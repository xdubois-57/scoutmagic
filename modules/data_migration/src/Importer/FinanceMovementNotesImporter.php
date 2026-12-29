<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\DataMigration\Importer;

use Core\Archive\ArchiveRejectedException;
use Core\Service\DateInput;
use Core\Service\TextNormalizerService;
use Modules\DataMigration\Finance\FinanceExportReader;
use Modules\Finance\Api\MovementNoteImportInterface;
use Modules\Finance\Api\NotedMovement;

/**
 * « Catégories et commentaires des mouvements » (issue #2074,
 * specifications.md §49.13): the category and the comment a former site had
 * given each bank movement, put back on the movements already imported here
 * from the bank's own statements.
 *
 * The source is the Excel file the former site exports from its finance
 * page, posted in this import's form; FinanceExportReader turns it into one
 * JSON line per movement line in the run's workspace. **It creates no
 * movement** — only a category the file names and ScoutMagic lacks.
 *
 * A line finds the movement it is one of two ways (issue #2222). When its
 * « Détails » carry the reference BNP Paribas Fortis wrote, by that
 * reference alone on the accounts of its IBAN — never its date, amount,
 * counterparty or communication, and never the other way when no movement
 * carries the reference. Otherwise by account, amount and date, then
 * counterparty and communication. It then replaces the category and the
 * comment the file fills, whatever the movement had. A line that finds none
 * is ignored; a line that finds several, or whose movement another line of
 * the file also finds, by either way, is ambiguous and writes nothing.
 *
 * Every deposit is a new source (a random installation id), so a later
 * export re-examines every line, and the import's own rule — the movement
 * already has this category and this comment — counts what has not changed
 * as « déjà présent ». « Relancer le même fichier » keeps the run's id and
 * re-applies nothing.
 */
final class FinanceMovementNotesImporter implements FormSourceImporter
{
    public const KEY = 'finances';
    public const FORMAT = 'finance-movement-notes';
    public const KIND = 'movement-notes';
    public const TARGET_TYPE = 'finance_movement';
    public const LINES_FILE = 'lines.jsonl';
    public const MAX_FILE_BYTES = 10 * 1024 * 1024;

    /** Days a movement's date may differ from the line's when none has the line's own date. */
    public const DATE_TOLERANCE_DAYS = 3;

    public const REASON_PENDING = 'Mouvement non finalisé sur l\'ancien site';
    public const REASON_NOTHING = 'Rien à reprendre sur cette ligne';
    public const REASON_ACCOUNT = 'Compte inconnu dans ScoutMagic';
    public const REASON_NO_MATCH = 'Aucun mouvement correspondant dans ScoutMagic';
    public const REASON_SEVERAL = 'Plusieurs mouvements correspondent';
    public const REASON_SEVERAL_ROUNDED_MOVEMENT = 'Plusieurs mouvements correspondent, dont un au libellé arrondi '
        . 'par un tableur : importez d\'abord de nouveau l\'extrait d\'origine de la banque, qui le répare';
    public const REASON_SEVERAL_ROUNDED_SOURCE = 'Plusieurs mouvements correspondent et la communication du fichier '
        . 'est arrondie par un tableur : demandez un export où elle est écrite en entier';
    /** The reasons that leave a line ambiguous: several movements could be it. */
    private const SEVERAL = [
        self::REASON_SEVERAL, self::REASON_SEVERAL_ROUNDED_MOVEMENT, self::REASON_SEVERAL_ROUNDED_SOURCE,
        self::REASON_REFERENCE_SEVERAL,
    ];
    public const REASON_REFERENCE_NO_MATCH = 'Aucun mouvement de ce compte ne porte cette référence bancaire';
    public const REASON_REFERENCE_SEVERAL = 'Plusieurs mouvements portent cette référence bancaire';
    public const REASON_REFERENCE_UNREADABLE = 'Référence bancaire illisible dans la colonne « Détails »';
    public const REASON_SAME_REFERENCE = 'Une autre ligne du fichier porte la même référence bancaire';
    public const REASON_TWIN = 'Ligne identique à une autre ligne du fichier';
    public const REASON_SHARED = 'Une autre ligne du fichier désigne le même mouvement';
    public const REASON_UNKNOWN_CATEGORY_ONLY = 'Catégorie non reprise, pas de commentaire';
    public const UNREADABLE_PREFIX = 'Ligne illisible : ';

    public const TAG_CATEGORY = 'category';
    public const TAG_COMMENT = 'comment';
    public const TAG_DATE_SHIFT = 'date-shift';
    /** Found by the bank reference of its « Détails ». */
    public const TAG_BANK_REFERENCE = 'bank-reference';
    /** A category ScoutMagic lacks, created when the line is written. */
    public const TAG_NEW_CATEGORY = 'new-category:';
    /** A category to create past the MAX_SHOWN_CATEGORIES first: created all the same, counted unnamed. */
    public const TAG_NEW_CATEGORY_OTHER = 'new-category-other';
    /** A category that cannot be created: a disabled one bears its name, or several do. */
    public const TAG_UNKNOWN_CATEGORY = 'unknown-category:';
    /** Such a category past the MAX_SHOWN_CATEGORIES first: counted unnamed. */
    public const TAG_UNKNOWN_CATEGORY_OTHER = 'unknown-category-other';

    /**
     * How many category names of the file, in file order, the preview and
     * the report may name one by one. Each name is a tag, kept with the
     * run's counts and rewritten at every slice: a free-text column must not
     * make thousands. The first ones of the file, whatever exists: the same
     * at every slice, so categories created by a slice do not let the next
     * one name others. It bounds what is shown, never what is taken — a
     * category past them is created all the same, and its lines are counted
     * (#2222).
     */
    public const MAX_SHOWN_CATEGORIES = 50;

    /** @var \Closure(string): bool */
    private \Closure $isUploadedFile;

    /**
     * The lines matched in this request, by what a match reads — a line and
     * the lines next to it ask about the same movements.
     *
     * @var array<string, array{0: NotedMovement, 1: bool}|string>
     */
    private array $matches = [];

    /**
     * The lines of the file being read that could claim a movement, for
     * telling whether two of them claim the same one (issue #2222): those
     * found by account and amount, by account|cents; the bank references
     * of those found by reference, by account.
     *
     * @var array{byAmount: array<string, list<array<string, mixed>>>, references: array<string, list<string>>}
     */
    private array $file = ['byAmount' => [], 'references' => []];

    /**
     * The movements the file's references designate, by account then id.
     * Which movement a reference designates does not change when a line is
     * written, so this outlives the writes $matches does not.
     *
     * @var array<string, array<int, true>>
     */
    private array $claimed = [];

    /**
     * @param (\Closure(string): bool)|null $isUploadedFile whether a path is a
     *        file PHP received with this request — `is_uploaded_file()`, which
     *        a test, posting no real request, replaces
     */
    public function __construct(
        private ?MovementNoteImportInterface $finance,
        private FinanceExportReader $reader = new FinanceExportReader(),
        ?\Closure $isUploadedFile = null
    ) {
        $this->isUploadedFile = $isUploadedFile ?? static fn (string $path): bool => is_uploaded_file($path);
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function requiredModule(): string
    {
        return 'finance';
    }

    public function title(): string
    {
        return 'Catégories et commentaires des mouvements';
    }

    public function description(): string
    {
        return 'La catégorie et le commentaire que l\'ancien site donnait à chaque mouvement bancaire, '
            . 'remis sur les mouvements déjà importés depuis les extraits.';
    }

    public function unitLabel(): string
    {
        return 'mouvements';
    }

    public function archiveFormat(): ?ArchiveFormat
    {
        return null;
    }

    public function sourceFormTemplate(): string
    {
        return '@data_migration/sources/finances.html.twig';
    }

    public function sourceFormContext(int $userAccountId): array
    {
        return ['finances_max_megabytes' => intdiv(self::MAX_FILE_BYTES, 1024 * 1024)];
    }

    public function acceptSource(array $fields, string $workspace, int $userAccountId): AcceptedSource
    {
        $file = $fields[self::FILE_FIELD] ?? null;
        if (!is_array($file) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new SourceRejectedException(
                (int) (is_array($file) ? ($file['error'] ?? 0) : 0) === UPLOAD_ERR_INI_SIZE
                    ? 'Le fichier est trop lourd pour ce serveur.'
                    : 'Choisissez le fichier Excel exporté de la page Finances de l\'ancien site.'
            );
        }
        $name = basename(str_replace('\\', '/', (string) ($file['name'] ?? '')));
        if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'xlsx') {
            throw new SourceRejectedException('Le fichier doit être un classeur Excel (.xlsx).');
        }
        $temporary = (string) ($file['tmp_name'] ?? '');
        if ($temporary === '' || !($this->isUploadedFile)($temporary)) {
            // Only a file PHP received with this very request is read, never
            // a path somebody wrote into the form (SECURITY.md checklist §2).
            throw new SourceRejectedException(
                'Choisissez le fichier Excel exporté de la page Finances de l\'ancien site.'
            );
        }
        $size = is_file($temporary) ? filesize($temporary) : false;
        if ($size === false || $size === 0) {
            throw new SourceRejectedException('Le fichier est vide.');
        }
        if ($size > self::MAX_FILE_BYTES) {
            throw new SourceRejectedException(sprintf(
                'Le fichier fait plus de %d Mo.',
                intdiv(self::MAX_FILE_BYTES, 1024 * 1024)
            ));
        }

        $xlsx = $workspace . '/source.xlsx';
        $lines = $workspace . '/' . self::LINES_FILE;
        if (!copy($temporary, $xlsx)) {
            throw new \RuntimeException('Cannot copy the deposited finance export.');
        }
        try {
            $this->reader->convert($xlsx, $lines);
        } finally {
            @unlink($xlsx);
        }

        return new AcceptedSource(
            'finance-notes:' . bin2hex(random_bytes(12)),
            self::FORMAT,
            [],
            $lines,
            $name !== '' ? $name : 'Export des finances'
        );
    }

    /**
     * @throws ArchiveRejectedException when the converted file was purged
     */
    public function items(ImportSource $source, int $from): iterable
    {
        $lines = array_map(
            fn (?array $line): ?array => $line !== null ? $this->withBankReference($line) : null,
            $this->lines($source)
        );
        $twins = [];
        /** @var array<string, list<int>> $byAmount account|cents => positions */
        $byAmount = [];
        $this->file = ['byAmount' => [], 'references' => []];
        $this->claimed = [];
        foreach ($lines as $position => $line) {
            if (!is_array($line) || !self::wouldWrite($line)) {
                continue;
            }
            $key = self::twinKey($line);
            $twins[$key] = ($twins[$key] ?? 0) + 1;
            if (is_string($line['bankReference'])) {
                $this->file['references'][(string) $line['account']][] = $line['bankReference'];
            } else {
                $byAmount[$line['account'] . '|' . $line['cents']][] = $position;
                $this->file['byAmount'][$line['account'] . '|' . $line['cents']][] = self::matchable($line);
            }
        }
        [$labels, $shown] = self::categoryNames($lines);

        foreach ($lines as $position => $line) {
            if ($position < $from) {
                continue;
            }
            yield $position => self::item(
                $position,
                $line,
                $twins,
                self::siblings($position, $lines, $byAmount),
                $labels,
                $shown
            );
        }
    }

    /**
     * The category names of the lines it writes, folded as the finance
     * module compares them (« Dons » and « dons » are one category), each
     * with its first spelling in the file; and which of them may be named —
     * the first MAX_SHOWN_CATEGORIES.
     *
     * @param array<int, array<string, mixed>|null> $lines
     * @return array{0: array<string, string>, 1: array<string, true>}
     */
    private static function categoryNames(array $lines): array
    {
        $labels = [];
        foreach ($lines as $line) {
            // A line never written (unreadable, not finalised) creates
            // nothing, and is not named either.
            $name = is_array($line) && self::wouldWrite($line) ? (string) ($line['category'] ?? '') : '';
            $key = TextNormalizerService::fold($name);
            if ($key !== '' && !isset($labels[$key])) {
                $labels[$key] = $name;
            }
        }
        $shown = array_fill_keys(array_slice(array_keys($labels), 0, self::MAX_SHOWN_CATEGORIES), true);

        return [$labels, $shown];
    }

    /**
     * The line with the bank reference its « Détails » carry, read by the
     * finance module as its statement import reads it — `bankReference`, or
     * null — and whether they carry one that cannot be read. The text itself
     * goes no further than this.
     *
     * @param array<string, mixed> $line
     * @return array<string, mixed>
     */
    private function withBankReference(array $line): array
    {
        $details = is_string($line['details'] ?? null) ? $line['details'] : '';
        unset($line['details']);
        $line['bankReference'] = null;
        $line['bankReferenceUnreadable'] = false;
        if ($details === '' || ($line['unreadable'] ?? null) !== null) {
            return $line;
        }
        $line['bankReference'] = $this->finance()->bankReferenceIn($details, (string) ($line['communication'] ?? ''));
        $line['bankReferenceUnreadable'] = $line['bankReference'] === null
            && $this->finance()->mentionsBankReference($details);

        return $line;
    }

    public function inspect(SourceItem $item, ImportContext $context): ItemVerdict
    {
        if ($item->isUnreadable()) {
            return ItemVerdict::ignored((string) $item->unreadableReason);
        }
        $line = $item->data;
        if (($line['twin'] ?? false) === true) {
            return ItemVerdict::ambiguous(
                is_string($line['bankReference'] ?? null) ? self::REASON_SAME_REFERENCE : self::REASON_TWIN
            );
        }
        if (trim((string) ($line['sequence'] ?? '')) === '0') {
            return ItemVerdict::ignored(self::REASON_PENDING);
        }
        $categoryName = (string) ($line['category'] ?? '');
        $comment = (string) ($line['comment'] ?? '');
        if ($categoryName === '' && $comment === '') {
            return ItemVerdict::ignored(self::REASON_NOTHING);
        }
        if (($line['bankReferenceUnreadable'] ?? false) === true) {
            // Never guessed, and never the other way either: the movement
            // the reference names may be another than the one it would find.
            return ItemVerdict::ignored(self::REASON_REFERENCE_UNREADABLE);
        }

        $match = $this->match($line);
        if (is_string($match)) {
            return in_array($match, self::SEVERAL, true)
                ? ItemVerdict::ambiguous($match)
                : ItemVerdict::ignored($match);
        }
        [$movement, $shifted] = $match;
        if ($this->isClaimedTwice($line, $movement)) {
            // Two lines of the file would each write this movement, the
            // second over the first: neither is applied.
            return ItemVerdict::ambiguous(self::REASON_SHARED);
        }

        $tags = $shifted ? [self::TAG_DATE_SHIFT] : [];
        if (is_string($line['bankReference'] ?? null)) {
            $tags[] = self::TAG_BANK_REFERENCE;
        }
        $categoryId = null;
        $createsCategory = false;
        if ($categoryName !== '') {
            $categoryId = $this->finance()->categoryIdByName($categoryName);
            if ($categoryId === null) {
                $shown = ($line['categoryShown'] ?? false) === true;
                $label = (string) ($line['categoryLabel'] ?? $categoryName);
                $createsCategory = $this->finance()->canCreateCategory($label);
                if ($createsCategory) {
                    $tags[] = $shown ? self::TAG_NEW_CATEGORY . $label : self::TAG_NEW_CATEGORY_OTHER;
                } else {
                    $tags[] = $shown ? self::TAG_UNKNOWN_CATEGORY . $label : self::TAG_UNKNOWN_CATEGORY_OTHER;
                    if ($comment === '') {
                        return ItemVerdict::ignored(self::REASON_UNKNOWN_CATEGORY_ONLY)->tagged(...$tags);
                    }
                }
            }
        }

        $changesCategory = $createsCategory || ($categoryId !== null
            && ($categoryId !== $movement->categoryId || !$movement->categoryIsManual));
        $changesComment = $comment !== '' && $comment !== $movement->comment;
        if (!$changesCategory && !$changesComment) {
            return ItemVerdict::present()->tagged(...$tags);
        }
        if ($changesCategory) {
            $tags[] = self::TAG_CATEGORY;
        }
        if ($changesComment) {
            $tags[] = self::TAG_COMMENT;
        }

        return ItemVerdict::import()->tagged(...$tags);
    }

    public function write(SourceItem $item, ImportContext $context): WrittenTarget
    {
        $match = $this->match($item->data);
        if (is_string($match)) {
            throw new \RuntimeException('The movement of this line can no longer be told apart.');
        }
        $movement = $match[0];
        $categoryName = (string) ($item->data['category'] ?? '');
        $comment = (string) ($item->data['comment'] ?? '');

        $categoryId = null;
        if ($categoryName !== '') {
            $categoryId = $this->finance()->categoryIdByName($categoryName);
            if ($categoryId === null) {
                // Created by the first line that needs it; the next ones find it.
                $categoryId = $this->finance()->createCategory(
                    (string) ($item->data['categoryLabel'] ?? $categoryName),
                    $context->userAccountId
                );
            }
        }
        $applied = $this->finance()->applyNotes(
            $movement->id,
            $categoryId,
            $comment !== '' ? $comment : null,
            $context->userAccountId
        );
        // What was matched before this write still names the same movements,
        // but no longer their category or comment.
        $this->matches = [];
        if (!$applied) {
            // The movement went between the match and the write (a purge):
            // a technical error, retried on the next run, never « imported ».
            throw new \RuntimeException('The movement of this line no longer exists.');
        }

        return new WrittenTarget(self::TARGET_TYPE, (string) $movement->id);
    }

    public function previewNotes(AnalysisSummary $summary): array
    {
        $notes = [];
        $categories = $summary->tag(self::TAG_CATEGORY);
        $comments = $summary->tag(self::TAG_COMMENT);
        if ($categories > 0 || $comments > 0) {
            $notes[] = PreviewNote::info(sprintf(
                'Seront remplacés : %s et %s. La valeur du fichier remplace celle de ScoutMagic, '
                . 'même choisie ou saisie à la main ; une cellule vide la laisse intacte.',
                self::counted($categories, 'catégorie', 'catégories'),
                self::counted($comments, 'commentaire', 'commentaires')
            ));
        }

        $byReference = $summary->tag(self::TAG_BANK_REFERENCE);
        if ($byReference > 0) {
            $notes[] = PreviewNote::info(sprintf(
                '%s retrouvé%s par la référence bancaire de la colonne « Détails », '
                . 'quels que soient sa date et son montant dans le fichier.',
                self::counted($byReference, 'ligne', 'lignes'),
                $byReference > 1 ? 'es' : 'e'
            ));
        }

        $shifted = $summary->tag(self::TAG_DATE_SHIFT);
        if ($shifted > 0) {
            $notes[] = PreviewNote::info(sprintf(
                '%s rapproché%s d\'un mouvement daté à %d jours d\'écart au plus, '
                . 'faute de mouvement à la même date.',
                self::counted($shifted, 'ligne', 'lignes'),
                $shifted > 1 ? 'es' : 'e',
                self::DATE_TOLERANCE_DAYS
            ));
        }

        $created = [];
        foreach ($summary->tags as $tag => $count) {
            if (str_starts_with($tag, self::TAG_NEW_CATEGORY)) {
                $created[] = sprintf(
                    '« %s » (%s)',
                    substr($tag, strlen(self::TAG_NEW_CATEGORY)),
                    self::counted($count, 'ligne', 'lignes')
                );
            }
        }
        $createdOthers = $summary->tag(self::TAG_NEW_CATEGORY_OTHER);
        if ($createdOthers > 0 && $created === []) {
            // The names shown are the file's first fifty, existing or not:
            // every one of them may already exist, leaving none to name.
            $notes[] = PreviewNote::info(sprintf(
                'Des catégories seront créées dans ScoutMagic, non nommées ici (%s). Renommez-les ou complétez '
                . 'leur description ensuite dans Configuration › Finances › Catégories si besoin.',
                self::counted($createdOthers, 'ligne', 'lignes')
            ));
        } elseif ($createdOthers > 0) {
            $created[] = sprintf(
                'et d\'autres, non nommées ici (%s)',
                self::counted($createdOthers, 'ligne', 'lignes')
            );
        }
        if ($created !== []) {
            $notes[] = PreviewNote::info(sprintf(
                '%s dans ScoutMagic : %s. Renommez-les ou complétez leur description ensuite dans '
                . 'Configuration › Finances › Catégories si besoin.',
                count($created) > 1 ? 'Catégories créées' : 'Catégorie créée',
                implode(', ', $created)
            ));
        }

        foreach ($summary->tags as $tag => $count) {
            if (!str_starts_with($tag, self::TAG_UNKNOWN_CATEGORY)) {
                continue;
            }
            $notes[] = PreviewNote::warning(sprintf(
                'Catégorie « %s » (%s) : ScoutMagic en a une désactivée de ce nom, ou plusieurs ; %s. '
                . 'Réactivez-la ou renommez le doublon dans Configuration › Finances › Catégories, puis déposez '
                . 'à nouveau le fichier avant de confirmer.',
                substr($tag, strlen(self::TAG_UNKNOWN_CATEGORY)),
                self::counted($count, 'ligne', 'lignes'),
                $count > 1
                    ? 'la catégorie de ces mouvements ne change pas, leur commentaire est repris'
                    : 'la catégorie de ce mouvement ne change pas, son commentaire est repris'
            ));
        }

        $others = $summary->tag(self::TAG_UNKNOWN_CATEGORY_OTHER);
        if ($others > 0) {
            $notes[] = PreviewNote::warning(
                ($others === 1
                    ? '1 ligne porte une autre catégorie que ScoutMagic ne peut pas créer, une désactivée ou '
                        . 'plusieurs portant son nom : la catégorie de ce mouvement ne change pas, '
                        . 'son commentaire est repris.'
                    : sprintf(
                        '%d lignes portent d\'autres catégories que ScoutMagic ne peut pas créer, une désactivée '
                        . 'ou plusieurs portant leur nom : la catégorie de ces mouvements ne change pas, '
                        . 'leur commentaire est repris.',
                        $others
                    ))
                . ' Vérifiez-les dans Configuration › Finances › Catégories, puis déposez à nouveau le fichier.'
            );
        }

        $pending = $summary->ignoredReasons[self::REASON_PENDING] ?? 0;
        if ($pending > 0) {
            $notes[] = PreviewNote::info(
                self::counted($pending, 'mouvement non finalisé', 'mouvements non finalisés')
                . ' sur l\'ancien site : non repris.'
            );
        }

        return $notes;
    }

    public function effects(): array
    {
        return [
            'Aucun mouvement n\'est créé : seuls la catégorie et le commentaire de mouvements déjà importés '
                . 'changent.',
            'Une catégorie que ScoutMagic ne connaît pas est créée, sous le nom que le fichier lui donne.',
            'Une cellule remplie remplace la valeur de ScoutMagic, même choisie ou saisie à la main ; '
                . 'une cellule vide la laisse intacte.',
            'La catégorie reprise compte comme un choix manuel : les règles automatiques ne la changent plus.',
            'Aucun courriel, aucune notification.',
        ];
    }

    /**
     * The one movement a line is, with whether it was found at a shifted
     * date — or why there is none.
     *
     * @param array<string, mixed> $line
     * @return array{0: NotedMovement, 1: bool}|string
     */
    private function match(array $line): array|string
    {
        $key = self::twinKey($line) . '|' . (string) ($line['date'] ?? '');
        if (!array_key_exists($key, $this->matches)) {
            $this->matches[$key] = is_string($line['bankReference'] ?? null)
                ? $this->resolveByReference((string) ($line['account'] ?? ''), $line['bankReference'])
                : $this->resolve($line);
        }

        return $this->matches[$key];
    }

    /**
     * The one movement of the accounts of this IBAN keyed by this bank
     * reference — nothing else of the line is read (issue #2222).
     *
     * @return array{0: NotedMovement, 1: bool}|string
     */
    private function resolveByReference(string $iban, string $bankReference): array|string
    {
        $accounts = $this->finance()->accountIdsForIban($iban);
        if ($accounts === []) {
            return self::REASON_ACCOUNT;
        }
        $found = $this->finance()->movementsWithBankReferences($accounts, [$bankReference]);
        if ($found === []) {
            return self::REASON_REFERENCE_NO_MATCH;
        }

        return count($found) > 1 ? self::REASON_REFERENCE_SEVERAL : [$found[0], false];
    }

    /**
     * Whether another line of the file, by either way, finds this movement
     * too. A line found by amount and date meets the others found so near
     * it (its siblings) and every movement the file's references designate;
     * a line found by reference meets the lines found by amount and date
     * that could reach its movement: same account and amount, a date at
     * most DATE_TOLERANCE_DAYS from the movement's. The whole file is read
     * at every slice, so this holds across slices too.
     *
     * @param array<string, mixed> $line
     */
    private function isClaimedTwice(array $line, NotedMovement $movement): bool
    {
        $account = (string) ($line['account'] ?? '');
        if (is_string($line['bankReference'] ?? null)) {
            $day = DateInput::iso($movement->date);
            foreach ($this->file['byAmount'][$account . '|' . $movement->amountCents] ?? [] as $other) {
                $otherDay = DateInput::iso((string) ($other['date'] ?? ''));
                if ($day === null || $otherDay === null
                    || (int) $day->diff($otherDay)->days > self::DATE_TOLERANCE_DAYS) {
                    continue;
                }
                $found = $this->match($other);
                if (is_array($found) && $found[0]->id === $movement->id) {
                    return true;
                }
            }

            return false;
        }

        foreach ((array) ($line['siblings'] ?? []) as $sibling) {
            $other = is_array($sibling) ? $this->match($sibling) : null;
            if (is_array($other) && $other[0]->id === $movement->id) {
                return true;
            }
        }

        return isset($this->claimedByReferences($account)[$movement->id]);
    }

    /**
     * @return array<int, true> the movements the file's references on this account designate
     */
    private function claimedByReferences(string $iban): array
    {
        if (!isset($this->claimed[$iban])) {
            $references = $this->file['references'][$iban] ?? [];
            $accounts = $references !== [] ? $this->finance()->accountIdsForIban($iban) : [];
            $this->claimed[$iban] = [];
            foreach ($this->finance()->movementsWithBankReferences($accounts, $references) as $movement) {
                $this->claimed[$iban][$movement->id] = true;
            }
        }

        return $this->claimed[$iban];
    }

    /**
     * @param array<string, mixed> $line
     * @return array{0: NotedMovement, 1: bool}|string
     */
    private function resolve(array $line): array|string
    {
        $accounts = $this->finance()->accountIdsForIban((string) ($line['account'] ?? ''));
        if ($accounts === []) {
            return self::REASON_ACCOUNT;
        }

        $date = (string) ($line['date'] ?? '');
        $cents = (int) ($line['cents'] ?? 0);
        $shifted = false;
        $candidates = $this->finance()->movementsOf($accounts, $cents, $date, $date);
        $day = DateInput::iso($date);
        if ($candidates === [] && $day !== null) {
            $tolerance = 'P' . self::DATE_TOLERANCE_DAYS . 'D';
            $candidates = $this->finance()->movementsOf(
                $accounts,
                $cents,
                $day->sub(new \DateInterval($tolerance))->format('Y-m-d'),
                $day->add(new \DateInterval($tolerance))->format('Y-m-d')
            );
            $shifted = true;
        }

        $counterparty = (string) ($line['counterparty'] ?? '');
        $sameCounterparty = static fn (NotedMovement $movement): bool =>
            $counterparty !== '' && $movement->counterpartyIban === $counterparty;
        $candidates = self::narrowed($candidates, $sameCounterparty);
        $communication = self::comparable((string) ($line['communication'] ?? ''));
        $sameCommunication = static fn (NotedMovement $movement): bool =>
            $communication !== '' && str_contains(self::comparable($movement->bankText), $communication);
        $candidates = self::narrowed($candidates, $sameCommunication);

        if ($candidates === []) {
            return self::REASON_NO_MATCH;
        }
        if (count($candidates) > 1) {
            // A rounded communication tells nothing apart (issue #2159): the
            // line stays unmatched, and the reason says what would match it.
            if (self::isRounded((string) ($line['communication'] ?? ''))) {
                return self::REASON_SEVERAL_ROUNDED_SOURCE;
            }
            foreach ($candidates as $candidate) {
                if (self::isRounded($candidate->bankText)) {
                    return self::REASON_SEVERAL_ROUNDED_MOVEMENT;
                }
            }

            return self::REASON_SEVERAL;
        }

        return [$candidates[0], $shifted && $candidates[0]->date !== $date];
    }

    /**
     * « 1,03195E+11 »: what a spreadsheet writes for a communication of twelve
     * digits or more, its dropped digits lost — the same reading as the
     * finance module's import, which refuses a statement carrying one. A
     * smaller power of ten is a number a spreadsheet writes whole, so text.
     */
    private static function isRounded(string $text): bool
    {
        return preg_match('/^\s*[1-9](?:[.,]\d+)?\s*[eE]\+?(\d+)\s*$/', $text, $m) === 1 && (int) $m[1] >= 11;
    }

    /**
     * The candidates the test keeps, when it keeps one or more; all of them
     * otherwise — a statement format that does not carry the counterparty
     * or the communication must not make a line match nothing.
     *
     * @param list<NotedMovement> $candidates
     * @param \Closure(NotedMovement): bool $test
     * @return list<NotedMovement>
     */
    private static function narrowed(array $candidates, \Closure $test): array
    {
        if (count($candidates) < 2) {
            return $candidates;
        }
        $kept = array_values(array_filter($candidates, $test));

        return $kept !== [] ? $kept : $candidates;
    }

    /**
     * A communication or a bank label reduced to what both sides write the
     * same way: a structured communication keeps its twelve digits, any
     * other text is folded (case, accents, punctuation and spacing).
     */
    private static function comparable(string $text): string
    {
        if (preg_match('#\+\+\+\s*(\d{3})\s*/\s*(\d{4})\s*/\s*(\d{5})\s*\+\+\+#', $text, $m) === 1) {
            return $m[1] . $m[2] . $m[3];
        }
        $digits = preg_replace('/\D/', '', $text) ?? '';
        if (strlen($digits) === 12 && preg_match('/^[\d\s\/+.-]+$/', $text) === 1) {
            return $digits;
        }

        return str_replace(' ', '', TextNormalizerService::fold($text));
    }

    /**
     * Whether a line has something to write: only those can claim a
     * movement, so only those can be twins of one another.
     *
     * @param array<string, mixed> $line
     */
    private static function wouldWrite(array $line): bool
    {
        return ($line['unreadable'] ?? null) === null
            && ($line['bankReferenceUnreadable'] ?? false) !== true
            && trim((string) ($line['sequence'] ?? '')) !== '0'
            && ((string) ($line['category'] ?? '') !== '' || (string) ($line['comment'] ?? '') !== '');
    }

    /**
     * The other lines of the file that could land on the same movement as
     * the line at `$position`: something to write, the same account and
     * amount, a date close enough that both date windows can meet.
     *
     * @param array<int, array<string, mixed>|null> $lines
     * @param array<string, list<int>> $byAmount
     * @return list<array<string, mixed>>
     */
    private static function siblings(int $position, array $lines, array $byAmount): array
    {
        $line = $lines[$position] ?? null;
        if (!is_array($line) || !self::wouldWrite($line) || is_string($line['bankReference'] ?? null)) {
            return [];
        }
        // Calendar days, not seconds: across a clock change two dates six
        // days apart are six days and an hour apart in seconds.
        $day = DateInput::iso((string) $line['date']);
        if ($day === null) {
            return [];
        }
        $siblings = [];
        foreach ($byAmount[$line['account'] . '|' . $line['cents']] ?? [] as $other) {
            $candidate = $lines[$other];
            if ($other === $position || !is_array($candidate)) {
                continue;
            }
            $otherDay = DateInput::iso((string) $candidate['date']);
            if ($otherDay !== null && (int) $day->diff($otherDay)->days <= 2 * self::DATE_TOLERANCE_DAYS) {
                $siblings[] = self::matchable($candidate);
            }
        }

        return $siblings;
    }

    /**
     * What resolve() reads of a line found by amount and date.
     *
     * @param array<string, mixed> $line
     * @return array<string, mixed>
     */
    private static function matchable(array $line): array
    {
        return ['bankReference' => null] + array_intersect_key(
            $line,
            array_flip(['account', 'date', 'cents', 'counterparty', 'communication'])
        );
    }

    /**
     * Two lines of one key are the same movement twice: by account and
     * bank reference for a line that has one, by everything resolve()
     * reads otherwise.
     *
     * @param array<string, mixed> $line
     */
    private static function twinKey(array $line): string
    {
        if (is_string($line['bankReference'] ?? null)) {
            return 'reference|' . (string) ($line['account'] ?? '') . '|' . $line['bankReference'];
        }

        return implode('|', [
            (string) ($line['account'] ?? ''),
            (string) ($line['date'] ?? ''),
            (string) ($line['cents'] ?? ''),
            (string) ($line['counterparty'] ?? ''),
            self::comparable((string) ($line['communication'] ?? '')),
        ]);
    }

    /**
     * @param array<string, mixed>|null $line
     * @param array<string, int> $twins
     * @param list<array<string, mixed>> $siblings
     * @param array<string, string> $labels folded name => first spelling
     * @param array<string, true> $shown folded names the preview names
     */
    private static function item(
        int $position,
        ?array $line,
        array $twins,
        array $siblings,
        array $labels,
        array $shown
    ): SourceItem
    {
        if ($line === null) {
            return SourceItem::unreadable(
                self::KIND,
                'ligne n° ' . ($position + 1),
                self::UNREADABLE_PREFIX . 'contenu inattendu'
            );
        }
        $reference = self::reference($line);
        if (($line['unreadable'] ?? null) !== null) {
            return SourceItem::unreadable(
                self::KIND,
                $reference,
                self::UNREADABLE_PREFIX . (string) $line['unreadable']
            );
        }
        $sourceId = 'row:' . (int) ($line['row'] ?? 0) . ':' . hash('sha256', (string) json_encode($line));
        $line['twin'] = self::wouldWrite($line) && ($twins[self::twinKey($line)] ?? 0) > 1;
        $line['siblings'] = $siblings;
        $folded = TextNormalizerService::fold((string) ($line['category'] ?? ''));
        $line['categoryShown'] = isset($shown[$folded]);
        if (isset($labels[$folded])) {
            // Every spelling of one category is created, and announced, as the first.
            $line['categoryLabel'] = $labels[$folded];
        }

        return new SourceItem(self::KIND, $sourceId, $line, $reference);
    }

    /**
     * What the preview and the report show: the line of the file, its date
     * and its amount — never a name, a communication or a comment (D8).
     *
     * @param array<string, mixed> $line
     */
    private static function reference(array $line): string
    {
        $parts = ['ligne ' . (int) ($line['row'] ?? 0)];
        $date = is_string($line['date'] ?? null) ? DateInput::iso($line['date']) : null;
        if ($date !== null) {
            $parts[] = $date->format('d/m/Y');
        }
        if (is_int($line['cents'] ?? null)) {
            $parts[] = number_format($line['cents'] / 100, 2, ',', "\u{202F}") . ' €';
        }

        return implode(' · ', $parts);
    }

    /**
     * The lines of the converted file, by position; a line that is not a
     * JSON object comes back as null.
     *
     * @return array<int, array<string, mixed>|null>
     *
     * @throws ArchiveRejectedException
     */
    private function lines(ImportSource $source): array
    {
        $file = $source->filePath !== null ? @fopen($source->filePath, 'rb') : false;
        if ($file === false) {
            // Purged 24 hours after the run's last move, like an archive.
            throw new ArchiveRejectedException(
                'Le fichier déposé n\'est plus sur le serveur. Déposez-le à nouveau.'
            );
        }

        $lines = [];
        try {
            while (($text = fgets($file)) !== false) {
                $decoded = json_decode($text, true);
                $lines[] = is_array($decoded) && !array_is_list($decoded) ? $decoded : null;
            }
        } finally {
            fclose($file);
        }

        return $lines;
    }

    private static function counted(int $count, string $singular, string $plural): string
    {
        return $count . ' ' . ($count > 1 ? $plural : $singular);
    }

    private function finance(): MovementNoteImportInterface
    {
        return $this->finance ?? throw new \LogicException('The finance module is not enabled.');
    }
}

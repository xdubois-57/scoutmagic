<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\DataMigration\Importer;

use Core\Archive\ArchiveLimits;
use Core\Archive\ArchiveRejectedException;
use Core\Import\MemberRepository;
use Core\Member\ImportedMemberEmailWriter;
use Core\Member\MemberEmailException;
use Core\Member\MemberEmailService;
use Core\Service\DateInput;
use Modules\DataMigration\Repository\ItemMappingRepository;

/**
 * « Adresses e-mail secondaires » — format `scoutmagic-member-emails` 1.x,
 * documented for exporters in `docs/formats/data-migration/member-emails.md`.
 *
 * One line of `emails.jsonl` is one address of one member: the member by
 * their Desk id (merge aliases included, through
 * `Core\Import\MemberRepository::findByDeskId()`), the address as the old
 * site holds it. Secondary addresses are a core capability, so there is no
 * `Api\` contract and no required module: the address goes through
 * `Core\Member\ImportedMemberEmailWriter`, the core's own door onto
 * `member_emails`.
 *
 * Every imported address is confirmed at once and nothing is sent — that is
 * the maintainer's decision, written in the format document and repeated
 * in the preview. Never an overwrite: an address the member already has, in
 * any status, is « déjà présente » and left exactly as it is.
 *
 * What the mapping table keeps — for good, it is never deleted — is the
 * site's keyed blind index of the normalised address, never the address
 * and never an unkeyed hash of it (which anybody holding the table could
 * test guessed addresses against): `<desk_id>/<blind index>`.
 *
 * Two lines of the file giving the same member the same address: the
 * first is imported, the later ones are ignored. That is decided in
 * {@see items()}, from the lines alone and before the engine's own
 * deduplication, so the analysis and the execution count the same.
 */
final class MemberEmailsImporter implements Importer
{
    public const KEY = 'adresses-secondaires';
    public const FORMAT = 'scoutmagic-member-emails';
    public const MAJOR_VERSION = 1;
    public const KIND = 'email';
    public const TARGET_TYPE = 'member_email';
    public const LINES = 'emails.jsonl';

    /** Lines of `emails.jsonl`; a longer file refuses the archive. */
    public const MAX_LINES = 50000;

    /** `emails.jsonl` decompressed, and the whole archive decompressed. */
    public const MAX_ENTRY_BYTES = 16 * 1024 * 1024;

    /** The archive as dropped. */
    public const MAX_ARCHIVE_BYTES = 16 * 1024 * 1024;

    /** A Desk id is at most 50 characters on this site (`members.desk_id`). */
    private const MAX_DESK_ID_BYTES = 100;

    public const REASON_UNKNOWN_MEMBER = 'Membre introuvable dans ScoutMagic';
    public const REASON_UNREADABLE_LINE = 'Ligne illisible';
    public const REASON_MISSING_FIELD = 'Champ obligatoire manquant';
    public const REASON_NUMERIC_ID = 'Identifiant numérique';
    public const REASON_DUPLICATE = 'Adresse en double dans le fichier';

    /** Tag of a line whose address the member already has. */
    public const TAG_ALREADY_THERE = 'already_there';

    /**
     * Addresses of the lines before one, kept with it for the analysis's
     * count of the member's cap. A member holds at most five secondary
     * addresses, so only the first few earlier lines can matter; the bound
     * keeps a file that repeats one member 50 000 times linear.
     */
    private const MAX_EARLIER = 25;

    /**
     * @param int $maxLines the file's ceiling, a parameter only for the tests
     */
    public function __construct(
        private MemberRepository $members,
        private ImportedMemberEmailWriter $emails,
        private ItemMappingRepository $mappings,
        private int $maxLines = self::MAX_LINES
    ) {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function requiredModule(): ?string
    {
        return null;
    }

    public function title(): string
    {
        return 'Adresses e-mail secondaires';
    }

    public function description(): string
    {
        return 'Les adresses supplémentaires des membres sur l\'ancien site, rattachées par leur identifiant Desk. '
            . 'Elles sont confirmées aussitôt, sans courriel.';
    }

    public function unitLabel(): string
    {
        return 'adresses';
    }

    public function archiveFormat(): ArchiveFormat
    {
        return new ArchiveFormat(
            self::FORMAT,
            self::MAJOR_VERSION,
            new ArchiveLimits(
                // manifest.json, emails.jsonl and a directory entry an
                // archiver may add.
                3,
                self::MAX_ENTRY_BYTES,
                self::MAX_ENTRY_BYTES,
                ['json', 'jsonl']
            ),
            self::MAX_ARCHIVE_BYTES
        );
    }

    /**
     * Reads `emails.jsonl` from its first line every time and yields from
     * `$from`: whether a line repeats an earlier one depends on the lines
     * before it, which an earlier slice read.
     *
     * @throws ArchiveRejectedException when the file has more than {@see MAX_LINES} lines
     */
    public function items(ImportSource $source, int $from): iterable
    {
        /** @var array<string, true> $seen « desk id \n address » of the well-formed lines before */
        $seen = [];
        /** @var array<string, list<string>> $earlier desk id => addresses of the lines before it, in order */
        $earlier = [];

        foreach ($source->jsonLines(self::LINES, 0) as $position => $row) {
            if ($position >= $this->maxLines) {
                throw new ArchiveRejectedException(sprintf(
                    'Le fichier « %s » compte plus de %d lignes.',
                    self::LINES,
                    $this->maxLines
                ));
            }

            $reference = 'ligne ' . ($position + 1);
            $parsed = $row === null ? self::REASON_UNREADABLE_LINE : $this->parse($row);

            if (is_array($parsed)) {
                $couple = $parsed['desk_id'] . "\n" . $parsed['email'];
                $reference = self::referenceOf($parsed['desk_id'], $reference);
                if (isset($seen[$couple])) {
                    $parsed = self::REASON_DUPLICATE;
                } else {
                    $seen[$couple] = true;
                    $parsed['earlier'] = $earlier[$parsed['desk_id']] ?? [];
                    if (count($parsed['earlier']) < self::MAX_EARLIER) {
                        $earlier[$parsed['desk_id']][] = $parsed['email'];
                    }
                }
            } elseif (is_string($named = $row['desk_id'] ?? null) && $named !== '') {
                // The line names its member: the report says which one,
                // never the address.
                $reference = self::referenceOf($named, $reference);
            }

            if ($position < $from) {
                continue;
            }

            yield $position => is_string($parsed)
                ? SourceItem::unreadable(self::KIND, $reference, $parsed)
                : new SourceItem(
                    self::KIND,
                    $this->sourceIdOf($parsed['desk_id'], $parsed['email']),
                    $parsed,
                    $reference
                );
        }
    }

    public function inspect(SourceItem $item, ImportContext $context): ItemVerdict
    {
        $data = self::data($item);

        $member = $this->members->findByDeskId($data['desk_id']);
        if ($member === null) {
            return ItemVerdict::ignored(self::REASON_UNKNOWN_MEMBER);
        }

        // The Desk address is the member's own whatever rows hold it, so it
        // is judged before « already there » (a Desk status row would
        // otherwise hide it).
        if ($this->emails->isPrimaryAddress($member['id'], $data['email'])) {
            return ItemVerdict::ignored(ImportedMemberEmailWriter::REASON_PRIMARY);
        }

        // An address the member has is left as it is, whatever its status.
        if ($this->emails->hasAddress($member['id'], $data['email'])) {
            return ItemVerdict::present()->tagged(self::TAG_ALREADY_THERE);
        }

        $reason = $this->emails->rejectionReason(
            $member['id'],
            $data['email'],
            $context->executing ? 0 : $this->plannedBefore($item, $context, $member['id'])
        );

        return $reason === null ? ItemVerdict::import() : ItemVerdict::ignored($reason);
    }

    public function write(SourceItem $item, ImportContext $context): WrittenTarget
    {
        $data = self::data($item);
        $member = $this->members->findByDeskId($data['desk_id'])
            ?? throw new \RuntimeException('The member of an imported address vanished since its inspection.');

        try {
            $id = $this->emails->write(
                $member['id'],
                $data['email'],
                DateInput::fromStorage($data['added_at']),
                $context->userAccountId
            );
        } catch (MemberEmailException $e) {
            // Taken or filled between the inspection and this write: counted
            // as an error and rolled back, never forced.
            throw new \RuntimeException('The address can no longer be imported: ' . $e->getMessage(), 0, $e);
        }
        if ($id === null) {
            throw new \RuntimeException('The member got this address while it was being imported.');
        }

        return new WrittenTarget(self::TARGET_TYPE, (string) $id);
    }

    public function previewNotes(AnalysisSummary $summary): array
    {
        $notes = [
            PreviewNote::warning(
                'Chaque adresse importée est confirmée aussitôt : elle reçoit les messages du membre et permet '
                . 'de se connecter à son nom, sans qu\'il ait cliqué sur un lien. Vérifiez que l\'ancien site ne '
                . 'vous a donné que des adresses en service.'
            ),
        ];

        $there = $summary->tag(self::TAG_ALREADY_THERE);
        if ($there > 0) {
            $notes[] = PreviewNote::info($there === 1
                ? '1 adresse est déjà sur la fiche du membre. Elle est laissée telle quelle.'
                : $there . ' adresses sont déjà sur la fiche de leur membre. Elles sont laissées telles quelles.');
        }

        return $notes;
    }

    public function effects(): array
    {
        return [
            'Aucun courriel n\'est envoyé : ni lien de confirmation, ni alerte de sécurité au membre.',
            'Aucune adresse existante n\'est modifiée, confirmée ni réactivée, et l\'adresse Desk n\'est pas touchée.',
            'Le domaine des adresses n\'est pas vérifié.',
            'Chaque adresse importée est inscrite au journal, sans l\'adresse elle-même.',
        ];
    }

    /**
     * How many addresses of the same member, on lines before this one, the
     * execution will have added by the time it reaches this line. The
     * analysis writes nothing, so it counts them itself, with the same
     * rules; at the execution they are in the database.
     */
    private function plannedBefore(SourceItem $item, ImportContext $context, int $memberId): int
    {
        $deskId = self::data($item)['desk_id'];
        $added = 0;
        foreach (self::data($item)['earlier'] as $address) {
            // What the engine skips before inspecting: an address a former
            // run imported, which the member may have removed since.
            $sourceId = $this->sourceIdOf($deskId, $address);
            if (
                $this->emails->hasAddress($memberId, $address)
                || $this->mappings->exists($context->installationId, $context->format, self::KIND, $sourceId)
            ) {
                continue;
            }
            $refused = $this->emails->rejectionReason($memberId, $address, $added) !== null;
            if (!$refused && ++$added >= MemberEmailService::MAX_MANUAL_EMAILS) {
                break;
            }
        }

        return $added;
    }

    /**
     * One line, checked for what does not need the database. A French
     * reason when it falls short.
     *
     * @param array<string, mixed> $row
     * @return array{desk_id: string, email: string, added_at: ?string, earlier: list<string>}|string
     */
    private function parse(array $row): array|string
    {
        $deskId = $row['desk_id'] ?? null;
        if (is_int($deskId) || is_float($deskId)) {
            return self::REASON_NUMERIC_ID;
        }
        $deskId = SourceItem::idFrom($deskId);
        $email = $row['email'] ?? null;
        if ($deskId === null || !is_string($email) || trim($email) === '') {
            return self::REASON_MISSING_FIELD;
        }

        $normalized = $this->emails->normalize($email);
        if ($normalized === null) {
            return ImportedMemberEmailWriter::REASON_INVALID;
        }
        if (strlen($deskId) > self::MAX_DESK_ID_BYTES) {
            // No member of this site carries such an id.
            return self::REASON_UNKNOWN_MEMBER;
        }

        return [
            'desk_id' => $deskId,
            'email' => $normalized,
            'added_at' => self::addedAt($row['added_at'] ?? null),
            'earlier' => [],
        ];
    }

    /** What the mapping table keeps: the Desk id and the keyed blind index of the address, never the address. */
    private function sourceIdOf(string $deskId, string $normalizedAddress): string
    {
        return $deskId . '/' . $this->emails->addressKey($normalizedAddress);
    }

    /**
     * What the report shows of a line: its member's Desk id and its number.
     * A Desk id that looks like an address (a malformed export) is left
     * out, so that the report never holds one.
     */
    private static function referenceOf(string $deskId, string $line): string
    {
        return str_contains($deskId, '@') ? $line : 'desk ' . mb_strimwidth($deskId, 0, 60, '…') . ' · ' . $line;
    }

    /** The old site's date if it is a well-formed ISO 8601 instant with a zone, else null. */
    private static function addedAt(mixed $value): ?string
    {
        if (
            !is_string($value)
            || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/', $value) !== 1
        ) {
            return null;
        }

        return DateInput::fromStorage($value) === null ? null : $value;
    }

    /**
     * @return array{desk_id: string, email: string, added_at: ?string, earlier: list<string>}
     */
    private static function data(SourceItem $item): array
    {
        $data = $item->data;
        $earlier = is_array($data['earlier'] ?? null) ? array_values(array_filter($data['earlier'], 'is_string')) : [];
        $addedAt = $data['added_at'] ?? null;

        return [
            'desk_id' => (string) ($data['desk_id'] ?? ''),
            'email' => (string) ($data['email'] ?? ''),
            'added_at' => is_string($addedAt) ? $addedAt : null,
            'earlier' => $earlier,
        ];
    }
}

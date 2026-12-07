<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Request\Copy;

use Core\Privacy\PersonalDataReport;

/**
 * What the superadmin decided on the review screen of a copy (chantier
 * RGPD, IT-11, « Un écran de relecture montre chaque bloc et permet d'en
 * écarter un ou de masquer un passage qui concerne un tiers »):
 *
 * - **blocks, lines and files discarded**, each named by its position in
 *   the report — `module.block`, `module.block.line`, `module.file`. A
 *   position means something only for the data the page showed; the review
 *   is applied only if the data still has the fingerprint the page showed
 *   ({@see PersonalDataFingerprint}), so a position never lands on another
 *   line;
 * - **passages masked**, one per line of the form: every occurrence, in
 *   every value of the copy, whatever its case, is replaced by
 *   {@see MASK}. A passage is a third party's name, a phrase about
 *   somebody else; an attachment cannot be masked, only discarded.
 *
 * {@see apply()} builds the {@see ReviewedCopy} the archive is written
 * from: what was discarded or masked is absent from it, not hidden. It is
 * applied the moment the review is posted, and the reviewed copy is what
 * waits for the build task — the review itself, which names third parties
 * in its passages, is kept nowhere.
 */
final class PrivacyExportReview
{
    /** What a masked passage becomes in the copy. */
    public const MASK = '[passage masqué]';

    public const MAX_MASKS = 50;

    /** Shorter, a passage would mask fragments of every word. */
    public const MASK_MIN_LENGTH = 2;

    public const MASK_MAX_LENGTH = 200;

    /**
     * The field the review form posts last, always `1`. PHP drops the
     * fields past `max_input_vars`, last first: a long review cut short
     * arrives without it — and without the checkboxes and passages that
     * followed the cut, which would otherwise read as « nothing to discard,
     * nothing to mask ». A review without it is refused
     * ({@see PrivacyExportService::prepare()}).
     */
    public const COMPLETE_FIELD = 'review_complete';

    /**
     * @param list<string> $blocks
     * @param list<string> $records
     * @param list<string> $files
     * @param list<string> $masks
     */
    private function __construct(
        private readonly array $blocks,
        private readonly array $records,
        private readonly array $files,
        private readonly array $masks
    ) {
    }

    public static function none(): self
    {
        return new self([], [], [], []);
    }

    /**
     * The review as the page posted it, checked against the report the page
     * was built from: a position the report does not have is refused — a
     * forged form, or a page older than the data.
     *
     * @param array<string, mixed> $input `discard_block`, `discard_record`,
     *        `discard_file` (lists of positions) and `masks` (one passage
     *        per line)
     * @throws PrivacyExportException
     */
    public static function fromForm(array $input, PersonalDataReport $report): self
    {
        $blocks = self::positions($input['discard_block'] ?? [], 2);
        $records = self::positions($input['discard_record'] ?? [], 3);
        $files = self::positions($input['discard_file'] ?? [], 2);
        foreach ($blocks as $position) {
            [$m, $b] = array_map('intval', explode('.', $position));
            if (!isset($report->modules[$m]->export->blocks[$b])) {
                throw PrivacyExportException::stale();
            }
        }
        foreach ($records as $position) {
            [$m, $b, $r] = array_map('intval', explode('.', $position));
            if (!isset($report->modules[$m]->export->blocks[$b]->records[$r])) {
                throw PrivacyExportException::stale();
            }
        }
        foreach ($files as $position) {
            [$m, $f] = array_map('intval', explode('.', $position));
            if (!isset($report->modules[$m]->export->files[$f])) {
                throw PrivacyExportException::stale();
            }
        }

        return new self($blocks, $records, $files, self::masksOf($input['masks'] ?? ''));
    }

    /** @return list<string> */
    public function masks(): array
    {
        return $this->masks;
    }

    /** @return array{blocks: list<string>, records: list<string>, files: list<string>} */
    public function discarded(): array
    {
        return ['blocks' => $this->blocks, 'records' => $this->records, 'files' => $this->files];
    }

    public function changesNothing(): bool
    {
        return $this->blocks === [] && $this->records === [] && $this->files === [] && $this->masks === [];
    }

    /**
     * The copy as the archive will hold it: discarded blocks, lines and
     * files left out, every value made text and its masked passages
     * replaced. A module left with nothing is left out too.
     */
    public function apply(PersonalDataReport $report): ReviewedCopy
    {
        $pattern = $this->maskPattern();
        $blocks = array_flip($this->blocks);
        $records = array_flip($this->records);
        $files = array_flip($this->files);
        $altered = !$this->changesNothing();

        $modules = [];
        foreach ($report->modules as $m => $module) {
            $keptBlocks = [];
            foreach ($module->export->blocks as $b => $block) {
                if (isset($blocks["{$m}.{$b}"])) {
                    continue;
                }
                $keptRecords = [];
                foreach ($block->records as $r => $record) {
                    if (isset($records["{$m}.{$b}.{$r}"])) {
                        continue;
                    }
                    $values = [];
                    foreach ($record as $label => $value) {
                        $values[(string) $label] = self::masked(self::textOf($value), $pattern);
                    }
                    $keptRecords[] = $values;
                }
                if ($keptRecords === []) {
                    continue;
                }
                $keptBlocks[] = ['title' => $block->title, 'note' => $block->note, 'records' => $keptRecords];
            }
            $keptFiles = [];
            foreach ($module->export->files as $f => $file) {
                if (!isset($files["{$m}.{$f}"])) {
                    $keptFiles[] = ['label' => $file->label, 'file' => $file];
                }
            }
            if ($keptBlocks !== [] || $keptFiles !== []) {
                $modules[] = ['module' => $module->moduleName, 'blocks' => $keptBlocks, 'files' => $keptFiles];
            }
        }

        $unanswered = [];
        foreach ($report->failures as $failure) {
            $unanswered[$failure->moduleName] = true;
        }

        return new ReviewedCopy($modules, array_map('strval', array_keys($unanswered)), $altered);
    }

    /**
     * One alternation of every passage, the longest first, matched without
     * regard to case: one pass over each value, so a passage replaced is
     * never matched again inside {@see MASK}.
     */
    private function maskPattern(): ?string
    {
        if ($this->masks === []) {
            return null;
        }
        $masks = $this->masks;
        usort($masks, static fn(string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        return '/' . implode('|', array_map(static fn(string $mask): string => preg_quote($mask, '/'), $masks)) . '/iu';
    }

    private static function masked(?string $value, ?string $pattern): ?string
    {
        if ($value === null || $pattern === null) {
            return $value;
        }
        $masked = preg_replace($pattern, self::MASK, $value);
        if ($masked === null) {
            // Never the value unmasked: a value the pattern cannot read is
            // withheld whole.
            return self::MASK;
        }

        return $masked;
    }

    /** A value of a record as text — what the copy holds and the review page shows. */
    public static function textOf(mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            is_bool($value) => $value ? 'oui' : 'non',
            is_string($value) => $value,
            is_int($value), is_float($value) => (string) $value,
            default => null,
        };
    }

    /**
     * @return list<string>
     * @throws PrivacyExportException
     */
    private static function positions(mixed $value, int $parts): array
    {
        if ($value === '' || $value === null) {
            return [];
        }
        if (!is_array($value)) {
            throw PrivacyExportException::stale();
        }
        $pattern = '/^\d{1,4}(?:\.\d{1,5}){' . ($parts - 1) . '}$/';
        $positions = [];
        foreach ($value as $position) {
            if (!is_string($position) || preg_match($pattern, $position) !== 1) {
                throw PrivacyExportException::stale();
            }
            // Canonical, as apply() looks it up: « 01.2 » is the block
            // « 1.2 », never a position nothing matches.
            $positions[implode('.', array_map('intval', explode('.', $position)))] = true;
        }

        return array_map('strval', array_keys($positions));
    }

    /**
     * @return list<string>
     * @throws PrivacyExportException
     */
    private static function masksOf(mixed $value): array
    {
        if (!is_string($value)) {
            throw new PrivacyExportException('Les passages à masquer s\'écrivent un par ligne, en texte.');
        }
        if (preg_match('//u', $value) !== 1) {
            throw new PrivacyExportException('Les passages à masquer contiennent des caractères illisibles.');
        }
        $masks = [];
        foreach (preg_split('/\R/u', $value) ?: [] as $line) {
            $mask = trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $line));
            if ($mask === '') {
                continue;
            }
            $length = mb_strlen($mask);
            if ($length < self::MASK_MIN_LENGTH || $length > self::MASK_MAX_LENGTH) {
                throw new PrivacyExportException(sprintf(
                    'Chaque passage à masquer compte de %d à %d caractères.',
                    self::MASK_MIN_LENGTH,
                    self::MASK_MAX_LENGTH
                ));
            }
            $masks[mb_strtolower($mask)] = $mask;
        }
        if (count($masks) > self::MAX_MASKS) {
            throw new PrivacyExportException(sprintf('Au plus %d passages à masquer.', self::MAX_MASKS));
        }

        return array_values($masks);
    }
}

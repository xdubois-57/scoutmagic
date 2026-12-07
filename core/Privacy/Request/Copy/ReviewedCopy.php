<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Request\Copy;

use Core\Privacy\PersonalFile;

/**
 * A copy of somebody's data once the superadmin's review is applied
 * (chantier RGPD, IT-11): the blocks, lines and files kept, every value as
 * text with the masked passages replaced — what the archive's document,
 * its structured data and its attachments are written from, and nothing
 * else. What was discarded or masked is not hidden here: it is absent.
 *
 * Made when the review is posted, from the very data the page showed, and
 * kept as JSON, encrypted (`privacy_exports.copy_encrypted`), until the
 * build task writes the archive from it: the archive holds exactly what
 * was reviewed — a notification that arrived in between, a login, a mail
 * sent, is not in it and does not undo the review. The attachments are
 * the one thing read at build time: by their storage path, a file gone
 * since being said so in the document.
 */
final class ReviewedCopy
{
    /**
     * @param list<array{
     *     module: string,
     *     blocks: list<array{title: string, note: string|null, records: list<array<string, string|null>>}>,
     *     files: list<array{label: string, file: PersonalFile}>
     * }> $modules the modules that still hold something after the review
     * @param list<string> $unanswered the names of the modules that could not answer
     * @param bool $altered whether anything was discarded or masked — the
     *        document then says so, without saying what
     */
    public function __construct(
        public readonly array $modules,
        public readonly array $unanswered,
        public readonly bool $altered
    ) {
    }

    public function fileCount(): int
    {
        $count = 0;
        foreach ($this->modules as $module) {
            $count += count($module['files']);
        }

        return $count;
    }

    public function toJson(): string
    {
        $modules = [];
        foreach ($this->modules as $module) {
            $modules[] = [
                'module' => $module['module'],
                'blocks' => $module['blocks'],
                'files' => array_map(static fn(array $entry): array => [
                    'label' => $entry['label'],
                    'path' => $entry['file']->relativePath,
                    'encrypted' => $entry['file']->encrypted,
                    'mime' => $entry['file']->mimeType,
                ], $module['files']),
            ];
        }

        return json_encode(
            ['modules' => $modules, 'unanswered' => $this->unanswered, 'altered' => $this->altered],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );
    }

    /**
     * The copy {@see toJson()} wrote — refused whole, never read in part,
     * when anything in it has another shape.
     *
     * @throws \UnexpectedValueException
     */
    public static function fromJson(string $json): self
    {
        try {
            $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \UnexpectedValueException('A reviewed copy is JSON.', 0, $e);
        }
        if (!is_array($data) || !is_array($data['modules'] ?? null) || !is_array($data['unanswered'] ?? null)
            || !is_bool($data['altered'] ?? null)) {
            throw new \UnexpectedValueException('A reviewed copy has modules, unanswered and altered.');
        }

        $modules = [];
        foreach ($data['modules'] as $module) {
            if (!is_array($module) || !is_string($module['module'] ?? null) || !is_array($module['blocks'] ?? null)
                || !is_array($module['files'] ?? null)) {
                throw new \UnexpectedValueException('A module of a reviewed copy has another shape.');
            }
            $modules[] = [
                'module' => $module['module'],
                'blocks' => array_map(self::blockOf(...), array_values($module['blocks'])),
                'files' => array_map(self::fileOf(...), array_values($module['files'])),
            ];
        }

        return new self($modules, array_values(array_map(self::text(...), $data['unanswered'])), $data['altered']);
    }

    /** @return array{title: string, note: string|null, records: list<array<string, string|null>>} */
    private static function blockOf(mixed $block): array
    {
        if (!is_array($block) || !is_string($block['title'] ?? null) || !is_array($block['records'] ?? null)) {
            throw new \UnexpectedValueException('A block of a reviewed copy has another shape.');
        }
        $note = $block['note'] ?? null;
        $records = [];
        foreach ($block['records'] as $record) {
            if (!is_array($record)) {
                throw new \UnexpectedValueException('A line of a reviewed copy has another shape.');
            }
            $values = [];
            foreach ($record as $label => $value) {
                $values[(string) $label] = $value === null ? null : self::text($value);
            }
            $records[] = $values;
        }

        return ['title' => $block['title'], 'note' => $note === null ? null : self::text($note), 'records' => $records];
    }

    /** @return array{label: string, file: PersonalFile} */
    private static function fileOf(mixed $file): array
    {
        if (!is_array($file) || !is_string($file['label'] ?? null) || !is_string($file['path'] ?? null)
            || !is_bool($file['encrypted'] ?? null)) {
            throw new \UnexpectedValueException('A file of a reviewed copy has another shape.');
        }
        $mime = $file['mime'] ?? null;
        try {
            $personalFile = new PersonalFile(
                $file['label'],
                $file['path'],
                $file['encrypted'],
                $mime === null ? null : self::text($mime)
            );
        } catch (\InvalidArgumentException $e) {
            throw new \UnexpectedValueException('A file of a reviewed copy has another shape.', 0, $e);
        }

        return ['label' => $file['label'], 'file' => $personalFile];
    }

    private static function text(mixed $value): string
    {
        if (!is_string($value)) {
            throw new \UnexpectedValueException('A value of a reviewed copy is text.');
        }

        return $value;
    }
}

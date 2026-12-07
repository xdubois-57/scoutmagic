<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy;

/**
 * One processing a module (or the core) performs, as the notice (IT-05)
 * and the register (IT-08) state it — capability 1 of the RGPD contract.
 *
 * **Static and person-free.** It describes what the code does, never whom
 * it does it to: the public `/rgpd` page reads it without a session. Every
 * text is French and written for a family, not for a developer.
 *
 * **No sub-processor here.** Who receives the data outside the unit
 * depends on the configuration, and `Core\Module\SubProcessorProvider`
 * already says that from the real configuration; repeating it statically
 * would be the second source the roadmap forbids. `$recipients` names the
 * people and bodies that receive it by design (the staff, the federation).
 */
final class ProcessingDeclaration
{
    /**
     * The longest key: `privacy_register_complements.processing_key` is a
     * VARCHAR(64), and a longer key could never carry a complement.
     */
    public const KEY_MAX_LENGTH = 64;

    /** @var list<DataSubjectCategory> */
    public readonly array $dataSubjects;

    /** @var list<string> */
    public readonly array $dataCategories;

    /** @var list<string> */
    public readonly array $recipients;

    /** @var list<LegalBasis> */
    public readonly array $legalBases;

    /**
     * @param string $key a stable English identifier, unique within its
     *        module (`member_records`), of at most {@see KEY_MAX_LENGTH}
     *        characters — what the register (IT-08) hangs a unit's additions
     *        on, so it never changes once shipped
     * @param string $name what the processing is called, in French
     * @param string $purpose why, in French
     * @param list<DataSubjectCategory> $dataSubjects whose data, at least one
     * @param list<string> $dataCategories what data, in French, at least one
     * @param string $source where the data comes from, in French
     * @param list<string> $recipients who receives it by design, in French, at least one
     * @param list<LegalBasis> $legalBases at least one
     * @param string|null $legalBasisNote what the basis alone does not say, in
     *        French — « vous pouvez vous désinscrire des envois groupés »
     */
    public function __construct(
        public readonly string $key,
        public readonly string $name,
        public readonly string $purpose,
        array $dataSubjects,
        array $dataCategories,
        public readonly string $source,
        array $recipients,
        array $legalBases,
        public readonly RetentionRule $retention,
        public readonly ?string $legalBasisNote = null
    ) {
        if (preg_match('/^[a-z][a-z0-9_]*$/', $key) !== 1) {
            throw new \InvalidArgumentException('A processing key is a snake_case identifier: ' . $key);
        }
        if (strlen($key) > self::KEY_MAX_LENGTH) {
            throw new \InvalidArgumentException(sprintf(
                'A processing key is at most %d characters long: %s',
                self::KEY_MAX_LENGTH,
                $key
            ));
        }
        foreach (['name' => $name, 'purpose' => $purpose, 'source' => $source] as $field => $value) {
            if (trim($value) === '') {
                throw new \InvalidArgumentException("Processing {$key}: {$field} must not be empty.");
            }
        }
        if ($legalBasisNote !== null && trim($legalBasisNote) === '') {
            throw new \InvalidArgumentException("Processing {$key}: an empty legal basis note is no note.");
        }

        $this->dataSubjects = self::listOf($key, 'dataSubjects', $dataSubjects, DataSubjectCategory::class);
        $this->legalBases = self::listOf($key, 'legalBases', $legalBases, LegalBasis::class);
        $this->dataCategories = self::texts($key, 'dataCategories', $dataCategories);
        $this->recipients = self::texts($key, 'recipients', $recipients);
    }

    /**
     * @template T of object
     * @param array<mixed> $values
     * @param class-string<T> $class
     * @return list<T>
     */
    private static function listOf(string $key, string $field, array $values, string $class): array
    {
        $list = [];
        foreach ($values as $value) {
            if (!$value instanceof $class) {
                throw new \InvalidArgumentException("Processing {$key}: {$field} holds something else than {$class}.");
            }
            if (!in_array($value, $list, true)) {
                $list[] = $value;
            }
        }
        if ($list === []) {
            throw new \InvalidArgumentException("Processing {$key}: {$field} must not be empty.");
        }

        return $list;
    }

    /**
     * @param array<mixed> $values
     * @return list<string>
     */
    private static function texts(string $key, string $field, array $values): array
    {
        $list = [];
        foreach ($values as $value) {
            if (!is_string($value) || trim($value) === '') {
                throw new \InvalidArgumentException("Processing {$key}: {$field} holds an empty or non-text entry.");
            }
            $list[] = trim($value);
        }
        if ($list === []) {
            throw new \InvalidArgumentException("Processing {$key}: {$field} must not be empty.");
        }

        return array_values(array_unique($list));
    }
}

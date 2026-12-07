<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Review;

use Core\Privacy\Register\RegisterChange;

/**
 * The changes of the register the privacy policy may have to follow,
 * gathered since the last review was confirmed (chantier RGPD, IT-09).
 *
 * Only references, field KEYS and a random mark, never a text: an entry is
 * `declared:<module>/<key>` (the unit's complement to a declared
 * processing) or `unit:<id>` (a processing of the unit's own), with the
 * keys of RegisterChange::POLICY_FIELDS that changed, and REMOVED for a
 * processing of the unit's deleted since. Stored as JSON in one setting
 * ({@see PrivacyReviewService::CHANGES_SETTING}), which holds no personal
 * data and can be shown to whoever reads the attention page.
 *
 * Bounded: past MAX_ENTRIES the entries already listed keep growing and a
 * new one is only counted — the citation then says « et d'autres ».
 */
final class RegisterPolicyChanges
{
    /** A processing of the unit's own, deleted since the last review. */
    public const REMOVED = 'removed';

    /** Entries kept by name; any further one is counted in $more. */
    public const MAX_ENTRIES = 100;

    /**
     * How each key is cited, in the order they are cited.
     */
    public const LABELS = [
        'purpose' => 'la finalité',
        'data_categories' => 'les données',
        'recipients' => 'les destinataires',
        'transfers' => 'les transferts hors de l\'Espace économique européen',
        'retention' => 'la durée de conservation',
        'legal_basis' => 'la base légale',
        self::REMOVED => 'sa suppression',
    ];

    private const DECLARED_PREFIX = 'declared:';

    private const UNIT_PREFIX = 'unit:';

    /**
     * @param array<string, list<string>> $entries reference => keys, in the order recorded
     * @param int $more entries not kept by name, past MAX_ENTRIES
     * @param bool $unreadable a stored value that is not ours to read: something changed, nobody can say
     *        what — counted in $more too, so that it survives the next write
     * @param string $mark drawn afresh by every change noted, so that the stored value — and the token
     *        a review page posts back — differs after each one, a change to a field already listed
     *        included; random, so that it never repeats after a confirmation empties the list
     */
    private function __construct(
        private readonly array $entries,
        public readonly int $more = 0,
        public readonly bool $unreadable = false,
        private readonly string $mark = ''
    ) {
    }

    public static function none(): self
    {
        return new self([]);
    }

    /**
     * The stored value: '' is none, anything that does not read as this
     * class wrote it is « unreadable » — a change nobody can name, never
     * no change at all.
     */
    public static function fromStored(string $stored): self
    {
        if (trim($stored) === '') {
            return self::none();
        }
        $data = json_decode($stored, true);
        if (!is_array($data) || !is_array($data['entries'] ?? null)) {
            return new self([], 1, true);
        }
        $entries = [];
        foreach ($data['entries'] as $reference => $keys) {
            if (!is_string($reference) || self::parse($reference) === null || !is_array($keys)) {
                return new self([], 1, true);
            }
            $known = array_values(array_filter(
                array_keys(self::LABELS),
                static fn (string $key): bool => in_array($key, $keys, true)
            ));
            if ($known !== []) {
                $entries[$reference] = $known;
            }
        }
        $more = $data['more'] ?? 0;
        $mark = $data['mark'] ?? '';

        return new self(
            $entries,
            is_int($more) && $more > 0 ? $more : 0,
            false,
            is_string($mark) && preg_match('/^[0-9a-f]{1,64}$/', $mark) === 1 ? $mark : ''
        );
    }

    public static function declaredReference(string $moduleId, string $processingKey): string
    {
        return self::DECLARED_PREFIX . $moduleId . '/' . $processingKey;
    }

    public static function unitReference(int $processingId): string
    {
        return self::UNIT_PREFIX . $processingId;
    }

    /**
     * What a reference names: a declared processing as [module, key], a
     * unit's processing as its id, or null for anything else.
     *
     * @return array{string, string}|int|null
     */
    public static function parse(string $reference): array|int|null
    {
        if (str_starts_with($reference, self::DECLARED_PREFIX)) {
            $parts = explode('/', substr($reference, strlen(self::DECLARED_PREFIX)), 2);

            return count($parts) === 2 && $parts[0] !== '' && $parts[1] !== '' ? [$parts[0], $parts[1]] : null;
        }
        if (str_starts_with($reference, self::UNIT_PREFIX)) {
            $id = substr($reference, strlen(self::UNIT_PREFIX));

            return ctype_digit($id) && (int) $id > 0 ? (int) $id : null;
        }

        return null;
    }

    /**
     * These changes, and the keys of $change the policy may have to
     * follow under $reference. Unchanged (the same instance) when none of
     * its keys concerns the policy.
     */
    public function with(string $reference, RegisterChange $change): self
    {
        return $this->withKeys($reference, $change->policyFields());
    }

    /** These changes, and a processing of the unit's own deleted. */
    public function withRemoved(int $processingId): self
    {
        return $this->withKeys(self::unitReference($processingId), [self::REMOVED]);
    }

    /**
     * @param list<string> $keys
     */
    private function withKeys(string $reference, array $keys): self
    {
        if ($keys === [] || self::parse($reference) === null) {
            return $this;
        }
        $entries = $this->entries;
        if (!isset($entries[$reference]) && count($entries) >= self::MAX_ENTRIES) {
            return new self($entries, $this->more + 1, $this->unreadable, self::newMark());
        }
        $merged = array_unique([...($entries[$reference] ?? []), ...$keys]);
        $entries[$reference] = array_values(array_filter(
            array_keys(self::LABELS),
            static fn (string $key): bool => in_array($key, $merged, true)
        ));

        return new self($entries, $this->more, $this->unreadable, self::newMark());
    }

    /** Sixteen random hexadecimal digits: no text, nothing that can repeat. */
    private static function newMark(): string
    {
        return bin2hex(random_bytes(8));
    }

    public function isEmpty(): bool
    {
        return $this->entries === [] && $this->more === 0 && !$this->unreadable;
    }

    /**
     * @return array<string, list<string>> reference => keys, in the order recorded
     */
    public function entries(): array
    {
        return $this->entries;
    }

    /**
     * Every key changed, whichever processing it was in, in the order of
     * LABELS.
     *
     * @return list<string>
     */
    public function keys(): array
    {
        $all = array_merge([], ...array_values($this->entries));

        return array_values(array_filter(
            array_keys(self::LABELS),
            static fn (string $key): bool => in_array($key, $all, true)
        ));
    }

    /**
     * « la finalité, les destinataires et la durée de conservation ».
     *
     * @param list<string> $keys
     */
    public static function cite(array $keys): string
    {
        $labels = array_values(array_map(
            static fn (string $key): string => self::LABELS[$key],
            array_filter($keys, static fn (string $key): bool => isset(self::LABELS[$key]))
        ));
        if (count($labels) <= 1) {
            return $labels[0] ?? '';
        }
        $last = array_pop($labels);

        return implode(', ', $labels) . ' et ' . $last;
    }

    /**
     * No change, as a confirmed review leaves the setting: empty, but
     * under a fresh mark. A review page shown BEFORE that confirmation —
     * with no change listed either — then holds a token that no longer
     * matches, and cannot confirm over a change it never showed.
     */
    public static function cleared(): self
    {
        return new self([], 0, false, self::newMark());
    }

    /** As stored; '' for none that no review ever cleared. */
    public function toStored(): string
    {
        if ($this->entries === [] && $this->more === 0 && $this->mark === '') {
            return '';
        }

        return (string) json_encode(
            ['entries' => $this->entries, 'more' => $this->more, 'mark' => $this->mark],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );
    }

    /** A digest of what was shown, to confirm only that ({@see PrivacyReviewService::confirm()}). */
    public static function token(string $stored): string
    {
        return hash('sha256', $stored);
    }
}

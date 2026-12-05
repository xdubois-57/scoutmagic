<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy;

use Core\Security\EncryptionService;

/**
 * The person a copy or an erasure is about, as every provider receives it.
 *
 * **Built by the core, never by a module** ({@see PrivacySubjectResolver};
 * `Tests\Architecture\PrivacyContractIsKeptTest` fails on a module that
 * constructs one). A module never resolves an identity itself: it looks up
 * its own rows by what it is handed, and nothing else.
 *
 * Four keys, each possibly empty:
 *
 * - **member ids** — the persistent `members.id` AND every record merged
 *   into it (`merged_into_member_id`, ARCHITECTURE.md §8.80): what a module
 *   left under an absorbed id belongs to the same person;
 * - **user account ids**;
 * - **e-mail addresses**, normalised (`EncryptionService::
 *   normalizeEmailForIndex()`) — the ADDRESSES, not a blind index. The
 *   modules index an address under purposes of their own (`email`,
 *   `camp_contacts.email`, `registration_email`, mass mail's and rental's),
 *   and a blind index cannot be turned into another one: a subject carrying
 *   only the core's `email` index would let inbound mail, rental,
 *   registration, camps and mass mail find nothing. {@see emailBlindIndexes()}
 *   derives the index a module needs. This is the one point where the
 *   contract departs from D4's wording (« index aveugles d'adresse »), and
 *   for that reason;
 * - **name + birth date keys**, normalised by `Core\Member\NameDobKey`
 *   (to be blind-indexed under its context), for a module that matches
 *   people that way (registration).
 *
 * Lives in memory only: it is never serialised, and a dump shows counts,
 * not addresses.
 */
final class PrivacySubject
{
    /** @var list<int> */
    private array $memberIds;

    /** @var list<int> */
    private array $userAccountIds;

    /** @var list<string> */
    private array $emailAddresses;

    /** @var list<string> */
    private array $nameDobKeys;

    /**
     * @internal built by {@see PrivacySubjectResolver} and by tests
     *
     * @param array<int> $memberIds
     * @param array<int> $userAccountIds
     * @param array<string> $emailAddresses
     * @param array<string> $nameDobKeys
     * @param bool $complete false when the core could not resolve every key
     *        it should hold: a year of these members, or an account's
     *        address, that did not decrypt
     */
    public function __construct(
        array $memberIds = [],
        array $userAccountIds = [],
        array $emailAddresses = [],
        array $nameDobKeys = [],
        private readonly bool $complete = true
    ) {
        $this->memberIds = self::ids($memberIds);
        $this->userAccountIds = self::ids($userAccountIds);

        $emails = [];
        foreach ($emailAddresses as $email) {
            $normalized = EncryptionService::normalizeEmailForIndex($email);
            if ($normalized !== '') {
                $emails[$normalized] = true;
            }
        }
        $this->emailAddresses = array_map('strval', array_keys($emails));

        $keys = [];
        foreach ($nameDobKeys as $key) {
            if (trim($key) !== '') {
                $keys[trim($key)] = true;
            }
        }
        $this->nameDobKeys = array_map('strval', array_keys($keys));
    }

    /** @return list<int> */
    public function memberIds(): array
    {
        return $this->memberIds;
    }

    /** @return list<int> */
    public function userAccountIds(): array
    {
        return $this->userAccountIds;
    }

    /**
     * Normalised addresses. Never journaled, never shown, never persisted.
     *
     * @return list<string>
     */
    public function emailAddresses(): array
    {
        return $this->emailAddresses;
    }

    /**
     * The blind index of every address under $purpose — the purpose the
     * calling module indexes its own column with.
     *
     * @return list<string>
     */
    public function emailBlindIndexes(EncryptionService $encryption, string $purpose): array
    {
        return array_map(
            static fn(string $email): string => $encryption->blindIndex($email, $purpose),
            $this->emailAddresses
        );
    }

    /** @return list<string> normalised `NameDobKey` values */
    public function nameDobKeys(): array
    {
        return $this->nameDobKeys;
    }

    /**
     * False when a key the core should have resolved is missing because the
     * value behind it did not decrypt — a year of these members (no name +
     * birth date key) or an account's sign-in address (no address): what a
     * module holds under the lost key may be missed, and the orchestrator
     * reports it ({@see ProviderFailure::SUBJECT_INCOMPLETE}).
     */
    public function isComplete(): bool
    {
        return $this->complete;
    }

    public function isEmpty(): bool
    {
        return $this->memberIds === [] && $this->userAccountIds === []
            && $this->emailAddresses === [] && $this->nameDobKeys === [];
    }

    /** Both people as one subject: a member together with their own account. */
    public function with(self $other): self
    {
        return new self(
            [...$this->memberIds, ...$other->memberIds],
            [...$this->userAccountIds, ...$other->userAccountIds],
            [...$this->emailAddresses, ...$other->emailAddresses],
            [...$this->nameDobKeys, ...$other->nameDobKeys],
            $this->complete && $other->complete
        );
    }

    /** @return array<string, int> */
    public function __debugInfo(): array
    {
        return [
            'members' => count($this->memberIds),
            'user_accounts' => count($this->userAccountIds),
            'email_addresses' => count($this->emailAddresses),
            'name_dob_keys' => count($this->nameDobKeys),
        ];
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new \LogicException('A privacy subject is never serialised: it carries addresses.');
    }

    /**
     * @param array<mixed> $data
     */
    public function __unserialize(array $data): void
    {
        throw new \LogicException('A privacy subject is never serialised: it carries addresses.');
    }

    /**
     * @param array<int> $ids
     * @return list<int>
     */
    private static function ids(array $ids): array
    {
        $kept = [];
        foreach ($ids as $id) {
            if ($id < 1) {
                throw new \InvalidArgumentException('A privacy subject id is a positive integer.');
            }
            $kept[$id] = true;
        }
        $list = array_keys($kept);
        sort($list);

        return $list;
    }
}

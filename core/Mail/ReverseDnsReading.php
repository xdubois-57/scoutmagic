<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Mail;

use Core\Mail\Feedback\Dmarc\SourceNames;
use Core\Net\ReverseLookup;

/**
 * The two checks receiving providers make on the address a message comes
 * from: it has a reverse name (PTR), and that name answers on the same
 * address (A or AAAA). Issue #2164.
 *
 * **Only for the local send.** A relay's reverse DNS is its provider's
 * business. And only for an address the site's own messages were SEEN
 * leaving from ({@see Feedback\Dmarc\ObservedSenders}): the web server's
 * address is not the mail server's, and guessing it from the domain would
 * report on somebody else's machine.
 *
 * « Absent » and « could not ask » are never the same answer.
 */
final class ReverseDnsReading
{
    public const OK = 'ok';
    public const MISSING = 'missing';
    public const MISMATCH = 'mismatch';
    public const UNVERIFIED = 'unverified';
    public const NOT_APPLICABLE = 'not_applicable';

    /** Why a check answers {@see self::UNVERIFIED}. */
    public const UNKNOWN_ADDRESS = 'unknown_address';
    public const UNKNOWN_LANES = 'unknown_lanes';
    public const NO_ANSWER = 'no_answer';
    public const NO_NAME = 'no_name';

    /** A reverse zone may list many names; only this many are followed. */
    private const MAX_NAMES_TRIED = 5;

    /** How many addresses of a name are kept for the screen. */
    private const MAX_ADDRESSES_SHOWN = 8;

    /**
     * @param ?bool $localSendInUse null when the lanes could not be read
     * @param ?string $address the public address the local send was last seen
     *     leaving from, null when it never was
     * @return array{address: ?string,
     *     ptr: array{state: string, reason: string, names: list<string>},
     *     forward: array{state: string, reason: string, name: string, addresses: list<string>}}
     */
    public static function take(ReverseLookup $lookup, ?bool $localSendInUse, ?string $address): array
    {
        if ($localSendInUse === false) {
            return self::neither(null, self::NOT_APPLICABLE, '');
        }

        if ($localSendInUse === null || $address === null) {
            $reason = $localSendInUse === null ? self::UNKNOWN_LANES : self::UNKNOWN_ADDRESS;

            return self::neither(null, self::UNVERIFIED, $reason);
        }

        return self::ofAddress($lookup, $address);
    }

    /**
     * @return array{address: ?string,
     *     ptr: array{state: string, reason: string, names: list<string>},
     *     forward: array{state: string, reason: string, name: string, addresses: list<string>}}
     */
    private static function ofAddress(ReverseLookup $lookup, string $address): array
    {
        $published = $lookup->namesFor($address);
        $names = self::hostNames($published ?? []);

        if ($names !== []) {
            return [
                'address' => $address,
                'ptr' => ['state' => self::OK, 'reason' => '', 'names' => $names],
                'forward' => self::forward($lookup, $address, $names),
            ];
        }

        $reading = $published === null
            ? self::neither($address, self::UNVERIFIED, self::NO_ANSWER)
            : self::neither($address, self::MISSING, '');
        // Either way there is no name to ask about.
        $reading['forward']['state'] = self::UNVERIFIED;
        $reading['forward']['reason'] = self::NO_NAME;

        return $reading;
    }

    /**
     * The zone's owner writes these: only what reads as a host name is kept,
     * asked about or shown.
     *
     * @param list<string> $published
     * @return list<string>
     */
    private static function hostNames(array $published): array
    {
        $names = [];
        foreach ($published as $name) {
            $name = rtrim(strtolower(trim($name)), '.');
            if (SourceNames::isHostName($name)) {
                $names[] = $name;
            }
        }
        $names = array_values(array_unique($names));
        sort($names);

        return array_slice($names, 0, self::MAX_NAMES_TRIED);
    }

    /**
     * @param non-empty-list<string> $names
     * @return array{state: string, reason: string, name: string, addresses: list<string>}
     */
    private static function forward(ReverseLookup $lookup, string $address, array $names): array
    {
        // Compared as bytes: one IPv6 address has many spellings.
        $wanted = @inet_pton($address);
        $ipv6 = str_contains($address, ':');
        $others = [];
        $unanswered = false;

        foreach ($names as $name) {
            $answers = $lookup->addressesFor($name, $ipv6);
            if ($answers === null) {
                $unanswered = true;
                continue;
            }

            foreach ($answers as $answer) {
                if (@inet_pton($answer) === $wanted) {
                    return ['state' => self::OK, 'reason' => '', 'name' => $name, 'addresses' => [$address]];
                }
                $public = filter_var($answer, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
                if ($public !== false) {
                    $others[] = $answer;
                }
            }
        }

        // One name nobody answered for may be the one that matches.
        if ($unanswered) {
            return ['state' => self::UNVERIFIED, 'reason' => self::NO_ANSWER, 'name' => '', 'addresses' => []];
        }

        return [
            'state' => self::MISMATCH,
            'reason' => '',
            'name' => $names[0],
            'addresses' => array_slice(array_values(array_unique($others)), 0, self::MAX_ADDRESSES_SHOWN),
        ];
    }

    /**
     * @return array{address: ?string,
     *     ptr: array{state: string, reason: string, names: list<string>},
     *     forward: array{state: string, reason: string, name: string, addresses: list<string>}}
     */
    private static function neither(?string $address, string $state, string $reason): array
    {
        return [
            'address' => $address,
            'ptr' => ['state' => $state, 'reason' => $reason, 'names' => []],
            'forward' => ['state' => $state, 'reason' => $reason, 'name' => '', 'addresses' => []],
        ];
    }
}

<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Mail\Feedback\Dmarc;

use Core\Config\SettingService;
use Core\Net\ReverseLookup;
use Core\Service\DateInput;

/**
 * The public name of a sending address, when the DNS confirms one (issue
 * #2016).
 *
 * **It says who runs the machine, and nothing else.** « mail7.hebergeur.be »
 * tells a volunteer which company to think of; it does not say the unit is
 * that company's customer, nor that the message was wanted. So a name never
 * makes a source « reconnue » and never removes it from a count — that is
 * {@see ObservedSenders} and {@see KnownSenders}, on evidence of use.
 *
 * **Only a confirmed name is kept** (forward-confirmed reverse DNS). The
 * reverse zone belongs to whoever holds the address, who can write
 * « smtp.google.com » in it; the name counts once ITS OWN zone answers with
 * the same address. An unconfirmed one is not shown at all, and the page
 * says the name could not be confirmed.
 *
 * **The page renders a remembered reading and never a lookup of its own**,
 * like {@see KnownSenders} and {@see SpfCoverage}. **Unlike them, no button
 * takes it either**: anybody can write a report naming an address whose
 * reverse zone they run, and make its answer as slow as the resolver
 * allows. Only a daily task asks
 * ({@see Task\ResolveDmarcSourceNamesHandler}), under a time budget.
 */
final class SourceNames
{
    public const SETTING_KEY = 'mail_dmarc_source_names';

    /** The DNS confirmed a name. */
    public const NAMED = 'named';
    /** No name is published for this address. */
    public const NONE = 'none';
    /** Names are published and none answers with this address. */
    public const UNCONFIRMED = 'unconfirmed';
    /** The question could not be asked. */
    public const FAILED = 'failed';

    /**
     * How long each answer stands, in days. A confirmed name moves rarely;
     * an absence is asked again within the week, because it is what a new
     * server looks like before its zone is written; a failure is not a fact
     * about the address and is asked again the next day.
     */
    public const VALIDITY_DAYS = [
        self::NAMED => 30,
        self::NONE => 7,
        self::UNCONFIRMED => 7,
        self::FAILED => 1,
    ];

    /** How many addresses are kept: as many as the page draws rows for. */
    public const MAX_ADDRESSES = 200;

    /**
     * The longest name kept. With {@see MAX_ADDRESSES} it bounds the stored
     * value: 200 rows of at most some 250 bytes, inside the setting's
     * 65 535.
     */
    private const MAX_NAME_LENGTH = 150;

    /** How many of an address's names are tried before giving up on it. */
    private const MAX_NAMES_TRIED = 3;

    /**
     * @param array<string, array{state: string, name: string, at: \DateTimeImmutable}> $readings
     *        by packed address, prefixed so PHP never turns a key into an int
     */
    private function __construct(private array $readings)
    {
    }

    /** The one declaration of the setting; {@see self::refresh()} makes it too, the scheduler may run first. */
    public static function declareSetting(SettingService $settings): void
    {
        $settings->register(
            self::SETTING_KEY,
            '',
            'text',
            'Noms publics des serveurs expéditeurs',
            'Noms DNS confirmés des serveurs cités par les rapports DMARC, avec la date de chaque recherche.',
            null,
            null,
            null,
            false,
            58
        );
    }

    public static function remembered(SettingService $settings): self
    {
        $decoded = json_decode((string) ($settings->get(self::SETTING_KEY) ?? ''), true);
        $readings = [];

        foreach (is_array($decoded) ? $decoded : [] as $row) {
            if (!is_array($row) || !is_string($row['a'] ?? null) || !is_string($row['s'] ?? null)) {
                continue;
            }

            $at = DateInput::fromStorage(is_string($row['at'] ?? null) ? $row['at'] : null);
            $key = self::key($row['a']);
            $name = is_string($row['n'] ?? null) ? $row['n'] : '';
            if (
                $at === null
                || $key === null
                || !isset(self::VALIDITY_DAYS[$row['s']])
                || ($row['s'] === self::NAMED && !self::isHostName($name))
            ) {
                continue;
            }

            $readings[$key] = ['state' => $row['s'], 'name' => $name, 'at' => $at];
        }

        return new self($readings);
    }

    /**
     * Ask the DNS about the addresses whose answer is missing or expired.
     * **Blocks on a resolver**: never called from a page render.
     *
     * The clock is read before each question, since a resolver call takes no
     * timeout. An address the budget did not reach keeps the reading it had
     * and is asked the next time; an address no longer in the list is
     * dropped. The ones that failed last time go last, so a few addresses
     * whose zone never answers cannot spend every run's budget.
     *
     * @param list<string> $addresses most important first
     * @return array{asked: int, named: int, failed: int, postponed: int}
     */
    public static function refresh(
        SettingService $settings,
        array $addresses,
        ReverseLookup $lookup,
        float $budgetSeconds,
        ?\DateTimeImmutable $now = null
    ): array {
        self::declareSetting($settings);
        $now ??= new \DateTimeImmutable();
        $known = self::remembered($settings);
        $deadline = microtime(true) + $budgetSeconds;
        $counts = ['asked' => 0, 'named' => 0, 'failed' => 0, 'postponed' => 0];
        $readings = [];

        $addresses = array_slice($addresses, 0, self::MAX_ADDRESSES);
        $failedBefore = static fn(string $address): bool =>
            ($known->readings[self::key($address) ?? '']['state'] ?? null) === self::FAILED;
        // `usort()` is stable: within each half the caller's order stands.
        usort($addresses, static fn(string $a, string $b): int => $failedBefore($a) <=> $failedBefore($b));

        foreach ($addresses as $address) {
            $key = self::key($address);
            if ($key === null || isset($readings[$key])) {
                continue;
            }

            if ($known->current($key, $now) !== null) {
                $readings[$key] = $known->readings[$key];
                continue;
            }

            $reading = self::isPublic($address)
                ? self::read($address, $lookup, $deadline)
                : ['state' => self::NONE, 'name' => ''];
            if ($reading === null) {
                $counts['postponed']++;
                if (isset($known->readings[$key])) {
                    $readings[$key] = $known->readings[$key];
                }
                continue;
            }

            $counts['asked']++;
            $counts['named'] += $reading['state'] === self::NAMED ? 1 : 0;
            $counts['failed'] += $reading['state'] === self::FAILED ? 1 : 0;
            $readings[$key] = $reading + ['at' => $now];
        }

        (new self($readings))->store($settings);

        return $counts;
    }

    /** The confirmed public name, or null when there is none in force. */
    public function nameFor(string $sourceIp, ?\DateTimeImmutable $now = null): ?string
    {
        $reading = $this->current(self::key($sourceIp) ?? '', $now ?? new \DateTimeImmutable());

        return $reading !== null && $reading['state'] === self::NAMED ? $reading['name'] : null;
    }

    /**
     * What is known about this address: one of the four states, or null when
     * it was never asked or the answer has expired.
     */
    public function stateFor(string $sourceIp, ?\DateTimeImmutable $now = null): ?string
    {
        return $this->current(self::key($sourceIp) ?? '', $now ?? new \DateTimeImmutable())['state'] ?? null;
    }

    /** @return array{state: string, name: string, at: \DateTimeImmutable}|null */
    private function current(string $key, \DateTimeImmutable $now): ?array
    {
        $reading = $this->readings[$key] ?? null;
        if ($reading === null) {
            return null;
        }

        $until = $reading['at']->modify('+' . self::VALIDITY_DAYS[$reading['state']] . ' days');

        return $until > $now ? $reading : null;
    }

    /**
     * One address, or null when the budget ran out before an answer.
     *
     * @return array{state: string, name: string}|null
     */
    private static function read(string $address, ReverseLookup $lookup, float $deadline): ?array
    {
        if (microtime(true) >= $deadline) {
            return null;
        }

        $published = $lookup->namesFor($address);
        if ($published === null) {
            return ['state' => self::FAILED, 'name' => ''];
        }

        if ($published === []) {
            return ['state' => self::NONE, 'name' => ''];
        }

        $names = [];
        foreach ($published as $name) {
            $name = rtrim(strtolower(trim($name)), '.');
            if (self::isHostName($name)) {
                $names[] = $name;
            }
        }
        // Sorted, so an address with several names shows the same one every
        // time whatever order the resolver returned them in.
        $names = array_values(array_unique($names));
        sort($names);

        $key = self::key($address);
        $unanswered = false;
        foreach (array_slice($names, 0, self::MAX_NAMES_TRIED) as $name) {
            // Out of time after a question was asked: this address is the
            // slow one, and is filed as such rather than asked first again.
            if (microtime(true) >= $deadline) {
                return ['state' => self::FAILED, 'name' => ''];
            }

            $answers = $lookup->addressesFor($name, str_contains($address, ':'));
            if ($answers === null) {
                $unanswered = true;
                continue;
            }

            foreach ($answers as $answer) {
                if (self::key($answer) === $key) {
                    return ['state' => self::NAMED, 'name' => $name];
                }
            }
        }

        // « Nobody answered » is not « the name is wrong »: the first is
        // asked again tomorrow, the second is a finding.
        return ['state' => $unanswered ? self::FAILED : self::UNCONFIRMED, 'name' => ''];
    }

    private function store(SettingService $settings): void
    {
        $rows = [];
        foreach ($this->readings as $key => $reading) {
            $rows[] = [
                'a' => (string) inet_ntop((string) hex2bin(substr($key, 1))),
                's' => $reading['state'],
                'n' => $reading['name'],
                'at' => $reading['at']->format('Y-m-d H:i:s'),
            ];
        }

        $settings->setInternal(self::SETTING_KEY, json_encode($rows, JSON_THROW_ON_ERROR));
    }

    /** A name fit to be shown: a full host name, nothing a reverse zone could smuggle in. */
    private static function isHostName(string $name): bool
    {
        $label = '[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9])?';

        return strlen($name) <= self::MAX_NAME_LENGTH
            && preg_match('/^(?:' . $label . '\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]\z/', $name) === 1;
    }

    /** A private or reserved address has no public name, and is not a question for a public resolver. */
    private static function isPublic(string $address): bool
    {
        return filter_var(
            trim($address),
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) !== false;
    }

    private static function key(string $address): ?string
    {
        $packed = @inet_pton(trim($address));

        return $packed === false ? null : 'x' . bin2hex($packed);
    }
}

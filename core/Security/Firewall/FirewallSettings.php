<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall;

use Core\Config\SettingService;

/**
 * The firewall's two settings. `editable = false`: they belong to
 * Configuration › Maintenance › Pare-feu, never to the generic page, where
 * neither a bare select nor a JSON list would say what it does.
 */
final class FirewallSettings
{
    public const MODE = 'firewall_mode';
    public const ALLOWLIST = 'firewall_allowlist';

    public function __construct(private SettingService $settings)
    {
    }

    public static function declare(SettingService $settings): void
    {
        $settings->register(
            self::MODE,
            FirewallMode::Observe->value,
            'text',
            'Mode du pare-feu',
            'Désactivé, observation (rien n\'est bloqué) ou actif.',
            null,
            '^(off|observe|active)$',
            null,
            false
        );
        $settings->register(
            self::ALLOWLIST,
            '[]',
            // Not a credential: people's addresses, which the support package must not carry.
            'secret',
            'Adresses jamais freinées par le pare-feu',
            'Adresses et blocs d\'adresses que le pare-feu n\'examine jamais, avec une note pour mémoire.',
            null,
            null,
            null,
            false
        );
    }

    public function mode(): FirewallMode
    {
        return FirewallMode::fromSetting($this->settings->get(self::MODE));
    }

    /** Through FirewallModeSwitch, which also deals with what the previous mode left behind. */
    public function setMode(FirewallMode $mode): void
    {
        $this->settings->setInternal(self::MODE, $mode->value);
    }

    /** @param \Closure(): void $writes with those of any other table of the same connection */
    public function transactionally(\Closure $writes): void
    {
        $this->settings->transactionally($writes);
    }

    /** @return list<array{range: AddressRange, note: string}> */
    public function allowlist(): array
    {
        return self::decode((string) $this->settings->get(self::ALLOWLIST, null, '[]'));
    }

    /**
     * The list as it is now, held until the caller's transaction ends: a
     * second superadmin changing it waits, and reads this change.
     *
     * @return list<array{range: AddressRange, note: string}>
     */
    public function allowlistForUpdate(): array
    {
        return self::decode($this->settings->lockedValue(self::ALLOWLIST));
    }

    /**
     * An entry that is not an address any more is dropped, not guessed.
     *
     * @return list<array{range: AddressRange, note: string}>
     */
    private static function decode(string $json): array
    {
        $decoded = json_decode($json, true);
        $entries = [];
        foreach (is_array($decoded) ? $decoded : [] as $entry) {
            $range = is_array($entry) && is_string($entry['range'] ?? null)
                ? AddressRange::parse($entry['range'])
                : null;
            if ($range !== null) {
                $entries[] = ['range' => $range, 'note' => is_string($entry['note'] ?? null) ? $entry['note'] : ''];
            }
        }

        return $entries;
    }

    /** @param list<array{range: AddressRange, note: string}> $entries */
    public function setAllowlist(array $entries): void
    {
        $stored = array_map(
            static fn(array $entry): array => ['range' => $entry['range']->toString(), 'note' => $entry['note']],
            $entries
        );
        $json = (string) json_encode($stored, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->settings->setInternal(self::ALLOWLIST, $json);
    }
}

<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall\SecondOpinion;

use Core\Config\SettingService;

/**
 * What the second opinion keeps in the settings: the service chosen, the
 * threshold, and two notes the site writes for itself. Never a key or a
 * password (CredentialRepository). `editable = false`, like the firewall's
 * own (Core\Security\Firewall\FirewallSettings).
 */
final class OpinionSettings
{
    public const SERVICE = 'firewall_reputation_service';
    public const THRESHOLD = 'firewall_reputation_threshold';
    /** Until when the service is left alone, and why. */
    public const PAUSE = 'firewall_reputation_pause';
    /** The last time the list was asked for, and how it went. */
    public const LAST_DOWNLOAD = 'firewall_blocklist_last_download';

    public const NONE = 'none';
    public const DEFAULT_THRESHOLD = 75;
    public const LOWEST_THRESHOLD = 25;
    public const HIGHEST_THRESHOLD = 100;

    public function __construct(private SettingService $settings)
    {
    }

    public static function declare(SettingService $settings): void
    {
        foreach ([
            [self::SERVICE, self::NONE, 'text', 'Service de réputation du pare-feu',
                'Service interrogé pour une requête déjà suspecte, ou aucun.', '^(none|reportedip|abuseipdb)$'],
            [self::THRESHOLD, (string) self::DEFAULT_THRESHOLD, 'number', 'Score de réputation qui bloque d\'emblée',
                'De 25 à 100. Une adresse dont le score l\'atteint passe directement au blocage.', null],
            [self::PAUSE, '', 'text', 'Pause du service de réputation',
                'Instant jusqu\'auquel le service n\'est plus interrogé après une panne, et la raison.', null],
            [self::LAST_DOWNLOAD, '', 'text', 'Dernier téléchargement de la liste CrowdSec',
                'Instant et résultat du dernier téléchargement.', null],
        ] as [$key, $default, $type, $label, $description, $pattern]) {
            $settings->register($key, $default, $type, $label, $description, null, $pattern, null, false);
        }
    }

    /** A change and its journal line: neither stands alone. */
    public function transactionally(\Closure $writes): void
    {
        $this->settings->transactionally($writes);
    }

    /** The id of the service chosen, `none` when there is none. */
    public function service(): string
    {
        return (string) ($this->settings->get(self::SERVICE) ?: self::NONE);
    }

    public function setService(string $id): void
    {
        $this->settings->setInternal(self::SERVICE, $id);
    }

    public function threshold(): int
    {
        $stored = (int) $this->settings->get(self::THRESHOLD, null, (string) self::DEFAULT_THRESHOLD);

        return self::isThreshold($stored) ? $stored : self::DEFAULT_THRESHOLD;
    }

    public function setThreshold(int $threshold): void
    {
        $this->settings->setInternal(self::THRESHOLD, (string) $threshold);
    }

    public static function isThreshold(int $value): bool
    {
        return $value >= self::LOWEST_THRESHOLD && $value <= self::HIGHEST_THRESHOLD;
    }

    /** Why the service is left alone now, or null when it may be asked. */
    public function pausedFor(string $service, \DateTimeImmutable $now): ?ReputationProblem
    {
        $pause = $this->note(self::PAUSE);

        return ($pause['service'] ?? null) === $service && (int) ($pause['until'] ?? 0) > $now->getTimestamp()
            ? ReputationProblem::tryFrom((string) ($pause['reason'] ?? ''))
            : null;
    }

    public function pause(string $service, ReputationReply $reply, \DateTimeImmutable $now): void
    {
        if ($reply->problem === null) {
            return;
        }
        $seconds = $reply->retryAfterSeconds ?? $reply->problem->pauseSeconds();
        $this->writeNote(self::PAUSE, [
            'service' => $service,
            'until' => $now->getTimestamp() + $seconds,
            'reason' => $reply->problem->value,
        ]);
    }

    public function clearPause(): void
    {
        if ((string) $this->settings->get(self::PAUSE, null, '') !== '') {
            $this->settings->setInternal(self::PAUSE, '');
        }
    }

    /** @return array{at: \DateTimeImmutable, outcome: DownloadOutcome}|null */
    public function lastDownload(): ?array
    {
        $note = $this->note(self::LAST_DOWNLOAD);
        $outcome = DownloadOutcome::tryFrom((string) ($note['outcome'] ?? ''));

        return $outcome === null
            ? null
            : ['at' => (new \DateTimeImmutable())->setTimestamp((int) ($note['at'] ?? 0)), 'outcome' => $outcome];
    }

    public function noteDownload(DownloadOutcome $outcome, \DateTimeImmutable $at): void
    {
        $this->writeNote(self::LAST_DOWNLOAD, ['at' => $at->getTimestamp(), 'outcome' => $outcome->value]);
    }

    public function forgetDownload(): void
    {
        $this->settings->setInternal(self::LAST_DOWNLOAD, '');
    }

    /** @return array<mixed> */
    private function note(string $key): array
    {
        $decoded = json_decode((string) $this->settings->get($key, null, ''), true);

        return is_array($decoded) ? $decoded : [];
    }

    /** @param array<string, int|string> $note */
    private function writeNote(string $key, array $note): void
    {
        $this->settings->setInternal($key, (string) json_encode($note));
    }
}

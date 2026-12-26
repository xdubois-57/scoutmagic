<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall\SecondOpinion;

use Core\Journal\JournalService;
use Core\Security\AuthSession;
use Core\Security\Firewall\FirewallCounterRepository;

/**
 * Everything the « Second avis » card and the nightly task do (#2108). The
 * access rules and the CSRF check are the controller's.
 *
 * A credential is written, used and removed here, and never handed back.
 */
final class SecondOpinionAdministration
{
    /** The superadmin is waiting; the scheduler is not. */
    private const PAGE_TIMEOUT_SECONDS = 20.0;
    private const TASK_TIMEOUT_SECONDS = 60.0;

    public function __construct(
        private Blocklist $blocklist,
        private BlocklistDownload $download,
        private ReputationServices $services,
        private OpinionSettings $settings,
        private CredentialRepository $credentials,
        private SecondOpinion $secondOpinion,
        private FirewallCounterRepository $counters,
        private JournalService $journal
    ) {
    }

    public function blocklistStatus(): BlocklistStatus
    {
        $header = $this->blocklist->header();
        $last = $this->settings->lastDownload();

        return new BlocklistStatus(
            $this->credentials->has(SecondOpinion::CROWDSEC),
            $header['at'] ?? null,
            $header['entries'] ?? 0,
            $last['outcome'] ?? null,
            $last['at'] ?? null
        );
    }

    /**
     * « Enregistrer et tester ». The test IS the first download, since a free
     * account has one a day. Refused values are not kept; anything else is,
     * and the next night tries again.
     */
    public function saveCrowdSec(CrowdSecAccess $access, \DateTimeImmutable $now): DownloadOutcome
    {
        $list = $this->download->fetch($access, self::PAGE_TIMEOUT_SECONDS);
        if ($list->outcome === DownloadOutcome::Refused) {
            $this->settings->noteDownload($list->outcome, $now);

            return $list->outcome;
        }
        $this->settings->transactionally(function () use ($access, $list, $now): void {
            $this->credentials->save(SecondOpinion::CROWDSEC, $access->toJson());
            $this->journalChange('firewall_crowdsec_saved', 'Pare-feu : accès à la liste CrowdSec enregistré');
            $this->publish($list, $now);
        });

        return $list->outcome;
    }

    /**
     * « Tester l'accès », and the nightly download: the same request. Null
     * when no usable access is saved, or no longer the one it was asked with:
     * an answer that comes after « Retirer » is thrown away.
     */
    public function refreshBlocklist(\DateTimeImmutable $now, bool $isScheduled = false): ?DownloadOutcome
    {
        $saved = $this->credentials->read(SecondOpinion::CROWDSEC) ?? '';
        $access = CrowdSecAccess::fromJson($saved);
        if ($access === null) {
            return null;
        }
        $list = $this->download->fetch($access, $isScheduled ? self::TASK_TIMEOUT_SECONDS : self::PAGE_TIMEOUT_SECONDS);
        $isCurrent = false;
        $this->settings->transactionally(function () use ($saved, $list, $now, &$isCurrent): void {
            $isCurrent = $this->credentials->readLocked(SecondOpinion::CROWDSEC) === $saved;
            if ($isCurrent) {
                $this->publish($list, $now);
            }
        });

        return $isCurrent ? $list->outcome : null;
    }

    /**
     * « Retirer »: the access goes, and the list with it. False when the file
     * could not be deleted; without an access it is not looked at any more
     * (SecondOpinion::about()).
     */
    public function removeCrowdSec(): bool
    {
        $isDeleted = false;
        $this->settings->transactionally(function () use (&$isDeleted): void {
            $this->credentials->delete(SecondOpinion::CROWDSEC);
            $this->settings->forgetDownload();
            $this->journalChange('firewall_crowdsec_removed', 'Pare-feu : liste CrowdSec retirée');
            // Last, since no rollback brings a file back; and before the
            // commit, so that a list saved next is not the one deleted.
            $isDeleted = $this->blocklist->remove();
        });

        return $isDeleted;
    }

    /**
     * Puts a downloaded list in place, as the last thing of a transaction that
     * holds the access's row: saving, refreshing and removing wait for each
     * other there. Whatever else CrowdSec answered, the list here stays.
     */
    private function publish(DownloadedList $list, \DateTimeImmutable $now): void
    {
        $this->settings->noteDownload($list->outcome, $now);
        if ($list->records !== []) {
            $this->blocklist->replace($list->records, $now);
        }
    }

    /** @return non-empty-list<ReputationService> the choices, ReportedIP first */
    public function reputationServices(): array
    {
        return $this->services->all();
    }

    public function reputationStatus(\DateTimeImmutable $now): ReputationStatus
    {
        $service = $this->services->byId($this->settings->service());

        return new ReputationStatus(
            $service,
            $service !== null && $this->credentials->has($service->id()),
            $service === null ? 0 : $this->counters->totalOn(
                SecondOpinion::quotaCounter($service->id()),
                SecondOpinion::quotaDay($now)
            ),
            $this->settings->threshold(),
            $service === null ? null : $this->settings->pausedFor($service->id(), $now)
        );
    }

    /** Null for « Aucun ». Changing service sends nothing and keeps the other one's key. */
    public function chooseService(?ReputationService $service): void
    {
        $id = $service?->id() ?? OpinionSettings::NONE;
        if ($this->settings->service() === $id) {
            return;
        }
        $this->settings->transactionally(function () use ($id, $service): void {
            $this->settings->setService($id);
            $this->journalChange(
                'firewall_reputation_service',
                'Pare-feu : service de réputation choisi : ' . ($service?->label() ?? 'aucun'),
                $id
            );
        });
    }

    /** « Enregistrer et tester »: chooses the service too. A key the service refuses is not kept. */
    public function saveKey(
        ReputationService $service,
        #[\SensitiveParameter] string $key,
        \DateTimeImmutable $now
    ): ReputationReply {
        // It goes in a header: nothing a header could be broken with.
        $reply = preg_match('/^[\x21-\x7e]{1,500}$/D', $key) === 1
            ? $this->test($service, $key, $now)
            : ReputationReply::failed(ReputationProblem::KeyRefused);
        if ($reply->problem !== ReputationProblem::KeyRefused) {
            $this->settings->transactionally(function () use ($service, $key): void {
                $this->credentials->save($service->id(), $key);
                $this->settings->clearPause();
                $this->journalChange(
                    'firewall_reputation_key',
                    'Pare-feu : clé ' . $service->label() . ' enregistrée',
                    $service->id()
                );
                $this->chooseService($service);
            });
        }

        return $reply;
    }

    /** « Tester la clé ». Null when no key is saved for this service. */
    public function testKey(ReputationService $service, \DateTimeImmutable $now): ?ReputationReply
    {
        $key = $this->credentials->read($service->id());
        if ($key === null) {
            return null;
        }
        $reply = $this->test($service, $key, $now);
        if ($reply->problem === null) {
            $this->settings->clearPause();
        }

        return $reply;
    }

    /** « Retirer la clé » */
    public function removeKey(ReputationService $service): void
    {
        $this->settings->transactionally(function () use ($service): void {
            $this->credentials->delete($service->id());
            $this->settings->clearPause();
            $this->journalChange(
                'firewall_reputation_key_removed',
                'Pare-feu : clé ' . $service->label() . ' retirée',
                $service->id()
            );
        });
    }

    /** False when it is not from 25 to 100: nothing is changed. */
    public function setThreshold(int $threshold): bool
    {
        if (!OpinionSettings::isThreshold($threshold)) {
            return false;
        }
        if ($threshold !== $this->settings->threshold()) {
            $this->settings->transactionally(function () use ($threshold): void {
                $this->settings->setThreshold($threshold);
                $this->journalChange(
                    'firewall_reputation_threshold',
                    'Pare-feu : score de réputation qui bloque : ' . $threshold
                );
            });
        }

        return true;
    }

    private function test(
        ReputationService $service,
        #[\SensitiveParameter] string $key,
        \DateTimeImmutable $now
    ): ReputationReply {
        // A test that costs a lookup is held to the day's quota like any other.
        return $service->testCostsALookup() && !$this->secondOpinion->spendOneLookup($service, $now)
            ? ReputationReply::failed(ReputationProblem::RateLimited)
            : $service->testKey($key);
    }

    private function journalChange(string $type, string $description, ?string $service = null): void
    {
        $context = $service === null ? [] : ['service' => $service];
        $this->journal->log('core', $type, 'security', $description, $context, AuthSession::getUserAccountId());
    }
}

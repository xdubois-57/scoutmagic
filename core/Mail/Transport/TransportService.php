<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Mail\Transport;

use Core\Journal\JournalService;
use Core\Security\StoredCredentialDestination;

/**
 * What the Courrier sortant screen may do to the chains
 * (ARCHITECTURE.md §8.106).
 *
 * Two rules live here rather than in a repository, because both need to
 * be explained to somebody rather than merely enforced:
 *
 * - **A lane is never left with no enabled entry.** An empty
 *   authentication chain locks every account out of the site, the
 *   super-admin who would come to repair it included — which is the
 *   exact failure this whole mechanism exists to remove, arrived at from
 *   the configuration screen instead of from a relay going down.
 * - **The local send is never deleted**, only moved or disabled (D5). It
 *   is not a row, so there is nothing to delete; this is the message
 *   that says so when somebody tries.
 *
 * Every mutation is journaled at `security` level, deliberately: which
 * relay carries the sign-in links is a security decision even when it is
 * taken in good faith.
 */
final class TransportService
{
    public function __construct(
        private MailProviderRepository $providers,
        private LaneChainRepository $chains,
        private SendCounterRepository $counters,
        private ProviderConnections $connections,
        private MailProviderDirectory $directory,
        private JournalService $journal,
        /**
         * Nullable only so a test that does not care about the breaker
         * can leave it out. **Every composition root passes it**: without
         * it a deleted relay leaves its health row behind for ever — and
         * that row carries its last failure reason, which the support
         * archive then prints for a provider nobody can see any more.
         */
        private ?ProviderHealthRepository $health = null
    ) {
    }

    /**
     * Add a relay, and put it at the end of all three chains, disabled.
     *
     * Disabled everywhere on purpose: a provider that started carrying
     * the site's sign-in links the moment it was saved would be a routing
     * decision nobody took. The page says so under the button.
     */
    public function addProvider(
        string $name,
        string $host,
        int $port,
        string $username,
        string $password,
        ?int $dailyQuota,
        int $batchSize,
        int $batchIntervalMinutes,
        ?int $actorId = null,
        bool $dkimDelegated = false
    ): int {
        $name = $this->requireName($name);
        $host = trim($host);
        if ($host === '') {
            throw new TransportException('Indiquez le serveur SMTP de ce fournisseur.');
        }

        $id = $this->providers->create(
            $name,
            $this->normaliseQuota($dailyQuota),
            $this->normaliseBatchSize($batchSize),
            $this->normaliseInterval($batchIntervalMinutes),
            dkimDelegated: $dkimDelegated
        );

        // The row has to exist first — `prefixFor($id)` needs the id — so
        // this failure cannot be ordered away as `deleteProvider()` orders
        // its own. It is compensated instead: a provider whose credentials
        // were never written is in no lane, has no host, and would sit on
        // the page as a fournisseur that cannot be used, one more on every
        // retry. Taking the row back makes the retry an ordinary retry.
        //
        // Two writes, two stores, two causes — and two sentences (#1209). The
        // secrets file failing is the one the sentence about the file is true
        // for; the database refusing the lane entries is not, and blaming the
        // file sent a superadmin to check permissions that were fine.
        try {
            $this->connections->store(
                ProviderConnections::prefixFor($id),
                $host,
                $this->normalisePort($port),
                $username,
                $password
            );
        } catch (\Throwable $e) {
            $this->rollBack($id);

            throw new TransportException(
                'Les identifiants de ce fournisseur n’ont pas pu être enregistrés, donc il n’a pas été créé. '
                . 'Vérifiez que le fichier des secrets est accessible en écriture, puis réessayez.',
                0,
                $e
            );
        }

        try {
            $this->chains->appendToEveryLane($id, false);
        } catch (\Throwable $e) {
            $this->rollBack($id);
            $this->journalSaveFailure('add', $id, $e, $actorId);

            throw new TransportException(
                'Ce fournisseur n’a pas pu être enregistré en base de données, donc il n’a pas été créé. '
                . 'Réessayez ; si cela se reproduit, consultez le journal.',
                0,
                $e
            );
        }

        $this->directory->refresh();

        $this->journal->log(
            'core',
            'mail_provider_added',
            'security',
            'Fournisseur d’envoi ajouté',
            [
                'provider_id' => $id,
                'provider' => $name,
                'host' => $host,
                'port' => $this->normalisePort($port),
                'dkim_delegated' => $dkimDelegated,
            ],
            $actorId
        );

        return $id;
    }

    /**
     * Save a relay.
     *
     * A null password means « keep the stored one » — the form cannot
     * show an operator what they would be retyping, so a blank field has
     * to mean unchanged rather than cleared. Same rule, same reason, as
     * `inbound_mail`'s mailbox form (§8.58).
     */
    public function updateProvider(
        int $id,
        string $name,
        string $host,
        int $port,
        string $username,
        ?string $password,
        ?int $dailyQuota,
        int $batchSize,
        int $batchIntervalMinutes,
        ?int $actorId = null,
        ?bool $dkimDelegated = null
    ): void {
        $row = $this->providers->findById($id);
        if ($row === null) {
            throw new TransportException('Ce fournisseur n’existe plus — rechargez la page.');
        }

        $name = $this->requireName($name);
        $host = trim($host);
        if ($host === '') {
            throw new TransportException('Indiquez le serveur SMTP de ce fournisseur.');
        }

        // A blank password keeps the stored one only for the relay it was
        // typed for (#1542): sent to another host, port or account, it
        // would hand the relay's password to a server nobody chose. The
        // encryption follows the port here, so the port covers it.
        $prefix = $row['secret_prefix'];
        if (
            $password === null
            && $this->connections->hasPassword($prefix)
            && (
                !StoredCredentialDestination::sameHost($this->connections->host($prefix), $host)
                || $this->connections->port($prefix) !== $this->normalisePort($port)
                || trim($this->connections->username($prefix)) !== trim($username)
            )
        ) {
            throw new TransportException(StoredCredentialDestination::PASSWORD_REQUIRED);
        }

        // A delegation was granted to one server: a save that moves the relay
        // without choosing gives the site its signature back.
        $moved = !StoredCredentialDestination::sameHost($this->connections->host($prefix), $host);
        if ($moved && $dkimDelegated === null) {
            $dkimDelegated = false;
        }

        // One exception to the order below (#1965): taking the delegation
        // away is written before the credentials. A new server saved beside a
        // delegation the database then failed to remove would leave unsigned;
        // signing for a relay that signs too is harmless.
        if ($dkimDelegated === false && $row['dkim_delegated']) {
            $this->stopDelegating($id, $row['name'], $actorId);
        }

        // Credentials first, metadata second — the same reasoning as
        // `deleteProvider()`. Written the other way round, a failed secret
        // write left the new name, quota and cadence saved beside the OLD
        // host and password, splitting one fournisseur's state across two
        // stores with nothing saying so. This way a failure changes
        // nothing at all. The remaining window is the harmless one: new
        // credentials under the previous name, which the retry finishes
        // and which sends correctly meanwhile.
        try {
            $this->connections->store(
                $row['secret_prefix'],
                $host,
                $this->normalisePort($port),
                $username,
                $password
            );
        } catch (\Throwable $e) {
            // `TransportException` is final and `ProviderConnections`
            // throws a plain `RuntimeException`, so without this the
            // controller's `catch (TransportException)` misses it and a
            // superadmin gets a 500 instead of a sentence. The message is
            // written here rather than taken from $e, which names a path
            // on the server (SECURITY.md §11).
            throw new TransportException(
                'Ce fournisseur n’a pas pu être enregistré. Vérifiez que le fichier des secrets est '
                . 'accessible en écriture, puis réessayez.',
                0,
                $e
            );
        }

        // The credentials are stored: whatever fails now is the database,
        // and the secrets file is not to blame (#1209). The new credentials
        // under the previous name are the harmless window the comment above
        // accepts, which the retry finishes.
        try {
            $this->providers->update(
                $id,
                $name,
                $this->normaliseQuota($dailyQuota),
                $this->normaliseBatchSize($batchSize),
                $this->normaliseInterval($batchIntervalMinutes),
                $dkimDelegated
            );
        } catch (\Throwable $e) {
            $this->journalSaveFailure('update', $id, $e, $actorId);

            throw new TransportException(
                'Ce fournisseur n’a pas pu être enregistré en base de données. Réessayez ; si cela se '
                . 'reproduit, consultez le journal.',
                0,
                $e
            );
        }

        $this->directory->refresh();

        $this->journal->log(
            'core',
            'mail_provider_updated',
            'security',
            'Fournisseur d’envoi modifié',
            [
                'provider_id' => $id,
                'provider' => $name,
                'host' => $host,
                'port' => $this->normalisePort($port),
                // Turning the site's own signature off is a security-relevant
                // change (issue #1962): the journal says which way it went.
                // Read back when this save did not choose: another one may have.
                'dkim_delegated' => $dkimDelegated
                    ?? $this->providers->findById($id)['dkim_delegated']
                    ?? $row['dkim_delegated'],
            ],
            $actorId
        );
    }

    /**
     * Turn a relay's DKIM delegation off on its own, ahead of the rest of
     * the save, and journal it: the save that follows may still fail.
     */
    private function stopDelegating(int $id, string $name, ?int $actorId): void
    {
        try {
            $removed = $this->providers->stopDelegating($id);
        } catch (\Throwable $e) {
            $this->journalSaveFailure('update', $id, $e, $actorId);

            throw new TransportException(
                'Ce fournisseur n’a pas pu être enregistré en base de données. Réessayez ; si cela se '
                . 'reproduit, consultez le journal.',
                0,
                $e
            );
        }

        if (!$removed) {
            return;
        }
        $this->directory->refresh();

        try {
            $this->journal->log(
                'core',
                'mail_provider_dkim_delegation_removed',
                'security',
                'Délégation DKIM retirée à un fournisseur d’envoi',
                ['provider_id' => $id, 'provider' => $name],
                $actorId
            );
        } catch (\Throwable $e) {
            throw new TransportException(
                'La délégation DKIM a été retirée, mais le journal est indisponible et le reste n’a pas été '
                . 'enregistré. Réessayez.',
                0,
                $e
            );
        }
    }

    /**
     * The technical cause of a save the database refused, where an
     * administrator can read it: the sentence the superadmin gets names no
     * cause (and must not reuse the exception's words, which can name a path
     * or a table), so the journal is where it is told, at `error` level
     * (#1209). The class and a shortened message — never a credential, none
     * of which a database error carries.
     */
    private function journalSaveFailure(string $operation, int $providerId, \Throwable $e, ?int $actorId): void
    {
        // Best effort, like rollBack() below: it runs inside a `catch` whose
        // exception is the one worth reporting, and the journal is a table of
        // the very database that may be the cause. A failure here must not
        // replace it with a second exception that escapes the controller,
        // which only expects a TransportException.
        try {
            $this->journal->log(
                'core',
                'mail_provider_save_failed',
                'error',
                'L’enregistrement d’un fournisseur d’envoi a échoué en base de données',
                [
                    'operation' => $operation,
                    'provider_id' => $providerId,
                    'cause' => $e::class,
                    'detail' => mb_substr($e->getMessage(), 0, 300),
                ],
                $actorId
            );
        } catch (\Throwable) {
            // Nothing left to tell anybody with: the exception that follows is
            // the report.
        }
    }

    /**
     * Undo a provider whose creation could not be finished.
     *
     * Best effort, and deliberately silent: it runs inside a `catch` whose
     * exception is the one worth reporting, so a failure here must not
     * replace it with a second one. `forget()` first, for the reason
     * {@see deleteProvider()} spells out — a secret outliving its row is
     * worse than a row outliving its secret.
     */
    private function rollBack(int $id): void
    {
        try {
            $this->connections->forget(ProviderConnections::prefixFor($id));
        } catch (\Throwable) {
            // Nothing to add: the caller is already throwing.
        }

        try {
            $this->chains->removeProvider($id);
            $this->health?->forget($id);
            $this->providers->delete($id);
        } catch (\Throwable) {
            // Same.
        }
    }

    /**
     * Remove a relay from the installation.
     *
     * Refused while it is the last enabled entry of any lane: deleting it
     * would empty that chain, and the message names the lane rather than
     * saying « impossible ».
     */
    public function deleteProvider(int $id, ?int $actorId = null): void
    {
        if ($id === MailProvider::LOCAL_ID) {
            throw new TransportException(
                'L’envoi local ne peut pas être supprimé — il est le dernier recours des trois voies. '
                . 'Vous pouvez le désactiver dans une voie, ou le placer en dernier.'
            );
        }

        $row = $this->providers->findById($id);
        if ($row === null) {
            return;
        }

        foreach (MailLane::ordered() as $lane) {
            if ($this->isLastEnabledOf($lane, $id)) {
                throw new TransportException(sprintf(
                    'Ce fournisseur est le seul actif de la voie « %s ». Activez-en un autre avant de le supprimer.',
                    $lane->label()
                ));
            }
        }

        // **The credentials go first, and the row second.** `forget()` is
        // file I/O on `secrets.enc` and can fail — an unreadable file, a
        // disk that is full. Erasing after the row is gone would strand
        // that relay's host, user and password there for good: the retry
        // finds no row, returns at the `findById()` guard above having
        // done nothing, and no code path anywhere else knows the prefix
        // to erase. A third party's password would outlive the
        // fournisseur that justified keeping it.
        //
        // Doing it first fails cleanly instead — nothing else has moved,
        // so a retry is an ordinary retry — and the window it opens is
        // the harmless one: a provider row whose secrets are gone has no
        // host, so `MailProvider::isUsable()` is false and the chain
        // steps over it exactly as it steps over a spent one.
        try {
            $this->connections->forget($row['secret_prefix']);
        } catch (\Throwable $e) {
            // `ProviderConnections` throws a plain `RuntimeException`, and
            // `TransportException` is final, so this would otherwise leave
            // the controller's `catch (TransportException)` untouched and
            // reach the visitor as a 500. The message is written here
            // rather than taken from $e: that one names a path on the
            // server (SECURITY.md §11).
            throw new TransportException(
                'Les identifiants de ce fournisseur n’ont pas pu être effacés, donc il n’a pas été supprimé. '
                . 'Vérifiez que le fichier des secrets est accessible en écriture, puis réessayez.',
                0,
                $e
            );
        }

        $this->chains->removeProvider($id);
        $this->counters->forgetProvider($id);
        // The breaker's memory goes with everything else. There is no
        // foreign key to do it — `mail_provider_health` deliberately has
        // none, since provider 0 has no row in `mail_providers` — so the
        // row would otherwise outlive the relay it describes, keep its
        // last SMTP reason in the database and in every later support
        // archive, and hand its `open_count` (and possibly an unexpired
        // lockout) to whoever next takes that id.
        $this->health?->forget($id);
        $this->providers->delete($id);
        $this->directory->refresh();

        $this->journal->log(
            'core',
            'mail_provider_deleted',
            'security',
            'Fournisseur d’envoi supprimé',
            ['provider_id' => $id, 'provider' => $row['name']],
            $actorId
        );
    }

    /**
     * Rewrite one lane's order.
     *
     * @param array<int, int> $providerIds
     */
    public function reorderLane(MailLane $lane, array $providerIds, ?int $actorId = null): void
    {
        $this->chains->reorder($lane, $providerIds);

        $this->journal->log(
            'core',
            'mail_lane_reordered',
            'security',
            'Chaîne d’envoi réordonnée',
            ['lane' => $lane->value, 'order' => $providerIds],
            $actorId
        );
    }

    /**
     * Turn one entry of one lane on or off.
     */
    public function setEntryEnabled(MailLane $lane, int $providerId, bool $enabled, ?int $actorId = null): void
    {
        if (!$this->chains->exists($lane, $providerId)) {
            throw new TransportException('Cette entrée n’existe plus — rechargez la page.');
        }

        if (!$enabled && $this->isLastEnabledOf($lane, $providerId)) {
            throw new TransportException(sprintf(
                'La voie « %s » doit garder au moins un fournisseur actif. %s',
                $lane->label(),
                $lane === MailLane::Authentication
                    ? 'Sans elle, plus personne ne peut se connecter au site.'
                    : 'Activez-en un autre d’abord.'
            ));
        }

        $this->chains->setEnabled($lane, $providerId, $enabled);

        $this->journal->log(
            'core',
            $enabled ? 'mail_lane_entry_enabled' : 'mail_lane_entry_disabled',
            'security',
            $enabled ? 'Fournisseur activé dans une voie' : 'Fournisseur désactivé dans une voie',
            ['lane' => $lane->value, 'provider_id' => $providerId],
            $actorId
        );
    }

    /**
     * Is this entry the only enabled one left on that lane?
     */
    public function isLastEnabledOf(MailLane $lane, int $providerId): bool
    {
        if ($this->chains->countEnabled($lane) > 1) {
            return false;
        }

        foreach ($this->chains->forLane($lane) as $entry) {
            if ($entry->enabled) {
                return $entry->providerId === $providerId;
            }
        }

        return false;
    }

    private function requireName(string $name): string
    {
        $name = trim($name);
        if ($name === '') {
            throw new TransportException('Donnez un nom à ce fournisseur — c’est ce que les écrans afficheront.');
        }

        return mb_substr($name, 0, 100);
    }

    private function normalisePort(int $port): int
    {
        return $port >= 1 && $port <= 65535 ? $port : 587;
    }

    /**
     * Zero and « nothing typed » both mean « no known daily ceiling »,
     * which is what null stores (D6). It never means unlimited: the chain
     * simply has no quota reason to step past this provider.
     */
    private function normaliseQuota(?int $quota): ?int
    {
        return $quota !== null && $quota > 0 ? $quota : null;
    }

    private function normaliseBatchSize(int $batchSize): int
    {
        return $batchSize > 0 ? min($batchSize, 10000) : 50;
    }

    private function normaliseInterval(int $minutes): int
    {
        return $minutes > 0 ? min($minutes, 1440) : 10;
    }
}

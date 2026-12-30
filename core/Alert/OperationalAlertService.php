<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Alert;

use Core\Journal\JournalService;
use Core\Notification\NotificationService;

/**
 * The armed/triggered state machine, run once for every operational check
 * (`docs/exigences-non-fonctionnelles.md` §4).
 *
 * **A notification goes out on the armed → triggered transition, and at
 * that moment only.** That single sentence is the whole design. A check
 * that announced « disque à 92 % » on every scheduler pass would be
 * switched off within three days, and would then not exist on the day it
 * mattered.
 *
 * **There is no "back to normal" notification.** Re-arming is silent. A
 * site that recovers on its own does not need to be told, and the message
 * would double the volume of a channel whose value depends entirely on
 * being rare.
 *
 * The notification and the attention point (§8.79,
 * {@see OperationalAttentionProvider}) read the same row, written by the
 * same run. They are not two features: the notification says « this has
 * just tipped over », the attention point says « this is still true ».
 */
final class OperationalAlertService
{
    /** The ordinary alert: in-app, push, and above all e-mail. */
    public const TYPE_DEFAULT = 'core.operational_alert';

    /**
     * The one alert that must not travel by e-mail, because it is about
     * e-mail not working. Declared with `email => 'off'`, a locked value
     * no preference can turn on.
     */
    public const TYPE_MAIL = 'core.operational_alert_mail';

    /**
     * Keys whose notification uses {@see TYPE_MAIL}.
     *
     * All four are alerts ABOUT outbound mail, so all four must reach
     * their reader by some other road. The authentication one is the
     * sharpest case: it fires precisely when nothing can carry a sign-in
     * link, so an e-mail about it is the one message guaranteed not to
     * arrive.
     */
    private const MAIL_KEYS = [
        Check\MailDeliveryCheck::KEY,
        Check\AuthenticationLaneCheck::KEY,
        Check\DeferredMailBacklogCheck::KEY,
        Check\UnsentMailCheck::KEY,
    ];

    public function __construct(
        private readonly OperationalAlertRepository $repository,
        private readonly ?NotificationService $notifications = null,
        private readonly ?JournalService $journal = null
    ) {
    }

    /**
     * Runs every check given, and returns how many alerts newly tripped.
     *
     * One check's failure never stops the others: a check that throws is
     * journaled and skipped, exactly as {@see \Core\Attention\
     * AttentionService} does for its providers. A site whose disk check is
     * broken must still be told its cron has stopped.
     *
     * @param OperationalCheck[] $checks
     */
    public function run(array $checks): int
    {
        $triggered = 0;
        foreach ($checks as $check) {
            try {
                if ($this->evaluate($check)) {
                    $triggered++;
                }
            } catch (\Throwable $e) {
                $this->journal?->log(
                    'core',
                    'operational_check_failed',
                    'warning',
                    'Un contrôle opérationnel n\'a pas pu s\'exécuter',
                    ['check' => $check->key(), 'error' => $e->getMessage()]
                );
            }
        }

        return $triggered;
    }

    /**
     * One check, one decision. Returns true only when this call is the one
     * that moved the alert from armed to triggered — or, for a reading that
     * names its subjects, the one that announced a subject not announced
     * before.
     */
    public function evaluate(OperationalCheck $check): bool
    {
        $reading = $check->read();
        $stored = $this->repository->findOrArmed($check->key());

        // The notification is handed off BEFORE the state records it as
        // given, and the journal comes last, best effort (issue #1358,
        // review of #1415): a notification that throws leaves the alert
        // armed — or the subjects unannounced — so the next pass tries
        // again, and a journal that refuses a row can no longer stand
        // between the transition and the people it is for. The price is
        // the opposite failure: a state write that fails after the
        // hand-off makes the next pass announce once more. A duplicate is
        // read; a lost announcement is not.
        if (!$stored->isTriggered() && $reading->overTrigger) {
            $this->notify($check, $reading);
            $this->repository->markTriggered($check->key(), $reading->value, $reading->subjects);
            [$title, $context] = $this->journalEntry($check->key(), $reading, [
                'check' => $check->key(),
                'value' => $reading->value,
            ]);
            $this->journalBestEffort('operational_alert_triggered', $title, $context);

            return true;
        }

        // The one exception to « once, on the transition » (issue #1358,
        // the maintainer's decision 3): a reading that names what it is
        // about — the advisories of a host security check — speaks again
        // when that set has GROWN since it last spoke. Once per growth: the
        // announced set is stored, so a pass that sees the same advisories
        // says nothing, and a new advisory on a component already in alert
        // is still announced. Checks whose readings name nothing never get
        // here, and keep the rule above untouched.
        if ($stored->isTriggered() && $reading->overTrigger && $reading->subjects !== []) {
            $new = array_diff($reading->subjects, $stored->notifiedSubjects);
            if ($new !== []) {
                $this->notify($check, $reading);
                $this->repository->markRenotified(
                    $check->key(),
                    $reading->value,
                    array_values(array_unique(array_merge($stored->notifiedSubjects, $reading->subjects)))
                );
                [$title, $context] = $this->journalEntry($check->key(), $reading, [
                    'check' => $check->key(),
                    'value' => $reading->value,
                    'new' => array_values($new),
                ]);
                $this->journalBestEffort('operational_alert_grew', $title, $context);

                return true;
            }
        }

        if ($stored->isTriggered() && $reading->underRearm) {
            // Silent on purpose — see this class's docblock.
            $this->repository->markArmed($check->key(), $reading->value);

            return false;
        }

        // Between the two thresholds, or simply healthy. The state does
        // not move; only what it last saw does — and an INCONCLUSIVE
        // reading saw nothing.
        //
        // `AlertReading::inconclusive()` carries an empty value, so
        // recording it unconditionally would blank the figure a still-
        // triggered alert is displaying: the attention point would fall
        // from « Espace disque : 92 % » back to a bare « Espace disque »
        // the first time the host stopped reporting, which is the exact
        // opposite of what that value is stored for. A check that cannot
        // tell must leave the last thing that could.
        if ($reading->value !== '') {
            $this->repository->recordValue($check->key(), $reading->value);
        }

        return false;
    }

    /**
     * The journal row of a transition that has already been announced and
     * recorded: worth writing, never worth undoing the transition for.
     *
     * @param array<string, mixed> $context
     */
    private function journalBestEffort(string $action, string $title, array $context): void
    {
        try {
            $this->journal?->log('core', $action, 'warning', $title, $context);
        } catch (\Throwable) {
            // The notification left and the state moved; a missing journal
            // row is the cheapest of the possible losses here.
        }
    }

    /**
     * Announces to every super-admin — every ACTIVE one with at least one
     * channel of the type on (issue #1579).
     *
     * `recipientsForType()` resolves the audience from the type's own
     * `role_min` and re-checks each recipient's CURRENT role, so the
     * restriction holds without any hand-filtering here — and without a
     * second way of asking "who are the super-admins", which would be one
     * more thing to keep in step with the role resolver.
     */
    private function notify(OperationalCheck $check, AlertReading $reading): void
    {
        if ($this->notifications === null) {
            return;
        }

        $typeId = in_array($check->key(), self::MAIL_KEYS, true) ? self::TYPE_MAIL : self::TYPE_DEFAULT;
        $recipients = $this->notifications->recipientsForType($typeId);
        if ($recipients === []) {
            // Nobody to tell (issue #1579): every active superadmin has
            // switched every channel of this type off. The transition is
            // still recorded — the attention point reads it — but an alert
            // that reached nobody must not look like one that was given.
            // The attention-points page says the same thing for as long
            // as it stays true (Core\Notification\
            // NotificationReachAttentionProvider); this is the dated fact.
            $this->journalBestEffort(
                'operational_alert_unreached',
                'Alerte opérationnelle envoyée à personne : aucun superadmin actif ne la reçoit par un canal',
                ['check' => $check->key(), 'type_id' => $typeId]
            );

            return;
        }

        $this->notifications->dispatch($typeId, $recipients, [
            'title' => $reading->title,
            'body' => $reading->why,
            'url' => $reading->actionUrl ?? '/config/maintenance',
        ]);
    }

    /**
     * What the journal keeps of a reading. The journal page is
     * `role_min: admin`, and a superadmin-only alert (the host security
     * family, {@see AlertSurfaces::superadminOnlyKeys()}, issue #1358) reads
     * the host's exact versions and its advisories: for those the entry says
     * that the alert moved and which one, never the reading itself. The
     * Santé page and the notification, both superadmin only, carry the rest.
     * The same for the web server's rules (issue #2104,
     * {@see AlertSurfaces::superadminReadingKeys()}), whose reading names the
     * private files a visitor can download.
     *
     * @param array<string, mixed> $context
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function journalEntry(string $key, AlertReading $reading, array $context): array
    {
        if (in_array($key, AlertSurfaces::superadminOnlyKeys(), true)) {
            return [
                'Alerte de sécurité de l\'hébergement (détail sur la page Santé)',
                ['check' => $key],
            ];
        }
        if (in_array($key, AlertSurfaces::superadminReadingKeys(), true)) {
            return [
                'Alerte du serveur web (détail dans les points d\'attention des superadmins)',
                ['check' => $key],
            ];
        }

        return [$reading->title, $context];
    }
}

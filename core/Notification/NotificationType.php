<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Notification;

use Core\Security\Role;

/**
 * A declared notification type — the single source of truth a type is
 * ever described from, whether it's a core type (Core\Notification\
 * NotificationRegistry) or a module type (module.json "notifications"
 * section, aggregated by Core\Module\ModuleManager into
 * NotificationService::getAllDeclaredTypes()). Never sent ad-hoc:
 * NotificationService::dispatch() rejects any type_id it can't resolve
 * here — same fail-safe spirit as a route with no role_min
 * (ARCHITECTURE.md §7.1).
 */
class NotificationType
{
    private const LOCKED_VALUES = ['on', 'off'];
    private const ENABLED_VALUES = ['on', 'default_on'];

    /**
     * @param array{
     *     in_app: string,
     *     push: string,
     *     email: string
     * } $channels each value one of "on"/"off"/"default_on"/"default_off"
     * @param ?string $defaultOnRoleMin role at or above which a "default_on" channel actually starts on — see
     *     defaultsOnForRole()
     * @param bool $deliversImmediately see the property's own note below
     * @param bool $mustLeaveSite see the property's own note below
     */
    public function __construct(
        public readonly string $id,
        public readonly string $label,
        public readonly string $description,
        public readonly string $group,
        public readonly string $roleMin,
        public readonly array $channels,
        public readonly ?string $defaultOnRoleMin = null,
        /**
         * Whether push and e-mail leave during the dispatch itself
         * instead of being queued for `public/cron.php` to send.
         *
         * **False for everything but an alert about the site's own
         * machinery**, and the default is what makes that true. A
         * mailing to a section is hundreds of SMTP round trips, which is
         * exactly why the queue exists; a type that opts out of it is
         * asking to pay those in the request that raised it.
         *
         * The one type that must (issue #296) is the operational alert.
         * `Core\Alert\Check\CronSilenceCheck` fires when the real cron
         * has been silent for 48 h — and the queue is drained by that
         * same cron, so its e-mail waited behind the failure it was
         * describing and arrived as old news once somebody had fixed it
         * by hand. The channel that exists for an administrator who is
         * NOT looking at the site was the one channel that could not
         * reach them.
         *
         * A module cannot declare this: `registerModuleTypes()` builds
         * from a `module.json` shape that has no such key, so it stays a
         * core decision. Nothing about that is a technical limit — it is
         * that "send this one in the visitor's request" is a judgement
         * about the site's own health, and a module asking for it is
         * usually asking for something else.
         */
        public readonly bool $deliversImmediately = false,
        /**
         * Whether the type exists to reach its reader OUTSIDE the site —
         * by push or e-mail, for somebody who is not looking at the bell.
         *
         * **False for everything but the operational alerts** (issue
         * #1579). For an ordinary type the « Site » channel is the switch
         * that decides whether somebody hears of it at all:
         * {@see NotificationService::recipientsForType()} keeps only the
         * accounts whose in-app channel is on, because `dispatch()` always
         * writes the centre row. That reasoning turns against a type
         * whose whole point is to leave the site: a superadmin who
         * switched « Site » off to keep only the e-mail fell out of the
         * list, and received nothing by any channel — the cron could stop
         * on a one-superadmin unit with nobody told.
         *
         * For a type that sets this, three things change and nothing
         * else does:
         * - `recipientsForType()` keeps an account as soon as one channel
         *   can actually deliver — « Site » on, e-mail on with an address,
         *   push on with a subscribed device — and leaves out a
         *   deactivated account (it can no longer sign in to act on the
         *   alert);
         * - `dispatch()` writes the centre row only when « Site » is on.
         *   With it off, the row that carries the push and the e-mail is
         *   written hidden from the centre and already read
         *   (`notifications.shown_in_centre = 0`), so it never shows in
         *   the bell or the list and the retention purge removes it like
         *   any read row; when neither push nor e-mail can actually
         *   leave, nothing is written at all;
         * - the preferences page warns an account that turns every
         *   channel off or leaves push alone with no device, and the
         *   attention-points page says so when no active account can
         *   receive the type by any channel
         *   ({@see NotificationReachAttentionProvider}).
         *
         * Like `$deliversImmediately`, a module cannot declare it: it is a
         * statement about the site's own health, and `module.json` has no
         * such key.
         */
        public readonly bool $mustLeaveSite = false
    ) {
    }

    /**
     * Whether this type's "default_on" channels actually start on for
     * $role. Null (the usual case) means "for everybody the type is
     * offered to at all" — the declared defaults apply as-is to every
     * role from $roleMin up.
     *
     * A type sets $defaultOnRoleMin when it is genuinely useful to two
     * audiences with opposite expectations: an automatic-update notice
     * is something a superadmin wants unprompted, and something an
     * ordinary admin should be able to switch on without having had it
     * switched on for them. Below $defaultOnRoleMin the type still
     * appears on /notifications/preferences with every switch it declares
     * — only its "default_on" channels start off instead of on, so
     * "available, off by default" needs no second declaration mechanism.
     *
     * A LOCKED channel ("on"/"off") is never affected: locking is a
     * statement that the member has no say at all, which a per-role
     * default must not quietly reopen.
     */
    public function defaultsOnForRole(Role $role): bool
    {
        if ($this->defaultOnRoleMin === null) {
            return true;
        }

        return $role->hasAccess(Role::fromString($this->defaultOnRoleMin));
    }

    /**
     * Whether $channel is forced ("on"/"off") — the member can never
     * override it, and the preferences page renders it greyed rather than
     * a live toggle.
     */
    public function isChannelLocked(string $channel): bool
    {
        return in_array($this->channels[$channel] ?? '', self::LOCKED_VALUES, true);
    }

    /**
     * The channel's forced value when locked, else its default when the
     * member hasn't customized it.
     *
     * $defaultsOn is defaultsOnForRole() for the account being resolved,
     * passed in rather than looked up here so this class stays a plain
     * value object with no idea who is asking. False downgrades a
     * "default_on" channel to off — never a locked one, and never one
     * already declared "default_off".
     */
    public function defaultEnabled(string $channel, bool $defaultsOn = true): bool
    {
        $declared = $this->channels[$channel] ?? 'default_off';

        if ($declared === 'default_on' && !$defaultsOn) {
            return false;
        }

        return in_array($declared, self::ENABLED_VALUES, true);
    }
}

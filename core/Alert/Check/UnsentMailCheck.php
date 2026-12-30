<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Alert\Check;

use Core\Alert\AlertReading;
use Core\Alert\OperationalCheck;
use Core\Mail\Transport\DeferredMailRepository;

/**
 * « E-mails jamais partis » (issue #2188): a message the deferred queue
 * gave up on without its ever leaving, that nobody shows to the person
 * who sent it.
 *
 * {@see DeferredMailBacklogCheck} watches the queue while it holds the
 * messages; once one is abandoned it no longer counts there, and its
 * sender had been told « envoyé ». A module that registers
 * `Core\Module\DeferredMailOutcomeListener` — a mailing, a rental booking — shows the
 * failure itself; every other e-mail of the site has no page that would, so
 * the superadmin is told here. **One is enough**: each
 * is somebody who will never receive what the site said it sent.
 *
 * Counted from `mail_deferred_messages.unseen`, which the drain sets only
 * for a message abandoned because its deadline passed or it could not be
 * read back, and whose sender's module did not take it. A suspended
 * address, a refusal by the recipient's server, an unsubscribe and a
 * withdrawal are not the site failing to send, and stay out.
 *
 * **The last day only** ({@see self::WINDOW_HOURS}), so the alert re-arms
 * on its own once a day passes without a new one — the Relance screen keeps the older ones for
 * as long as their retention runs. A count, a link, nothing else: never a
 * recipient, never a subject.
 */
final class UnsentMailCheck implements OperationalCheck
{
    public const KEY = 'mail_never_sent';

    /**
     * « The last 24 hours » as a daily pass can keep it: the pass runs at
     * 04:00 plus up to an hour of jitter, so two passes stand 23 to 25 hours
     * apart, and a window of exactly 24 would let a message abandoned just
     * after one pass fall out before the next. Two hours over the day closes
     * that gap and still re-arms the alert the day after the last case.
     */
    public const WINDOW_HOURS = 26;

    /** Where both surfaces send the reader: the Relance screen is there. */
    public const ACTION_PATH = '/config/courrier-sortant';

    public const ACTION_LABEL = 'Voir le courrier sortant';

    /** What the attention point says, which constructs no check ({@see \Core\Alert\AlertSurfaces}). */
    public const ATTENTION_WHY = 'Des e-mails du site ont été abandonnés sans être partis, et leur expéditeur '
        . 'ne le sait pas. Le courrier sortant permet de les relancer.';

    /** @param (\Closure(): \DateTimeImmutable)|null $clock */
    public function __construct(
        private readonly DeferredMailRepository $repository,
        private readonly ?\Closure $clock = null
    ) {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'E-mails jamais partis';
    }

    public function read(): AlertReading
    {
        $now = $this->clock !== null ? ($this->clock)() : new \DateTimeImmutable();
        $since = $now->modify('-' . self::WINDOW_HOURS . ' hours')->format('Y-m-d H:i:s');

        try {
            $unsent = $this->repository->countUnseenAbandonedSince($since);
        } catch (\Throwable) {
            return AlertReading::inconclusive();
        }

        return new AlertReading(
            overTrigger: $unsent >= 1,
            underRearm: $unsent === 0,
            value: $unsent . ' depuis la veille',
            title: $unsent === 1
                ? 'Un e-mail du site n\'est jamais parti.'
                : sprintf('%d e-mails du site ne sont jamais partis.', $unsent),
            why: 'Aucun fournisseur d\'envoi ne les a acceptés à temps, et le site a fini par y renoncer. '
                . 'Leur expéditeur a vu un envoi réussi et rien ne lui dit le contraire : ils peuvent '
                . 'être relancés depuis le courrier sortant.',
            actionUrl: self::ACTION_PATH,
            actionLabel: self::ACTION_LABEL
        );
    }
}

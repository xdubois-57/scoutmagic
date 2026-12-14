<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\InboundMail\Service;

use Core\Journal\JournalService;
use Modules\InboundMail\Api\AnalysisResult;

/**
 * What the analysis pipeline leaves behind in the event journal.
 *
 * **Why it exists.** Until now the pipeline was silent from end to end: a
 * message arrived, every module was asked what it made of it, every module
 * said nothing, and there was no trace anywhere that the question had even
 * been put. A unit whose `camps@` box produced no stay could not tell a
 * mailbox that never synchronised from a module that was never asked, from
 * a module that was asked and declined — three completely different
 * problems with one identical symptom. Worse, a consumer that *threw* was
 * swallowed on purpose, so the one case that is unambiguously a defect was
 * the least visible of all.
 *
 * **What it may say, and what it may never say.** Journal entries are read
 * by a superadmin and travel in a support archive, so nothing here names a
 * sender, a subject, a recipient or a file (§8.6). What is left is enough:
 * an internal message id, a mailbox id and its name (organisational, and
 * already in the journal for every mailbox event), the consumer ids asked,
 * and what each one answered. A message id is the handle a superadmin can
 * then open in « Courrier » if they are entitled to.
 *
 * **Bounded by the mail itself.** One entry per stored message, and one
 * summary per deferred run that actually examined something. A unit
 * receives a handful of messages a day; a task that examines none writes
 * nothing at all, which is what keeps an hourly pass from filling the
 * journal the way the scheduler once did.
 */
class AnalysisJournal
{
    public const CATEGORY = 'inbound_mail';

    /** The arrival pass, inside the synchronisation. */
    public const PASS_ARRIVAL = 'arrivee';

    /** The deferred content pass, which may read an attachment's bytes. */
    public const PASS_STORED = 'differe';

    /**
     * The callback after an association is created — where a consumer
     * turns a message's attachments into documents of its own (§7.8). Its
     * own pass, because a failure there is a different fact from a failure
     * to recognise the message: the association exists and the filing did
     * not, which is how a stay ends up without the contract that made it.
     */
    public const PASS_FILING = 'classement';

    /**
     * How much of a failure's own message is kept. Long enough to name a
     * missing column or a refused connection, short enough that a stack
     * trace's first quoted line cannot drag a subject in with it.
     */
    public const MAX_REASON_CHARS = 300;

    public function __construct(private ?JournalService $journal = null)
    {
    }

    /**
     * What every module made of one message.
     *
     * Written for a message that produced nothing just as much as for one
     * that produced an association — « personne ne l'a reconnu » is the
     * answer a unit most often needs and the one that was hardest to get.
     *
     * @param string[] $consumerIds the consumers this box is offered to
     * @param array<string, AnalysisResult> $results keyed by consumer id
     */
    public function analysed(
        int $messageId,
        int $mailboxId,
        array $consumerIds,
        array $results,
        string $pass
    ): void {
        $this->journal?->log(
            self::CATEGORY,
            'inbound_message_analysed',
            'info',
            sprintf(
                'Message #%d (boîte #%d) : %s',
                $messageId,
                $mailboxId,
                self::summarise($consumerIds, $results)
            ),
            [
                'message_id' => $messageId,
                'mailbox_id' => $mailboxId,
                'pass' => $pass,
                'asked' => $consumerIds,
                'outcome' => self::outcomes($consumerIds, $results),
            ]
        );
    }

    /**
     * A consumer that threw while analysing.
     *
     * `error`, and never anything softer: the pipeline goes on without it,
     * so nothing else in the application will ever complain, and a module
     * silently declining to look at a unit's mail for weeks is exactly the
     * failure this journal exists to end.
     */
    public function failed(string $consumerId, int $mailboxId, string $pass, \Throwable $error): void
    {
        $this->journal?->log(
            self::CATEGORY,
            'inbound_analysis_failed',
            'error',
            sprintf(
                'Le module « %s » a échoué en analysant un message : %s',
                $consumerId,
                self::redact($error->getMessage())
            ),
            [
                'consumer' => $consumerId,
                'mailbox_id' => $mailboxId,
                'pass' => $pass,
                'error_class' => $error::class,
            ]
        );
    }

    /**
     * The deferred run's own line, written only when it examined something.
     *
     * An hourly task that finds nothing to do says nothing: the interesting
     * fact is « il reste du courrier à analyser » or « rien n'a été
     * reconnu », not « la tâche a tourné », which Configuration > Actions
     * planifiées already shows and the journal no longer carries for a
     * routine run (issue #1451).
     */
    public function storedPassDone(
        int $examined,
        int $linked,
        int $proposed,
        int $requeued = 0,
        int $filed = 0
    ): void
    {
        if ($examined === 0) {
            return;
        }

        $this->journal?->log(
            self::CATEGORY,
            'inbound_stored_analysis_done',
            'info',
            sprintf(
                'Analyse différée : %d message(s) examiné(s), %d rattachement(s), %d proposition(s)%s%s.',
                $examined,
                $linked,
                $proposed,
                // Same rule as the counter below: only when there were any.
                // A receipt filed in « Compte inconnu » is neither a link
                // nor a proposition, and the line used to say « 0, 0 » over
                // a run that had filed one (#1406).
                $filed === 0 ? '' : sprintf(', %d reçu(s) à trier', $filed),
                // Only when there were any: an extra « 0 à relire » on
                // every hourly line would be noise on the ordinary run,
                // and the whole point of this counter is that it is
                // normally zero.
                $requeued === 0 ? '' : sprintf(', %d à relire (lecture indisponible)', $requeued)
            ),
            [
                'examined' => $examined,
                'linked' => $linked,
                'proposed' => $proposed,
                'requeued' => $requeued,
                'filed' => $filed,
            ]
        );
    }

    /**
     * A message whose reading kept failing until its budget ran out.
     *
     * The end of the retry #172 introduced, and the only place it is
     * visible: from here on nothing looks at that message again on its
     * own, so a chief who never sees the stay they were promised needs a
     * line saying why and what to press. `warning`, not `info` — this is
     * an OCR service that has been failing for three hours, which is a
     * problem with the installation and not with the mail.
     */
    public function readingGivenUp(int $messageId, int $attempts): void
    {
        $this->journal?->log(
            self::CATEGORY,
            'inbound_stored_analysis_given_up',
            'warning',
            sprintf(
                'Message #%d : la lecture des pièces jointes a échoué %d fois — '
                . 'plus aucune relecture automatique. Utilisez « Relancer l\'analyse ».',
                $messageId,
                $attempts
            ),
            ['message_id' => $messageId, 'attempts' => $attempts]
        );
    }

    /**
     * Attachments a stopped pass never finished, and no pass came back for
     * (#1466 review): the message was no longer on the server to be read
     * again. Given up, so the message is at least analysed and linked.
     */
    public function attachmentsAbandoned(int $messageId): void
    {
        $this->journal?->log(
            self::CATEGORY,
            'inbound_attachments_abandoned',
            'warning',
            sprintf(
                'Message #%d : pièces jointes jamais terminées par une relève interrompue, '
                . 'le message n\'étant plus sur le serveur — elles ne seront pas conservées.',
                $messageId
            ),
            ['message_id' => $messageId]
        );
    }

    /** A message a consumer asked about again later, as many times as it may (issue #1519). */
    public function deferralGivenUp(int $messageId, int $deferrals): void
    {
        $this->journal?->log(
            self::CATEGORY,
            'inbound_stored_analysis_deferral_given_up',
            'warning',
            sprintf(
                'Message #%d : analyse reportée %d fois — plus aucun report automatique. '
                . 'Utilisez « Relancer l\'analyse ».',
                $messageId,
                $deferrals
            ),
            ['message_id' => $messageId, 'deferrals' => $deferrals]
        );
    }

    /**
     * Nothing to analyse at all: no active module reads this box — none
     * reads mail, or the one it is reserved to is switched off.
     *
     * Distinct from « tout le monde a dit non » on purpose: it is a
     * configuration answer, a different instruction from telling a
     * superadmin their mail does not match anything.
     */
    public function noConsumerAllowed(int $mailboxId): void
    {
        $this->journal?->log(
            self::CATEGORY,
            'inbound_no_module_analyses',
            'warning',
            sprintf(
                'Boîte #%d : aucun module actif ne lit son courrier. '
                . 'Le courrier est conservé, rien ne le classe.',
                $mailboxId
            ),
            ['mailbox_id' => $mailboxId]
        );
    }

    /**
     * How many messages the first read of a folder left aside (D11): older
     * than its window, or beyond its cap. A count and a folder name, never
     * a word of any of the messages — and nothing in the interface: the
     * journal is where « pourquoi mon ancien courrier n'est pas là » finds
     * its answer.
     */
    public function firstReadLimited(
        int $mailboxId,
        string $folder,
        int $retained,
        int $leftAside
    ): void {
        $this->journal?->log(
            self::CATEGORY,
            'inbound_first_read_limited',
            'info',
            sprintf(
                'Boîte #%d, dossier « %s » : première relève limitée au courrier récent, '
                . '%d message(s) retenu(s), %d message(s) plus ancien(s) laissé(s) de côté.',
                $mailboxId,
                $folder,
                $retained,
                $leftAside
            ),
            ['mailbox_id' => $mailboxId, 'retained' => $retained, 'left_aside' => $leftAside]
        );
    }

    /**
     * One consumer's answer, as a word: what a reader scans a journal for.
     *
     * @param string[] $consumerIds
     * @param array<string, AnalysisResult> $results
     * @return array<string, string>
     */
    private static function outcomes(array $consumerIds, array $results): array
    {
        $outcomes = [];
        foreach ($consumerIds as $consumerId) {
            $result = $results[$consumerId] ?? null;
            $outcomes[$consumerId] = match (true) {
                // Before « rien », because a reading that failed IS empty
                // and reading the two as one word is the confusion #172
                // was made of.
                $result !== null && $result->readingFailed => 'lecture_impossible',
                $result !== null && $result->retryAfter !== null => 'reporte',
                $result === null || $result->isEmpty() => 'rien',
                $result->links !== [] && $result->candidates !== [] => 'rattache_et_propose',
                $result->links !== [] => 'rattache',
                default => 'propose',
            };
        }

        return $outcomes;
    }

    /**
     * @param string[] $consumerIds
     * @param array<string, AnalysisResult> $results
     */
    private static function summarise(array $consumerIds, array $results): string
    {
        if ($consumerIds === []) {
            return 'aucun module n\'analyse cette boîte.';
        }

        $said = [];
        foreach (self::outcomes($consumerIds, $results) as $consumerId => $outcome) {
            $said[] = $consumerId . ' : ' . match ($outcome) {
                'rattache' => 'rattaché',
                'propose' => 'proposition',
                'rattache_et_propose' => 'rattaché et proposition',
                // « rien » would say the module looked and found nothing,
                // which is the one thing this outcome does NOT mean.
                'lecture_impossible' => 'lecture impossible',
                default => 'rien',
            };
        }

        return implode(' · ', $said);
    }

    /**
     * An exception's own words, bounded, and with anything that looks like
     * an address taken out — a driver echoing a failing statement can quote
     * a sender back at us, and the journal is not where that belongs.
     */
    public static function redact(string $reason): string
    {
        $clean = (string) preg_replace(
            '/[^\s<>"\']+@[^\s<>"\']+/',
            '[adresse]',
            trim($reason)
        );

        return mb_strlen($clean) > self::MAX_REASON_CHARS
            ? mb_substr($clean, 0, self::MAX_REASON_CHARS) . '…'
            : $clean;
    }
}

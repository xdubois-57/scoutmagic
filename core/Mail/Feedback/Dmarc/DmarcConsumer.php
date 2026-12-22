<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Mail\Feedback\Dmarc;

use Core\Journal\JournalService;
use Core\Mail\MailIdentity;
use Core\Service\DateInput;
use Modules\InboundMail\Api\AnalysisResult;
use Modules\InboundMail\Api\CandidateMessage;
use Modules\InboundMail\Api\InboundMessage;
use Modules\InboundMail\Api\MessageConsumerInterface;
use Modules\InboundMail\Api\MessageLink;
use Modules\InboundMail\Api\PayloadConsumerInterface;

/**
 * Reads the DMARC aggregate reports that arrive in a watched mailbox
 * (roadmap IT-06).
 *
 * **The core implementing a module's contract, and only its `Api\`** — the
 * same allowed arrow as {@see \Core\Mail\Feedback\Bounce\BounceConsumer}
 * and {@see \Core\Mail\Feedback\ReturnPathConsumer} (§7.5,
 * `Tests\Architecture\ModuleBoundariesTest`). The composition root builds
 * it only inside the branch that runs when `inbound_mail` is enabled, so
 * with the module off nothing here is loaded and the DMARC sub-page is
 * simply absent. That is the whole of D2.
 *
 * **The report arrives as a compressed attachment, which is why this is
 * the one consumer that reads bytes.** `Api\CandidateAttachment` carries
 * metadata only, and `Service\AttachmentPolicy` refuses archives outright
 * on the sound grounds that a zip is a container nobody inspected — so a
 * consumer built on either would see every report as `MIME_REJECTED` and
 * read none. {@see \Modules\InboundMail\Api\PayloadConsumerInterface} is
 * the narrow, declared, bounded door that answers that, and this class
 * declares the smallest ceiling that fits a real report.
 *
 * **It claims nothing**, exactly like the bounce consumer: counters are
 * recorded against the unit's own domain and the message is answered
 * `nothing()`, so the ordinary unassociated-mail retention removes it on
 * schedule and nobody's triage list grows a row for a machine writing to
 * a machine.
 */
final class DmarcConsumer implements MessageConsumerInterface, PayloadConsumerInterface
{
    public const CONSUMER_ID = 'core_mail_dmarc';

    /**
     * The types a reporter actually sends.
     *
     * Google gzips, several others zip, and a few post the XML bare. The
     * sniffed type decides — never the `Content-Type` the sender wrote,
     * which costs nothing to lie about.
     */
    public const MIME_TYPES = [
        'application/gzip',
        'application/x-gzip',
        'application/zip',
        'application/xml',
        'text/xml',
    ];

    /**
     * **Two megabytes compressed, which is enormous for what this is.** A
     * daily report for a unit that sends a few thousand messages is a
     * handful of kilobytes; the largest a big provider posts for a busy
     * domain is well under a megabyte. Anything past this is not a report
     * that got big, it is something else wearing a report's name — and
     * whatever it expands to is bounded again by {@see BoundedArchive}.
     */
    public const MAX_PAYLOAD_BYTES = 2 * 1024 * 1024;

    /**
     * How many source lines a day may add, per sending domain the receiving
     * server vouched for, and for all the unverified senders together
     * (issue #1920). A unit receives a few dozen.
     *
     * Per domain and not « verified » as a whole: a verified sender is only
     * somebody who writes from where they say, so any ordinary mailbox is
     * one, and a common share would be theirs to use up.
     */
    public const DAILY_LINES_PER_SENDER = 1000;

    /**
     * And for everybody, so that the table stays bounded whatever the number
     * of domains somebody owns: far above what real reporters send.
     */
    public const DAILY_LINES_TOTAL = 10000;

    /**
     * @param MailIdentity $identity which domain this site sends from. A
     *        report is written by whoever posts it, about whatever domain
     *        they name: only the ones about this site's own are kept.
     */
    public function __construct(
        private DmarcReportParser $parser,
        private DmarcReportRepository $reports,
        private BoundedArchive $archive,
        private MailIdentity $identity,
        private ?JournalService $journal = null
    ) {
    }

    public function consumerId(): string
    {
        return self::CONSUMER_ID;
    }

    public function displayName(): string
    {
        return 'Courrier sortant — rapports DMARC';
    }

    public function payloadMimeTypes(): array
    {
        return self::MIME_TYPES;
    }

    public function maxPayloadBytes(): int
    {
        return self::MAX_PAYLOAD_BYTES;
    }

    public function analyzePayloads(CandidateMessage $message, array $payloads): AnalysisResult
    {
        $now = new \DateTimeImmutable();

        foreach ($payloads as $payload) {
            foreach ($this->archive->membersOf($payload->bytes, $payload->mimeType) as $member) {
                // The clock is passed rather than taken again inside:
                // the parser refuses a period ending in the future, and
                // every member of one archive is judged against one
                // instant rather than against a clock that moved.
                $report = $this->parser->parse($member, $now);
                if ($report === null) {
                    continue;
                }

                $this->keep($report, self::provenDomainOf($message), $now);
            }
        }

        // Claims nothing: see the class docblock.
        return AnalysisResult::nothing();
    }

    /**
     * Records one report, or refuses it and says so once a day.
     *
     * The domain first: a report about somebody else's is not this site's
     * business, and recording it let any stranger fill « qui envoie en mon
     * nom » (issue #1920). Then the day's share, counted whole: a report cut
     * to what is left of it would show figures nobody sent.
     */
    private function keep(DmarcReport $report, string $senderDomain, \DateTimeImmutable $now): void
    {
        if (!$this->identity->isReportedDomain($report->domain)) {
            $this->journalRefusal(
                'mail_dmarc_report_foreign',
                'Rapport DMARC ignoré : il ne concerne pas le domaine d’envoi du site',
                ['domain' => self::printableDomain($report->domain)],
                $now
            );

            return;
        }

        // Before the ceiling: a folder read again must not look like a flood.
        if ($this->reports->alreadyHave($report)) {
            return;
        }

        $since = $now->modify('-1 day');
        $lines = count($report->records);
        if (
            $this->reports->linesReceivedSince($since, $senderDomain) + $lines > self::DAILY_LINES_PER_SENDER
            || $this->reports->linesReceivedSince($since) + $lines > self::DAILY_LINES_TOTAL
        ) {
            $this->journalRefusal(
                'mail_dmarc_report_over_quota',
                'Rapport DMARC ignoré : trop de lignes reçues en vingt-quatre heures',
                ['lines' => $lines, 'sender_verified' => $senderDomain !== ''],
                $now
            );

            return;
        }

        if ($this->reports->record($report, $now, $senderDomain)) {
            $this->journalReport($report, $senderDomain !== '');
        }
    }

    /**
     * One line a day per reason: refusing costs a stranger nothing, so a
     * line each time would only move the flood into the journal.
     *
     * @param array<string, mixed> $context
     */
    private function journalRefusal(string $type, string $description, array $context, \DateTimeImmutable $now): void
    {
        $latest = $this->journal?->latest('core', $type);
        $loggedAt = $latest === null ? null : DateInput::fromStorage($latest['logged_at'] ?? null);
        if ($loggedAt !== null && $loggedAt > $now->modify('-1 day')) {
            return;
        }

        $this->journal?->log('core', $type, 'warning', $description, $context);
    }

    /**
     * The domain the report really came from, or '' when the receiving
     * server vouched for none.
     *
     * Its last two labels: whoever owns `exemple.net` can write from as many
     * subdomains as they like, and each would otherwise be a new sender.
     * Reporters under one shared suffix (`co.uk`) then share a ceiling,
     * which is the harmless way to be wrong without a Public Suffix List.
     */
    private static function provenDomainOf(CandidateMessage $message): string
    {
        if (!$message->senderVerified) {
            return '';
        }

        return implode('.', array_slice(explode('.', MailIdentity::domainOf($message->fromEmail)), -2));
    }

    /** The domain a stranger typed, only when it is one. */
    private static function printableDomain(string $domain): string
    {
        return filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false ? 'illisible' : $domain;
    }

    /**
     * **No address, no recipient, and no source IP.** An aggregate report
     * names no person by construction (D12), and the journal is read on a
     * screen and carried in a support archive — so what goes in is the
     * shape of what arrived, never its contents. The reporter's name is
     * a company's, which is not personal data and is what makes the line
     * worth reading at all.
     */
    private function journalReport(DmarcReport $report, bool $senderVerified): void
    {
        $this->journal?->log(
            'core',
            'mail_dmarc_report_recorded',
            'info',
            'Rapport DMARC enregistré',
            [
                'organisation' => $report->organisation,
                'domain' => $report->domain,
                'sources' => count($report->records),
                'messages' => $report->totalMessages(),
                'authenticated' => $report->authenticatedMessages(),
                'sender_verified' => $senderVerified,
            ]
        );
    }

    /**
     * Nothing here: a DMARC report says nothing in its body, and the
     * attachment is read by the payload pass above.
     */
    public function analyze(CandidateMessage $message): AnalysisResult
    {
        return AnalysisResult::nothing();
    }

    /**
     * Nothing either. The report was read on arrival and written down;
     * re-reading a stored message would find no attachment to read, since
     * the archive was never stored — which is the point.
     */
    public function analyzeStored(InboundMessage $message): AnalysisResult
    {
        return AnalysisResult::nothing();
    }

    public function onLinked(InboundMessage $message, MessageLink $link): void
    {
    }

    public function onUnlinked(InboundMessage $message, MessageLink $link): void
    {
    }

    /**
     * This consumer owns no business object, so there is nothing of « its
     * own » for anybody to open. A refusal is the only honest answer.
     */
    public function canRead(string $businessReference, array $linkedMemberIds, string $role): bool
    {
        return false;
    }

    public function describeReference(string $businessReference): ?string
    {
        return null;
    }

    public function describeEvidence(): array
    {
        return ['rapport agrégé DMARC (RFC 7489) en pièce jointe compressée'];
    }

    public function triageAudienceLabel(): string
    {
        return 'personne : les compteurs sont enregistrés, puis le message est oublié';
    }

    public function triageAudienceCount(): int
    {
        // Nobody is shown these messages. Inflating the figure would make
        // every other consumer's count read as noise — the rule is on
        // MessageConsumerInterface::triageAudienceCount(), which is where
        // it says why the figure has to be exact or is worse than absent.
        return 0;
    }
}

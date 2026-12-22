<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Camps\Mail;

use Core\Mail\UnitAddresses;
use Core\Security\EncryptionService;
use Core\Security\Role;
use Core\Service\DateInput;
use Modules\Camps\Repository\Camp;
use Modules\Camps\Repository\CampRepository;
use Modules\Camps\Service\CampLabels;
use Modules\Camps\Service\DocumentService;
use Modules\InboundMail\Api\AnalysisResult;
use Modules\InboundMail\Api\CandidateMessage;
use Modules\InboundMail\Api\InboundMailInterface;
use Modules\InboundMail\Api\InboundMessage;
use Modules\InboundMail\Api\LinkOrigin;
use Modules\InboundMail\Api\MessageCandidate;
use Modules\InboundMail\Api\MessageConsumerInterface;
use Modules\InboundMail\Api\MessageLink;
use Modules\InboundMail\Api\ReferenceDirectory;
use Modules\InboundMail\Api\ReferenceSuggestion;

/**
 * Which stay an incoming message belongs to (§7.6).
 *
 * This consumer has TWO modes, and the difference between them is the
 * mailbox the message arrived in:
 *
 * **A shared mailbox** — the unit's ordinary address, also read by other
 * modules. Claiming is NARROW here, and deliberately so: everything this
 * consumer takes is a message another module will never see, and a camp
 * module that claimed on subject keywords would quietly swallow the
 * unit's mail. Two identifications only, both close to certain:
 *   1. a reply in a thread already attached to a stay;
 *   2. a sender matching a known contact's blind index, bounded by a time
 *      window around that stay.
 * Nothing weaker. Never a place name in a subject, never auto-creation.
 *
 * **A dedicated mailbox** — an address whose whole contents are about
 * camps, e.g. camps@unite.be. Everything above still applies, and one
 * reading more is allowed:
 *   3. the PERIOD the message announces, when the module already holds
 *      exactly one stay running over exactly those days
 *      (`Mail\ExistingStayMatcher`).
 * That third rule exists because the first two miss the ordinary case:
 * two messages about one booking — a contract and, weeks later, a note
 * asking about the arrival time — carry different subjects, share no
 * `References` chain, and are as often sent BY the unit as to it. Nothing
 * in a thread id or a sender address connects them; the dates do, and
 * they are stated in both.
 *
 * Beyond that, mail nobody could attribute produces no association at
 * all: the message is stored like every other (§8.58), the chief sees it
 * in the unit's mail, and the module's own users see it too because they
 * read the box reserved to Camps in full (§8.58). The reserved `unsorted`
 * reference this replaced was a business object that was not one — a
 * bucket masquerading as a stay, with its own retention, its own screen
 * and its own purge task, all duplicating what `inbound_mail` now does
 * once for everybody.
 *
 * **Ambiguity produces propositions, never a guess.** Two stays matching
 * one sender inside the window — or two stays over the same days —
 * means two propositions and no attachment:
 * putting a farmer's e-mail on whichever of two stays sorted first is
 * worse than leaving it unattached, because the chief reading the wrong
 * stay has no way to know. Saying « c'est l'un de ces deux, choisissez »
 * is the honest middle the module used to lack.
 */
class CampsMessageConsumer implements
    MessageConsumerInterface,
    ReferenceDirectory,
    \Modules\InboundMail\Api\PropositionListener,
    \Modules\InboundMail\Api\HoldsAttachmentFiles
{
    public const CONSUMER_ID = 'camps';

    /**
     * How many propositions one ambiguous message may produce. A farmer
     * who has hosted the unit ten times would otherwise turn one e-mail
     * into a wall nobody reads, which is a different way of saying
     * nothing.
     */
    public const MAX_PROPOSITIONS = 5;

    /**
     * How far around a stay a sender-matched message is still assumed to
     * be about it. Wide before — booking a field starts a year ahead —
     * and narrower after, so next year's enquiry from the same farmer
     * does not land on last year's camp.
     */
    public const WINDOW_DAYS_BEFORE = 400;
    public const WINDOW_DAYS_AFTER = 90;

    public function __construct(
        private CampRepository $camps,
        private \PDO $pdo,
        private EncryptionService $encryption,
        private ?InboundMailInterface $inboundMail = null,
        private ?DocumentService $documents = null,
        private ?MailFieldCompletionService $fieldCompletion = null,
        /**
         * `camps_auto_create_from_mail`. Null simply means a message
         * nobody could attribute stays unsorted, which is what this module
         * did before the setting had any code behind it.
         */
        private ?StayFromMailService $stayFromMail = null,
        /**
         * Recognising a stay the module ALREADY has
         * (`Mail\ExistingStayMatcher`).
         *
         * Separate from the service above, and not optional in the same
         * sense: it costs no model call, obeys no setting, and writes
         * nothing. Null only because every collaborator here is, and a
         * caller that builds none of them still gets the two
         * identifications this consumer has always had.
         */
        private ?ExistingStayMatcher $existingStay = null,
        /**
         * « Quel séjour ? » for the chief's screen (`Api\ReferenceDirectory`)
         * — the same search the camps mail screen's own picker uses. Null
         * on the scheduled path, where nobody searches.
         */
        private ?\Modules\Camps\Service\StaySearchService $staySearch = null,
        /**
         * The model as a last resort between several stays
         * (`Mail\StayChoiceByModel`). Null, or no model on the cheap
         * tier, leaves the propositions exactly as the rules made them.
         */
        private ?StayChoiceByModel $modelChoice = null,
        /**
         * Who tells the stay's chiefs that a message waits for their
         * decision, or that a stay was just created from one
         * (`Mail\CampsMailNotifier`). Null: nobody is told.
         */
        private ?CampsMailNotifier $notifier = null,
        /**
         * The unit's own addresses (`Core\Mail\UnitAddresses`), never
         * taught to a stay as a contact. Null: none known.
         */
        private ?UnitAddresses $unitAddresses = null
    ) {
    }

    /**
     * A message proposed towards stays of this module: their chiefs are
     * told (`Api\PropositionListener`).
     *
     * @param \Modules\InboundMail\Api\MessageCandidate[] $candidates
     */
    public function onProposed(InboundMessage $message, array $candidates): void
    {
        // A proposition on any other box waits for the Staff d'U, and the
        // camps' screen does not show it (issue #1519): telling the
        // animateurs of a decision they cannot see, let alone make, would
        // only name a correspondent's mail to them.
        if ($this->notifier === null || !$this->isDedicatedMailbox($message->mailboxId)) {
            return;
        }

        $camps = [];
        $labels = [];
        foreach ($candidates as $candidate) {
            $campId = self::campIdFromReference($candidate->businessReference);
            $camp = $campId === null ? null : $this->camps->findById($campId);
            if ($camp === null || isset($labels[$camp->id])) {
                continue;
            }
            $camps[] = $camp;
            $labels[$camp->id] = $this->labelFor($camp);
        }

        $this->notifier->proposed($camps, $labels, !$message->senderUnverified());
    }

    // ── Api\ReferenceDirectory: the stays as a chief names them ────────

    /**
     * @return ReferenceSuggestion[]
     */
    public function searchReferences(string $query, int $limit = 10): array
    {
        if ($this->staySearch === null) {
            return [];
        }

        $suggestions = [];
        foreach ($this->staySearch->search($query, [], $limit) as $row) {
            $suggestions[] = new ReferenceSuggestion(
                self::referenceFor($row['id']),
                $row['label'],
                $row['detail'] !== '' ? $row['detail'] : null
            );
        }

        // An exact reference typed in full is offered as itself, which is
        // what the chief's screen requires before it files anything.
        $campId = self::campIdFromReference(trim($query));
        if ($campId !== null && $this->camps->findById($campId) !== null) {
            array_unshift(
                $suggestions,
                new ReferenceSuggestion(
                    self::referenceFor($campId),
                    $this->describeReference(self::referenceFor($campId)) ?? self::referenceFor($campId)
                )
            );
        }

        return array_slice($suggestions, 0, max(1, $limit));
    }

    public function referenceUrl(string $businessReference): ?string
    {
        $campId = self::campIdFromReference($businessReference);

        return $campId !== null && $this->camps->findById($campId) !== null
            ? '/chefs/camps/sejours/' . $campId
            : null;
    }

    public function consumerId(): string
    {
        return self::CONSUMER_ID;
    }

    public function displayName(): string
    {
        return 'Camps';
    }

    public static function referenceFor(int $campId): string
    {
        return 'camp-' . $campId;
    }

    public static function campIdFromReference(string $reference): ?int
    {
        if (!str_starts_with($reference, 'camp-')) {
            return null;
        }
        $id = (int) substr($reference, 5);

        return $id > 0 ? $id : null;
    }

    public function analyze(CandidateMessage $message): AnalysisResult
    {
        // 1. A reply in a thread already attached to a stay. The ids were
        //    minted by a client answering a specific message, so this is
        //    as close to certain as it gets — and it works identically in
        //    both modes.
        $threadIds = array_values(array_filter(array_merge(
            $message->inReplyTo !== null ? [$message->inReplyTo] : [],
            $message->references
        )));
        if ($threadIds !== [] && $this->inboundMail !== null) {
            $reference = $this->inboundMail->findReferenceByThread(
                self::CONSUMER_ID,
                $message->mailboxId,
                $threadIds
            );
            if ($reference !== null) {
                return AnalysisResult::linkedTo(self::CONSUMER_ID, $reference, LinkOrigin::THREAD);
            }
        }

        // 2. A known contact writing, bounded by a window around the stay
        //    they are a contact of. One match is an association; several
        //    are propositions, and none is chosen.
        $bySender = $this->fromSender($message);
        if ($bySender->links !== [] || $bySender->candidates !== []) {
            return $bySender;
        }

        // 3. The period the message announces, on a dedicated box only.
        //
        //    Third and last because it is the weakest of the three, and
        //    last is also the only place it is safe: on the unit's shared
        //    address a parent writing « on part du 18 au 20 » about a
        //    week-end de section would land on the camp booked those days.
        //    A box whose whole contents are about camps is the one place
        //    that reading is worth acting on — the same asymmetry this
        //    class already applies to auto-creation.
        return $this->fromPeriod($message);
    }

    /**
     * The stay whose days this message states, when there is exactly one.
     *
     * Reads the subject and the body and nothing else: this runs on
     * arrival, inside the synchronisation loop, where an attachment's
     * bytes may not be touched (§8.58). The deferred pass reads the
     * contract too — see `analyzeStored()` — and that is the difference
     * between the two, not a difference of rule.
     */
    private function fromPeriod(CandidateMessage $message): AnalysisResult
    {
        if ($this->existingStay === null || $message->mailboxDedicatedTo !== self::CONSUMER_ID) {
            return AnalysisResult::nothing();
        }

        $text = trim($message->subject . "\n" . $message->bodyText);

        return $this->resultForPeriod(
            $this->existingStay->matching($text, $message->sentAt),
            $text,
            !$message->senderUnverified()
        );
    }

    /**
     * One stay is an association, several are propositions, none is
     * nothing — the shape `fromSender()` already answers in, so a chief
     * reading either explanation reads the same kind of sentence.
     *
     * **For a sender nobody vouched for, even one stay is only proposed**
     * (issue #1912): dates cost nothing to write, and an association filed
     * the attachments on the stay and filled its empty price without anyone
     * being asked. An animateur confirming it files them.
     *
     * @param Camp[] $camps
     */
    private function resultForPeriod(array $camps, string $text, bool $mayFile): AnalysisResult
    {
        if (count($camps) === 1 && !$mayFile) {
            return new AnalysisResult([], [new MessageCandidate(
                businessReference: self::referenceFor($camps[0]->id),
                label: $this->labelFor($camps[0]),
                evidenceType: 'period',
                explanation: 'Le message annonce exactement les dates de ce séjour, mais son expéditeur '
                    . 'n\'est pas vérifié : rien n\'est classé tant qu\'un animateur ne l\'a pas confirmé.'
            )]);
        }

        if (count($camps) === 1) {
            return AnalysisResult::linkedTo(
                self::CONSUMER_ID,
                self::referenceFor($camps[0]->id),
                LinkOrigin::PERIOD
            );
        }

        if (count($camps) < 2) {
            return AnalysisResult::nothing();
        }

        $shortlist = array_slice($camps, 0, self::MAX_PROPOSITIONS);
        $picked = $this->modelPick($text, $shortlist);
        $candidates = [];
        foreach (self::pickFirst($shortlist, $picked) as $camp) {
            $isPick = $camp->id === $picked;
            $candidates[] = new MessageCandidate(
                businessReference: self::referenceFor($camp->id),
                label: $this->labelFor($camp),
                evidenceType: $isPick ? 'ai' : 'period',
                explanation: ($isPick ? 'Le modèle suggère ce séjour d\'après le contenu du message. ' : '')
                    . 'Le message annonce exactement les dates de ce séjour. '
                    . count($camps) . ' séjours couvrent cette période : '
                    . 'ScoutMagic n\'en choisit aucun.'
            );
        }

        return new AnalysisResult([], $candidates);
    }

    /**
     * What a chief's decision teaches the module, and what it does with it
     * at once.
     *
     * The sender becomes a contact of the stay — the farmer's spouse, the
     * commune's clerk — so the next message from that address is
     * recognised on its own. And the unattributed mail is offered to this
     * module again straight away: the rest of the thread just became
     * attributable. An earlier message from that address did not — a
     * contact counts only for the mail sent after it (issue #1519).
     * Bounded, and only ever inside a request — a manual association
     * never happens during a synchronisation. The rules only: the deferred
     * pass keeps its marker and its attempts, because that marker is the
     * message's and not this module's — resetting it would hand every
     * other consumer's model call on a shared box a fresh start, an
     * answer it already declined included (#720, step 6).
     */
    private function learnFrom(InboundMessage $message, MessageLink $link): void
    {
        $campId = self::campIdFromReference($link->businessReference);
        // Never a contact from a sender nobody vouched for (issue #1121):
        // a contact files every later message from that address
        // unattended, so a forged `From:` would be taught to the stay by
        // the very decision it fooled.
        $email = $message->senderUnverified() ? '' : trim(mb_strtolower($message->fromEmail));
        // Nor one of the unit's own addresses (issue #1519): the
        // treasurer writing from the unit's domain is a colleague, and as
        // a contact would file the unit's mail on the stay.
        if ($this->unitAddresses?->contains($email) === true) {
            $email = '';
        }
        if ($campId !== null && $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
            $contacts = new \Modules\Camps\Repository\ContactRepository($this->pdo, $this->encryption);
            $known = false;
            foreach ($contacts->findByCamp($campId) as $contact) {
                if (mb_strtolower(trim((string) $contact->email)) === $email) {
                    $known = true;
                    break;
                }
            }
            if (!$known) {
                $contacts->create($campId, $message->fromName, 'Correspondant', $email, null, null);
            }
        }

        try {
            $this->inboundMail?->reanalyzeUnlinked(self::CONSUMER_ID, self::REANALYSIS_AFTER_DECISION, false);
        } catch (\Throwable) {
            // The association a person just made is already written; a
            // re-run that fails must not undo their click.
        }
    }

    /** How many unattributed messages one manual decision re-examines. */
    public const REANALYSIS_AFTER_DECISION = 50;

    /**
     * @return int[] the stays this sender could plausibly be writing about
     */
    private function campIdsForSender(CandidateMessage $message): array
    {
        // Never a sender nobody vouched for (issue #1519, after #1121): a
        // forged `From:` naming the stay's farmer — or the federation, once
        // somebody made it a contact — would otherwise pick the stay its
        // message lands on, and every animateur would read it there.
        if ($message->fromEmail === '' || $message->senderUnverified()) {
            return [];
        }

        $index = $this->encryption->blindIndex(
            EncryptionService::normalizeEmailForIndex($message->fromEmail),
            'camp_contacts.email'
        );

        // Only a contact the stay already had when the message was sent
        // (issue #1519): adding — or retyping — an address must not reach
        // back into the mail collected before, « Relancer l'analyse »
        // included. `updated_at` and not `created_at`: an address typed
        // into a contact that had only a phone number is as new as a new
        // contact. Both columns are written by PHP in the site's zone.
        $sentAt = $message->sentAt->setTimezone(new \DateTimeZone(date_default_timezone_get()));
        $stmt = $this->pdo->prepare(
            'SELECT DISTINCT camp_id FROM camp_contacts WHERE email_blind_index = ? AND updated_at <= ?'
        );
        $stmt->execute([$index, $sentAt->format('Y-m-d H:i:s')]);

        $inWindow = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $camp = $this->camps->findById((int) $row['camp_id']);
            // A cancelled stay is out of every rule. Left in, a stay
            // cancelled and re-booked with the same farmer turned every
            // one of their messages into two propositions for sixteen
            // months, and a cancelled stay could even win a message
            // outright.
            if ($camp !== null && !$camp->isCancelled() && $this->isInWindow($camp, $message->sentAt)) {
                $inWindow[] = (int) $row['camp_id'];
            }
        }

        return $inWindow;
    }

    private function fromSender(CandidateMessage $message): AnalysisResult
    {
        $inWindow = $this->campIdsForSender($message);

        // Two signals crossed before anybody is asked: a farmer who hosts
        // the unit every year always has two stays in the window, and
        // the period the message states is what tells them apart. One
        // stay in both lists is an association, on the sender — the
        // period only narrowed a list the sender had already drawn.
        if (count($inWindow) > 1 && $this->existingStay !== null) {
            $byPeriod = array_map(
                static fn(Camp $camp): int => $camp->id,
                $this->existingStay->matching($message->subject . "\n" . $message->bodyText, $message->sentAt)
            );
            $both = array_values(array_intersect($inWindow, $byPeriod));
            if (count($both) === 1) {
                $inWindow = $both;
            }
        }

        // An association only on the camps' own box, which every animateur
        // reads whole anyway. Anywhere else — the unit's general box — the
        // contact's address is a proposition the Staff d'U confirms
        // (issue #1519): an animateur may type any address into a contact,
        // and that alone must not open a correspondent's mail to all of
        // them.
        $ownBox = $message->mailboxIsDedicatedTo(self::CONSUMER_ID);
        if (count($inWindow) === 1 && $ownBox) {
            return AnalysisResult::linkedTo(
                self::CONSUMER_ID,
                self::referenceFor($inWindow[0]),
                LinkOrigin::SENDER
            );
        }

        if ($inWindow === []) {
            // Including on a dedicated mailbox. The message is stored
            // anyway, the chief sees it in the unit's mail, and this
            // module's own users see it because a dedicated box grants
            // them the whole box — none of which needs a fake business
            // object to hang it on.
            return AnalysisResult::nothing();
        }

        $camps = [];
        foreach (array_slice($inWindow, 0, self::MAX_PROPOSITIONS) as $campId) {
            $camp = $this->camps->findById($campId);
            if ($camp !== null) {
                $camps[] = $camp;
            }
        }

        $picked = $this->modelPick($message->subject . "\n" . $message->bodyText, $camps);
        $candidates = [];
        foreach (self::pickFirst($camps, $picked) as $camp) {
            $isPick = $camp->id === $picked;
            $candidates[] = new MessageCandidate(
                businessReference: self::referenceFor($camp->id),
                label: $this->labelFor($camp),
                evidenceType: $isPick ? 'ai' : 'sender_window',
                explanation: ($isPick ? 'Le modèle suggère ce séjour d\'après le contenu du message. ' : '')
                    . 'L\'expéditeur est un contact de ce séjour, et le message est arrivé '
                    . 'dans sa période. '
                    . (count($inWindow) === 1
                        ? 'Il est arrivé sur la boîte de l\'unité : le staff d\'unité confirme le classement.'
                        : count($inWindow) . ' séjours de ce contact correspondent : '
                            . 'ScoutMagic n\'en choisit aucun.')
            );
        }

        return new AnalysisResult([], $candidates);
    }

    /**
     * The model's pick among several stays, or null — it orders a list of
     * propositions and never associates (§8.67).
     *
     * @param Camp[] $camps
     */
    private function modelPick(string $text, array $camps): ?int
    {
        if ($this->modelChoice === null || count($camps) < 2) {
            return null;
        }

        $options = [];
        foreach ($camps as $camp) {
            $options[self::referenceFor($camp->id)] = $this->labelFor($camp);
        }

        $choice = $this->modelChoice->choose($text, $options);

        return $choice === null ? null : self::campIdFromReference($choice);
    }

    /**
     * @param Camp[] $camps
     * @return Camp[]
     */
    private static function pickFirst(array $camps, ?int $picked): array
    {
        if ($picked === null) {
            return $camps;
        }

        usort(
            $camps,
            static fn(Camp $a, Camp $b): int => ($a->id === $picked ? 0 : 1) <=> ($b->id === $picked ? 0 : 1)
        );

        return $camps;
    }

    /**
     * A stay as a chief recognises it. The reference (`camp-51`) is an
     * identifier, not something anybody reads at a glance.
     *
     * Through `Service\CampLabels`, which is what every other camps screen
     * uses: a second way of writing a stay's dates would drift from the
     * first within a season, and this string is read next to those screens.
     */
    private function labelFor(Camp $camp): string
    {
        $dates = CampLabels::dateRange($camp->startDate, $camp->endDate, $camp->yearOnly);
        $type = CampLabels::stayType($camp->stayType);

        return $dates === '' ? $type : $type . ' — ' . $dates;
    }

    /**
     * The deferred pass: recognise a stay this module already has, and
     * failing that, create one.
     *
     * It belongs here rather than on arrival for two reasons. It needs a
     * **stored** message — the attachments' bytes and, for creation, the
     * AI connector, neither of which `CandidateMessage` can carry — and it
     * is bounded and hourly, so a first synchronisation of a five-year-old
     * box does not try to invent four hundred stays inside one page view.
     *
     * **Recognising comes first, and obeys none of creation's settings.**
     * That ordering is the whole point: attaching a message to a stay the
     * unit already booked writes nothing new down, so gating it on
     * `camps_auto_create_from_mail` — a setting about INVENTING stays —
     * was a unit with automatic creation off getting no association
     * either, and a unit with it on getting one only as a side effect of
     * `StayFromMailService::createFrom()` failing to find a place to
     * duplicate. Reading the contract's own dates and putting the message
     * on the booking they name needs neither a setting nor a model.
     *
     * The guards that remain are still load-bearing:
     *
     * - **a dedicated mailbox only**, for both readings. On the unit's
     *   shared address a supplier's quotation would become a camp, and a
     *   parent's « on part du 18 au 20 » would land on one.
     * - **`camps_auto_create_from_mail`** for creation and creation
     *   alone, through `StayFromMailService::isAutomatic()`.
     * - **nothing already attached.** A message that a chief has since
     *   oriented by hand must not sprout a second stay because an hourly
     *   task got to it afterwards.
     */
    public function analyzeStored(InboundMessage $message): AnalysisResult
    {
        // A message something else already claimed is not a message anybody
        // is wondering about, and it leaves nothing behind: the journal
        // entries below are for the mail that produced NOTHING, which is
        // the only case a chief comes looking for.
        if ($message->links !== []) {
            return AnalysisResult::nothing();
        }

        if (!$this->isDedicatedMailbox($message->mailboxId)) {
            $this->stayFromMail?->journalSkip($message->id, StayFromMailService::SKIP_MAILBOX_NOT_DEDICATED);

            return AnalysisResult::nothing();
        }

        $matched = $this->fromStoredPeriod($message);
        if ($matched->links !== [] || $matched->candidates !== []) {
            return $matched;
        }

        if ($this->stayFromMail === null) {
            return AnalysisResult::nothing();
        }

        // Only creation is left, and the setting that governs it says so
        // by name — « ma boîte camps ne crée rien » used to have five
        // possible causes and no way to tell them apart. See
        // Mail\StayFromMailService::journalSkip().
        if (!$this->stayFromMail->isAutomatic()) {
            $this->stayFromMail->journalSkip($message->id, StayFromMailService::SKIP_NOT_AUTOMATIC);

            return AnalysisResult::nothing();
        }

        // Only a sender the receiving server vouched for (issue #1519).
        // Anybody else who learns the box's address would fill the list of
        // places, have the model read their text and notify the animateurs
        // — writing a known contact's address in `From:` included, which
        // costs nothing. Their message waits in the triage instead, where
        // « Créer un camp depuis ce message » is a person's decision.
        if ($message->senderUnverified()) {
            $this->stayFromMail->journalSkip($message->id, StayFromMailService::SKIP_SENDER_UNVERIFIED);

            return AnalysisResult::nothing();
        }

        $campId = $this->stayFromMail->createFrom($message);
        // The daily ceiling is no answer about the message (issue #1519):
        // the deferred pass comes back once it frees a place.
        $ceilingLifts = $campId === null ? $this->stayFromMail->dailyCeilingLiftsFor($message) : null;
        if ($ceilingLifts !== null) {
            return AnalysisResult::retryAfter($ceilingLifts);
        }
        if ($campId === null) {
            // The installation's daily AI budget refused a reading (#1835):
            // not « aucun séjour », and not a failed reading that would use
            // up one of the message's attempts — « redemande-moi quand le
            // budget est revenu ».
            $budgetBack = $this->stayFromMail->deferredUntilFor($message);
            if ($budgetBack !== null) {
                return AnalysisResult::retryAfter($budgetBack);
            }
            // « Rien » and « je n'ai pas pu lire » are different answers,
            // and until #172 they were the same one. A booking contract
            // that arrives as a scan is read by an OCR service, that
            // service can have a bad minute, and the deferred pass reads
            // each message once for ever — so one failed transcription
            // marked a perfectly legible contract « aucune période de
            // séjour lisible » and nothing ever looked at it again. The
            // pass decides what to do with this; all this says is that the
            // question was never actually put.
            return $this->stayFromMail->readingFailedFor($message)
                ? AnalysisResult::readingFailed()
                : AnalysisResult::nothing();
        }

        // The chiefs learn of a stay they did not create from the site,
        // not from finding it on the list a week later.
        $created = $this->camps->findById($campId);
        if ($created !== null) {
            $this->notifier?->stayCreated($created, $this->labelFor($created));
        }

        // PERIOD, not SENDER: the stay exists because of the dates read in
        // the message's content, and the origin a chief reads next to it
        // has to be the reason it is actually there.
        return AnalysisResult::linkedTo(self::CONSUMER_ID, self::referenceFor($campId), LinkOrigin::PERIOD);
    }

    /**
     * The period reading again, with the contract in it.
     *
     * The difference from `fromPeriod()` is the text, not the rule: here
     * the attachments have been read (`Core\Mail\AttachmentTextReader`), which
     * is what makes it work on the ordinary booking — a PDF stating
     * « Arrivée : 18-09-26 / Départ : 20-09-26 » under a covering note
     * that states nothing at all.
     *
     * A model call happens in exactly one case: two stays over the same
     * days, where the venue is the only thing that can separate them.
     * That price is worth paying to avoid a wrong attachment and is not
     * worth paying for anything else here.
     */
    private function fromStoredPeriod(InboundMessage $message): AnalysisResult
    {
        if ($this->existingStay === null) {
            return AnalysisResult::nothing();
        }

        // The subject and the body first, and on their own. They answer
        // the ordinary case — « Camp complet du 18 au 20 septembre 2026 »
        // in the subject line — for the price of a regular expression, and
        // an answer found here costs no file read, no OCR call and nothing
        // leaving the installation.
        $service = $this->stayFromMail;
        $text = trim($message->subject . "\n" . $message->bodyText);
        $camps = $this->existingStay->matching($text, $message->sentAt);

        // Only when they said nothing is the contract worth opening: a
        // booking often arrives as a PDF under a covering note that states
        // no date at all, and that PDF is the one place the period is
        // written down.
        if ($camps === [] && $service !== null) {
            $text = $service->fullTextOf($message);
            $camps = $this->existingStay->matching($text, $message->sentAt);
        }

        if (count($camps) > 1 && $service !== null) {
            $camps = ExistingStayMatcher::narrowedToPlace(
                $camps,
                $service->matchPlaceIdFor($message, $service->readValues($message)['place_name'])
            );
        }

        $result = $this->resultForPeriod($camps, $text, !$message->senderUnverified());
        if ($result->links !== []) {
            $this->existingStay->journalMatch(
                $message->id,
                $text,
                $camps,
                ExistingStayMatcher::OUTCOME_LINKED
            );
        } elseif ($result->candidates !== []) {
            $this->existingStay->journalMatch(
                $message->id,
                $text,
                $camps,
                ExistingStayMatcher::OUTCOME_PROPOSED
            );
        }

        return $result;
    }

    /** A stay's documents share the message's files (issue #1912). */
    public function heldFileIds(array $fileIds): array
    {
        return (new \Modules\Camps\Repository\DocumentRepository($this->pdo))->referencedFileIds($fileIds);
    }

    public function describeReference(string $businessReference): ?string
    {
        // « camp-51 » on a green badge told a Chef d'Unité nothing, and
        // was not even in their language. The stay as every camps screen
        // names it: its place, then its type and dates.
        $campId = self::campIdFromReference($businessReference);
        $camp = $campId === null ? null : $this->camps->findById($campId);
        if ($camp === null) {
            return null;
        }

        // The name is encrypted: read through the repository that owns it.
        $place = (new \Modules\Camps\Repository\PlaceRepository($this->pdo, $this->encryption))
            ->findById($camp->placeId);

        return \Modules\Camps\Service\StaySearchService::labelFor($camp, $place !== null ? $place->name : '');
    }

    /**
     * @return string[]
     */
    public function describeEvidence(): array
    {
        return [
            'réponse dans une conversation déjà rattachée à un séjour',
            'adresse d\'un contact du séjour, expéditeur vérifié, pendant la fenêtre du camp et '
                . 'après l\'ajout du contact : rattachement sur la boîte des camps, '
                . 'proposition au staff d\'unité sur une autre boîte',
            'sur une boîte dédiée uniquement : période annoncée par le message, '
                . 'quand un seul séjour couvre exactement ces dates ; pour un expéditeur non vérifié, '
                . 'seulement proposée',
            'sur une boîte dédiée uniquement : tout le courrier, non classé par défaut',
        ];
    }

    public function triageAudienceLabel(): string
    {
        // Every animateur, whatever their section (issue #1519): the count
        // below is theirs, and « le staff d'unité » named a narrower
        // audience than the one that actually reads this mail.
        return 'les animateurs';
    }

    /**
     * Every chief of the unit sees every stay — this module has no per-camp
     * visibility — so the audience is every animateur.
     *
     * Counted on the scout year actually in effect, never estimated and
     * never frozen: opening a mailbox to this module is opening it to these
     * people, and the warning that says so is the only guard-rail on that
     * choice.
     */
    public function triageAudienceCount(): int
    {
        $stmt = $this->pdo->query(
            'SELECT COUNT(DISTINCT my.member_id)
               FROM member_years my
               JOIN member_functions mf ON mf.member_year_id = my.id
               JOIN functions f ON mf.function_id = f.id
               JOIN scout_years sy ON sy.id = my.scout_year_id
              WHERE sy.is_current = 1 AND my.is_active = 1
                AND f.role IN (\'chief\', \'admin\', \'superadmin\')'
        );

        return $stmt === false ? 0 : (int) $stmt->fetchColumn();
    }

    /**
     * Attaches the message's own attachments to the stay as documents.
     *
     * The bytes are NOT copied — a camp_documents row points at the same
     * `files` id the message uses, so removing the document later leaves
     * the message intact (Service\DocumentService::delete()).
     *
     * Whatever happens here is beside the point of the synchronisation: a
     * throw would already have cost nothing, since the message is stored
     * before this runs.
     */
    public function onLinked(InboundMessage $message, MessageLink $link): void
    {
        if ($link->origin === LinkOrigin::MANUAL) {
            $this->learnFrom($message, $link);
        }

        $campId = self::campIdFromReference($link->businessReference);
        if ($campId === null) {
            // Not one of this module's references. Automatic stay creation
            // used to live here, hanging off the `unsorted` association;
            // it has moved to analyzeStored(), which is where a stored
            // message and a deferred, bounded pass already meet.
            return;
        }

        // The reference names a stay; it does not prove one still exists.
        // A message can be claimed under `camp-{id}` and the stay deleted
        // or merged away before the sync that stores it gets here — and
        // camp_documents.camp_id is a foreign key, so attaching would fail
        // the whole synchronisation pass over a row nobody can even see.
        if ($this->camps->findById($campId) === null) {
            return;
        }

        if ($this->documents === null || $message->attachments === []) {
            // No attachments to file, but the body may still say
            // something about the stay.
            $this->completeFields($campId, $message);

            return;
        }

        foreach ($message->attachments as $attachment) {
            $this->documents->attachExistingFile(
                $campId,
                $attachment->fileId,
                $attachment->filename,
                'inbound-message-' . $message->id,
                null
            );
        }

        $this->completeFields($campId, $message);
    }

    /**
     * Take back what `onLinked()` filed on that stay.
     *
     * A message moved from one stay to another used to leave its documents
     * behind on the first: invisible to whoever manages the second, and
     * unexplainable to whoever manages the first. The bytes are never
     * touched — a document sourced from an email points at the message's
     * own file, which the message still owns.
     *
     * The field completions are deliberately NOT undone: a chief may have
     * accepted one, and silently reverting a value somebody validated is
     * worse than leaving a field filled from a message that has moved on.
     */
    public function onUnlinked(InboundMessage $message, MessageLink $link): void
    {
        $campId = self::campIdFromReference($link->businessReference);
        if ($campId === null || $this->documents === null) {
            return;
        }

        $this->documents->detachSourced($campId, 'inbound-message-' . $message->id, null);
    }

    /**
     * Who may read an attachment of a message attached to a stay.
     *
     * Every stay is readable by every chief of the unit — this module has
     * no per-camp visibility — so the answer is the role and nothing else,
     * exactly as `Service\CampFileOwnershipChecker` already answers for a
     * stay's own documents. Answering anything narrower here would make an
     * emailed contract less reachable than the same file filed by hand.
     *
     * @param array<int, int> $linkedMemberIds
     */
    public function canRead(string $businessReference, array $linkedMemberIds, string $role): bool
    {
        return (Role::tryFrom($role) ?? Role::PUBLIC)->hasAccess(Role::CHIEF);
    }

    /**
     * Reads what the message says about the stay and either fills an
     * empty field or parks a proposal next to a full one
     * (Mail\MailFieldCompletionService).
     */
    private function completeFields(int $campId, InboundMessage $message): void
    {
        if ($this->fieldCompletion === null) {
            return;
        }
        $camp = $this->camps->findById($campId);
        if ($camp === null) {
            return;
        }

        $this->fieldCompletion->apply(
            $camp,
            trim($message->subject . "\n" . $message->bodyText),
            'inbound-message-' . $message->id
        );
    }

    /**
     * The stay a known contact's address points at, or null when there is
     * none — or when there are SEVERAL.
     */
    private function isInWindow(Camp $camp, \DateTimeImmutable $sentAt): bool
    {
        $start = $camp->startDate ?? $camp->endDate;
        $end = $camp->endDate ?? $camp->startDate;
        if ($start === null || $end === null) {
            // A year-only stay has no day to measure from. Its whole year
            // plus the run-up is the honest window.
            if ($camp->yearOnly === null) {
                return false;
            }
            $start = $camp->yearOnly . '-01-01';
            $end = $camp->yearOnly . '-12-31';
        }

        $from = DateInput::fromStorage($start)?->modify('-' . self::WINDOW_DAYS_BEFORE . ' days');
        $to = DateInput::fromStorage($end)?->modify('+' . self::WINDOW_DAYS_AFTER . ' days');
        if ($from === null || $to === null) {
            // Same answer as a stay with no day at all: a window we cannot
            // compute does not get to claim a message.
            return false;
        }

        return $sentAt >= $from && $sentAt <= $to;
    }

    /**
     * Whether that box is the one the operator declared to be the camps
     * box — asked of `inbound_mail`, which owns the answer.
     *
     * **It used to be read from this module's own list of box ids
     * (a retired setting), and that had stopped being true.** The
     * mailbox configuration took the question over — a box is the unit's
     * general mail or reserved to one module (`Api\MailboxPurpose`) — and
     * never wrote to the old list again, so on every installation that
     * reserved its camps box there, this method answered « non » and
     * automatic stay creation was silently off. The setting is gone.
     *
     * No `inbound_mail`, no answer, and therefore no creation: §7.5's
     * degradation, and the safe direction — a stay invented on a box
     * nobody declared is worse than a stay nobody invented.
     */
    private function isDedicatedMailbox(int $mailboxId): bool
    {
        return $this->inboundMail?->isDedicatedTo(self::CONSUMER_ID, $mailboxId) ?? false;
    }
}

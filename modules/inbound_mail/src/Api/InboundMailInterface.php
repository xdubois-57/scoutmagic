<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\InboundMail\Api;

/**
 * What another module may do with the mail this module collected (§7.11).
 *
 * **Every method is scoped to one consumer, and to references that
 * consumer's caller supplies.** There is deliberately no `findAll()`, no
 * `findByMailbox()` and no `search()`: a manager who may open a booking
 * must not thereby gain a window onto the unit's whole mailbox, and the
 * way to make that impossible is to never offer the query. A consumer id
 * is passed on every call for the same reason — `rental` asking for
 * `finance`'s messages gets nothing, rather than getting them because it
 * knew a reference.
 *
 * `findForTriage()` is the one method that returns messages the caller did
 * not name a reference for, and it is still not a general read: what it
 * adds comes from the **mailbox configuration** — a box the superadmin
 * declared this consumer may read in full — and from nowhere else. A
 * consumer cannot widen its own scope through this interface; only the
 * configuration screen can, and it says in as many words what it is doing.
 * The Chef d'Unité's own unscoped view lives inside `inbound_mail`
 * (`Service\GeneralMailboxService`) and is not reachable from here.
 *
 * Consumed the §7.5 way: a nullable dependency the consumer degrades
 * without.
 */
interface InboundMailInterface
{
    /**
     * The messages attached to one business object, oldest first.
     *
     * @return InboundMessage[]
     */
    public function findForReference(string $consumerId, string $businessReference): array;

    /**
     * One message, but only if it really belongs to that reference —
     * an id alone is never enough. A consumer that has an id from
     * somewhere else gets null rather than somebody else's mail.
     */
    public function findOneForReference(string $consumerId, string $businessReference, int $messageId): ?InboundMessage;

    /**
     * The newest association of a message with this object, as an opaque
     * position: what a consumer stores to say « read up to here » (#720).
     *
     * A position rather than a date, so that « what came after » is
     * decided by the order the associations were written in and never by
     * comparing a server clock with an application one. 0 when nothing is
     * filed under the object. Attachment-level associations do not count:
     * they are part of a message already counted.
     */
    public function latestLinkPosition(string $consumerId, string $businessReference): int;

    /**
     * How many messages were filed under each object after the given
     * position (`latestLinkPosition()`), keyed by reference — the « non
     * lus » of a consumer's screens (#720). An object absent from the
     * answer has none.
     *
     * @param array<string, int> $afterByReference reference => position
     * @return array<string, int>
     */
    public function countLinksAfter(string $consumerId, array $afterByReference): array;

    /**
     * Associate a message with one of this consumer's business objects,
     * because a person said so.
     *
     * `LinkOrigin::MANUAL`, always: the origin answers « comment ce
     * rattachement a-t-il été fait », and a human decision presented as a
     * heuristic makes every later reader trust it less than they should.
     *
     * **Idempotent** — two people orienting one message towards the same
     * object produce one association and neither sees an error. It does
     * not remove any other association either: a message can legitimately
     * belong to a stay and to an invoice at once, and « rattacher ici » is
     * not « retirer de là ».
     *
     * The caller passes the references the user may reach (§7.7) — this
     * module cannot know a consumer's authorisation rules — and the target
     * must be one of them. **The message is checked here** (#1519): only
     * one this consumer's triage list shows for those references
     * (`triageRows()` — the box reserved to it, or a message already filed
     * or proposed under one of them) can be filed. Anything else — a
     * message of the unit's general box, of a box reserved to another
     * module, an unknown number — answers false, as an association that
     * already exists does, and writes nothing. Every association made is
     * journalled (`inbound_link_added`, ids only; `security` for a message
     * of a general box), as every one removed by `detach()` is.
     *
     * @param string[] $ownReferences references the requester may manage
     * @return bool whether an association was created (false when it
     *   already existed, or when the message is not this consumer's to file)
     */
    public function attach(
        string $consumerId,
        array $ownReferences,
        string $businessReference,
        int $messageId,
        ?int $userAccountId = null
    ): bool;

    /**
     * The mail this consumer's own users may sort — the business triage
     * list (§8.58, IT-07).
     *
     * **Still scoped**, and that is why it may live on this contract at
     * all: the caller passes the references the requester can actually
     * reach, and this module never invents one. What it adds on top comes
     * from the mailbox configuration alone — the box reserved to this
     * consumer contributes everything it holds, and the general box
     * contributes only what is attached to one of those references.
     *
     * Propositions are included alongside associations **on the box
     * reserved to this consumer only** (rule A, §8.58). There a proposition
     * exists to be confirmed or dismissed by the module's users; on the
     * general box it stays with the Staff d'U in « Courrier reçu », and
     * the module sees the message once somebody has confirmed it.
     *
     * Messages this consumer has SET ASIDE are left out unless
     * `$dismissed` asks for exactly those — a chief's « ce courrier ne
     * concerne pas les camps », which hides a row from this module's list
     * and from nothing else (#174).
     *
     * `$ownReferencesOnly` leaves the boxes this consumer reads in full out
     * of the scope, so the list holds only what is filed or proposed under
     * `$ownReferences` — for a consumer whose users are narrower than the
     * module (a rental manager is one asset's, the module reads the whole
     * rentals box). Narrowed in the query, before `$limit`: filtering a
     * bounded list afterwards would leave a user whatever the whole box's
     * most recent messages happened to include of theirs.
     *
     * @param string[] $ownReferences references the requester may manage
     * @param bool $dismissed false: the list to work through; true: what
     *                        was set aside, so a screen can offer it back
     * @return InboundMessage[] newest first, bounded
     */
    public function findForTriage(
        string $consumerId,
        array $ownReferences,
        int $limit = 50,
        bool $dismissed = false,
        bool $ownReferencesOnly = false
    ): array;

    /**
     * The rows of a triage screen (`TriageScreen`, issue #462): the
     * messages `findForTriage()` returns, each with this consumer's own
     * links and standing propositions and what a row needs to render — a
     * one-line excerpt, whether it was cut, whether there is a body at all,
     * how many attachments.
     *
     * Only THIS consumer's links and propositions — propositions on its
     * reserved box only, as `findCandidatesFor()` answers: another module's
     * business on the same message is not this screen's, and showing it
     * would leak one module's guesses into another's audience. Scoped
     * exactly as `findForTriage()` is, which it reads through.
     *
     * @param string[] $ownReferences references the requester may manage
     * @return list<array{message: InboundMessage, excerpt: string, truncated: bool, has_body: bool,
     *     attachment_count: int, links: MessageLink[], candidates: MessageCandidate[]}>
     */
    public function triageRows(
        string $consumerId,
        array $ownReferences,
        int $limit = 50,
        bool $dismissed = false,
        bool $ownReferencesOnly = false
    ): array;

    /**
     * « Ce courrier ne concerne pas ce module. »
     *
     * A dedicated mailbox collects newsletters, bounces and delivery
     * receipts alongside the mail that matters, and until #174 a chief
     * could only wait ninety days for the retention to take them — the
     * dozen messages needing a decision buried under hundreds that never
     * will.
     *
     * **Per consumer, and it deletes nothing.** A message written off for
     * camps may be the receipt finance is waiting for; the unit's general
     * mail screen shows it either way. What this hides is one row of one
     * module's triage list.
     *
     * **It protects nothing** (A3), exactly as dismissing a proposition
     * does not: the unassociated-mail retention removes a set-aside
     * message on the same day it would have removed it anyway, or
     * « écarter » would quietly mean « conserver ».
     *
     * Scoped like everything else here: a message outside this
     * requester's triage list is refused rather than hidden. Idempotent.
     *
     * Refused too on a message this consumer has already filed under one
     * of its own objects — that one leaves the list by being detached,
     * and a rule only the template knows is a rule a POST does not have
     * to obey.
     *
     * @param string[] $ownReferences references the requester may manage
     * @return bool whether the message was in scope to be set aside
     */
    public function dismissMessage(
        string $consumerId,
        array $ownReferences,
        int $messageId,
        ?int $userAccountId = null
    ): bool;

    /**
     * Put a set-aside message back in the list — the undo half, and the
     * reason a dismissal is a row rather than a deletion.
     *
     * Scoped exactly as {@see self::dismissMessage()} is: an id in a URL
     * is not an authorization (SECURITY.md §3), and « ça ne fait que
     * ré-afficher » is the reasoning that ships an IDOR.
     *
     * @param string[] $ownReferences references the requester may manage
     * @return bool whether something was actually put back
     */
    public function restoreMessage(string $consumerId, array $ownReferences, int $messageId): bool;

    /**
     * How many messages this consumer has set aside, so a screen offers
     * the « écartés » filter only when there is something behind it.
     *
     * @param string[] $ownReferences references the requester may manage
     */
    public function countDismissedMessages(string $consumerId, array $ownReferences): int;

    /**
     * This consumer's still-standing propositions on a set of messages,
     * keyed by message id — what a triage screen renders next to each row
     * without querying inside its own loop.
     *
     * Another module's propositions on the same message are deliberately
     * absent: they are not this screen's business, and showing them would
     * leak one module's guesses into another module's audience. So are
     * this consumer's own propositions on a message of the general box:
     * the Staff d'U settles those in « Courrier reçu » (rule A, §8.58).
     *
     * @param int[] $messageIds
     * @return array<int, MessageCandidate[]>
     */
    public function findCandidatesFor(string $consumerId, array $messageIds): array;

    /**
     * Confirm one of this consumer's own propositions, as a person.
     *
     * The association is recorded with `LinkOrigin::MANUAL` rather than
     * the heuristic that produced the proposition (D20): once somebody has
     * read the message and said yes, presenting their decision as a guess
     * would make every later reader trust it less than they should.
     *
     * Scoped like everything else here — a proposition whose reference is
     * not among `$ownReferences` is refused rather than confirmed, so a
     * screen cannot be talked into filing a message under an object its
     * user may not reach.
     *
     * @param string[] $ownReferences
     */
    public function confirmCandidate(
        string $consumerId,
        array $ownReferences,
        int $messageId,
        int $candidateId,
        ?int $userAccountId = null
    ): bool;

    /**
     * Set one of this consumer's own propositions aside, for good (A3).
     *
     * Dismissing protects nothing: a message the module no longer proposes
     * anything about is a message the retention may remove, or « écarter »
     * would quietly mean « conserver ».
     *
     * @param string[] $ownReferences
     */
    public function dismissCandidate(
        string $consumerId,
        array $ownReferences,
        int $messageId,
        int $candidateId
    ): bool;

    /**
     * Detach a message: it leaves **this** business object, and nothing
     * else happens to it.
     *
     * **It is not destroyed, and it used to be.** Detaching is almost
     * always a correction — the message was filed under the wrong booking —
     * and destroying it made the correction impossible to finish. It now
     * falls back into the unit's general mail, where only a chef d'unité
     * sees it and where the module's own retention removes it if nobody
     * re-orients it. A detached message keeps a floor of thirty days
     * whatever its age, so a mis-click has a window to be noticed.
     *
     * `$preserveFileIds` names the files the consumer has re-classified as
     * something of its own — §7.7. They are **released from the message**:
     * its attachment row stops naming them and says why, so the retention
     * purge cannot take a booking's signed contract away with the email it
     * arrived in. A consumer that names a file here becomes responsible for
     * it, `files.owner_id` included; only it knows what it did with them.
     *
     * `$excludeFromAnalysis` makes it final for THIS object (#720): no
     * automatic path — arrival, deferred pass, re-analysis — files the
     * message under it again, while another object of the same consumer
     * stays open to it. Without it, a detached message is merely unlinked,
     * and the next re-analysis may put it straight back. `$userAccountId`
     * names who decided, for that record only.
     *
     * @param int[] $preserveFileIds
     * @return bool false when the message does not belong to that reference
     */
    public function detach(
        string $consumerId,
        string $businessReference,
        int $messageId,
        array $preserveFileIds = [],
        bool $excludeFromAnalysis = false,
        ?int $userAccountId = null
    ): bool;

    /**
     * Whether a person detached this message from this object for good
     * (`detach()` with `$excludeFromAnalysis`, #720). The applier already
     * refuses such a link whatever a consumer answers; this lets a consumer
     * leave the object out of what it weighs in the first place — a model
     * asked to choose between two bookings must not spend its one answer on
     * the one the message was taken off.
     */
    public function isExcluded(string $consumerId, int $messageId, string $businessReference): bool;

    /**
     * Move a message from one business object to another **within the same
     * consumer**. The caller is responsible for having checked that the
     * user may reach BOTH references (§7.7) — this module cannot know a
     * consumer's authorisation rules, which is exactly why the caller is
     * required to narrow the target list before offering it.
     *
     * The association becomes a `manual` one naming `$userAccountId`: a
     * move is a person deciding, and the target's page must not go on
     * presenting their decision as the heuristic that first placed the
     * message.
     *
     * @return bool false when the message does not belong to $fromReference
     */
    public function move(
        string $consumerId,
        string $fromReference,
        string $toReference,
        int $messageId,
        ?int $userAccountId = null
    ): bool;

    /**
     * Release everything held for a business object — used by a consumer's
     * own retention policy (§7.10) and when the object itself is deleted.
     *
     * Each message leaves that object; the ones nothing else recognises are
     * destroyed with their attachments, and the ones another module also
     * recognises stay where they are.
     *
     * @return int the number of messages released from that object
     */
    public function purgeReference(string $consumerId, string $businessReference): int;

    /**
     * Whether any mailbox is configured and enabled at all. A consumer uses
     * this to decide whether to show a communications tab that would
     * otherwise always be empty.
     */
    public function isCollecting(): bool;

    /**
     * Whether that box is the one the operator declared to be **this
     * consumer's own** — `Api\MailboxPurpose::DEDICATED`.
     *
     * A consumer may legitimately read a signal more strongly on its own
     * address than on the unit's public one: `camps@unite.be` receives
     * nothing but camp mail, so a message there that states its dates may
     * become a stay, where the same message on the unit's shared address
     * may not. The arrival pass already gets this answer on
     * `Api\CandidateMessage::$mailboxDedicatedTo`; this is the same
     * question for the deferred pass, which works from a stored message.
     *
     * It exists because a consumer must not answer it for itself. Camps
     * used to, from a list of ids in its own settings, and the answer went
     * stale the day the configuration screen took the question over: a box
     * declared dedicated there stayed « not dedicated » for the module it
     * was dedicated to, and nothing anywhere said so.
     */
    public function isDedicatedTo(string $consumerId, int $mailboxId): bool;

    /**
     * Every ENABLED mailbox the operator declared to be this consumer's own
     * (issue #462, D8).
     *
     * A list rather than « the » box, and deliberately: the configuration
     * screen lets two boxes be dedicated to one module, and the consumer —
     * not this module — decides what that means for it. A rental's
     * « Courrier » page exists for exactly one; with two, it exists for
     * neither rather than for an arbitrary one, and the configuration screen
     * says why. A disabled box is absent: nothing arrives in it.
     *
     * @return list<DedicatedMailbox>
     */
    public function dedicatedMailboxesFor(string $consumerId): array;

    /**
     * Offer this consumer, again, every stored message that belongs to
     * nothing — « relancer l'analyse ».
     *
     * **Why a re-run finds what the first run could not.** A message is
     * analysed once, on arrival, against what the site knew that day. The
     * knowledge moves: a chief attaches one e-mail of a thread to a stay
     * and the rest of that thread becomes attributable; a place is created
     * and a farmer's address starts matching; a contact is added to a
     * camp. None of that reaches back to the mail already collected, and
     * before this there was no way to make it.
     *
     * **Unlinked only, and that is the whole filter.** A message already
     * attached to something is a message somebody's reading already
     * settled; offering it around again could only produce a second claim
     * on what is not in doubt.
     *
     * **Scoped twice.** Only the boxes this consumer analyses — the
     * general box and its own — are read, and only THIS consumer is asked:
     * a chief pressing a button on their own module's screen must not
     * quietly make another module claim mail, nor reach a box reserved to
     * another module.
     *
     * It also puts the messages back in front of the deferred,
     * content-level pass, whose readings (an attachment's text, a model
     * call) are too slow to run inside a request. So the answer is in two
     * parts: what this call settles immediately, and what the hourly task
     * settles afterwards.
     *
     * `$requeueStoredPass` false keeps that second part out: a consumer
     * re-reading its mail after one of its own decisions wants the rules
     * re-run with what it just learned, not every unlinked message's
     * deferred reading — a model call among them — started again from
     * zero, attempts and a declined answer included (#720, step 6). A
     * person's « Relancer l'analyse » keeps the default.
     *
     * @return array{examined: int, linked: int, proposed: int}
     */
    public function reanalyzeUnlinked(string $consumerId, int $limit = 100, bool $requeueStoredPass = true): array;

    /**
     * The business object a message belongs to, found from the Message-IDs
     * a reply names — §7.6's second level, and the reason a reply carrying
     * no reference still lands on the right file.
     *
     * It lives here rather than in the consumer because the consumer has no
     * way to look inside this module's storage, and it is scoped to the
     * caller's own consumer id for the same reason everything else is.
     *
     * @param string[] $messageIds most specific first
     */
    public function findReferenceByThread(string $consumerId, int $mailboxId, array $messageIds): ?string;

    /**
     * Remember a Message-ID this consumer just SENT about one of its
     * objects, so the reply to it lands on that object (§7.6, level 2).
     *
     * The ordinary first reply — « Re: votre réservation », the reference
     * gone from the subject — answers a message the site wrote, and until
     * this existed the thread rule could only recognise a reply to a
     * reply. Only the id's blind index is kept: never the recipient, never
     * the subject.
     */
    public function recordOutboundMessageId(string $consumerId, string $businessReference, string $messageId): void;

    /**
     * Whether $messageId is one this consumer recorded as sent by the site
     * (`recordOutboundMessageId()`) — the copy a provider files in the
     * box's « Envoyés » when the site sends through it (#720). Certain,
     * since the site minted the id; a consumer that keeps its own log of
     * what it sent reads this to avoid showing one e-mail twice.
     */
    public function wasSentByThisSite(string $consumerId, string $messageId): bool;

    /**
     * The address a consumer puts in the `Reply-To` of what it sends about
     * one of its objects, so that a bare « Répondre » comes back naming
     * that object (`CandidateMessage::$addressedTo`, §8.58). Signed by
     * this site; null when the operator turned the feature off, or no box
     * of this consumer can receive it — send without one then.
     */
    public function replyAddressFor(string $consumerId, string $businessReference): ?string;

    /**
     * How many messages carry a proposition of this consumer that nobody
     * has settled and that its users are shown — on its reserved box only,
     * as `findCandidatesFor()` answers. What a module's attention point
     * counts.
     */
    public function countCandidatesFor(string $consumerId): int;

    /**
     * What a non-superadmin may know about the configured mailboxes: its
     * address, which is a box's only name, and whether it is working
     * (§7.4). Never the host or the port — a manager needs to recognise a
     * box, not to be able to log into it.
     *
     * @return array<int, array{name: string, state: string, is_enabled: bool}> keyed by mailbox id
     */
    public function listMailboxSummaries(): array;

    /**
     * The same summaries, for the boxes ONE consumer is allowed to analyse
     * and no others — what a module's own screen shows when it says where
     * its mail comes from (issue #748).
     *
     * The box's purpose decides, exactly as it decides what the consumer
     * is offered: the general box, and the box reserved to it. A box
     * reserved to another module is absent — a module's page that listed
     * every box on the site would read as « these are mine ».
     *
     * A disabled box stays in the list, flagged by `is_enabled`, as
     * `listMailboxSummaries()` does: the box is still this module's,
     * nothing arrives in it for now, and saying so is the point.
     *
     * @return array<int, array{name: string, state: string, is_enabled: bool}> keyed by mailbox id
     */
    public function listMailboxSummariesFor(string $consumerId): array;

    /**
     * The addresses of the enabled mailboxes this consumer is allowed to
     * analyse — the boxes a diagnostic probe should be sent to
     * (roadmap IT-27).
     *
     * **This is the one method that hands out an account address**, and it
     * is a deliberate exception to `listMailboxSummaries()`'s rule right
     * above. The difference is what the answer is for: a summary is shown
     * to a manager picking a box, where the address adds nothing and gives
     * away something; this is a *destination*, and a probe that cannot be
     * addressed is not a probe. It answers for one consumer, about boxes
     * that consumer already reads, and its own caller is expected to be an
     * authenticated one — publishing it on an open route would be handing
     * out mailbox addresses to anybody.
     *
     * An address is organisational (`design.md` §2.6), never a member's.
     * A disabled box is absent: writing to one nothing synchronises would
     * produce a « jamais reçu » that says nothing about the mail path.
     *
     * @return list<string>
     */
    public function probeAddressesFor(string $consumerId): array;

    /**
     * Which folders each of those boxes is actually read in — the
     * question « what could this consumer possibly observe? ».
     *
     * **It exists because a box watches its inbox and nothing else
     * unless somebody said otherwise**, and for a consumer that measures
     * where mail LANDS that default is not a limitation, it is a wrong
     * answer: a copy the provider files under « Indésirables » is never
     * fetched, so it is never recorded, so it is given up on as « jamais
     * arrivé ». The gravest verdict the seed screen has would then be
     * produced, systematically, by the one outcome the screen exists to
     * detect.
     *
     * The answer is folder NAMES and no more — never a box's address,
     * never its host. Naming what is read is what lets a caller say « two
     * of your boxes cannot see their junk folder »; classifying those
     * names is the caller's business, because only the caller knows what
     * it is looking for.
     *
     * Scoped and filtered exactly like {@see self::probeAddressesFor()},
     * and in the same order, so the two answers line up box for box.
     *
     * @return list<list<string>> one entry per box, its watched folders
     */
    public function watchedFoldersFor(string $consumerId): array;
}

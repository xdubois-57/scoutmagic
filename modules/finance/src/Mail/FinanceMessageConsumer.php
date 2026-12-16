<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Finance\Mail;

use Core\Mail\AttachmentTextReader;
use Core\Security\EncryptionService;
use Core\Security\Role;
use Modules\Finance\Api\ExpenseReceiptInterface;
use Modules\Finance\Repository\Account;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Repository\Attachment;
use Modules\Finance\Repository\AttachmentRepository;
use Modules\Finance\Repository\ReceiptMailSourceRepository;
use Modules\Finance\Service\AccountVisibility;
use Modules\Finance\Service\IbanNormalizer;
use Modules\Finance\Service\ReceiptService;
use Modules\Finance\Service\TreasurerScope;
use Modules\Finance\Service\TreasurerScopeService;
use Modules\InboundMail\Api\AnalysisResult;
use Modules\InboundMail\Api\AttachmentFate;
use Modules\InboundMail\Api\CandidateAttachment;
use Modules\InboundMail\Api\CandidateMessage;
use Modules\InboundMail\Api\InboundAttachment;
use Modules\InboundMail\Api\InboundMailInterface;
use Modules\InboundMail\Api\InboundMessage;
use Modules\InboundMail\Api\LinkOrigin;
use Modules\InboundMail\Api\MessageCandidate;
use Modules\InboundMail\Api\MessageConsumerInterface;
use Modules\InboundMail\Api\MessageLink;
use Modules\InboundMail\Api\ReferenceDirectory;
use Modules\InboundMail\Api\ReferenceSuggestion;
use Modules\InboundMail\Api\ReportsAttachmentFates;

/**
 * An invoice arriving by email, offered as a receipt on the account it
 * names (§8.58's consumer contract, §8.70's receipts).
 *
 * **An attachment of a receipt type is the price of admission**, and
 * nothing here happens without one: a PDF, a photo. However much a message
 * talks about money, there is nothing to file without a document.
 *
 * Given one, three rules run in order, and the order is the design:
 *
 * 1. **Exactly one of the unit's own IBANs in the text** → a proposition
 *    on that account, confirmed by a treasurer before anything is filed.
 *    An IBAN is matched through its blind index, so nothing is decrypted
 *    to answer the question; zero matches and two matches both mean
 *    silence, because an email quoting two of the unit's accounts is
 *    almost always a transfer between them.
 * 2. **The sender animates exactly one staff, and that staff has exactly
 *    one active account** → the receipt is filed there, unattended. An
 *    animateur photographing a receipt and sending it in is the ordinary
 *    case, and asking somebody to confirm what the unit's own membership
 *    data already says would be asking for the sake of asking. The staff
 *    is that of the year the site RECEIVED the mail (#1526), never of the
 *    year its `Date:` header claims.
 * 3. **Nothing places it, on a box dedicated to this module** → the
 *    receipt is kept with no account at all, in a sorting pile its
 *    treasurers work through. On the unit's public address this stops at
 *    silence instead: a photo in a parent's message is not a receipt.
 * 4. **Nothing places it, on the unit's public address, and the document
 *    itself reads like a receipt** → filed in the sorting pile, the
 *    message left unlinked (`analyzeStored()`, #1342). That is the
 *    deferred pass, the only one allowed to read an attachment's bytes.
 *
 * The IBAN wins over the sender deliberately. It is a statement about the
 * MONEY, made in the document's own covering text; the sender is a
 * statement about a person, and a person can be wrong about which account
 * an expense belongs to in a way an IBAN cannot.
 *
 * **Rule 2 files without anybody confirming, and the address behind it is
 * not always authenticated.** A `From:` header is forgeable, and a « De : »
 * line in a forwarded body more so. What a filing wins is a **document**
 * on an account — never an amount, never a euro. **Whether it also wins a
 * movement is decided apart (#1526).** Finance later matches a receipt to
 * a bank movement, and files one of the sorting pile onto that movement's
 * account, on its own — for a receipt from the mail, only when the real
 * `From:` is verified (`senderUnverified() === false`, #1121) AND is a
 * member of the staff in the scout year of the reception date
 * (`SenderTrust`). For any other sender — a stranger, an unverified
 * address, a former animateur, a back-dated message, a forwarded body's
 * « De : » — the match is only proposed, and a treasurer confirms or
 * refuses it on the receipts page; until then nothing the document says
 * is shown as the movement's. That standing is written with the receipt
 * when it is filed (`MailReceiptFiler`), since the matching runs later
 * without the message. A person's own filing (`REASON_MANUAL`) is a
 * person's, and matches as an upload does. Every rule this module runs is
 * published on the configuration screen (`describeEvidence()`), which the
 * superadmin reads before opening a mailbox to it — that publication is
 * the whole point of making each consumer say what it does.
 *
 * **Strictly additive.** Nothing in the finance module changed for this:
 * the consumer reaches finance through `Api\ExpenseReceiptInterface`,
 * which already existed for the federation-invoice flow, and through
 * `Service\AccountVisibility`, which already answers "may this role see
 * this account". A consumer that needed finance to change would have been
 * a consumer built at the wrong layer.
 */
class FinanceMessageConsumer implements
    MessageConsumerInterface,
    ReferenceDirectory,
    ReportsAttachmentFates,
    \Modules\InboundMail\Api\PropositionListener
{
    public const CONSUMER_ID = 'finance';

    /** `account-{id}` — never a bare id, which would collide with another module's. */
    public const REFERENCE_PREFIX = 'account-';

    /**
     * The sorting pile: a receipt this module is sure is its business and
     * cannot place.
     *
     * A business reference rather than "no link at all", because the link
     * is what makes the deposit happen exactly once. `AnalysisResultApplier`
     * calls `onLinked()` only for an association that was actually new, so
     * a folder re-read after a UIDVALIDITY reset recognises the message it
     * already has and does not file the same receipt a second time. Without
     * a reference there would be no association, therefore no callback, and
     * therefore no receipt at all.
     */
    public const REFERENCE_UNKNOWN = self::REFERENCE_PREFIX . 'unknown';

    /**
     * What a receipt can be — **the receipt store's own list, not a copy
     * of it**.
     *
     * It used to be a copy, and the copy had drifted: it accepted
     * `image/heic` and `image/webp`, which `Service\ReceiptService`
     * refuses (it keeps every receipt renderable as a thumbnail, and a
     * browser draws neither). So a HEIC photo — an iPhone's default — was
     * claimed here, refused there, and the refusal was swallowed by the
     * `catch` in onLinked(): the message showed as filed and no receipt
     * existed.
     *
     * Referencing the store means the two cannot disagree again. Still
     * narrower than what `inbound_mail` keeps: a spreadsheet is a
     * document, and an accounting receipt it is not.
     */
    public const RECEIPT_MIME_TYPES = ReceiptService::ALLOWED_MIME_TYPES;

    /** Built on first use: see filer(). */
    private ?MailReceiptFiler $filer = null;

    public function __construct(
        private AccountRepository $accounts,
        private TreasurerScopeService $treasurerScopeService,
        private \PDO $pdo,
        private EncryptionService $encryption,
        private int $scoutYearId,
        /**
         * How a confirmed proposition becomes a receipt. Null — finance's
         * own receipt surface unavailable — degrades to "the proposition
         * is made and confirming it associates the message, but files
         * nothing", which is visible rather than silent.
         */
        private ?ExpenseReceiptInterface $receipts = null,
        /**
         * Resolves the confirming user into the (role, members) pair
         * finance's authorisation needs. Null means no receipt is ever
         * stored: this module refuses to invent an actor, because the
         * account check is built from one.
         *
         * @var (\Closure(int): ?array{role: string, member_ids: int[]})|null
         */
        private ?\Closure $resolveActor = null,
        /**
         * Reads an attachment's bytes back out of encrypted storage.
         * Null — no reader wired — means the association is made and no
         * receipt is filed, which is the same visible degradation as no
         * actor.
         *
         * @var (\Closure(int): ?string)|null
         */
        private ?\Closure $readFile = null,
        /**
         * « Cette adresse anime-t-elle un seul staff ? ». Null leaves the
         * IBAN as the only signal — which is what this consumer was before
         * the resolver existed, and a complete behaviour rather than a
         * broken one.
         */
        private ?SenderStaffAccountResolver $senderStaff = null,
        /**
         * Reads the original sender out of a forwarded body. Null simply
         * means a forwarded message is judged on its real `From:`, which
         * is the trustworthy half of the signal anyway.
         */
        private ?ForwardedSenderExtractor $forwardedSender = null,
        /**
         * Who tells the treasurers that a receipt waits for them
         * (`Mail\FinanceMailNotifier`). Null: nobody is told, and the
         * proposition still waits in « Courrier à trier ».
         */
        private ?FinanceMailNotifier $notifier = null,
        /**
         * Says that a receipt this consumer claimed was NOT filed, and
         * why.
         *
         * The catch below is right to let the association stand — the
         * message belongs on that account whether or not the file could
         * be stored — but for a long time it was also the last silent
         * hole on this path. Every other refusal here says something:
         * an unreadable attachment is journalled by the reader closure
         * both composition roots install, a MIME type outside the store's
         * list is skipped by a rule written down next to it. A throw from
         * the store said nothing at all, so a receipt that never arrived
         * looked exactly like one nobody had sent — which is how #175 was
         * reported and why it could not be diagnosed from the outside.
         *
         * Null keeps the old behaviour, silence included: it is a trace,
         * never a gate, and a consumer built without one still files
         * every receipt it can.
         *
         * @var (\Closure(\Throwable, string, int): void)|null
         */
        private ?\Closure $onFilingFailed = null,
        /**
         * What a stored attachment says, as text — the deferred pass's
         * own reading (`analyzeStored()`, #1342). Null: that pass reads no
         * document, which is what it did before, and a receipt on the
         * unit's general address is found only by its covering e-mail.
         */
        private ?AttachmentTextReader $attachmentText = null,
        /**
         * Whether the box a stored message came from is this module's own.
         * The arrival pass is told on the candidate; the deferred pass
         * asks, as camps does. Null reads as « shared », which grants
         * nothing extra.
         */
        private ?InboundMailInterface $inboundMail = null,
        /**
         * Says what became of each attachment, in the journal (#1406): a
         * receipt filed, one already in Finance, a document that does not
         * read like a receipt. Null keeps the old silence, which is what a
         * test that does not read the journal wants.
         */
        private ?MailReceiptTrace $trace = null,
        /**
         * Whether the unit vouches for who sent a message (#1526): what lets
         * a receipt this consumer files be matched to a movement without a
         * treasurer. Null vouches for nobody — every match is proposed.
         */
        private ?SenderTrust $senderTrust = null,
        /**
         * « Today », for the message read straight off the server: its
         * reception date. Null is the application clock.
         *
         * @var (\Closure(): \DateTimeImmutable)|null
         */
        private ?\Closure $now = null
    ) {
    }

    /**
     * A receipt proposed towards accounts of this module: the treasurers
     * are told (`Api\PropositionListener`).
     *
     * @param \Modules\InboundMail\Api\MessageCandidate[] $candidates
     */
    public function onProposed(InboundMessage $message, array $candidates): void
    {
        if ($this->notifier === null) {
            return;
        }

        $labels = [];
        foreach ($candidates as $candidate) {
            $label = $this->describeReference($candidate->businessReference);
            if ($label !== null && !in_array($label, $labels, true)) {
                $labels[] = $label;
            }
        }

        $this->notifier->proposed($labels, !$message->senderUnverified());
    }

    public function consumerId(): string
    {
        return self::CONSUMER_ID;
    }

    public function displayName(): string
    {
        return 'Finances';
    }

    // ── Api\ReferenceDirectory: the accounts as a treasurer names them ──

    /**
     * @return ReferenceSuggestion[]
     */
    public function searchReferences(string $query, int $limit = 10): array
    {
        $needle = \Core\Service\TextNormalizerService::fold(trim($query));
        if ($needle === '') {
            return [];
        }

        $suggestions = [];
        foreach ($this->accounts->findAllOrdered() as $account) {
            if ($account->status !== Account::STATUS_ACTIVE) {
                continue;
            }

            $isExact = self::referenceFor($account->id) === trim($query);
            if ($isExact || str_contains(\Core\Service\TextNormalizerService::fold($account->name), $needle)) {
                $suggestion = new ReferenceSuggestion(self::referenceFor($account->id), $account->name, 'Compte');
                $isExact ? array_unshift($suggestions, $suggestion) : $suggestions[] = $suggestion;
            }
        }

        // The sorting pile is a place too: « je ne sais pas quel compte »
        // is an answer a chief may give, and it is where the treasury
        // sorts.
        if (trim($query) === self::REFERENCE_UNKNOWN || str_contains('compte inconnu', $needle)) {
            $suggestions[] = new ReferenceSuggestion(
                self::REFERENCE_UNKNOWN,
                'Compte inconnu',
                'La pile que la trésorerie trie'
            );
        }

        return array_slice($suggestions, 0, max(1, $limit));
    }

    /**
     * What became of each receipt-shaped attachment of a message linked to
     * an account (#1406) — the line the message page shows under the link.
     *
     * Read from finance's own memory of where each attachment went
     * (`finance_receipt_mail_sources`), which `inbound_mail` could not read
     * itself. The receipt's account is named, and linked, only to a viewer
     * who may see it (`AccountVisibility`, the rule `canRead()` applies);
     * anyone else is told the state and nothing more.
     *
     * @param array<int, int> $linkedMemberIds
     * @return list<AttachmentFate>
     */
    public function attachmentFates(
        InboundMessage $message,
        MessageLink $link,
        string $role,
        array $linkedMemberIds
    ): array {
        $attachments = MailReceiptFiler::receiptAttachmentsOf($message, $link);
        if ($attachments === []) {
            return [];
        }

        $rows = (new ReceiptMailSourceRepository($this->pdo))->forInboundAttachments(
            array_map(static fn(InboundAttachment $attachment): int => $attachment->id, $attachments)
        );
        $known = new AttachmentRepository($this->pdo, $this->encryption);
        $visibility = new AccountVisibility(
            TreasurerScope::forSession($this->treasurerScopeService, $linkedMemberIds, $this->scoutYearId)
        );

        $fates = [];
        foreach ($attachments as $attachment) {
            $row = $rows[$attachment->id] ?? null;
            $receipt = $row !== null && $row['attachment_id'] !== null
                ? $known->findById($row['attachment_id'])
                : null;

            $fates[] = $this->fateOf(
                $attachment->id,
                $row['reason'] ?? null,
                $receipt,
                $visibility,
                Role::fromString($role),
                // Finance remembers where an attachment went once, not once
                // per link. When two of the message's links cover it, the
                // receipt on record may belong to the OTHER one, and naming
                // its account under this link would be naming the wrong one.
                self::linksCovering($message, $attachment) <= 1
            );
        }

        return $fates;
    }

    /** How many of this consumer's links on the message cover this attachment. */
    private static function linksCovering(InboundMessage $message, InboundAttachment $attachment): int
    {
        $count = 0;
        foreach ($message->links as $link) {
            if ($link->consumerId !== self::CONSUMER_ID) {
                continue;
            }
            foreach (MailReceiptFiler::receiptAttachmentsOf($message, $link) as $covered) {
                if ($covered->id === $attachment->id) {
                    $count++;
                    break;
                }
            }
        }

        return $count;
    }

    private function fateOf(
        int $inboundAttachmentId,
        ?string $reason,
        ?Attachment $receipt,
        AccountVisibility $visibility,
        Role $role,
        bool $mayNameTheReceipt
    ): AttachmentFate {
        $state = match (true) {
            $reason === null => AttachmentFate::PENDING,
            $reason === ReceiptMailSourceRepository::REASON_NOT_FILED,
            $reason === ReceiptMailSourceRepository::REASON_PERSON_REFUSED => AttachmentFate::REFUSED,
            $reason === ReceiptMailSourceRepository::REASON_UNREADABLE => AttachmentFate::UNREADABLE,
            // Two different histories behind a receipt that is gone: finance
            // held an identical one that was deleted (nothing was created
            // from this attachment), or a receipt was created from THIS
            // attachment and deleted afterwards. « Identique » is true of
            // the first only.
            $receipt !== null && $receipt->status === Attachment::STATUS_ARCHIVED
                => $reason === ReceiptMailSourceRepository::REASON_ALREADY_HELD
                    ? AttachmentFate::DELETED
                    : AttachmentFate::REMOVED,
            $reason === ReceiptMailSourceRepository::REASON_ALREADY_HELD => AttachmentFate::ALREADY_PRESENT,
            default => AttachmentFate::CREATED,
        };

        $label = match ($state) {
            AttachmentFate::CREATED => match ($reason) {
                ReceiptMailSourceRepository::REASON_TOO_MANY
                    => 'Reçu créé sans lecture — trop de pièces dans le message',
                ReceiptMailSourceRepository::REASON_TOO_LARGE
                    => 'Reçu créé sans lecture — fichier trop lourd pour être lu',
                default => 'Reçu créé',
            },
            AttachmentFate::ALREADY_PRESENT => 'Reçu déjà présent dans Finance',
            AttachmentFate::DELETED => 'Reçu identique supprimé dans Finance — non recréé',
            AttachmentFate::REMOVED => 'Reçu supprimé dans Finance — non recréé',
            AttachmentFate::REFUSED => 'Reçu refusé par Finance — voir le journal',
            AttachmentFate::UNREADABLE => 'Pièce jointe illisible — aucun reçu créé',
            default => 'Pas encore traité par Finance',
        };

        // Where the receipt is, for whoever may see it. An archived receipt
        // is gone from every screen: nothing to point at.
        $url = null;
        $targetLabel = null;
        if ($mayNameTheReceipt && $receipt !== null && $receipt->status === Attachment::STATUS_ACTIVE) {
            $account = $receipt->accountId === null ? null : $this->accounts->findById($receipt->accountId);
            $visible = $receipt->accountId === null
                ? $visibility->isUnassignedReceiptVisibleTo($role)
                : $visibility->isVisibleTo($account, $role);
            if ($visible) {
                $url = '/finance/receipts?account_id=' . ($receipt->accountId ?? 'unassigned');
                $targetLabel = $account->name ?? 'Compte inconnu';
            }
        }

        return new AttachmentFate($inboundAttachmentId, $state, $label, $url, $targetLabel);
    }

    public function referenceUrl(string $businessReference): ?string
    {
        if ($businessReference === self::REFERENCE_UNKNOWN) {
            return '/finance/receipts?account_id=unassigned';
        }

        $accountId = self::accountIdFromReference($businessReference);

        return $accountId !== null && $this->accounts->findById($accountId) !== null
            ? '/finance/receipts?account_id=' . $accountId
            : null;
    }

    public static function referenceFor(int $accountId): string
    {
        return self::REFERENCE_PREFIX . $accountId;
    }

    public static function accountIdFromReference(string $reference): ?int
    {
        if (!str_starts_with($reference, self::REFERENCE_PREFIX) || $reference === self::REFERENCE_UNKNOWN) {
            return null;
        }

        $id = (int) substr($reference, strlen(self::REFERENCE_PREFIX));

        return $id > 0 ? $id : null;
    }

    /**
     * Everything this module needs is already on arrival: the attachment
     * metadata says whether there is a receipt-shaped file, and the IBAN
     * is in the text.
     *
     * Reading the PDF itself is deliberately not done here: it is
     * `analyzeStored()`'s territory, it costs an extraction per message,
     * and the synchronisation loop sees attachment metadata and nothing
     * else.
     */
    public function analyze(CandidateMessage $message): AnalysisResult
    {
        // Read off the server now: today is the day it was received.
        return $this->analyzeReceivedOn($message, $this->today());
    }

    private function today(): \DateTimeImmutable
    {
        return $this->now !== null ? ($this->now)() : \Core\Config\AppClock::now();
    }

    /**
     * The arrival rules, for a message the site received on $receivedAt.
     */
    private function analyzeReceivedOn(CandidateMessage $message, \DateTimeImmutable $receivedAt): AnalysisResult
    {
        if (!$message->hasAttachmentOfType(self::RECEIPT_MIME_TYPES)) {
            return AnalysisResult::nothing();
        }

        // The IBAN first, and it wins outright. It is a statement about the
        // MONEY, made inside the document's own covering text; the sender
        // is a statement about a person, and a person can be wrong about
        // which account an expense belongs to in a way an IBAN cannot.
        $account = $this->theOneAccountNamed(self::readableText($message));
        $staffAccount = $this->accountOfTheSendersStaff($message, $receivedAt);

        if ($account !== null) {
            // An association rather than a proposition in two cases, and
            // only those: the box is the treasury's own — the operator has
            // said everything arriving here is this module's business,
            // and the worst outcome is a receipt on the wrong account,
            // which « Changer de compte » corrects — or the sender's own
            // section says the same account the IBAN does, two independent
            // statements agreeing.
            if ($message->mailboxIsDedicatedTo(self::CONSUMER_ID)
                || ($staffAccount !== null && $staffAccount->id === $account->id)
            ) {
                return AnalysisResult::linkedTo(self::CONSUMER_ID, self::referenceFor($account->id), LinkOrigin::IBAN);
            }

            return AnalysisResult::proposing(new MessageCandidate(
                businessReference: self::referenceFor($account->id),
                label: $account->name,
                evidenceType: 'iban_in_body',
                explanation: 'Le message porte une pièce jointe et cite l\'IBAN de ce compte. '
                    . 'C\'est un signal faible : rien n\'est enregistré tant qu\'un trésorier ne l\'a pas confirmé.'
            ));
        }

        if ($staffAccount !== null) {
            return AnalysisResult::linkedTo(
                self::CONSUMER_ID,
                self::referenceFor($staffAccount->id),
                LinkOrigin::SENDER
            );
        }

        // Nothing places it. On the unit's PUBLIC address that is where
        // this stops: a photo attached to a parent's message is not a
        // receipt, and turning every one of them into something a treasurer
        // must sort would bury the real ones within a week. On a box the
        // unit declared to be its treasury's, the operator has already said
        // that everything arriving here is this module's business — so the
        // document is kept, unplaced, rather than lost.
        if ($message->mailboxIsDedicatedTo(self::CONSUMER_ID)) {
            return AnalysisResult::linkedTo(self::CONSUMER_ID, self::REFERENCE_UNKNOWN, LinkOrigin::ATTACHMENT);
        }

        return AnalysisResult::nothing();
    }

    /**
     * The account of the staff this message's sender animates — the real
     * `From:` first, and only then the address a forwarded body names.
     *
     * That order is the whole safety of it. An animateur forwarding a
     * supplier's receipt to the treasury address **is** the `From:`, so the
     * common case never reaches the body at all; the body is consulted only
     * when the real sender resolved to nobody, which is when it can add
     * something. It stays untrusted text either way, and what it can win is
     * bounded by what follows it: the address must resolve to a member who
     * animates exactly one staff holding exactly one active account
     * (`SenderStaffAccountResolver`), so an invented address wins nothing.
     * And whatever the body names, it places a document and nothing more:
     * only the verified real `From:` lets that document be matched to a
     * movement on its own (`SenderTrust`, #1526).
     */
    private function accountOfTheSendersStaff(CandidateMessage $message, \DateTimeImmutable $receivedAt): ?Account
    {
        if ($this->senderStaff === null) {
            return null;
        }

        // In the year the site RECEIVED the mail (#1526), not the year its
        // `Date:` header claims: that header is the sender's to write, and
        // a back-dated message would land on the staff its sender animated
        // years ago.
        $account = $this->senderStaff->resolve($message->fromEmail, $receivedAt);
        if ($account !== null) {
            return $account;
        }

        $forwarded = $this->forwardedSender?->extract($message->bodyText, $message->bodyHtml);

        return $forwarded === null ? null : $this->senderStaff->resolve($forwarded, $receivedAt);
    }

    /**
     * The deferred pass: what only the stored message can answer (#1342).
     *
     * **First, the arrival rules again, on what was actually kept.** The
     * arrival pass judged the attachments as they came off the server; a
     * HEIC or WebP photo was no receipt type there, and was then normalised
     * to a JPEG on its way to storage (`MailboxSyncService::prepareAttachment()`).
     * Read again here, the same rules see the JPEG. On a message the
     * arrival pass already placed this changes nothing: a link stops it
     * below, and a proposition re-made is the same proposition
     * (`AnalysisResultApplier` keeps one, and never revives one set aside).
     *
     * **Then, on the unit's general address only, the document itself**
     * (decisions 1 and 2). Nothing in the covering e-mail placed the
     * message — no IBAN of the unit, no single staff behind the sender —
     * so the attachments are read: their text first, on the site; a
     * picture or a scan with no text is transcribed by the model, once
     * per message at most (`Core\Mail\AttachmentTextReader`). Each one
     * that reads like a receipt (`ReceiptTextRecognizer`) is filed in the
     * sorting pile, **and the message is not linked**. A link to
     * « Compte inconnu » would make the whole message — the unit's general
     * mail, its other attachments — readable by every treasurer
     * (`canRead()`); what they are owed is the receipt, and the message
     * stays where the general address's own rule keeps it (#1333).
     *
     * Two IBANs of the unit in the text keep the content reading out, as
     * they keep the IBAN rule out on arrival: the covering e-mail of a
     * transfer between two accounts, whose document belongs to neither side
     * by default. The sender rule is untouched — on arrival, and replayed
     * above, a single staff behind the sender still places the receipt.
     *
     * A dedicated box needs no reading: the arrival rules already file
     * every receipt it receives.
     */
    public function analyzeStored(InboundMessage $message): AnalysisResult
    {
        $links = $message->linksFor(self::CONSUMER_ID);
        if ($links !== []) {
            // The catch-up of decision 9: an association nobody made whose
            // receipt was never filed (MailReceiptFiler::catchUp()). The
            // deferred pass reaches every message once on arrival, which is
            // the moment a failure in onLinked() is fresh.
            if ($this->readFile !== null) {
                $this->filer()?->catchUp($message, $links, $this->readFile);
            }

            return AnalysisResult::nothing();
        }

        $receipts = array_values(array_filter(
            $message->attachments,
            static fn(InboundAttachment $attachment): bool => in_array(
                $attachment->mimeType,
                self::RECEIPT_MIME_TYPES,
                true
            )
        ));
        if ($receipts === []) {
            return AnalysisResult::nothing();
        }

        $dedicated = $this->inboundMail?->isDedicatedTo(self::CONSUMER_ID, $message->mailboxId) ?? false;
        $arrival = $this->analyzeReceivedOn(
            self::candidateFrom($message, $dedicated),
            $message->receivedAt ?? $this->today()
        );
        if (!$arrival->isEmpty() || $dedicated) {
            return $arrival;
        }

        if (count($this->accountsNamed(self::textOf($message->subject, $message->bodyText, $message->bodyHtml))) > 1) {
            return AnalysisResult::nothing();
        }

        // A list mail's pictures are its layout — a newsletter's banner is
        // well past the logo floor — and transcribing them would be a
        // provider call per newsletter. Its PDFs are still read: a web
        // shop's invoice comes from exactly that kind of sender.
        if ($message->isBulk) {
            $receipts = array_values(array_filter(
                $receipts,
                static fn(InboundAttachment $attachment): bool => $attachment->mimeType === 'application/pdf'
            ));
        }

        return $this->fileWhatReadsLikeAReceipt($message, $receipts);
    }

    /** The filer every mail-to-receipt path goes through, once finance can file at all. */
    private function filer(): ?MailReceiptFiler
    {
        if ($this->receipts === null) {
            return null;
        }

        return $this->filer ??= new MailReceiptFiler(
            $this->pdo,
            $this->encryption,
            $this->receipts,
            $this->onFilingFailed,
            $this->trace,
            $this->senderTrust
        );
    }

    /**
     * The receipts among a general-address message's attachments, filed in
     * the sorting pile and nowhere else.
     *
     * « Reading failed » is reported only when nothing READ was filed — a
     * document filed unread, past the reader's count or size, does not
     * stand for the ones it failed to read (#1498): the
     * deferred pass then comes back for the message (`MAX_ANALYSIS_ATTEMPTS`),
     * and a document already filed would be offered again for nothing —
     * the store would recognise its bytes, but a second provider call
     * would have been paid to learn it.
     *
     * @param InboundAttachment[] $receipts
     */
    private function fileWhatReadsLikeAReceipt(InboundMessage $message, array $receipts): AnalysisResult
    {
        $filer = $this->filer();
        if ($this->attachmentText === null || $filer === null || $this->readFile === null) {
            return AnalysisResult::nothing();
        }

        // What finance already holds is not read again, nor filed again.
        // This message is never linked, so nothing else stops a second
        // pass — « Relancer l'analyse » requeues every unlinked message.
        // An attachment already through finance is skipped outright, and
        // the bytes are checked against every receipt, not only the pile
        // (`MailReceiptFiler::mayFileFrom()`). Same hash as the store's: the
        // bytes before any orientation fix.
        //
        // Within the reader's own bounds, BEFORE a byte is fetched: a file
        // it would refuse is not decrypted into memory here only to be
        // dropped — this is somebody else's mail. Except the two it refuses
        // for its own limits, not for what they are (#1498): a document
        // past its count, or too big for it, is still a document somebody
        // sent finance. Dropped, it was in no pile and in no journal, and no
        // later pass came back for it. Filed unread in the sorting pile, a
        // treasurer sees it, and the receipts screen says why nobody read
        // it. A picture too SMALL to be a document — the signature logo —
        // stays out without a word, as before.
        $fresh = [];
        $contents = [];
        $unread = [];
        foreach ($receipts as $attachment) {
            if ($attachment->sizeBytes > AttachmentTextReader::MAX_FILE_BYTES) {
                $unread[] = [$attachment, MailReceiptTrace::TOO_LARGE];
                continue;
            }
            if (!AttachmentTextReader::willRead($attachment)) {
                continue;
            }
            if (count($fresh) >= AttachmentTextReader::MAX_ATTACHMENTS) {
                $unread[] = [$attachment, MailReceiptTrace::TOO_MANY];
                continue;
            }
            $content = $this->freshContentOf($filer, $message, $attachment);
            if ($content === null) {
                continue;
            }
            $fresh[] = $attachment;
            $contents[$attachment->id] = $content;
        }

        $filed = 0;
        $readingFailed = false;
        if ($fresh !== []) {
            $texts = $this->attachmentText->readEach($fresh);
            $readingFailed = $this->attachmentText->readingFailed();
            $recognizer = new ReceiptTextRecognizer();

            foreach ($fresh as $attachment) {
                if (!$recognizer->looksLikeAReceipt($texts[$attachment->id] ?? '')) {
                    // A document that could not be read is not a document
                    // that does not look like a receipt: the first is
                    // retried, the second is final. Said apart.
                    $filer->said(
                        ($texts[$attachment->id] ?? '') === '' && $readingFailed
                            ? MailReceiptTrace::READING_FAILED
                            : MailReceiptTrace::NOT_A_RECEIPT,
                        $message,
                        $attachment
                    );
                    continue;
                }

                // The unattended door, on no account: nobody asked for
                // this, and nothing but the document says it is a receipt.
                if ($filer->fileUnattended(
                    $message,
                    $attachment,
                    $contents[$attachment->id],
                    null,
                    ReceiptMailSourceRepository::REASON_CONTENT
                )) {
                    $filed++;
                }
            }
        }

        $filedUnread = 0;
        foreach ($unread as [$attachment, $outcome]) {
            $content = $this->freshContentOf($filer, $message, $attachment);
            // The same door, the same pile, nothing read: only the reason
            // recorded with it — and so the sentence on the receipts
            // screen — and the journal's line say why.
            if ($content !== null && $filer->fileUnattended(
                $message,
                $attachment,
                $content,
                null,
                $outcome === MailReceiptTrace::TOO_LARGE
                    ? ReceiptMailSourceRepository::REASON_TOO_LARGE
                    : ReceiptMailSourceRepository::REASON_TOO_MANY,
                $outcome
            )) {
                $filedUnread++;
            }
        }

        // Filed in the sorting pile and linked to nothing: the pass's
        // summary still has to count it (#1406), unread ones included. A
        // reading that failed with nothing READ filed still asks for the
        // deferred pass to come back — what was filed unread is through
        // finance by then, and is not filed twice.
        // The daily AI budget refused a reading (#1835): ask to be called
        // again when it is back rather than spend one of the message's
        // attempts, which would leave it filed nowhere. This holds even when
        // another attachment was filed meanwhile — a receipt already filed
        // is skipped on the next pass, so it is not filed twice.
        $deferredUntil = $readingFailed ? $this->attachmentText->deferredUntil() : null;
        if ($deferredUntil !== null) {
            return new AnalysisResult([], [], false, $filed + $filedUnread, $deferredUntil);
        }
        if ($filed === 0 && $readingFailed) {
            return new AnalysisResult([], [], true, $filedUnread);
        }
        $filed += $filedUnread;

        return $filed === 0 ? AnalysisResult::nothing() : AnalysisResult::filedElsewhere($filed);
    }

    /**
     * This attachment's bytes, when finance may file them from this
     * message — null, and said, when it may not; null when the file cannot
     * be read, which the reader closure both composition roots install
     * says itself (`inbound_receipt_unreadable`).
     */
    private function freshContentOf(
        MailReceiptFiler $filer,
        InboundMessage $message,
        InboundAttachment $attachment
    ): ?string {
        if ($filer->alreadyThrough($attachment)) {
            $filer->said(MailReceiptTrace::ALREADY_THROUGH, $message, $attachment);

            return null;
        }
        \assert($this->readFile !== null);
        $content = ($this->readFile)($attachment->fileId);
        if ($content === null || $content === '') {
            return null;
        }
        if (!$filer->mayFileFrom($message, $content)) {
            $filer->said(MailReceiptTrace::ALREADY_HELD, $message, $attachment);

            return null;
        }

        return $content;
    }

    /**
     * A stored message in the shape the arrival rules read — with the
     * attachments as they were KEPT, which is the point.
     */
    private static function candidateFrom(InboundMessage $message, bool $dedicated): CandidateMessage
    {
        return new CandidateMessage(
            mailboxId: $message->mailboxId,
            subject: $message->subject,
            fromEmail: $message->fromEmail,
            fromName: $message->fromName,
            messageId: $message->messageId,
            inReplyTo: $message->inReplyTo,
            references: [],
            toEmails: $message->toEmails,
            sentAt: $message->sentAt,
            bodyText: $message->bodyText,
            bodyHtml: $message->bodyHtml,
            attachments: array_map(
                static fn(InboundAttachment $attachment): CandidateAttachment => new CandidateAttachment(
                    $attachment->filename,
                    $attachment->mimeType,
                    $attachment->sizeBytes
                ),
                $message->attachments
            ),
            mailboxDedicatedTo: $dedicated ? self::CONSUMER_ID : null,
            direction: $message->direction,
            senderVerified: $message->senderVerified,
            receivedAt: $message->receivedAt
        );
    }

    /**
     * A treasurer confirmed: the attachments become receipts on that
     * account.
     *
     * **Only when there is an actor.** `$link->createdByUserAccountId` is
     * set when a person made the association and null when a machine did;
     * finance's authorisation is built from the actor, and inventing one
     * here would be this module granting itself an account it may not
     * touch. No actor therefore means the association is made and no
     * receipt is filed — visible on the screen, rather than silent.
     */
    public function onLinked(InboundMessage $message, MessageLink $link): void
    {
        $unattributed = $link->businessReference === self::REFERENCE_UNKNOWN;
        $accountId = $unattributed ? null : self::accountIdFromReference($link->businessReference);

        if ((!$unattributed && $accountId === null) || $this->receipts === null || $this->readFile === null) {
            return;
        }

        // Who is filing this, if anybody. A person confirming a proposition
        // has finance's authorization built from THEM; an association this
        // module made on its own has nobody, and takes the unattended route
        // instead (Api\ExpenseReceiptInterface::storeUnattendedReceipt()).
        $actor = $link->createdByUserAccountId !== null && $this->resolveActor !== null
            ? ($this->resolveActor)($link->createdByUserAccountId)
            : null;

        // A person made the association but could not be resolved into a
        // role and members: nothing is filed. Inventing an actor would be
        // this module granting itself an account it may not touch — and
        // falling through to the unattended route would be worse still,
        // since that one exists for associations NOBODY made.
        $filer = $this->filer();
        if ($link->createdByUserAccountId !== null && $actor === null) {
            if ($filer !== null) {
                foreach (MailReceiptFiler::receiptAttachmentsOf($message, $link) as $attachment) {
                    $filer->said(MailReceiptTrace::PERSON_UNRESOLVED, $message, $attachment);
                    $filer->rememberRefusedForPerson($message, $attachment);
                }
            }

            return;
        }

        if ($filer === null) {
            return;
        }

        // Scoped to one attachment when the association is attachment-level,
        // which is what a proposition about a single invoice in a message
        // carrying three files means.
        foreach (MailReceiptFiler::receiptAttachmentsOf($message, $link) as $attachment) {
            // An attachment already through finance is not filed again by
            // nobody — a re-read, a move between accounts that re-links
            // (decision 3). A PERSON associating it is a decision of their
            // own, and files.
            if ($actor === null && $filer->alreadyThrough($attachment)) {
                $filer->said(MailReceiptTrace::ALREADY_THROUGH, $message, $attachment);
                continue;
            }

            $content = ($this->readFile)($attachment->fileId);
            if ($content === null || $content === '') {
                $filer->rememberUnreadable($message, $attachment);
                continue;
            }

            if ($actor === null) {
                // The same rule as every unattended filing: bytes finance
                // holds as a live receipt anywhere — moved since onto
                // another account — or a deleted one from this message, or
                // of unknown origin, are only remembered. The store's own
                // duplicate check sees one account at a time.
                if (!$filer->mayFileFrom($message, $content)) {
                    $filer->rememberHeld($message, $attachment, $content);
                    continue;
                }
                $filer->fileUnattended($message, $attachment, $content, $accountId, $link->origin->value);
                continue;
            }

            try {
                $fileId = $this->receipts->storeReceipt(
                    $content,
                    $attachment->mimeType,
                    $attachment->filename,
                    // Null for « Compte inconnu »: finance files it in the
                    // sorting pile under this person's right to it. Cast
                    // to an int, it was account 0, refused as unknown —
                    // and the message stayed linked with no receipt
                    // filed (#1342 §E).
                    $accountId,
                    null,
                    null,
                    $actor['role'],
                    $actor['member_ids'],
                    $link->createdByUserAccountId
                );
                $filer->remember($message, $attachment, $fileId, ReceiptMailSourceRepository::REASON_MANUAL);
            } catch (\Throwable $e) {
                // Finance refused the account, or the bytes could not be
                // read. Neither is worth failing the association over: the
                // message is on the account either way, and a treasurer
                // can attach the file by hand from the receipts screen.
                //
                // But it is worth SAYING. Swallowed without a word, this
                // is indistinguishable from a receipt nobody sent: the
                // message shows as filed, the receipts screen is empty,
                // and there is nothing anywhere to read (#175).
                $filer->sayNotFiled($e, $attachment);
                $filer->rememberRefusedForPerson($message, $attachment);

                continue;
            }
        }
    }

    /**
     * Nothing to take back.
     *
     * A receipt is an accounting document. Once a treasurer has filed one,
     * detaching the email it arrived in is a statement about the mail, not
     * about the books — and quietly deleting a receipt because somebody
     * tidied a mailbox is exactly the kind of surprise §8.70 exists to
     * prevent. The receipts screen is where a receipt is removed.
     */
    public function onUnlinked(InboundMessage $message, MessageLink $link): void
    {
    }

    /**
     * @param array<int, int> $linkedMemberIds
     */
    public function canRead(string $businessReference, array $linkedMemberIds, string $role): bool
    {
        // The same questions the finance screens ask — deliberately,
        // because a message filed against an account and the account's own
        // movements must not have two different rules, and neither must a
        // message in the sorting pile and the receipt it produced.
        $visibility = new AccountVisibility(
            TreasurerScope::forSession($this->treasurerScopeService, $linkedMemberIds, $this->scoutYearId)
        );

        if ($businessReference === self::REFERENCE_UNKNOWN) {
            return $visibility->isUnassignedReceiptVisibleTo(Role::fromString($role));
        }

        $accountId = self::accountIdFromReference($businessReference);
        if ($accountId === null) {
            return false;
        }

        return $visibility->isVisibleTo($this->accounts->findById($accountId), Role::fromString($role));
    }

    public function describeReference(string $businessReference): ?string
    {
        if ($businessReference === self::REFERENCE_UNKNOWN) {
            return 'compte inconnu';
        }

        $accountId = self::accountIdFromReference($businessReference);
        if ($accountId === null) {
            return null;
        }

        // Null for an account that has since been deleted: the screen then
        // shows the raw reference, which is more honest than a name for
        // something that is gone.
        return $this->accounts->findById($accountId)?->name;
    }

    /**
     * @return string[]
     */
    public function describeEvidence(): array
    {
        return [
            'pièce jointe de type reçu (PDF, image) ET IBAN d\'un compte de l\'unité cité dans le message '
                . '— signal faible, toujours une proposition',
            'pièce jointe de type reçu ET adresse d\'un animateur d\'un seul staff de l\'année de réception '
                . '(expéditeur, ou expéditeur d\'origine d\'un message transféré) — le reçu est classé '
                . 'directement sur le compte de ce staff, sans confirmation',
            'rapprochement d\'un reçu venu du courrier avec un mouvement bancaire : automatique seulement si '
                . 'l\'expéditeur réel est vérifié ET fait partie du staff (animateur, intendant, staff d\'unité, '
                . 'trésorier) de l\'année de réception ; sinon le rapprochement est seulement proposé, et un '
                . 'trésorier le confirme ou le refuse. L\'expéditeur d\'origine cité dans un message transféré '
                . 'ne compte jamais',
            'sur une boîte dédiée aux finances uniquement : pièce jointe de type reçu que rien ne permet '
                . 'de rattacher — le reçu est conservé sans compte, à trier par la trésorerie',
            'sur l\'adresse générale : pièce jointe dont le contenu ressemble à un reçu (« Total », « TVA », '
                . 'un montant…) — lue sur le site, ou par l\'IA pour une photo ou un scan, une fois par message '
                . 'au plus. Le reçu est conservé sans compte, à trier par la trésorerie ; le message, lui, '
                . 'n\'est pas rattaché et reste visible du seul staff d\'unité',
        ];
    }

    public function triageAudienceLabel(): string
    {
        return 'la trésorerie et le staff d\'unité';
    }

    /**
     * Who would actually see this module's mail: whoever may see at least
     * one account, which the treasurer scope already answers.
     *
     * Exact rather than estimated — the warning that shows this figure is
     * the only guard-rail on opening a shared mailbox to a module.
     */
    public function triageAudienceCount(): int
    {
        // Staff d'unité and above. A section treasurer holds a chief or
        // admin function too (`TreasurerScopeService` requires it before
        // the badge even counts), so they are already in this figure —
        // counting them again through the badge would inflate the number
        // the superadmin is asked to weigh.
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
     * The single account whose IBAN the text names — or null, which covers
     * both "none" and "more than one".
     *
     * Two matches is silence rather than two propositions: an email
     * quoting two of the unit's accounts is almost always a transfer
     * between them, and a transfer's receipt belongs to neither side by
     * default.
     */
    private function theOneAccountNamed(string $text): ?Account
    {
        $found = $this->accountsNamed($text);

        return count($found) === 1 ? array_values($found)[0] : null;
    }

    /**
     * Every active account of the unit whose IBAN the text names.
     *
     * @return array<int, Account> keyed by account id
     */
    private function accountsNamed(string $text): array
    {
        $found = [];

        foreach ($this->ibansIn($text) as $iban) {
            // Through the blind index, so an IBAN is never decrypted to
            // answer the question — the same route the statement import
            // takes to verify a source IBAN (§8.69).
            $account = $this->accounts->findByIbanBlindIndex(
                $this->encryption->blindIndex($iban, 'finance_iban')
            );
            if ($account !== null && $account->status === Account::STATUS_ACTIVE) {
                $found[$account->id] = $account;
            }
        }

        return $found;
    }

    /**
     * The subject, the text body and the text of the HTML body.
     *
     * The HTML part too, because a message written on a phone or in
     * Outlook often has no text part worth the name — and the IBAN a
     * supplier pastes into it was invisible to a search of `bodyText`
     * alone, while the very same class already fell back to the HTML to
     * find a forwarded sender.
     */
    private static function readableText(CandidateMessage $message): string
    {
        return self::textOf($message->subject, $message->bodyText, $message->bodyHtml);
    }

    private static function textOf(string $subject, string $bodyText, string $bodyHtml): string
    {
        $html = $bodyHtml === ''
            ? ''
            : html_entity_decode(
                strip_tags(preg_replace('/<[^>]+>/', ' ', $bodyHtml) ?? ''),
                ENT_QUOTES | ENT_HTML5,
                'UTF-8'
            );

        return $subject . "\n" . $bodyText . "\n" . $html;
    }

    /**
     * Every IBAN-shaped run in the text, normalised.
     *
     * A pattern rather than a parser: what comes back is checked against
     * the unit's own accounts, so a false positive costs a lookup that
     * finds nothing rather than a wrong answer.
     *
     * @return string[]
     */
    private function ibansIn(string $text): array
    {
        // What a bank site or a `&nbsp;` in HTML puts between the groups
        // — a no-break space, a narrow one, a figure space — and the
        // hyphen some people type instead: all read as the plain space
        // the pattern below expects. Before this, `BE68 5390 0754 7034`
        // copied from a banking site gave zero matches.
        $text = preg_replace('/[\x{00A0}\x{202F}\x{2007}]/u', ' ', $text) ?? $text;
        $text = preg_replace('/(?<=[A-Za-z0-9])-(?=[A-Za-z0-9]{2,4}\b)/', ' ', $text) ?? $text;

        // Single spaces only, and never a newline: a character class that
        // included `\s` would run past the end of the IBAN and swallow the
        // start of the next line, turning a perfectly good match into an
        // invalid one. Groups of two to four are how an IBAN is written
        // when it is written for a human to read.
        $pattern = '/\b[A-Z]{2}\d{2}(?:[ ]?[A-Z0-9]{2,4}){2,8}\b/i';
        $ibans = [];
        $offset = 0;

        while (preg_match($pattern, $text, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            [$raw, $at] = $match[0];
            $offset = $at + strlen($raw);

            // The greedy run swallows whatever short token follows on the
            // same line — « … 7034 BIC », or the « vers » between two
            // accounts in « de BE92 … vers BE71 … » — so the trailing
            // groups are dropped one at a time until what is left is a
            // valid IBAN, and the scan resumes right after it rather than
            // after everything the run swallowed.
            $groups = preg_split('/ /', trim($raw)) ?: [];
            while ($groups !== []) {
                $candidate = implode(' ', $groups);
                $normalized = IbanNormalizer::normalize($candidate);
                if (IbanNormalizer::isValidFullIban($normalized)) {
                    $ibans[$normalized] = $normalized;
                    $offset = $at + strlen($candidate);
                    break;
                }
                if (!IbanNormalizer::looksLikeFullIban($normalized)) {
                    break;
                }
                array_pop($groups);
            }
        }

        return array_values($ibans);
    }
}

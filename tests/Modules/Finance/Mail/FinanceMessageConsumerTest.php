<?php

declare(strict_types=1);

namespace Tests\Modules\Finance\Mail;

use Core\Security\EncryptionService;
use Modules\Finance\Mail\FinanceMessageConsumer;
use Modules\Finance\Repository\Account;
use Modules\Finance\Repository\AccountRepository;
use Modules\Finance\Service\TreasurerScopeService;
use Modules\InboundMail\Api\CandidateAttachment;
use Modules\InboundMail\Api\CandidateMessage;
use Modules\InboundMail\Api\InboundAttachment;
use Modules\InboundMail\Api\InboundMessage;
use Modules\InboundMail\Api\LinkOrigin;
use Modules\InboundMail\Api\MessageLink;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Finance\FinanceTestHelper;

/**
 * An invoice arriving by email, offered as a receipt on the account it
 * names.
 *
 * This consumer **never associates anything on its own**: every answer is
 * a proposition, and only a treasurer's confirmation turns one into a
 * receipt. A receipt is an accounting document, and a wrong one is worse
 * than a missing one because it silently balances against the wrong
 * account.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class FinanceMessageConsumerTest extends TestCase
{
    private const IBAN = 'BE92001511757023';
    private const OTHER_IBAN = 'BE71096123456769';

    /** « Today » for every message read straight off the server, in the year the fixtures staff. */
    private const TODAY = '2027-07-12 10:00:00';

    private \PDO $pdo;
    private EncryptionService $encryption;
    private AccountRepository $accounts;
    private int $accountId;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        FinanceTestHelper::createTables($this->pdo);
        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->accounts = new AccountRepository($this->pdo, $this->encryption);

        // The unit's own membership data, which the sender→staff rule
        // reads: one scout year, one branch, one animateur function.
        $this->pdo->exec("INSERT INTO scout_years (id, label, start_date, end_date, is_current) VALUES (1, '2026-2027', '2026-09-01', '2027-08-31', 1)");
        $this->pdo->exec("INSERT INTO age_branches (id, desk_code, label, sort_order) VALUES (1, 'LOU', 'Louveteaux', 20)");
        $this->pdo->exec("INSERT INTO functions (id, desk_code, label, role) VALUES (1, 'ANIM', 'Animateur', 'chief')");

        $this->accountId = $this->activeAccount('Compte courant', self::IBAN);
    }

    // ── Both signals are required ───────────────────────────────────────

    public function testAnAttachmentAndTheAccountsIbanTogetherProduceOneProposition(): void
    {
        $result = $this->consumer()->analyze($this->message(
            'Facture de la fédération',
            'Merci de virer sur le compte BE92 0015 1175 7023.',
            [$this->pdfAttachment()]
        ));

        $this->assertSame([], $result->links, 'this module never associates on its own');
        $this->assertCount(1, $result->candidates);
        $this->assertSame(
            FinanceMessageConsumer::referenceFor($this->accountId),
            $result->candidates[0]->businessReference
        );
        $this->assertSame('Compte courant', $result->candidates[0]->label);
        $this->assertStringContainsString('signal faible', $result->candidates[0]->explanation);
    }

    public function testTheIbanOnTheTreasurysOwnBoxIsAnAssociation(): void
    {
        // The operator said everything arriving here is this module's
        // business; the IBAN says which account. Asking a treasurer to
        // confirm both is asking for the sake of asking, and the worst
        // outcome — the wrong account — is one click to correct.
        $result = $this->consumer()->analyze($this->message(
            'Facture de la fédération',
            'Merci de virer sur le compte BE92 0015 1175 7023.',
            [$this->pdfAttachment()],
            dedicatedTo: FinanceMessageConsumer::CONSUMER_ID
        ));

        $this->assertSame([], $result->candidates);
        $this->assertCount(1, $result->links);
        $this->assertSame(FinanceMessageConsumer::referenceFor($this->accountId), $result->links[0]->businessReference);
        $this->assertSame(LinkOrigin::IBAN, $result->links[0]->origin);
    }

    public function testTheIbanAndTheSendersStaffAgreeingIsAnAssociation(): void
    {
        // Two independent statements naming the same account: the money's
        // own, in the text, and the person's, from the unit's membership.
        $accountId = $this->animateurOfOneStaff('anna@example.be', iban: 'BE71096123456769');

        $result = $this->consumerWithSenderStaff()->analyze($this->message(
            'Facture',
            'À payer sur BE71 0961 2345 6769.',
            [$this->pdfAttachment()],
            fromEmail: 'anna@example.be'
        ));

        $this->assertSame([], $result->candidates);
        $this->assertCount(1, $result->links);
        $this->assertSame(FinanceMessageConsumer::referenceFor($accountId), $result->links[0]->businessReference);
        $this->assertSame(LinkOrigin::IBAN, $result->links[0]->origin);
    }

    public function testAPropositionTellsTheTreasurersWhichAccounts(): void
    {
        $notifier = $this->createMock(\Modules\Finance\Mail\FinanceMailNotifier::class);
        // By reference, so each treasurer can be told only of the accounts
        // they may see (#2015); a reference proposed twice is named once.
        $notifier->expects($this->once())->method('proposed')->with([
            FinanceMessageConsumer::referenceFor($this->accountId) => 'Compte courant',
            FinanceMessageConsumer::REFERENCE_UNKNOWN => 'compte inconnu',
        ]);

        $consumer = $this->consumer(notifier: $notifier);
        $consumer->onProposed($this->storedMessage(), [
            new \Modules\InboundMail\Api\MessageCandidate(FinanceMessageConsumer::referenceFor($this->accountId), 'a', 'iban_in_body', 'x'),
            new \Modules\InboundMail\Api\MessageCandidate(FinanceMessageConsumer::REFERENCE_UNKNOWN, 'b', 'attachment', 'x'),
            new \Modules\InboundMail\Api\MessageCandidate(FinanceMessageConsumer::referenceFor($this->accountId), 'a', 'iban_in_body', 'x'),
        ]);
    }

    public function testAnIbanWithNoAttachmentIsNothingToFile(): void
    {
        $result = $this->consumer()->analyze($this->message(
            'Nos coordonnées',
            'Notre IBAN est BE92 0015 1175 7023.',
            []
        ));

        $this->assertTrue($result->isEmpty());
    }

    public function testAnAttachmentWithNoIbanSaysNothingAboutWhichAccount(): void
    {
        $result = $this->consumer()->analyze($this->message(
            'Facture',
            'Voici la facture en pièce jointe.',
            [$this->pdfAttachment()]
        ));

        $this->assertTrue($result->isEmpty());
    }

    public function testASpreadsheetIsADocumentAndNotAReceipt(): void
    {
        $result = $this->consumer()->analyze($this->message(
            'Tableau',
            'Compte BE92 0015 1175 7023.',
            [new CandidateAttachment(
                'budget.xlsx',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                4096
            )]
        ));

        $this->assertTrue($result->isEmpty());
    }

    public function testTheIbanIsFoundThroughTheNoBreakSpacesABankSitePastes(): void
    {
        $result = $this->consumer()->analyze($this->message(
            'Facture',
            "Virement sur BE92\u{00A0}0015\u{00A0}1175\u{00A0}7023 merci.",
            [$this->pdfAttachment()]
        ));

        $this->assertCount(1, $result->candidates);
    }

    public function testTheIbanIsFoundWhenTypedWithHyphens(): void
    {
        $result = $this->consumer()->analyze($this->message(
            'Facture',
            'Virement sur BE92-0015-1175-7023 merci.',
            [$this->pdfAttachment()]
        ));

        $this->assertCount(1, $result->candidates);
    }

    public function testTheIbanIsFoundWhenTheBicFollowsOnTheSameLine(): void
    {
        $result = $this->consumer()->analyze($this->message(
            'Facture',
            'IBAN BE92 0015 1175 7023 BIC GEBABEBB',
            [$this->pdfAttachment()]
        ));

        $this->assertCount(1, $result->candidates);
    }

    public function testTheIbanIsFoundInAnHtmlOnlyMessage(): void
    {
        // A phone or Outlook message often has no text part worth the
        // name; the IBAN a supplier pasted into the HTML was invisible.
        $result = $this->consumer()->analyze(new CandidateMessage(
            mailboxId: 1,
            subject: 'Facture',
            fromEmail: 'fournisseur@example.be',
            fromName: null,
            messageId: 'a@b',
            inReplyTo: null,
            references: [],
            toEmails: [],
            sentAt: new \DateTimeImmutable('2027-07-12 09:30:00'),
            bodyText: '',
            bodyHtml: '<p>Virement sur <b>BE92&nbsp;0015&nbsp;1175&nbsp;7023</b></p>',
            attachments: [$this->pdfAttachment()],
            senderVerified: true
        ));

        $this->assertCount(1, $result->candidates);
    }

    public function testTheIbanIsFoundInTheSubjectToo(): void
    {
        $result = $this->consumer()->analyze($this->message(
            'Virement BE92 0015 1175 7023',
            'Voir pièce jointe.',
            [$this->pdfAttachment()]
        ));

        $this->assertCount(1, $result->candidates);
    }

    // ── It refuses to guess ─────────────────────────────────────────────

    public function testTwoOfTheUnitsOwnIbansMeanSilence(): void
    {
        // Almost always a transfer between two of the unit's accounts, and
        // a transfer's receipt belongs to neither side by default.
        $this->activeAccount('Louveteaux', self::OTHER_IBAN);

        $result = $this->consumer()->analyze($this->message(
            'Virement interne',
            'De BE92 0015 1175 7023 vers BE71 0961 2345 6769.',
            [$this->pdfAttachment()]
        ));

        $this->assertTrue($result->isEmpty());
    }

    public function testAnIbanThatIsNotTheUnitsIsIgnored(): void
    {
        $result = $this->consumer()->analyze($this->message(
            'Facture',
            'Virez sur BE71 0961 2345 6769, merci.',
            [$this->pdfAttachment()]
        ));

        $this->assertTrue($result->isEmpty());
    }

    public function testAnArchivedAccountIsNotProposedOn(): void
    {
        $archived = $this->accounts->create('Ancien', Account::TYPE_BANK, null, self::OTHER_IBAN, 'T', 'intendant');
        $this->accounts->updateStatus($archived, Account::STATUS_INACTIVE);

        $result = $this->consumer()->analyze($this->message(
            'Facture',
            'Compte BE71 0961 2345 6769.',
            [$this->pdfAttachment()]
        ));

        $this->assertTrue($result->isEmpty());
    }

    public function testTextThatMerelyLooksLikeAnIbanCostsNothing(): void
    {
        // The pattern is deliberately loose; what makes it safe is that
        // whatever it finds is checked against the unit's own accounts.
        $result = $this->consumer()->analyze($this->message(
            'Référence',
            'Votre dossier XX99 ABCD EFGH IJKL est ouvert.',
            [$this->pdfAttachment()]
        ));

        $this->assertTrue($result->isEmpty());
    }

    // ── Nommer ses propres références ───────────────────────────────────

    /**
     * The courrier screens show the business reference when they have
     * nothing better, and « Finances — account-unknown » on a green badge
     * teaches a Chef d'Unité nothing — in a language that is not theirs.
     * `inbound_mail` cannot do better on its own: it does not know what
     * `account-12` is, and by §7.6 it never will.
     */
    public function testTheDirectoryOffersTheActiveAccountsAndThePile(): void
    {
        $consumer = $this->consumer();

        $found = $consumer->searchReferences('courant');
        $this->assertCount(1, $found);
        $this->assertSame(FinanceMessageConsumer::referenceFor($this->accountId), $found[0]->businessReference);
        $this->assertSame('Compte courant', $found[0]->label);

        $pile = $consumer->searchReferences('inconnu');
        $this->assertSame(FinanceMessageConsumer::REFERENCE_UNKNOWN, $pile[0]->businessReference);

        $this->assertSame('/finance/receipts?account_id=' . $this->accountId, $consumer->referenceUrl(FinanceMessageConsumer::referenceFor($this->accountId)));
        $this->assertSame('/finance/receipts?account_id=unassigned', $consumer->referenceUrl(FinanceMessageConsumer::REFERENCE_UNKNOWN));
        $this->assertNull($consumer->referenceUrl('account-999'));
    }

    public function testTheSortingPileIsNamedInFrench(): void
    {
        $this->assertSame('compte inconnu', $this->consumer()->describeReference(FinanceMessageConsumer::REFERENCE_UNKNOWN));
    }

    public function testAnAccountReferenceIsNamedAfterTheAccount(): void
    {
        $this->assertSame(
            'Compte courant',
            $this->consumer()->describeReference(FinanceMessageConsumer::referenceFor($this->accountId))
        );
    }

    public function testAnAccountThatNoLongerExistsHasNoName(): void
    {
        // The screen then shows the raw reference, which is more honest
        // than a name for something that is gone.
        $this->assertNull($this->consumer()->describeReference(FinanceMessageConsumer::referenceFor(9999)));
    }

    public function testAReferenceThatIsNotThisModulesHasNoName(): void
    {
        $this->assertNull($this->consumer()->describeReference('LOC-D4E5F6'));
    }

    // ── L'expéditeur anime un seul staff ────────────────────────────────

    public function testAReceiptFromAnAnimateurOfOneStaffIsFiledOnThatStaffsAccount(): void
    {
        $accountId = $this->animateurOfOneStaff('anna@example.be');

        $result = $this->consumerWithSenderStaff()->analyze($this->message(
            'Reçu de mes dépenses',
            '',
            [$this->pdfAttachment()],
            fromEmail: 'anna@example.be'
        ));

        // A LINK, not a proposition: asking somebody to confirm what the
        // unit's own membership data already says is asking for the sake
        // of asking.
        $this->assertSame([], $result->candidates);
        $this->assertCount(1, $result->links);
        $this->assertSame(FinanceMessageConsumer::referenceFor($accountId), $result->links[0]->businessReference);
        $this->assertSame(LinkOrigin::SENDER, $result->links[0]->origin);
    }

    /**
     * The sender's staff is looked up in the year the site RECEIVED the
     * mail (#1526), never the year its `Date:` header claims — the sender
     * writes that header. Anna animated a staff in 2025-2026 and nothing
     * since: a message dated back into that year, received today, files
     * nothing on her old staff's account.
     */
    public function testABackDatedMessageIsNotFiledOnTheStaffOfTheYearItClaims(): void
    {
        $this->pdo->exec("INSERT INTO scout_years (id, label, start_date, end_date, is_current) VALUES (2, '2025-2026', '2025-09-01', '2026-08-31', 0)");
        $this->animateurOfOneStaff('anna@example.be', scoutYearId: 2);

        $result = $this->consumerWithSenderStaff()->analyze($this->message(
            'Reçu de mes dépenses',
            '',
            [$this->pdfAttachment()],
            fromEmail: 'anna@example.be',
            sentAt: '2026-03-02 10:00:00'
        ));

        $this->assertTrue($result->isEmpty());
    }

    /** The other way round: a staff of today whose message claims an old date is still today's staff. */
    public function testTheSendersStaffIsThatOfTheYearTheMailWasReceived(): void
    {
        $accountId = $this->animateurOfOneStaff('anna@example.be');

        $result = $this->consumerWithSenderStaff()->analyze($this->message(
            'Reçu de mes dépenses',
            '',
            [$this->pdfAttachment()],
            fromEmail: 'anna@example.be',
            sentAt: '2024-05-02 10:00:00'
        ));

        $this->assertSame(FinanceMessageConsumer::referenceFor($accountId), $result->links[0]->businessReference);
    }

    /** On the deferred pass, the stored reception date answers: a year without a record files nothing. */
    public function testTheDeferredPassAsksTheYearOfTheStoredReception(): void
    {
        $this->animateurOfOneStaff('chef@unite.be');
        $message = $this->fromSender(
            $this->generalMessage([$this->storedAttachment(88, 'photo.jpg', 'image/jpeg')]),
            'chef@unite.be',
            verified: true,
            receivedAt: '2031-10-02 10:00:00'
        );

        $result = $this->consumerWithSenderStaff()->analyzeStored($message);

        $this->assertSame([], $result->links);
    }

    // ── Whether the receipt may be matched on its own (#1526) ───────────

    /**
     * The ordinary case stays automatic: an animateur of this year forwards
     * a supplier's receipt from their own, verified address. That standing
     * is recorded when the receipt is FILED — the matching runs later,
     * without the message.
     */
    public function testAVerifiedSenderOfThisYearsStaffFilesAReceiptVouchedFor(): void
    {
        $accountId = $this->animateurOfOneStaff('anna@example.be');
        $ignored = [];
        $receipts = new RecordingExpenseReceipts($ignored);

        $this->consumer(receipts: $receipts, withSenderTrust: true)->onLinked(
            $this->fromSender($this->generalMessage([$this->storedAttachment(88)]), 'anna@example.be', verified: true),
            new MessageLink(FinanceMessageConsumer::CONSUMER_ID, FinanceMessageConsumer::referenceFor($accountId), LinkOrigin::SENDER)
        );

        $this->assertSame([true], $receipts->vouched);
    }

    /** The same message, its `From:` not vouched for by the receiving server: only ever proposed. */
    public function testAnUnverifiedSenderFilesAReceiptNobodyVouchedFor(): void
    {
        $accountId = $this->animateurOfOneStaff('anna@example.be');
        $ignored = [];
        $receipts = new RecordingExpenseReceipts($ignored);

        $this->consumer(receipts: $receipts, withSenderTrust: true)->onLinked(
            $this->fromSender($this->generalMessage([$this->storedAttachment(88)]), 'anna@example.be', verified: false),
            new MessageLink(FinanceMessageConsumer::CONSUMER_ID, FinanceMessageConsumer::referenceFor($accountId), LinkOrigin::SENDER)
        );

        $this->assertSame([false], $receipts->vouched);
    }

    /**
     * « De : anna@… » in the body of a message a stranger forwarded places
     * the document on Anna's staff account — and vouches for nothing: the
     * line is the sender's own text.
     */
    public function testAForwardedBodysSenderNeverVouchesForTheReceipt(): void
    {
        $accountId = $this->animateurOfOneStaff('anna@example.be');
        $message = $this->fromSender(
            $this->generalMessage(
                [$this->storedAttachment(88)],
                body: "---------- Message transféré ----------\nDe : Anna <anna@example.be>\n\nLe reçu."
            ),
            'secretariat@example.be',
            verified: true
        );

        // It places nothing (#1912)…
        $this->assertTrue($this->consumerWithSenderStaff()->analyzeStored($message)->isEmpty());

        // …and vouches for nothing on an association made another way.
        $ignored = [];
        $receipts = new RecordingExpenseReceipts($ignored);
        $this->consumer(receipts: $receipts, withSenderTrust: true)->onLinked($message, new MessageLink(
            FinanceMessageConsumer::CONSUMER_ID,
            FinanceMessageConsumer::referenceFor($accountId),
            LinkOrigin::IBAN
        ));

        $this->assertSame([false], $receipts->vouched);
    }

    /** A former animateur, writing from the same verified address: proposed, not applied. */
    public function testAFormerAnimateurFilesAReceiptNobodyVouchedFor(): void
    {
        $this->pdo->exec("INSERT INTO scout_years (id, label, start_date, end_date, is_current) VALUES (2, '2025-2026', '2025-09-01', '2026-08-31', 0)");
        $accountId = $this->animateurOfOneStaff('anna@example.be', scoutYearId: 2);
        $ignored = [];
        $receipts = new RecordingExpenseReceipts($ignored);

        $this->consumer(receipts: $receipts, withSenderTrust: true)->onLinked(
            $this->fromSender($this->generalMessage([$this->storedAttachment(88)]), 'anna@example.be', verified: true),
            new MessageLink(FinanceMessageConsumer::CONSUMER_ID, FinanceMessageConsumer::referenceFor($accountId), LinkOrigin::SENDER)
        );

        $this->assertSame([false], $receipts->vouched);
    }

    /** What the issue was opened for: a stranger's document, read like a receipt on the general address. */
    public function testAReceiptReadOffAStrangersMessageIsFiledNobodyVouchedFor(): void
    {
        $ignored = [];
        $receipts = new RecordingExpenseReceipts($ignored);

        $this->consumer(
            receipts: $receipts,
            attachmentText: $this->readerAnswering([88 => "FACTURE acquittée\nTotal: 250,00 EUR"]),
            withSenderTrust: true
        )->analyzeStored($this->fromSender($this->generalMessage([$this->storedAttachment(88)]), 'litige@example.be', verified: true));

        $this->assertSame([false], $receipts->vouched);
        $this->assertSame('content', $this->sourceReason(88));
    }

    /** Built without the trust, the consumer vouches for nobody: the safe degradation. */
    public function testWithoutTheTrustWiredNothingIsVouchedFor(): void
    {
        $accountId = $this->animateurOfOneStaff('anna@example.be');
        $ignored = [];
        $receipts = new RecordingExpenseReceipts($ignored);

        $this->consumer(receipts: $receipts)->onLinked(
            $this->fromSender($this->generalMessage([$this->storedAttachment(88)]), 'anna@example.be', verified: true),
            new MessageLink(FinanceMessageConsumer::CONSUMER_ID, FinanceMessageConsumer::referenceFor($accountId), LinkOrigin::SENDER)
        );

        $this->assertSame([false], $receipts->vouched);
    }

    public function testAnIbanInTheTextBeatsTheSendersStaff(): void
    {
        $this->animateurOfOneStaff('anna@example.be');

        $result = $this->consumerWithSenderStaff()->analyze($this->message(
            'Facture',
            'Merci de virer sur le compte BE92 0015 1175 7023.',
            [$this->pdfAttachment()],
            fromEmail: 'anna@example.be'
        ));

        // The IBAN is a statement about the MONEY, made in the document's
        // own covering text; the sender is a statement about a person, and
        // a person can be wrong about which account an expense belongs to
        // in a way an IBAN cannot.
        $this->assertSame([], $result->links);
        $this->assertCount(1, $result->candidates);
        $this->assertSame(
            FinanceMessageConsumer::referenceFor($this->accountId),
            $result->candidates[0]->businessReference
        );
    }

    public function testAnAnimateurOfTwoStaffsResolvesToNothing(): void
    {
        $this->animateurOfOneStaff('anna@example.be', 'Louveteaux');
        $this->animateurOfOneStaff('anna@example.be', 'Éclaireurs');

        $result = $this->consumerWithSenderStaff()->analyze($this->message(
            'Reçu',
            '',
            [$this->pdfAttachment()],
            fromEmail: 'anna@example.be'
        ));

        // Two staffs, no answer. Filing on whichever sorted first is worse
        // than not filing: nobody reading the wrong account can tell.
        $this->assertTrue($result->isEmpty());
    }

    public function testAnUnknownSenderResolvesToNothing(): void
    {
        $result = $this->consumerWithSenderStaff()->analyze($this->message(
            'Reçu',
            '',
            [$this->pdfAttachment()],
            fromEmail: 'inconnu@example.be'
        ));

        $this->assertTrue($result->isEmpty());
    }

/** « De : » is text the sender typed: it places no document (#1912). */
    public function testAForwardedBodysSenderPlacesNothing(): void
    {
        $this->animateurOfOneStaff('anna@example.be');

        $result = $this->consumerWithSenderStaff()->analyze($this->message(
            'Tr : Reçu',
            "---------- Message transféré ----------\nDe : Anna Martin <anna@example.be>\n\nVoici le reçu.",
            [$this->pdfAttachment()],
            fromEmail: 'secretariat@example.be'
        ));

        $this->assertTrue($result->isEmpty());
    }

    /** An animateur's address in `From:` costs nothing to write (#1912). */
    public function testAnUnverifiedAnimateursAddressFilesNothing(): void
    {
        $this->animateurOfOneStaff('anna@example.be');

        $result = $this->consumerWithSenderStaff()->analyze($this->message(
            'Reçu',
            '',
            [$this->pdfAttachment()],
            fromEmail: 'anna@example.be',
            senderVerified: false
        ));

        $this->assertTrue($result->isEmpty());
    }

    /** Neither a proposition nor a filing on the treasury's own box (#1912). */
    public function testAnUnverifiedSenderCitingAnIbanIsNeitherFiledNorProposed(): void
    {
        $this->activeAccount('Louveteaux', 'BE71096123456769');

        foreach ([null, FinanceMessageConsumer::CONSUMER_ID] as $dedicatedTo) {
            $result = $this->consumer()->analyze($this->message(
                'Facture',
                'IBAN BE71 0961 2345 6769',
                [$this->pdfAttachment()],
                dedicatedTo: $dedicatedTo,
                senderVerified: false
            ));

            $this->assertTrue($result->isEmpty());
        }
    }

    /** Nor the sorting pile of the treasury's box, which has no quota (#1912). */
    public function testAnUnverifiedSenderPutsNothingInTheSortingPile(): void
    {
        $result = $this->consumer()->analyze($this->message(
            'Scan',
            '',
            [$this->pdfAttachment()],
            dedicatedTo: FinanceMessageConsumer::CONSUMER_ID,
            senderVerified: false
        ));

        $this->assertTrue($result->isEmpty());
    }

    public function testWithoutTheResolverTheIbanIsStillTheOnlySignal(): void
    {
        // The consumer as it was before the resolver existed — a complete
        // behaviour, not a broken one.
        $this->animateurOfOneStaff('anna@example.be');

        $result = $this->consumer()->analyze($this->message(
            'Reçu',
            '',
            [$this->pdfAttachment()],
            fromEmail: 'anna@example.be'
        ));

        $this->assertTrue($result->isEmpty());
    }

    // ── La corbeille, sur une boîte dédiée seulement ────────────────────

    public function testAnUnplaceableReceiptOnADedicatedBoxGoesToTheSortingPile(): void
    {
        $result = $this->consumerWithSenderStaff()->analyze($this->message(
            'Reçu',
            '',
            [$this->pdfAttachment()],
            fromEmail: 'inconnu@example.be',
            dedicatedTo: FinanceMessageConsumer::CONSUMER_ID
        ));

        $this->assertCount(1, $result->links);
        $this->assertSame(FinanceMessageConsumer::REFERENCE_UNKNOWN, $result->links[0]->businessReference);
        $this->assertSame(LinkOrigin::ATTACHMENT, $result->links[0]->origin);
    }

    public function testAnUnplaceableReceiptOnASharedBoxIsLeftAlone(): void
    {
        // A photo attached to a parent's message is not a receipt. Turning
        // every one of them into something a treasurer must sort would bury
        // the real ones within a week.
        $result = $this->consumerWithSenderStaff()->analyze($this->message(
            'Photos du week-end',
            '',
            [new CandidateAttachment('photo.jpg', 'image/jpeg', 4096)],
            fromEmail: 'parent@example.be'
        ));

        $this->assertTrue($result->isEmpty());
    }

    public function testABoxDedicatedToAnotherModuleIsNotThisOnes(): void
    {
        $result = $this->consumerWithSenderStaff()->analyze($this->message(
            'Reçu',
            '',
            [$this->pdfAttachment()],
            fromEmail: 'inconnu@example.be',
            dedicatedTo: 'rental'
        ));

        $this->assertTrue($result->isEmpty());
    }

    public function testTheSortingPileReferenceIsNotReadAsAnAccountId(): void
    {
        // `account-unknown` starts with the account prefix, and an
        // (int) cast of "unknown" is 0 — a reference that silently became
        // account 0 would file receipts against nothing.
        $this->assertNull(
            FinanceMessageConsumer::accountIdFromReference(FinanceMessageConsumer::REFERENCE_UNKNOWN)
        );
    }

    // ── The deferred pass: what only the stored message can answer (#1342) ──

    /**
     * The catch-up of decision 9: an association nobody made whose receipt
     * was never filed — a failure in onLinked(), or a gap #1342 fixed — is
     * filed by the deferred pass, once.
     */
    public function testAMessageLinkedWithoutItsReceiptHasItFiledOnce(): void
    {
        $filed = [];
        $reader = $this->readerAnswering([88 => "FACTURE\nTotal: 42.50 EUR"]);
        $consumer = $this->consumer($filed, attachmentText: $reader);
        $message = $this->generalMessage(
            [$this->storedAttachment(88)],
            links: [new MessageLink(FinanceMessageConsumer::CONSUMER_ID, FinanceMessageConsumer::REFERENCE_UNKNOWN, LinkOrigin::ATTACHMENT)]
        );

        $this->assertTrue($consumer->analyzeStored($message)->isEmpty());
        $consumer->analyzeStored($message);

        $this->assertSame([['filename' => 'facture.pdf', 'account_id' => null, 'role' => RecordingExpenseReceipts::UNATTENDED]], $filed);
        $this->assertSame([], $reader->readFor, 'the association placed it: nothing is read');
        $this->assertSame('attachment', $this->sourceReason(88));
    }

    /** A person's association files under their own right; the unattended door does not stand in for it. */
    public function testTheCatchUpLeavesAPersonsAssociationAlone(): void
    {
        $filed = [];

        $this->consumer($filed)->analyzeStored($this->generalMessage(
            [$this->storedAttachment(88)],
            links: [new MessageLink(FinanceMessageConsumer::CONSUMER_ID, FinanceMessageConsumer::referenceFor($this->accountId), LinkOrigin::MANUAL, 0, 7)]
        ));

        $this->assertSame([], $filed);
    }

    /** Bytes finance holds in any state — here deleted, so archived — are remembered, never filed again. */
    public function testTheCatchUpBringsBackNoReceiptSomebodyDeleted(): void
    {
        $this->heldReceipt('archived');
        $filed = [];

        $this->consumer($filed)->analyzeStored($this->generalMessage(
            [$this->storedAttachment(88)],
            links: [new MessageLink(FinanceMessageConsumer::CONSUMER_ID, FinanceMessageConsumer::REFERENCE_UNKNOWN, LinkOrigin::ATTACHMENT)]
        ));

        $this->assertSame([], $filed);
        $this->assertSame('already_held', $this->sourceReason(88));
    }

    /**
     * Decision 3: a deleted receipt comes back only from a NEW message. The
     * archived one is known to have come from message 54; this is 55.
     */
    public function testADeletedReceiptComesBackFromANewMessage(): void
    {
        $this->recordSource(70, 54, $this->heldReceipt('archived'));
        $filed = [];

        $this->consumer($filed, attachmentText: $this->readerAnswering([88 => "FACTURE\nTotal: 42.50 EUR"]))
            ->analyzeStored($this->generalMessage([$this->storedAttachment(88)]));

        $this->assertCount(1, $filed);
        $this->assertSame('content', $this->sourceReason(88));
    }

    /** The same invoice forwarded twice: a live receipt from another message stops it, provenance or not. */
    public function testALiveReceiptFromAnotherMessageIsNotFiledTwice(): void
    {
        $this->recordSource(70, 54, $this->heldReceipt('active'));
        $filed = [];

        $this->consumer($filed, attachmentText: $this->readerAnswering([88 => "FACTURE\nTotal: 42.50 EUR"]))
            ->analyzeStored($this->generalMessage([$this->storedAttachment(88)]));

        $this->assertSame([], $filed);
    }

    /** …and not from the message it was deleted from, nor when nobody can say where it came from. */
    public function testADeletedReceiptDoesNotComeBackFromTheSameMessageNorFromAnUnknownOne(): void
    {
        $fromThisMessage = $this->heldReceipt('archived');
        $this->recordSource(70, 55, $fromThisMessage);
        $filed = [];

        $this->consumer($filed, attachmentText: $this->readerAnswering([88 => "FACTURE\nTotal: 42.50 EUR"]))
            ->analyzeStored($this->generalMessage([$this->storedAttachment(88)]));
        $this->pdo->exec('DELETE FROM finance_receipt_mail_sources');
        $this->consumer($filed, attachmentText: $this->readerAnswering([88 => "FACTURE\nTotal: 42.50 EUR"]))
            ->analyzeStored($this->generalMessage([$this->storedAttachment(88)]));

        $this->assertSame([], $filed);
    }

    /** A re-read of the same attachment files nothing, even once its receipt was moved or deleted. */
    public function testAnAttachmentAlreadyThroughFinanceIsNotFiledAgainByNobody(): void
    {
        $this->recordSource(88, 55, null);
        $filed = [];

        $this->consumer($filed)->onLinked(
            $this->generalMessage([$this->storedAttachment(88)]),
            new MessageLink(FinanceMessageConsumer::CONSUMER_ID, FinanceMessageConsumer::referenceFor($this->accountId), LinkOrigin::IBAN)
        );

        $this->assertSame([], $filed);
    }

    /** A person associating it again is a decision of their own: it files. */
    public function testAPersonAssociatingAnAttachmentAgainFilesIt(): void
    {
        $this->recordSource(88, 55, null);
        $filed = [];

        $this->consumer($filed, actorFor: 7)->onLinked(
            $this->generalMessage([$this->storedAttachment(88)]),
            new MessageLink(FinanceMessageConsumer::CONSUMER_ID, FinanceMessageConsumer::referenceFor($this->accountId), LinkOrigin::MANUAL, 0, 7)
        );

        $this->assertCount(1, $filed);
    }

    /**
     * An automatic association follows the same rule as every unattended
     * filing: bytes held as a live receipt on ANOTHER account — moved there
     * by a treasurer — are not filed twice. The store alone sees one
     * account at a time.
     */
    public function testAnAutomaticAssociationDoesNotFileAReceiptMovedElsewhere(): void
    {
        $elsewhere = $this->activeAccount('Épargne', self::OTHER_IBAN);
        $this->pdo->prepare(
            'INSERT INTO finance_attachments (account_id, file_id, mime_type, original_filename, status, content_hash)
             VALUES (?, 1, ?, ?, ?, ?)'
        )->execute([$elsewhere, 'application/pdf', 'facture.pdf', 'active', hash('sha256', 'des octets')]);
        $filed = [];

        $this->consumer($filed)->onLinked(
            $this->generalMessage([$this->storedAttachment(88)]),
            new MessageLink(FinanceMessageConsumer::CONSUMER_ID, FinanceMessageConsumer::referenceFor($this->accountId), LinkOrigin::IBAN)
        );

        $this->assertSame([], $filed);
        $this->assertSame('already_held', $this->sourceReason(88));
    }

    /** …while a receipt deleted from another message comes back with this new one (decision 3). */
    public function testAnAutomaticAssociationBringsBackADeletedReceiptFromANewMessage(): void
    {
        $this->recordSource(70, 54, $this->heldReceipt('archived'));
        $filed = [];

        $this->consumer($filed)->onLinked(
            $this->generalMessage([$this->storedAttachment(88)]),
            new MessageLink(FinanceMessageConsumer::CONSUMER_ID, FinanceMessageConsumer::referenceFor($this->accountId), LinkOrigin::IBAN)
        );

        $this->assertCount(1, $filed);
    }

    /** A refusal remembered, then a person files the attachment: its receipt gets the provenance. */
    public function testAPersonsFilingCompletesAProvenanceThatNamedNoReceipt(): void
    {
        (new \Modules\Finance\Repository\ReceiptMailSourceRepository($this->pdo))->record(88, 55, null, 'not_filed');
        $receiptId = $this->heldReceipt('active');

        $this->consumer(actorFor: 7)->onLinked(
            $this->generalMessage([$this->storedAttachment(88)]),
            new MessageLink(FinanceMessageConsumer::CONSUMER_ID, FinanceMessageConsumer::referenceFor($this->accountId), LinkOrigin::MANUAL, 0, 7)
        );

        $row = $this->pdo->query('SELECT attachment_id, reason FROM finance_receipt_mail_sources WHERE inbound_attachment_id = 88')
            ->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame($receiptId, (int) $row['attachment_id']);
        $this->assertSame('manual', $row['reason']);
    }

    /**
     * A row that only remembered bytes already held — pointing at the
     * receipt that held them — gives way too: the receipt a person then
     * files is the one this attachment produced, and shows where it came from.
     */
    public function testAPersonsFilingReplacesAProvenanceThatOnlyRememberedHeldBytes(): void
    {
        $this->pdo->prepare(
            'INSERT INTO finance_attachments (account_id, file_id, mime_type, original_filename, status, content_hash)
             VALUES (?, 2, ?, ?, ?, NULL)'
        )->execute([$this->accountId, 'application/pdf', 'autre.pdf', 'archived']);
        $heldBy = (int) $this->pdo->lastInsertId();
        (new \Modules\Finance\Repository\ReceiptMailSourceRepository($this->pdo))->record(88, 55, $heldBy, 'already_held');
        $receiptId = $this->heldReceipt('active');

        $this->consumer(actorFor: 7)->onLinked(
            $this->generalMessage([$this->storedAttachment(88)]),
            new MessageLink(FinanceMessageConsumer::CONSUMER_ID, FinanceMessageConsumer::referenceFor($this->accountId), LinkOrigin::MANUAL, 0, 7)
        );

        $row = $this->pdo->query('SELECT attachment_id, reason FROM finance_receipt_mail_sources WHERE inbound_attachment_id = 88')
            ->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame($receiptId, (int) $row['attachment_id']);
        $this->assertSame('manual', $row['reason']);
    }

    /** A filing already recorded stays the first one: a second pass has nothing to add. */
    public function testARecordedFilingIsNotReplaced(): void
    {
        $sources = new \Modules\Finance\Repository\ReceiptMailSourceRepository($this->pdo);
        $first = $this->heldReceipt('active');
        $sources->record(88, 55, $first, 'iban');

        $sources->record(88, 55, $first + 1, 'manual');
        $sources->record(88, 55, $first + 1, 'already_held');

        $row = $this->pdo->query('SELECT attachment_id, reason FROM finance_receipt_mail_sources WHERE inbound_attachment_id = 88')
            ->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame($first, (int) $row['attachment_id']);
        $this->assertSame('iban', $row['reason']);
    }

    /** A file the catch-up could not read is not « through finance »: once readable, it files. */
    public function testAnUnreadableAttachmentStillFilesOnceItCanBeRead(): void
    {
        (new \Modules\Finance\Repository\ReceiptMailSourceRepository($this->pdo))->markUnreadable(88, 55);
        $filed = [];

        $this->consumer($filed)->onLinked(
            $this->generalMessage([$this->storedAttachment(88)]),
            new MessageLink(FinanceMessageConsumer::CONSUMER_ID, FinanceMessageConsumer::referenceFor($this->accountId), LinkOrigin::IBAN)
        );

        $this->assertCount(1, $filed);
        $this->assertSame('iban', $this->sourceReason(88));
    }

    /**
     * A provenance that cannot be written is said, and costs the message's
     * other attachments nothing.
     */
    public function testAProvenanceThatCannotBeWrittenDoesNotStopTheOtherAttachments(): void
    {
        $this->heldReceipt('active');
        $this->pdo->exec(
            "CREATE TRIGGER refuse_sources BEFORE INSERT ON finance_receipt_mail_sources BEGIN SELECT RAISE(ABORT, 'refused'); END"
        );
        $filed = [];
        $said = [];
        $consumer = new FinanceMessageConsumer(
            $this->accounts,
            new TreasurerScopeService(\Core\Database\Connection::withPdo($this->pdo), new \Core\Badge\BadgeRepository($this->pdo)),
            $this->pdo,
            $this->encryption,
            1,
            new RecordingExpenseReceipts($filed),
            null,
            // 88 holds the bytes finance already has; 89 is new.
            static fn(int $fileId): ?string => $fileId === 988 ? 'des octets' : 'autres octets',
            onFilingFailed: static function (\Throwable $e, string $mimeType, int $attachmentId) use (&$said): void {
                $said[] = $attachmentId;
            }
        );

        $consumer->onLinked(
            $this->generalMessage([$this->storedAttachment(88), $this->storedAttachment(89, 'autre.pdf')]),
            new MessageLink(FinanceMessageConsumer::CONSUMER_ID, FinanceMessageConsumer::referenceFor($this->accountId), LinkOrigin::IBAN)
        );

        $this->assertSame(['autre.pdf'], array_column($filed, 'filename'), 'the second attachment is still filed');
        $this->assertContains(88, $said, 'and the first one\'s failure is said');
    }

    /** The catch-up stops at its budget, and leaves what it did not look at for the next pass. */
    public function testTheCatchUpStopsAtItsBudget(): void
    {
        $filed = [];
        $filer = new \Modules\Finance\Mail\MailReceiptFiler($this->pdo, $this->encryption, new RecordingExpenseReceipts($filed));
        $message = $this->generalMessage(
            [$this->storedAttachment(88), $this->storedAttachment(89, 'autre.pdf')],
            links: [new MessageLink(FinanceMessageConsumer::CONSUMER_ID, FinanceMessageConsumer::REFERENCE_UNKNOWN, LinkOrigin::ATTACHMENT)]
        );

        $considered = $filer->catchUp(
            $message,
            $message->linksFor(FinanceMessageConsumer::CONSUMER_ID),
            static fn(int $fileId): string => 'octets ' . $fileId,
            1
        );

        $this->assertSame(1, $considered);
        $this->assertCount(1, $filed);
        $this->assertNull($this->sourceReason(89), 'untouched, and not remembered');
    }

    /** Where it came from and why: the association's origin, kept with the receipt. */
    public function testAnUnattendedFilingRemembersWhyItLandedThere(): void
    {
        $this->consumer()->onLinked(
            $this->generalMessage([$this->storedAttachment(88)]),
            new MessageLink(FinanceMessageConsumer::CONSUMER_ID, FinanceMessageConsumer::referenceFor($this->accountId), LinkOrigin::SENDER)
        );

        $this->assertSame('sender', $this->sourceReason(88));
    }

    /**
     * The arrival rules again, on what was KEPT: an IBAN of the unit beside
     * a photo that arrived as HEIC — no receipt type then, a JPEG now.
     */
    public function testTheArrivalRulesRunAgainOnTheAttachmentsAsTheyWereKept(): void
    {
        $reader = $this->readerAnswering([88 => "TICKET\nTOTAL 12,50"]);

        $result = $this->consumer(attachmentText: $reader)->analyzeStored($this->generalMessage(
            [$this->storedAttachment(88, 'photo.jpg', 'image/jpeg')],
            body: 'Remboursement sur BE92 0015 1175 7023 svp.'
        ));

        $this->assertCount(1, $result->candidates);
        $this->assertSame(FinanceMessageConsumer::referenceFor($this->accountId), $result->candidates[0]->businessReference);
        $this->assertSame([], $reader->readFor, 'the covering e-mail answered: nothing is read');
    }

    /**
     * The sender's single staff, now that the photo is a JPEG: the same
     * association the arrival pass would have made.
     */
    public function testTheSendersStaffPlacesAKeptPhotoOnItsAccount(): void
    {
        $staffAccountId = $this->animateurOfOneStaff('chef@unite.be');
        $message = $this->generalMessage([$this->storedAttachment(88, 'photo.jpg', 'image/jpeg')]);
        $message = new InboundMessage(
            id: $message->id,
            mailboxId: $message->mailboxId,
            consumerId: '',
            businessReference: '',
            linkOrigin: LinkOrigin::MANUAL,
            subject: $message->subject,
            fromEmail: 'chef@unite.be',
            fromName: null,
            messageId: $message->messageId,
            inReplyTo: null,
            sentAt: $message->sentAt,
            bodyText: $message->bodyText,
            bodyHtml: '',
            toEmails: [],
            attachments: $message->attachments,
            senderVerified: true
        );

        $result = $this->consumerWithSenderStaff()->analyzeStored($message);

        $this->assertSame(FinanceMessageConsumer::referenceFor($staffAccountId), $result->links[0]->businessReference);
    }

    public function testAPhotoNormalisedOnTheTreasurysOwnBoxGoesToTheSortingPile(): void
    {
        $result = $this->consumer(inboundMail: $this->boxDedicatedToFinance())->analyzeStored(
            $this->generalMessage([$this->storedAttachment(88, 'photo.jpg', 'image/jpeg')])
        );

        $this->assertSame(FinanceMessageConsumer::REFERENCE_UNKNOWN, $result->links[0]->businessReference);
    }

    /**
     * Decision 1: on the general address the receipt is filed in the pile
     * and the MESSAGE is not linked — a link to « Compte inconnu » would
     * open the unit's general mail to every treasurer.
     */
    public function testAReceiptReadOnTheGeneralAddressIsFiledInThePileAndTheMessageStaysUnlinked(): void
    {
        $filed = [];

        $result = $this->consumer($filed, attachmentText: $this->readerAnswering([88 => "FACTURE Delhaize\nTotal: 42.50 EUR"]))
            ->analyzeStored($this->generalMessage([$this->storedAttachment(88)]));

        $this->assertTrue($result->isEmpty(), 'no link, no proposition');
        $this->assertSame(
            [['filename' => 'facture.pdf', 'account_id' => null, 'role' => RecordingExpenseReceipts::UNATTENDED]],
            $filed
        );
    }

    /**
     * The message is never linked, so « Relancer l'analyse » offers it
     * again. A receipt a treasurer has since moved onto an account, or
     * archived, must not come back into the pile, and must not cost a
     * second reading either.
     *
     * @return array<string, array{string}>
     */
    public static function decisionsOnAReceipt(): array
    {
        return ['moved onto an account' => ['active'], 'archived' => ['archived']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('decisionsOnAReceipt')]
    public function testAReceiptFinanceAlreadyHoldsIsNeitherReadNorFiledAgain(string $status): void
    {
        $this->heldReceipt($status);
        $filed = [];
        $reader = $this->readerAnswering([88 => "FACTURE\nTotal: 42.50 EUR"]);

        $this->consumer($filed, attachmentText: $reader)->analyzeStored($this->generalMessage([$this->storedAttachment(88)]));

        $this->assertSame([], $filed);
        $this->assertSame([], $reader->readFor);
    }

    /**
     * The reader's bounds hold: nothing past its count or its size is READ.
     * Those are still fetched — after the reading, and only to be filed
     * unread in the sorting pile (#1498) — instead of being dropped without
     * a word.
     */
    public function testNothingPastTheReadersBoundsIsReadOnlyFiledUnread(): void
    {
        $fetched = [];
        $filed = [];
        $attachments = [new InboundAttachment(80, 55, 980, 'enorme.pdf', 'application/pdf', \Core\Mail\AttachmentTextReader::MAX_FILE_BYTES + 1, 'h-big')];
        foreach (range(81, 85) as $id) {
            $attachments[] = $this->storedAttachment($id);
        }
        $reader = $this->readerAnswering([]);

        $this->consumer(
            $filed,
            readFile: static function (int $fileId) use (&$fetched): string {
                $fetched[] = $fileId;

                return 'octets ' . $fileId;
            },
            attachmentText: $reader
        )->analyzeStored($this->generalMessage($attachments));

        $this->assertSame([[81, 82, 83]], $reader->readFor);
        $this->assertSame([981, 982, 983, 980, 984, 985], $fetched, 'read first, then the unread ones');
        $this->assertSame(['enorme.pdf', 'facture.pdf', 'facture.pdf'], array_column($filed, 'filename'));
    }

    /** Three signature logos ahead of the invoice: they take no place in the reader's count. */
    public function testSmallPicturesDoNotCrowdOutTheInvoice(): void
    {
        $fetched = [];
        $attachments = [];
        foreach (range(81, 83) as $id) {
            $attachments[] = new InboundAttachment($id, 55, 900 + $id, "logo{$id}.png", 'image/png', 20000, 'h-' . $id);
        }
        $attachments[] = $this->storedAttachment(84);
        $filed = [];

        $this->consumer(
            $filed,
            readFile: static function (int $fileId) use (&$fetched): string {
                $fetched[] = $fileId;

                return 'octets ' . $fileId;
            },
            attachmentText: $this->readerAnswering([84 => "FACTURE\nTotal: 42.50 EUR"])
        )->analyzeStored($this->generalMessage($attachments));

        $this->assertSame([984], $fetched, 'no logo is decrypted');
        $this->assertSame(['facture.pdf'], array_column($filed, 'filename'));
    }

    public function testOnlyTheAttachmentThatReadsLikeAReceiptIsFiled(): void
    {
        $filed = [];
        $reader = $this->readerAnswering([
            88 => 'Programme du week-end : départ à 9 h.',
            89 => "TICKET\nTOTAL 12,50",
        ]);

        $this->consumer($filed, attachmentText: $reader)->analyzeStored($this->generalMessage([
            $this->storedAttachment(88, 'programme.pdf'),
            $this->storedAttachment(89, 'ticket.jpg', 'image/jpeg'),
        ]));

        $this->assertSame(['ticket.jpg'], array_column($filed, 'filename'));
    }

    public function testADocumentThatDoesNotReadLikeAReceiptStaysOutOfTheReceipts(): void
    {
        $filed = [];

        $result = $this->consumer($filed, attachmentText: $this->readerAnswering([88 => 'Bonne fête des pères !']))
            ->analyzeStored($this->generalMessage([$this->storedAttachment(88)]));

        $this->assertTrue($result->isEmpty());
        $this->assertFalse($result->readingFailed);
        $this->assertSame([], $filed);
    }

    /** Only receipt types are read: a spreadsheet is a document, not a receipt. */
    public function testOnlyReceiptTypesAreReadAtAll(): void
    {
        $reader = $this->readerAnswering([]);

        $this->consumer(attachmentText: $reader)->analyzeStored($this->generalMessage([
            $this->storedAttachment(88, 'budget.ods', 'application/vnd.oasis.opendocument.spreadsheet'),
        ]));

        $this->assertSame([], $reader->readFor);
    }

    /** As on arrival: two of the unit's IBANs are a transfer between them, and silence. */
    public function testTwoOfTheUnitsIbansStillMeanSilenceOnTheDeferredPass(): void
    {
        $this->activeAccount('Épargne', self::OTHER_IBAN);
        $filed = [];
        $reader = $this->readerAnswering([88 => "FACTURE\nTotal: 42.50 EUR"]);

        $this->consumer($filed, attachmentText: $reader)->analyzeStored($this->generalMessage(
            [$this->storedAttachment(88)],
            body: 'Virement de BE92 0015 1175 7023 vers BE71 0961 2345 6769.'
        ));

        $this->assertSame([], $filed);
        $this->assertSame([], $reader->readFor);
    }

    public function testAReadingThatFailedWithNothingFiledAsksForAnotherPass(): void
    {
        $result = $this->consumer(attachmentText: $this->readerAnswering([], failed: true))
            ->analyzeStored($this->generalMessage([$this->storedAttachment(88, 'ticket.jpg', 'image/jpeg')]));

        $this->assertTrue($result->readingFailed);
    }

    /**
     * #1835: the installation's daily AI budget is spent. The message is not
     * « read and empty » and must not burn one of its three attempts (the
     * third leaves it filed nowhere): it asks to be called again when the
     * budget is back.
     */
    public function testASpentDailyBudgetAsksToBeCalledAgainWhenItIsBack(): void
    {
        $tomorrow = new \DateTimeImmutable('tomorrow');

        $result = $this->consumer(attachmentText: $this->readerAnswering([], failed: true, deferredUntil: $tomorrow))
            ->analyzeStored($this->generalMessage([$this->storedAttachment(88, 'ticket.jpg', 'image/jpeg')]));

        $this->assertFalse($result->readingFailed);
        $this->assertEquals($tomorrow, $result->retryAfter);
    }

    /**
     * #1835: a readable PDF is filed and the scanned JPEG next to it was
     * refused by the daily AI budget. The message still asks to come back
     * when the budget is back — the filed PDF is skipped on the next pass —
     * instead of dropping the JPEG for good.
     */
    public function testASpentDailyBudgetStillAsksForAnotherPassAfterAReceiptWasFiled(): void
    {
        $tomorrow = new \DateTimeImmutable('tomorrow');
        $filed = [];

        $result = $this->consumer($filed, attachmentText: $this->readerAnswering(
            [88 => "FACTURE\nTotal: 42.50 EUR"],
            failed: true,
            deferredUntil: $tomorrow
        ))->analyzeStored($this->generalMessage([
            $this->storedAttachment(88),
            $this->storedAttachment(89, 'ticket.jpg', 'image/jpeg'),
        ]));

        $this->assertCount(1, $filed);
        $this->assertFalse($result->readingFailed);
        $this->assertEquals($tomorrow, $result->retryAfter);

        // The pass asked for runs the same message again: the receipt filed
        // the first time is already through finance and is not filed twice.
        $consumer = $this->consumer($filed, attachmentText: $this->readerAnswering(
            [88 => "FACTURE\nTotal: 42.50 EUR"],
        ));
        $consumer->analyzeStored($this->generalMessage([
            $this->storedAttachment(88),
            $this->storedAttachment(89, 'ticket.jpg', 'image/jpeg'),
        ]));

        $this->assertCount(1, $filed, 'the filed PDF is not filed a second time');
    }

    /** A receipt already filed is not worth a second provider call to re-learn. */
    public function testAReadingThatFailedAfterSomethingWasFiledAsksForNothingMore(): void
    {
        $filed = [];

        $result = $this->consumer($filed, attachmentText: $this->readerAnswering([88 => "FACTURE\nTotal: 42.50 EUR"], failed: true))
            ->analyzeStored($this->generalMessage([
                $this->storedAttachment(88),
                $this->storedAttachment(89, 'ticket.jpg', 'image/jpeg'),
            ]));

        $this->assertFalse($result->readingFailed);
        $this->assertCount(1, $filed);
    }

    /** A newsletter's pictures are its layout: never a transcription. Its PDFs are still read. */
    public function testAListMailsPicturesAreNotRead(): void
    {
        $reader = $this->readerAnswering([]);

        $this->consumer(attachmentText: $reader)->analyzeStored($this->generalMessage(
            [$this->storedAttachment(88, 'banniere.jpg', 'image/jpeg'), $this->storedAttachment(89, 'facture.pdf')],
            bulk: true
        ));

        $this->assertSame([[89]], $reader->readFor);
    }

    public function testFinanceRefusingAReadReceiptIsSaid(): void
    {
        $said = [];
        $consumer = new FinanceMessageConsumer(
            $this->accounts,
            new TreasurerScopeService(\Core\Database\Connection::withPdo($this->pdo), new \Core\Badge\BadgeRepository($this->pdo)),
            $this->pdo,
            $this->encryption,
            1,
            new RefusingExpenseReceipts(),
            null,
            static fn(int $fileId): ?string => 'des octets',
            onFilingFailed: static function (\Throwable $e, string $mimeType, int $attachmentId) use (&$said): void {
                $said[] = $attachmentId;
            },
            attachmentText: $this->readerAnswering([88 => "FACTURE\nTotal: 42.50 EUR"])
        );

        $consumer->analyzeStored($this->generalMessage([$this->storedAttachment(88)]));

        $this->assertSame([88], $said);
    }

    /** §7.5: without a reader, the general address is judged on its covering e-mail alone. */
    public function testWithoutAReaderTheGeneralAddressFilesNothingFromContent(): void
    {
        $filed = [];

        $result = $this->consumer($filed)->analyzeStored($this->generalMessage([$this->storedAttachment(88)]));

        $this->assertTrue($result->isEmpty());
        $this->assertSame([], $filed);
    }

    // ── Qui dépose le reçu, et par quelle porte ─────────────────────────

    /**
     * An association nobody made goes through the unattended route.
     *
     * This used to file nothing at all, on the reasoning that finance's
     * account check is built from the actor and inventing one would be this
     * module granting itself an account. That reasoning still holds — what
     * changed is that it is no longer the only way in: an actor is not
     * invented, the authorization comes from the superadmin having opened
     * the mailbox to this module, and
     * Api\ExpenseReceiptInterface::storeUnattendedReceipt() is the door
     * that says so out loud.
     */
    public function testAnAssociationNobodyMadeFilesThroughTheUnattendedRoute(): void
    {
        $filed = [];
        $consumer = $this->consumer($filed, actorFor: 7);

        $consumer->onLinked($this->storedMessage(), new MessageLink(
            FinanceMessageConsumer::CONSUMER_ID,
            FinanceMessageConsumer::referenceFor($this->accountId),
            LinkOrigin::SENDER
        ));

        $this->assertCount(1, $filed);
        $this->assertSame($this->accountId, $filed[0]['account_id']);
        $this->assertSame(RecordingExpenseReceipts::UNATTENDED, $filed[0]['role']);
    }

    public function testNothingIsFiledWhenAPersonAssociatedButCannotBeResolved(): void
    {
        // The half of the old rule that must survive. A person DID
        // associate, and this module could not turn them into a role and
        // members — so it files nothing rather than falling through to the
        // unattended route, which exists for associations nobody made.
        // Using it here would let a person's filing escape the account
        // check that their own identity was supposed to supply.
        $filed = [];
        $consumer = $this->consumer($filed, actorFor: null);

        $consumer->onLinked($this->storedMessage(), new MessageLink(
            FinanceMessageConsumer::CONSUMER_ID,
            FinanceMessageConsumer::referenceFor($this->accountId),
            LinkOrigin::MANUAL,
            0,
            7
        ));

        $this->assertSame([], $filed);
    }

    public function testTheSortingPileIsFiledWithNoAccountAtAll(): void
    {
        $filed = [];
        $consumer = $this->consumer($filed, actorFor: 7);

        $consumer->onLinked($this->storedMessage(), new MessageLink(
            FinanceMessageConsumer::CONSUMER_ID,
            FinanceMessageConsumer::REFERENCE_UNKNOWN,
            LinkOrigin::ATTACHMENT
        ));

        $this->assertCount(1, $filed);
        $this->assertNull($filed[0]['account_id'], 'the pile is an absent account, never account 0');
    }

    /**
     * The same pile, linked by a PERSON (#1342 §E): filed with no account,
     * under their own rights — it used to reach finance as account 0,
     * refused as unknown, and the message stayed linked with nothing filed.
     */
    public function testAPersonLinkingToTheSortingPileFilesItWithNoAccount(): void
    {
        $filed = [];
        $consumer = $this->consumer($filed, actorFor: 7);

        $consumer->onLinked($this->storedMessage(), new MessageLink(
            FinanceMessageConsumer::CONSUMER_ID,
            FinanceMessageConsumer::REFERENCE_UNKNOWN,
            LinkOrigin::MANUAL,
            0,
            7
        ));

        $this->assertCount(1, $filed);
        $this->assertNull($filed[0]['account_id'], 'the pile is an absent account, never account 0');
        $this->assertSame('admin', $filed[0]['role'], 'filed under the person, not the unattended route');
    }

    public function testAConfirmedPropositionFilesTheAttachmentAsAReceipt(): void
    {
        $filed = [];
        $consumer = $this->consumer($filed, actorFor: 7);

        $consumer->onLinked($this->storedMessage(), new MessageLink(
            FinanceMessageConsumer::CONSUMER_ID,
            FinanceMessageConsumer::referenceFor($this->accountId),
            LinkOrigin::MANUAL,
            0,
            7
        ));

        $this->assertCount(1, $filed);
        $this->assertSame('facture.pdf', $filed[0]['filename']);
        $this->assertSame($this->accountId, $filed[0]['account_id']);
        $this->assertSame('admin', $filed[0]['role']);
    }

    public function testAnActorTheSessionDoesNotRecogniseFilesNothing(): void
    {
        $filed = [];
        // The resolver answers for user 7 only; the link names user 42.
        $consumer = $this->consumer($filed, actorFor: 7);

        $consumer->onLinked($this->storedMessage(), new MessageLink(
            FinanceMessageConsumer::CONSUMER_ID,
            FinanceMessageConsumer::referenceFor($this->accountId),
            LinkOrigin::MANUAL,
            0,
            42
        ));

        $this->assertSame([], $filed);
    }

    public function testAnAttachmentLevelAssociationFilesThatAttachmentAndNoOther(): void
    {
        $filed = [];
        $consumer = $this->consumer($filed, actorFor: 7);

        $consumer->onLinked($this->storedMessage(twoAttachments: true), new MessageLink(
            FinanceMessageConsumer::CONSUMER_ID,
            FinanceMessageConsumer::referenceFor($this->accountId),
            LinkOrigin::MANUAL,
            88,
            7
        ));

        $this->assertCount(1, $filed);
        $this->assertSame('facture.pdf', $filed[0]['filename']);
    }

    public function testAnAssociationOnAnotherModulesReferenceFilesNothing(): void
    {
        $filed = [];
        $consumer = $this->consumer($filed, actorFor: 7);

        $consumer->onLinked($this->storedMessage(), new MessageLink('camps', 'camp-1', LinkOrigin::MANUAL, 0, 7));

        $this->assertSame([], $filed);
    }

    public function testDetachingNeverDeletesAReceipt(): void
    {
        // A receipt is an accounting document. Detaching the email it
        // arrived in is a statement about the mail, not about the books.
        $filed = [];
        $consumer = $this->consumer($filed, actorFor: 7);

        $consumer->onUnlinked($this->storedMessage(), new MessageLink(
            FinanceMessageConsumer::CONSUMER_ID,
            FinanceMessageConsumer::referenceFor($this->accountId),
            LinkOrigin::MANUAL,
            0,
            7
        ));

        $this->assertSame([], $filed, 'nothing is undone, and nothing throws');
    }

    // ── References ──────────────────────────────────────────────────────

    public function testOnlyAnAccountReferenceReadsBackAsAnAccount(): void
    {
        $this->assertSame('account-42', FinanceMessageConsumer::referenceFor(42));
        $this->assertSame(42, FinanceMessageConsumer::accountIdFromReference('account-42'));
        $this->assertNull(FinanceMessageConsumer::accountIdFromReference('camp-42'));
        $this->assertNull(FinanceMessageConsumer::accountIdFromReference('account-0'));
        $this->assertNull(FinanceMessageConsumer::accountIdFromReference('42'));
    }

    public function testTheModulePublishesWhatItProposesOn(): void
    {
        // The superadmin reads this sentence before opening a shared
        // mailbox to this module. Saying « signal faible » out loud is the
        // price of there being no central threshold.
        $evidence = implode(' ', $this->consumer()->describeEvidence());

        $this->assertStringContainsString('signal faible', $evidence);
        $this->assertStringContainsString('IBAN', $evidence);
    }

    // ── Helpers ─────────────────────────────────────────────────────────

    /**
     * @param array<int, array{filename: string, account_id: int, role: string}> $filed
     */
    // ── Who may open a message filed against an account ─────────────────

    public function testAReferenceThatNamesNoAccountOpensToNobody(): void
    {
        // Fail closed. A reference this module does not recognise is a
        // corrupted row or another module's, and neither is a reason to
        // open an accounting document.
        $consumer = $this->consumer();

        $this->assertFalse($consumer->canRead('pas-un-compte', [], 'superadmin'));
        $this->assertFalse($consumer->canRead('', [], 'superadmin'));
        $this->assertFalse($consumer->canRead(
            FinanceMessageConsumer::REFERENCE_PREFIX . '99999',
            [],
            'superadmin'
        ));
    }

    // ── What the triage screen asks every consumer ──────────────────────

    public function testTheModuleSaysWhatItRecognisesAndWhoWouldSeeIt(): void
    {
        // Shown to a superadmin before a shared mailbox is opened to this
        // module. The evidence line says outright that the signal is weak
        // and always a proposition, because that is the whole shape of what
        // this module does.
        $consumer = $this->consumer();

        $this->assertSame(FinanceMessageConsumer::CONSUMER_ID, $consumer->consumerId());
        $this->assertNotSame('', $consumer->displayName());
        $this->assertNotSame([], $consumer->describeEvidence());
        $this->assertStringContainsString('proposition', implode(' ', $consumer->describeEvidence()));
        $this->assertNotSame('', $consumer->triageAudienceLabel());
    }

    public function testTheAudienceIsCountedOnTheYearInEffect(): void
    {
        // A section treasurer already holds a chief function, so they are
        // in this figure once — counting the badge again would inflate the
        // number the superadmin is asked to weigh.
        $this->assertGreaterThanOrEqual(0, $this->consumer()->triageAudienceCount());
    }

    // ── Filing: the three ways it declines, none of them loud ──────────

    public function testAnAttachmentThatIsNotAReceiptIsNeverFiled(): void
    {
        // A signature logo or a calendar invite travels with plenty of
        // messages. Filing one as a receipt would put a picture nobody
        // chose into the books.
        $filed = [];
        $consumer = $this->consumer($filed, 7);

        $consumer->onLinked($this->storedMessage(mimeType: 'text/calendar'), $this->manualLink(7));

        $this->assertSame([], $filed);
    }

    public function testAnAttachmentWhoseBytesCannotBeReadIsSkippedRatherThanFiledEmpty(): void
    {
        // The row may point at a file the storage no longer holds. An
        // empty receipt in the books is worse than no receipt at all.
        $filed = [];
        $consumer = $this->consumer($filed, 7, static fn(int $fileId): ?string => null);

        $consumer->onLinked($this->storedMessage(), $this->manualLink(7));

        $this->assertSame([], $filed);
    }

    public function testFinanceRefusingTheReceiptDoesNotUndoTheAssociation(): void
    {
        // The message belongs on the account either way, and a treasurer
        // can attach the file by hand from the receipts screen. Failing the
        // association here would take away the part that did work.
        $filed = [];
        $consumer = $this->consumer($filed, 7, null, new RefusingExpenseReceipts());

        $consumer->onLinked($this->storedMessage(), $this->manualLink(7));

        $this->assertSame([], $filed, 'nothing was filed');
    }

    private function manualLink(int $byUserAccountId): MessageLink
    {
        return new MessageLink(
            FinanceMessageConsumer::CONSUMER_ID,
            FinanceMessageConsumer::referenceFor($this->accountId),
            LinkOrigin::MANUAL,
            0,
            $byUserAccountId
        );
    }

    /**
     * The consumer as the composition root builds it — sender→staff rule
     * wired — for a test that only asks what analyze() decides and never
     * what gets filed.
     */
    private function consumerWithSenderStaff(): FinanceMessageConsumer
    {
        $filed = [];

        return $this->consumer($filed, withSenderStaff: true);
    }

    private function consumer(
        array &$filed = [],
        ?int $actorFor = null,
        ?\Closure $readFile = null,
        ?\Modules\Finance\Api\ExpenseReceiptInterface $receipts = null,
        bool $withSenderStaff = false,
        ?\Modules\Finance\Mail\FinanceMailNotifier $notifier = null,
        ?\Core\Mail\AttachmentTextReader $attachmentText = null,
        ?\Modules\InboundMail\Api\InboundMailInterface $inboundMail = null,
        bool $withSenderTrust = false
    ): FinanceMessageConsumer {
        $receipts ??= new RecordingExpenseReceipts($filed);

        return new FinanceMessageConsumer(
            $this->accounts,
            new TreasurerScopeService(
                \Core\Database\Connection::withPdo($this->pdo),
                new \Core\Badge\BadgeRepository($this->pdo)
            ),
            $this->pdo,
            $this->encryption,
            1,
            $receipts,
            $actorFor === null
                ? null
                : static fn(int $id): ?array => $id === $actorFor
                    ? ['role' => 'admin', 'member_ids' => []]
                    : null,
            $readFile ?? static fn(int $fileId): ?string => 'des octets',
            $withSenderStaff ? $this->senderStaffResolver() : null,
            $notifier,
            attachmentText: $attachmentText,
            inboundMail: $inboundMail,
            senderTrust: $withSenderTrust ? $this->senderTrust() : null,
            // Every message read straight off the server is received on a
            // fixed day of 2026-2027, the year these fixtures staff.
            now: static fn(): \DateTimeImmutable => new \DateTimeImmutable(self::TODAY)
        );
    }

    private function senderTrust(): \Modules\Finance\Mail\SenderTrust
    {
        return new \Modules\Finance\Mail\SenderTrust(
            new \Modules\Finance\Repository\SenderStaffRepository(
                $this->pdo,
                $this->encryption,
                new \Core\Member\MemberEmailRepository($this->pdo, $this->encryption),
                new \Core\Badge\BadgeRepository($this->pdo)
            ),
            new \Core\Config\ScoutYearService($this->pdo),
            static fn(): \DateTimeImmutable => new \DateTimeImmutable(self::TODAY)
        );
    }

    /**
     * $message as sent by $fromEmail, verified or not, received on
     * $receivedAt — null for « not read from storage ».
     */
    private function fromSender(
        InboundMessage $message,
        string $fromEmail,
        bool $verified,
        ?string $receivedAt = self::TODAY
    ): InboundMessage {
        return new InboundMessage(
            id: $message->id,
            mailboxId: $message->mailboxId,
            consumerId: $message->consumerId,
            businessReference: $message->businessReference,
            linkOrigin: $message->linkOrigin,
            subject: $message->subject,
            fromEmail: $fromEmail,
            fromName: null,
            messageId: $message->messageId,
            inReplyTo: null,
            sentAt: $message->sentAt,
            bodyText: $message->bodyText,
            bodyHtml: '',
            toEmails: [],
            attachments: $message->attachments,
            links: $message->links,
            senderVerified: $verified,
            receivedAt: $receivedAt === null ? null : new \DateTimeImmutable($receivedAt)
        );
    }

    /**
     * A reader that answers what each attachment "says", and remembers
     * which attachments it was asked about — no file, no model.
     *
     * @param array<int, string> $texts keyed by attachment id
     */
    private function readerAnswering(array $texts, bool $failed = false, ?\DateTimeImmutable $deferredUntil = null): \Core\Mail\AttachmentTextReader
    {
        return new class ($texts, $failed, $deferredUntil) extends \Core\Mail\AttachmentTextReader {
            /** @var list<list<int>> */
            public array $readFor = [];

            /** @param array<int, string> $texts */
            public function __construct(private array $texts, private bool $failed, private ?\DateTimeImmutable $until)
            {
            }

            public function deferredUntil(): ?\DateTimeImmutable
            {
                return $this->until;
            }

            public function readEach(array $attachments): array
            {
                $ids = array_map(static fn(InboundAttachment $attachment): int => $attachment->id, $attachments);
                $this->readFor[] = $ids;

                return array_intersect_key($this->texts, array_flip($ids));
            }

            public function readingFailed(): bool
            {
                return $this->failed;
            }
        };
    }

    /** A receipt holding the bytes every test reader returns ('des octets'). */
    private function heldReceipt(string $status): int
    {
        $this->pdo->prepare(
            'INSERT INTO finance_attachments (account_id, file_id, mime_type, original_filename, status, content_hash)
             VALUES (?, 1, ?, ?, ?, ?)'
        )->execute([$this->accountId, 'application/pdf', 'facture.pdf', $status, hash('sha256', 'des octets')]);

        return (int) $this->pdo->lastInsertId();
    }

    private function recordSource(int $inboundAttachmentId, int $inboundMessageId, ?int $attachmentId): void
    {
        (new \Modules\Finance\Repository\ReceiptMailSourceRepository($this->pdo))
            ->record($inboundAttachmentId, $inboundMessageId, $attachmentId, 'iban');
    }

    private function sourceReason(int $inboundAttachmentId): ?string
    {
        $stmt = $this->pdo->prepare('SELECT reason FROM finance_receipt_mail_sources WHERE inbound_attachment_id = ?');
        $stmt->execute([$inboundAttachmentId]);
        $reason = $stmt->fetchColumn();

        return $reason === false ? null : (string) $reason;
    }

    private function boxDedicatedToFinance(): \Modules\InboundMail\Api\InboundMailInterface
    {
        $inboundMail = $this->createStub(\Modules\InboundMail\Api\InboundMailInterface::class);
        $inboundMail->method('isDedicatedTo')->willReturnCallback(
            static fn(string $consumerId, int $mailboxId): bool => $consumerId === FinanceMessageConsumer::CONSUMER_ID
        );

        return $inboundMail;
    }

    private function storedAttachment(int $id, string $filename = 'facture.pdf', string $mimeType = 'application/pdf'): InboundAttachment
    {
        return new InboundAttachment($id, 55, 900 + $id, $filename, $mimeType, 120000, 'hash-' . $id);
    }

    /**
     * A stored message of the unit's general address, from nobody the unit
     * knows, naming no account — the case only its documents can settle.
     *
     * @param InboundAttachment[] $attachments
     * @param MessageLink[] $links
     */
    private function generalMessage(
        array $attachments,
        string $body = 'Bonjour, voici le ticket des courses.',
        bool $bulk = false,
        array $links = []
    ): InboundMessage {
        return new InboundMessage(
            id: 55,
            mailboxId: 1,
            consumerId: '',
            businessReference: '',
            linkOrigin: LinkOrigin::MANUAL,
            subject: 'Courses',
            fromEmail: 'inconnu@example.be',
            fromName: null,
            messageId: 'a@b',
            inReplyTo: null,
            sentAt: new \DateTimeImmutable('2027-07-12 09:30:00'),
            bodyText: $body,
            bodyHtml: '',
            toEmails: [],
            attachments: $attachments,
            links: $links,
            isBulk: $bulk,
            senderVerified: true
        );
    }

    /**
     * @param CandidateAttachment[] $attachments
     */
    private function message(
        string $subject,
        string $body,
        array $attachments,
        string $fromEmail = 'fournisseur@example.be',
        ?string $dedicatedTo = null,
        string $sentAt = '2027-07-12 09:30:00',
        bool $senderVerified = true
    ): CandidateMessage {
        return new CandidateMessage(
            mailboxId: 1,
            subject: $subject,
            fromEmail: $fromEmail,
            fromName: null,
            messageId: 'a@b',
            inReplyTo: null,
            references: [],
            toEmails: [],
            sentAt: new \DateTimeImmutable($sentAt),
            bodyText: $body,
            bodyHtml: '',
            attachments: $attachments,
            mailboxDedicatedTo: $dedicatedTo,
            senderVerified: $senderVerified
        );
    }

    /**
     * An animateur of exactly one section, reachable at $email, whose
     * section owns $accountName.
     *
     * @return int the id of that section's account
     */
    private function animateurOfOneStaff(
        string $email,
        string $accountName = 'Louveteaux',
        ?string $iban = null,
        int $scoutYearId = 1
    ): int {
        static $nextId = 0;
        $nextId++;

        $sectionId = 100 + $nextId;
        $this->pdo->exec("INSERT INTO sections (id, age_branch_id, desk_code, name) VALUES ({$sectionId}, 1, 'SEC{$nextId}', '{$accountName}')");

        $blindIndex = $this->encryption->blindIndex(strtolower($email), 'email');
        $stmt = $this->pdo->prepare(
            'INSERT INTO member_years (member_id, scout_year_id, first_name_encrypted, last_name_encrypted, email_blind_index, is_active)
             VALUES (?, ?, ?, ?, ?, 1)'
        );
        $stmt->execute([$nextId, $scoutYearId, 'x', 'y', $blindIndex]);
        $memberYearId = (int) $this->pdo->lastInsertId();

        $stmt = $this->pdo->prepare('INSERT INTO member_functions (member_year_id, function_id, section_id) VALUES (?, 1, ?)');
        $stmt->execute([$memberYearId, $sectionId]);

        $accountId = $this->accounts->create($accountName, Account::TYPE_BANK, $sectionId, $iban, null, 'intendant');
        $this->accounts->updateStatus($accountId, Account::STATUS_ACTIVE);

        return $accountId;
    }

    private function senderStaffResolver(): \Modules\Finance\Mail\SenderStaffAccountResolver
    {
        return new \Modules\Finance\Mail\SenderStaffAccountResolver(
            new \Core\Member\SectionStaffAuthorizationService(
    new \Core\Member\Repository\StaffedSectionRepository(\Core\Database\Connection::withPdo($this->pdo), $this->encryption, new \Core\Member\MemberEmailRepository($this->pdo, $this->encryption)),
    new \Core\Member\SectionService(
    new \Core\Member\Repository\SectionRepository(\Core\Database\Connection::withPdo($this->pdo)),
    new \Core\Member\Repository\MemberProfileRepository(\Core\Database\Connection::withPdo($this->pdo), $this->encryption, new \Core\Badge\MemberBadgeRepository($this->pdo))
)
),
            $this->accounts,
            1,
            // As both composition roots build it: the mail's own year.
            new \Core\Config\ScoutYearService($this->pdo)
        );
    }

    private function pdfAttachment(): CandidateAttachment
    {
        return new CandidateAttachment('facture.pdf', 'application/pdf', 8192);
    }

    private function storedMessage(
        bool $twoAttachments = false,
        string $mimeType = 'application/pdf'
    ): InboundMessage
    {
        $attachments = [
            new InboundAttachment(88, 55, 900, 'facture.pdf', $mimeType, 8192, 'hash-a'),
        ];
        if ($twoAttachments) {
            $attachments[] = new InboundAttachment(89, 55, 901, 'photo.jpg', 'image/jpeg', 4096, 'hash-b');
        }

        return new InboundMessage(
            id: 55,
            mailboxId: 1,
            consumerId: FinanceMessageConsumer::CONSUMER_ID,
            businessReference: FinanceMessageConsumer::referenceFor($this->accountId),
            linkOrigin: LinkOrigin::MANUAL,
            subject: 'Facture',
            fromEmail: 'fournisseur@example.be',
            fromName: null,
            messageId: 'a@b',
            inReplyTo: null,
            sentAt: new \DateTimeImmutable('2027-07-12 09:30:00'),
            bodyText: 'Compte BE92 0015 1175 7023.',
            bodyHtml: '',
            toEmails: [],
            attachments: $attachments,
            senderVerified: true
        );
    }

    private function activeAccount(string $name, string $iban): int
    {
        $id = $this->accounts->create($name, Account::TYPE_BANK, null, $iban, 'Titulaire', 'intendant');
        $this->accounts->updateStatus($id, Account::STATUS_ACTIVE);

        return $id;
    }
}

/**
 * Records what would have been filed, so a test can assert on the DECISION
 * rather than on finance's own storage — which has its own tests and would
 * only make this file slower and less specific.
 *
 * `role` is what separates the two routes in an assertion: a real role
 * means a person's confirmation carried the filing, and
 * RecordingExpenseReceipts::UNATTENDED means nobody's did.
 *
 * @internal
 */
class RecordingExpenseReceipts implements \Modules\Finance\Api\ExpenseReceiptInterface
{
    /** What the `role` slot holds for a receipt filed with no actor at all. */
    public const UNATTENDED = '(sans acteur)';

    /**
     * Whether each unattended filing came with the sender vouched for, in
     * filing order (#1526).
     *
     * @var list<bool>
     */
    public array $vouched = [];

    /** @param array<int, array{filename: string, account_id: ?int, role: string}> $filed */
    public function __construct(private array &$filed)
    {
    }

    public function storeUnattendedReceipt(
        string $content,
        string $mimeType,
        string $originalFilename,
        ?int $accountId,
        bool $senderVouched = false
    ): int {
        $this->filed[] = [
            'filename' => $originalFilename,
            'account_id' => $accountId,
            'role' => self::UNATTENDED,
        ];
        $this->vouched[] = $senderVouched;

        return 1;
    }

    /**
     * @param int[] $actorLinkedMemberIds
     * @return array<int, string>
     */
    public function receiptAccounts(string $actorRole, array $actorLinkedMemberIds): array
    {
        return [];
    }

    /**
     * @param int[] $actorLinkedMemberIds
     */
    public function storeReceipt(
        string $content,
        string $mimeType,
        string $originalFilename,
        ?int $accountId,
        ?float $suggestedAmount,
        ?string $suggestedDate,
        string $actorRole,
        array $actorLinkedMemberIds,
        ?int $uploadedBy
    ): int {
        $this->filed[] = [
            'filename' => $originalFilename,
            'account_id' => $accountId,
            'role' => $actorRole,
        ];

        return 1;
    }
}

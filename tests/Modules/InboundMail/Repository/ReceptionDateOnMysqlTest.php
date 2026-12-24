<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\InboundMail\Repository;

use Core\Security\EncryptionService;
use Modules\InboundMail\Api\LinkOrigin;
use Modules\InboundMail\Api\MessageCandidate;
use Modules\InboundMail\Mailbox\ProviderType;
use Modules\InboundMail\Repository\InboundMailboxRepository;
use Modules\InboundMail\Repository\InboundMessageRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * Issue #1534 on the engine production runs: retention, the emergency
 * purge's order, the intake budget and the reprise all read
 * `received_at`, the server's reception date, and never the `Date:` a
 * sender wrote.
 *
 * The audit's reproduction is the first test: two of the unit's messages
 * and one dated 2090. The emergency purge used to take the unit's two
 * first, and retention never reached the 2090 one.
 */
#[Group('database')]
final class ReceptionDateOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private \PDO $pdo;
    private InboundMessageRepository $messages;
    private int $mailboxId;
    private int $otherMailboxId;
    private \DateTimeImmutable $now;
    private int $uid = 0;
    private int $fileId = 0;

    protected function setUp(): void
    {
        $this->pdo = $this->productionEngine();
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->messages = new InboundMessageRepository($this->pdo, $encryption);
        $mailboxes = new InboundMailboxRepository($this->pdo, $encryption);
        $this->mailboxId = $mailboxes->create(
            ProviderType::FAKE,
            'imap.test',
            993,
            'ssl',
            'contact@unite.be',
            'secret',
            ['INBOX'],
            true
        );
        $this->otherMailboxId = $mailboxes->create(
            ProviderType::FAKE,
            'imap.test',
            993,
            'ssl',
            'tresorerie@unite.be',
            'secret',
            ['INBOX'],
            true
        );
        $this->now = new \DateTimeImmutable('2036-07-12 10:00:00');
    }

    public function testTheAuditsFloodIsPurgedFirstAndRetainedNinetyDaysAfterItsReception(): void
    {
        $unitA = $this->store('-20 days', 0.5);
        $unitB = $this->store('-15 days', 0.5);
        $flood = $this->store('-5 days', 9, '2090-01-01 00:00:00', 'flood@example.org');

        $order = array_column(
            $this->messages->findEmergencyPurgeCandidates($this->now->modify('-3 days'), 50),
            'id'
        );
        $this->assertSame([$flood, $unitA, $unitB], $order);

        $this->assertSame([], $this->messages->findPurgeableMessageIds($this->now, 90, 10));
        $this->assertSame(
            [$unitA, $unitB, $flood],
            $this->messages->findPurgeableMessageIds($this->now->modify('+90 days'), 90, 10),
            'the 2090 message goes with the others, ninety days after it arrived'
        );
    }

    public function testABackdatedMessageIsNotPurgedBeforeNinetyDays(): void
    {
        $backdated = $this->store('-10 days', 0, '2001-01-01 00:00:00');

        $this->assertSame([], $this->messages->findPurgeableMessageIds($this->now, 90, 10));
        $this->assertSame(
            [$backdated],
            $this->messages->findPurgeableMessageIds($this->now->modify('+81 days'), 90, 10)
        );
    }

    /**
     * Recent mail last; then the heaviest; never what frees nothing; never
     * what is filed somewhere — a proposition files nothing (#2040).
     */
    public function testTheEmergencyPurgeOrderOnTheRealEngine(): void
    {
        $recentHeavy = $this->store('-1 day', 8);
        $oldLight = $this->store('-30 days', 1);
        $oldHeavy = $this->store('-10 days', 4);
        $this->store('-40 days', 0);
        $linked = $this->store('-50 days', 6);
        $this->messages->addLink($linked, 'rental', 'LOC-1', LinkOrigin::REFERENCE);
        $proposed = $this->store('-50 days', 6);
        $this->messages->addCandidate($proposed, 'camps', new MessageCandidate('camp-3', 'S', 'sender_window', 'x'));
        $sharing = $this->store('-60 days', 3);
        $holder = $this->store('-1 day', 0);
        $this->pdo->prepare(
            'INSERT INTO inbound_message_attachments (message_id, file_id, filename_encrypted, mime_type, size_bytes,
                content_hash)
             SELECT ?, file_id, filename_encrypted, mime_type, size_bytes, content_hash
               FROM inbound_message_attachments WHERE message_id = ?'
        )->execute([$holder, $sharing]);

        $this->assertSame(
            [
                ['id' => $proposed, 'freed_bytes' => 6 * 1024 * 1024],
                ['id' => $oldHeavy, 'freed_bytes' => 4 * 1024 * 1024],
                ['id' => $oldLight, 'freed_bytes' => 1024 * 1024],
                ['id' => $recentHeavy, 'freed_bytes' => 8 * 1024 * 1024],
            ],
            $this->messages->findEmergencyPurgeCandidates($this->now->modify('-3 days'), 50)
        );
    }

    /**
     * Issue #1912: what an unverified sender's mail was filed on protects
     * nothing, on the real engine's correlated subqueries and paging.
     */
    public function testAnUnverifiedSendersFilingProtectsNothingOnTheRealEngine(): void
    {
        $verified = $this->store('-100 days', 1);
        $this->messages->addLink($verified, 'finance', 'account-1', LinkOrigin::SENDER);
        $unverified = $this->store('-99 days', 1);
        $this->messages->addLink($unverified, 'finance', 'account-1', LinkOrigin::SENDER);
        $this->messages->addCandidate($unverified, 'camps', new MessageCandidate('camp-3', 'S', 'period', 'x'));
        $byHand = $this->store('-98 days', 1);
        $this->messages->addLink($byHand, 'rental', 'LOC-1', LinkOrigin::MANUAL);
        // Proposed only, by a verified sender: no more protected (#2040).
        $plain = $this->store('-97 days', 1);
        $this->messages->addCandidate($plain, 'finance', new MessageCandidate('account-1', 'C', 'iban', 'x'));
        $this->pdo->prepare(
            "UPDATE inbound_messages SET sender_auth = 'verified', sender_verified = 1 WHERE id IN (?, ?)"
        )->execute([$verified, $plain]);
        $this->pdo->prepare("UPDATE inbound_messages SET sender_auth = 'unreported' WHERE id IN (?, ?)")
            ->execute([$unverified, $byHand]);

        $this->assertSame([$unverified, $plain], $this->messages->findPurgeableMessageIds($this->now, 90, 10));
        $this->assertSame([$plain], $this->messages->findPurgeableMessageIds($this->now, 90, 10, 1));
        $this->assertSame(
            [$unverified, $plain],
            array_column($this->messages->findEmergencyPurgeCandidates($this->now->modify('-3 days'), 10), 'id')
        );

        // Checked again, under a lock, when the message is deleted.
        $this->assertFalse($this->messages->deleteMessageIfUnprotected($verified));
        $this->assertFalse($this->messages->deleteMessageIfUnprotected($byHand));
        $this->assertTrue($this->messages->deleteMessageIfUnprotected($unverified));
        $this->assertTrue($this->messages->deleteMessageIfUnprotected($plain));
    }

    public function testTheIntakeBudgetCountsOneBoxOneSenderAndOneDay(): void
    {
        $this->store('-2 hours', 2, null, 'flood@example.org');
        $this->store('-3 hours', 1, null, 'Flood@Example.org');
        $this->store('-25 hours', 5, null, 'flood@example.org');
        $this->store('-1 hour', 3, null, 'jeanne@example.be');
        $this->store('-1 hour', 7, null, 'flood@example.org', $this->otherMailboxId);

        $since = $this->now->modify('-1 day');
        $this->assertSame(
            3 * 1024 * 1024,
            $this->messages->intakeBytesChargedSince($this->mailboxId, $since, 'flood@example.org')
        );
        $this->assertSame(6 * 1024 * 1024, $this->messages->intakeBytesChargedSince($this->mailboxId, $since));
    }

    /**
     * A file deduplicated onto one the box already held cost no disk: it
     * is charged once, to the message that first wrote it. And what the
     * box sent is not held to the budget of its incoming mail.
     */
    public function testTheBudgetChargesAFileOnceAndIgnoresSentMail(): void
    {
        $first = $this->store('-2 hours', 2, null, 'flood@example.org');
        $copy = $this->store('-1 hour', 0, null, 'jeanne@example.be');
        $this->pdo->prepare(
            'INSERT INTO inbound_message_attachments (message_id, file_id, filename_encrypted, mime_type, size_bytes,
                content_hash)
             SELECT ?, file_id, filename_encrypted, mime_type, size_bytes, content_hash
               FROM inbound_message_attachments WHERE message_id = ?'
        )->execute([$copy, $first]);
        $sent = $this->store('-1 hour', 3, null, 'contact@unite.be', null, false);
        $this->pdo->prepare("UPDATE inbound_messages SET direction = 'sent' WHERE id = ?")->execute([$sent]);

        $since = $this->now->modify('-1 day');
        $this->assertSame(2 * 1024 * 1024, $this->messages->intakeBytesChargedSince($this->mailboxId, $since));
        $this->assertSame(
            0,
            $this->messages->intakeBytesChargedSince($this->mailboxId, $since, 'jeanne@example.be'),
            'the copy cost its sender nothing'
        );
        $this->assertSame(
            0,
            $this->messages->intakeBytesChargedSince($this->mailboxId, $since, 'contact@unite.be')
        );
    }

    /**
     * Another session files the message under a booking and commits while
     * this one — already in a transaction, its snapshot older than the
     * link — asks to delete it: the link is seen and nothing is deleted.
     */
    public function testALinkCommittedByAnotherSessionStopsTheDeletion(): void
    {
        $id = $this->store('-1 day', 0);
        $this->pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');

        $other = $this->secondSession();
        $other->prepare(
            "INSERT INTO inbound_message_links (message_id, consumer_id, business_reference, attachment_id, link_origin)
             VALUES (?, 'rental', 'LOC-1', 0, 'manual')"
        )->execute([$id]);

        $deleted = $this->messages->deleteMessageIfUnclaimed($id);
        $this->pdo->commit();

        $this->assertFalse($deleted);
        $this->assertNotNull($this->messages->findAnyForAnalysis($id));
        $this->assertCount(1, $this->messages->findLinksForMessage($id));
    }

    public function testAMessageNothingPointsAtIsDeletedWithItsRows(): void
    {
        $id = $this->store('-1 day', 1);

        $this->assertTrue($this->messages->deleteMessageIfUnclaimed($id));
        $this->assertNull($this->messages->findAnyForAnalysis($id));
        $this->assertFalse($this->messages->deleteMessageIfUnclaimed($id), 'a second time finds nothing');
    }

    public function testTheRepriseDatesEveryOldRowWithItsStoringTimeOnce(): void
    {
        $id = $this->store('-1 day', 0, '2090-01-01 00:00:00');
        $this->pdo->prepare('UPDATE inbound_messages SET received_at = NULL, created_at = ? WHERE id = ?')
            ->execute(['2036-01-02 03:04:05', $id]);

        $this->assertSame(1, $this->messages->backfillReceivedAt());
        $this->assertSame(0, $this->messages->backfillReceivedAt());
        $stmt = $this->pdo->prepare('SELECT received_at FROM inbound_messages WHERE id = ?');
        $stmt->execute([$id]);
        $this->assertSame('2036-01-02 03:04:05', $stmt->fetchColumn());
    }

    public function testOnlyAMessageNothingPointsAtIsUnclaimed(): void
    {
        $free = $this->store('-1 day', 0);
        $linked = $this->store('-1 day', 0);
        $this->messages->addLink($linked, 'rental', 'LOC-1', LinkOrigin::REFERENCE);
        $proposed = $this->store('-1 day', 0);
        $this->messages->addCandidate($proposed, 'camps', new MessageCandidate('camp-3', 'S', 'sender_window', 'x'));

        $this->assertTrue($this->messages->isUnclaimed($free));
        $this->assertFalse($this->messages->isUnclaimed($linked));
        $this->assertFalse($this->messages->isUnclaimed($proposed));
        $this->assertFalse($this->messages->isUnclaimed(999_999));
    }

    protected function tearDown(): void
    {
        // Unset when productionEngine() skipped the test.
        if (isset($this->pdo) && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    private function secondSession(): \PDO
    {
        $database = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();

        return self::productionEngineConnection($database)->getPdo();
    }

    /**
     * A message the server received $age before $this->now, its `Date:`
     * set to $sentAt when given, holding one kept file of $megabytes.
     */
    private function store(
        string $age,
        float $megabytes,
        ?string $sentAt = null,
        string $fromEmail = 'jeanne@example.be',
        ?int $mailboxId = null,
        bool $charged = true
    ): int {
        $id = $this->messages->create(
            mailboxId: $mailboxId ?? $this->mailboxId,
            folder: 'INBOX',
            uidValidity: 1,
            imapUid: ++$this->uid,
            messageId: 'm' . $this->uid . '@example.be',
            inReplyTo: null,
            subject: 'Sujet',
            fromEmail: $fromEmail,
            fromName: null,
            bodyText: 'Bonjour',
            bodyHtml: '',
            sentAt: $sentAt !== null ? new \DateTimeImmutable($sentAt) : $this->now->modify($age),
            receivedAt: $this->now->modify($age)
        );

        if ($megabytes > 0) {
            $fileId = ++$this->fileId;
            $this->messages->addAttachment(
                $id,
                $fileId,
                'f.pdf',
                'application/pdf',
                (int) ($megabytes * 1024 * 1024),
                'hash-' . $fileId,
                $charged ? $this->now->modify($age) : null
            );
        }

        return $id;
    }
}

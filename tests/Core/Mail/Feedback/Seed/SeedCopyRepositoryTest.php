<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Mail\Feedback\Seed;

use Core\Mail\Feedback\Seed\SeedCopy;
use Core\Mail\Feedback\Seed\SeedCopyRepository;
use Core\Mail\Feedback\Seed\SeedVerdict;
use Core\Security\EncryptionService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * One row per (mailing run × seed mailbox), and what that pair buys
 * (roadmap IT-07).
 *
 * @group database
 */
#[Group('database')]
class SeedCopyRepositoryTest extends TestCase
{
    private \PDO $pdo;
    private SeedCopyRepository $copies;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->copies = new SeedCopyRepository(
            $this->pdo,
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        );
    }

    public function testAClaimedCopyIsWrittenDownWithItsProvider(): void
    {
        $now = new \DateTimeImmutable('2026-09-20 10:00:00');

        $this->assertTrue($this->copies->claim('envoi-1', 'temoin@gmail.com', $now));

        $forRun = $this->copies->forRun('envoi-1');
        $this->assertCount(1, $forRun);
        $this->assertSame('gmail.com', $forRun[0]->provider);
        $this->assertSame('temoin@gmail.com', $forRun[0]->address);
        $this->assertTrue($forRun[0]->isPending());
    }

    /**
     * **The claim is what stops a second copy**, and it is the unique
     * index that does it rather than a lookup. A mailing goes out in
     * batches over hours, a batch can be retried, and a run the scheduler
     * picks up twice must not put a second message in the same box: that
     * would double the measurement's denominator without saying so.
     */
    public function testTheSameBoxIsNotWrittenToTwiceForOneRun(): void
    {
        $now = new \DateTimeImmutable('2026-09-20 10:00:00');

        $this->assertTrue($this->copies->claim('envoi-1', 'temoin@gmail.com', $now));
        $this->assertFalse($this->copies->claim('envoi-1', 'temoin@gmail.com', $now->modify('+2 hours')));

        $this->assertCount(1, $this->copies->forRun('envoi-1'));
    }

    /** But the next run writes to it again — that is a new measurement. */
    public function testAnotherRunWritesToTheSameBoxAgain(): void
    {
        $now = new \DateTimeImmutable('2026-09-20 10:00:00');

        $this->assertTrue($this->copies->claim('envoi-1', 'temoin@gmail.com', $now));
        $this->assertTrue($this->copies->claim('envoi-2', 'temoin@gmail.com', $now->modify('+1 day')));

        $this->assertCount(1, $this->copies->forRun('envoi-1'));
        $this->assertCount(1, $this->copies->forRun('envoi-2'));
    }

    /**
     * **A failure that is not the duplicate must reach the caller.**
     *
     * IT-06 shipped the opposite twice — a database refusing to write
     * answering « we already had it » — and a seed copy claimed but never
     * recorded would leave the measurement silently short of one box.
     */
    public function testAWriteFailureThatIsNotADuplicateIsNotSwallowed(): void
    {
        $this->pdo->prepare('DROP TABLE mail_seed_copies')->execute();

        $this->expectException(\PDOException::class);

        $this->copies->claim('envoi-1', 'temoin@gmail.com', new \DateTimeImmutable());
    }

    public function testALandingInTheInboxIsRecordedAsSuch(): void
    {
        $now = new \DateTimeImmutable('2026-09-20 10:00:00');
        $this->copies->claim('envoi-1', 'temoin@gmail.com', $now);

        $this->assertTrue(
            $this->copies->recordLanding('envoi-1', 'temoin@gmail.com', 'INBOX', $now->modify('+5 minutes'))
        );

        $copy = $this->copies->forRun('envoi-1')[0];
        $this->assertSame(SeedVerdict::Inbox, $copy->verdict);
        $this->assertSame('INBOX', $copy->landedFolder);
    }

    /**
     * And the folder name is kept beside the verdict rather than instead
     * of it: « Junk » and « Indésirables » are one verdict and two names,
     * and the name is what an operator recognises when they go and look.
     */
    public function testALandingInTheJunkFolderKeepsTheProvidersOwnName(): void
    {
        $now = new \DateTimeImmutable('2026-09-20 10:00:00');
        $this->copies->claim('envoi-1', 'temoin@orange.fr', $now);

        $this->copies->recordLanding('envoi-1', 'temoin@orange.fr', 'Indésirables', $now);

        $copy = $this->copies->forRun('envoi-1')[0];
        $this->assertSame(SeedVerdict::Spam, $copy->verdict);
        $this->assertSame('Indésirables', $copy->landedFolder);
    }

    /**
     * A mailbox re-read is routine — a UIDVALIDITY reset re-reads a whole
     * folder — so a second arrival must not overwrite the first answer.
     */
    public function testASecondArrivalDoesNotRewriteTheFirstAnswer(): void
    {
        $now = new \DateTimeImmutable('2026-09-20 10:00:00');
        $this->copies->claim('envoi-1', 'temoin@gmail.com', $now);
        $this->copies->recordLanding('envoi-1', 'temoin@gmail.com', 'INBOX', $now);

        $this->assertFalse($this->copies->recordLanding('envoi-1', 'temoin@gmail.com', 'Junk', $now));
        $this->assertSame(SeedVerdict::Inbox, $this->copies->forRun('envoi-1')[0]->verdict);
    }

    /**
     * **A folder that says nothing is not a landing.** `fromFolder()`
     * answers `Pending` for « the relay did not say », and writing that
     * down would stamp `recorded_at` — the very guard the sweep reads —
     * so the copy would be neither found nor ever given up on. It would
     * read « en attente » for ever, in the one column of the screen that
     * is supposed to be temporary.
     */
    public function testAFolderThatSaysNothingIsNotRecordedAsALanding(): void
    {
        $now = new \DateTimeImmutable('2026-09-20 10:00:00');
        $this->copies->claim('envoi-1', 'temoin@gmail.com', $now->modify('-2 days'));

        $this->assertFalse($this->copies->recordLanding('envoi-1', 'temoin@gmail.com', '  ', $now));

        $this->assertSame(SeedVerdict::Pending, $this->copies->forRun('envoi-1')[0]->verdict);
        $this->assertSame(
            1,
            $this->copies->markMissingBefore($now->modify('-1 day')),
            'and the sweep can still reach it, which it could not have if recorded_at had been stamped.'
        );
    }

    /**
     * **A copy found after the sweep gave up on it is still an arrival.**
     * `markMissingBefore()` observes nothing — it surrenders after two
     * days — so a message a provider held in a queue may turn up
     * afterwards, and the verdict must become what was actually seen.
     * Refusing it left « jamais arrivé » written for a delivered message
     * and fed that to the routing.
     */
    public function testALandingSeenAfterTheSweepReplacesTheSurrender(): void
    {
        $now = new \DateTimeImmutable('2026-09-20 10:00:00');
        $this->copies->claim('envoi-1', 'temoin@gmail.com', $now->modify('-3 days'));
        $this->copies->markMissingBefore($now->modify('-1 day'));

        $this->assertTrue($this->copies->recordLanding('envoi-1', 'temoin@gmail.com', 'INBOX', $now));

        $copy = $this->copies->forRun('envoi-1')[0];
        $this->assertSame(SeedVerdict::Inbox, $copy->verdict);
        $this->assertSame('INBOX', $copy->landedFolder);
    }

    /**
     * **« Pas encore » et « jamais » sont deux réponses.** A copy sent
     * five minutes ago and not yet seen is the ordinary state of any run
     * still going out; only elapsed time turns it into a refusal, and the
     * sweep is what says so — once, rather than a screen recomputing it
     * and flipping its own verdict while somebody watches.
     */
    public function testOnlyTheOlderPendingCopiesAreGivenUpOn(): void
    {
        $now = new \DateTimeImmutable('2026-09-20 10:00:00');
        $this->copies->claim('vieux', 'temoin@gmail.com', $now->modify('-2 days'));
        $this->copies->claim('recent', 'temoin@gmail.com', $now->modify('-5 minutes'));

        $this->assertSame(1, $this->copies->markMissingBefore($now->modify('-1 day')));

        $this->assertSame(SeedVerdict::Missing, $this->copies->forRun('vieux')[0]->verdict);
        $this->assertSame(SeedVerdict::Pending, $this->copies->forRun('recent')[0]->verdict);
    }

    /** A copy already answered is never given up on. */
    public function testASweepNeverOverwritesAnAnswerAlreadyGiven(): void
    {
        $now = new \DateTimeImmutable('2026-09-20 10:00:00');
        $this->copies->claim('envoi-1', 'temoin@gmail.com', $now->modify('-2 days'));
        $this->copies->recordLanding('envoi-1', 'temoin@gmail.com', 'Junk', $now->modify('-2 days'));

        $this->assertSame(0, $this->copies->markMissingBefore($now->modify('-1 day')));
        $this->assertSame(SeedVerdict::Spam, $this->copies->forRun('envoi-1')[0]->verdict);
    }

    /** The shape the screen draws: one row per run, one column per provider. */
    public function testTheRunsOfTheWindowComeBackGroupedByRun(): void
    {
        $now = new \DateTimeImmutable('2026-09-20 10:00:00');
        $this->copies->claim('envoi-1', 'temoin@gmail.com', $now->modify('-2 hours'));
        $this->copies->claim('envoi-1', 'temoin@outlook.com', $now->modify('-2 hours'));
        $this->copies->claim('envoi-2', 'temoin@gmail.com', $now->modify('-1 hour'));

        $runs = $this->copies->runsSince($now->modify('-1 day'));

        $this->assertCount(2, $runs);
        $this->assertCount(2, $runs['envoi-1']);
        $this->assertCount(1, $runs['envoi-2']);
    }

    /**
     * The tally is uncapped and computed by the database — never summed
     * from the capped listing above, which is the defect IT-06 shipped
     * and had to correct twice.
     */
    public function testTheTallyCountsEveryCopyPerProvider(): void
    {
        $now = new \DateTimeImmutable('2026-09-20 10:00:00');
        $this->copies->claim('envoi-1', 'temoin@gmail.com', $now);
        $this->copies->recordLanding('envoi-1', 'temoin@gmail.com', 'INBOX', $now);
        $this->copies->claim('envoi-2', 'temoin@gmail.com', $now);
        $this->copies->recordLanding('envoi-2', 'temoin@gmail.com', 'Junk', $now);
        $this->copies->claim('envoi-3', 'temoin@outlook.com', $now);

        $tally = $this->copies->tallyByProviderSince($now->modify('-1 day'));

        $this->assertSame('gmail.com', $tally[0]['provider']);
        $this->assertSame(1, $tally[0]['inbox']);
        $this->assertSame(1, $tally[0]['spam']);
        $this->assertSame('outlook.com', $tally[1]['provider']);
        $this->assertSame(1, $tally[1]['pending']);
    }

    public function testCopiesPurgeOnTheirSendDate(): void
    {
        $now = new \DateTimeImmutable('2026-09-20 10:00:00');
        $this->copies->claim('vieux', 'temoin@gmail.com', $now->modify('-100 days'));
        $this->copies->claim('recent', 'temoin@gmail.com', $now->modify('-1 day'));

        $this->assertSame(1, $this->copies->purgeBefore($now->modify('-90 days')));
        $this->assertCount(0, $this->copies->forRun('vieux'));
        $this->assertCount(1, $this->copies->forRun('recent'));
    }

    /** The provider is the domain, lower-cased, and nothing cleverer. */
    public function testTheProviderIsTheDomain(): void
    {
        $this->assertSame('gmail.com', SeedCopy::providerOf('Temoin@Gmail.COM'));
        $this->assertSame('inconnu', SeedCopy::providerOf('pas-une-adresse'));
    }

    /**
     * **A stored moment is read through `DateInput`, never through the
     * raw constructor.**
     *
     * The constructor has two failure modes and the second is the one
     * that matters: it throws on a malformed string — one bad row and the
     * page is a 500 — and it answers *now* for an empty one. A copy that
     * silently claimed to have been sent today would re-enter every
     * thirty-day window for ever and never be purged, so a corrupt row
     * would quietly become a permanent one.
     *
     * `Tests\Security\StoredDateReadingRatchetTest` holds the rule across
     * the whole site; this holds what the rule buys here.
     */
    public function testACopyWhoseStoredMomentIsEmptyIsRefusedRatherThanDatedToday(): void
    {
        $this->copies->claim('envoi', 'temoin@gmail.com', new \DateTimeImmutable('-40 days'));
        $statement = $this->pdo->prepare("UPDATE mail_seed_copies SET sent_at = '' WHERE run_reference = ?");
        $statement->execute(['envoi']);

        $this->expectException(\RuntimeException::class);

        $this->copies->forRun('envoi');
    }

    /** And a landing nobody has recorded stays null rather than becoming now. */
    public function testACopyWithNoLandingYetHasNoRecordedMoment(): void
    {
        $this->copies->claim('envoi', 'temoin@gmail.com', new \DateTimeImmutable('-1 hour'));

        $this->assertNull($this->copies->forRun('envoi')[0]->recordedAt);
    }

    // ── the header is checked, never believed ─────────────────────────

    /**
     * **A stamp this installation made is the only one it accepts.**
     *
     * A run reference is `mass_mail:<id>`, a plain auto-increment, and a
     * seed box is an ordinary mailbox whose address anyone may learn — so
     * a bare reference on the header is something a stranger can guess
     * and send. They would land in whichever folder they chose and have
     * the site record that as a real mailing's verdict, first-writer-wins
     * against the copy still in flight.
     */
    public function testAStampRoundTripsAndAForgedOneIsRefused(): void
    {
        $stamp = $this->copies->stamp('mass_mail:42');

        $this->assertSame('mass_mail:42', $this->copies->referenceFromStamp($stamp));

        foreach (
            [
                'mass_mail:42',
                'mass_mail:42.',
                'mass_mail:42.' . str_repeat('0', 32),
                'mass_mail:43.' . substr($stamp, strrpos($stamp, '.') + 1),
                '.' . substr($stamp, strrpos($stamp, '.') + 1),
                '',
            ] as $forged
        ) {
            $this->assertNull(
                $this->copies->referenceFromStamp($forged),
                var_export($forged, true) . ' is not a stamp this installation produced.'
            );
        }
    }

    /** Two installations do not accept each other's stamps. */
    public function testAStampFromAnotherInstallationIsRefused(): void
    {
        $elsewhere = new SeedCopyRepository(
            $this->pdo,
            new EncryptionService(str_repeat('c', 32), str_repeat('d', 32))
        );

        $this->assertNull($this->copies->referenceFromStamp($elsewhere->stamp('mass_mail:42')));
    }

    /** A reference containing a dot survives the round trip. */
    public function testAReferenceWithADotIsReadBackWhole(): void
    {
        $stamp = $this->copies->stamp('mass_mail:v1.2:7');

        $this->assertSame('mass_mail:v1.2:7', $this->copies->referenceFromStamp($stamp));
    }

    // ── a copy that arrived is never « jamais arrivé » ────────────────

    /**
     * **The sweep may not overwrite a landing it can see.**
     *
     * Belt to the braces of `SeedVerdict::fromFolder()` no longer
     * answering `Pending` for a named folder: a row whose `recorded_at`
     * is set is a copy that demonstrably arrived, and the sweep has no
     * business calling it « jamais arrivé » — the gravest badge the
     * screen has — however its verdict column happens to read.
     */
    public function testASweepNeverGivesUpOnACopyWhoseLandingWasRecorded(): void
    {
        $sent = new \DateTimeImmutable('-10 days');
        $this->copies->claim('envoi', 'temoin@gmail.com', $sent);
        // A row that landed and, for whatever reason, still reads
        // `pending` — the exact state the old `fromFolder()` produced.
        $statement = $this->pdo->prepare(
            "UPDATE mail_seed_copies SET landed_folder = 'Quarantaine', recorded_at = ? WHERE run_reference = ?"
        );
        $statement->execute([$sent->format('Y-m-d H:i:s'), 'envoi']);

        $this->copies->markMissingBefore(new \DateTimeImmutable('-2 days'));

        $this->assertNotSame(
            SeedVerdict::Missing,
            $this->copies->forRun('envoi')[0]->verdict,
            'a copy that was found is not a copy that never came.'
        );
    }

    /** And one nobody ever saw still is given up on. */
    public function testASweepStillGivesUpOnACopyNobodyEverSaw(): void
    {
        $this->copies->claim('envoi', 'temoin@gmail.com', new \DateTimeImmutable('-10 days'));

        $this->copies->markMissingBefore(new \DateTimeImmutable('-2 days'));

        $this->assertSame(SeedVerdict::Missing, $this->copies->forRun('envoi')[0]->verdict);
    }

    // ── The rows the weekly trend is built from (issue #420) ──────────

    /**
     * **One row per mailing, not per copy, and the two numbers on it count
     * different things.** `sample` is 1 — one mailing, however many boxes it
     * reached — because five copies of one mailing say one thing five times;
     * `total` is the answered copies, because that is the denominator the
     * ranking screen already divides by.
     */
    public function testATrendRowIsOneMailingWithItsAnsweredCopies(): void
    {
        $now = new \DateTimeImmutable('2026-09-21 09:00:00');
        $this->copies->claim('envoi-1', 'a@gmail.com', $now);
        $this->copies->claim('envoi-1', 'b@gmail.com', $now);
        $this->copies->claim('envoi-1', 'c@gmail.com', $now);
        $this->copies->recordLanding('envoi-1', 'a@gmail.com', 'INBOX', $now->modify('+5 minutes'));
        $this->copies->recordLanding('envoi-1', 'b@gmail.com', 'INBOX', $now->modify('+5 minutes'));
        $this->copies->recordLanding('envoi-1', 'c@gmail.com', 'Indésirables', $now->modify('+5 minutes'));

        $rows = $this->copies->landingsPerRunSince(new \DateTimeImmutable('2026-09-01 00:00:00'));

        $this->assertSame(['gmail.com'], array_keys($rows), 'keyed by provider');
        $this->assertCount(1, $rows['gmail.com'], 'three copies of one mailing are one row');
        $this->assertSame(1, $rows['gmail.com'][0]['sample'], 'one mailing of evidence');
        $this->assertSame(3, $rows['gmail.com'][0]['total'], 'three answered copies');
        $this->assertSame(2, $rows['gmail.com'][0]['hits'], 'two of them reached an inbox');
    }

    /**
     * **A copy nobody has answered for is not evidence yet**, exactly as the
     * ranking treats it: counting it would make the curve move as the sweep
     * runs rather than as delivery changes.
     */
    public function testAPendingCopyCountsInNeitherNumber(): void
    {
        $now = new \DateTimeImmutable('2026-09-21 09:00:00');
        $this->copies->claim('envoi-1', 'a@gmail.com', $now);
        $this->copies->claim('envoi-1', 'b@gmail.com', $now);
        $this->copies->recordLanding('envoi-1', 'a@gmail.com', 'INBOX', $now->modify('+5 minutes'));

        $rows = $this->copies->landingsPerRunSince(new \DateTimeImmutable('2026-09-01 00:00:00'));

        $this->assertSame(1, $rows['gmail.com'][0]['total'], 'the pending copy is not in the denominator');
        $this->assertSame(1, $rows['gmail.com'][0]['hits']);
    }

    /**
     * And a mailing whose every copy is still pending contributes **no row at
     * all** — never a row of zeros, which would read as a mailing that landed
     * nowhere rather than one nobody has looked for yet.
     */
    public function testAMailingStillEntirelyPendingIsNotARow(): void
    {
        $now = new \DateTimeImmutable('2026-09-21 09:00:00');
        $this->copies->claim('envoi-1', 'a@gmail.com', $now);
        $this->copies->claim('envoi-1', 'b@gmail.com', $now);

        $this->assertSame(
            [],
            $this->copies->landingsPerRunSince(new \DateTimeImmutable('2026-09-01 00:00:00')),
            'nothing answered is nothing to plot, not a zero'
        );
    }

    /** Two providers are two series, each ordered oldest first. */
    public function testEachProviderGetsItsOwnSeriesOldestFirst(): void
    {
        $first = new \DateTimeImmutable('2026-09-14 09:00:00');
        $second = new \DateTimeImmutable('2026-09-21 09:00:00');

        foreach ([['envoi-1', $first], ['envoi-2', $second]] as [$run, $at]) {
            $this->copies->claim($run, 'a@gmail.com', $at);
            $this->copies->claim($run, 'b@orange.fr', $at);
            $this->copies->recordLanding($run, 'a@gmail.com', 'INBOX', $at->modify('+5 minutes'));
            $this->copies->recordLanding($run, 'b@orange.fr', 'Indésirables', $at->modify('+5 minutes'));
        }

        $rows = $this->copies->landingsPerRunSince(new \DateTimeImmutable('2026-09-01 00:00:00'));

        $this->assertSame(['gmail.com', 'orange.fr'], array_keys($rows));
        $this->assertSame(
            ['2026-09-14', '2026-09-21'],
            array_map(
                static fn(array $row): string => $row['at']->format('Y-m-d'),
                $rows['gmail.com']
            ),
            'dated by the send, oldest first'
        );
        $this->assertSame(
            [0, 0],
            array_column($rows['orange.fr'], 'hits'),
            'the provider that filtered both times has no inbox hit'
        );
    }

    /**
     * **The trend groups under the ATTRIBUTED provider, like the ranking
     * above it** (issue #422 meeting #420). Two of a provider's domains
     * holding the same mailing is ONE unit of evidence — otherwise a unit
     * whose boxes are all on personal domains would cross `MINIMUM_RUNS`
     * on a single mailing, and the chart would draw a line for a domain
     * the table above it counts under Google.
     */
    public function testATrendRowFoldsTwoDomainsOfOneProviderIntoOneMailing(): void
    {
        $sent = new \DateTimeImmutable('2026-09-21 09:00:00');
        foreach (['envoi-1', 'envoi-2'] as $run) {
            $this->copies->claim($run, 'temoin@gmail.com', $sent);
            $this->copies->recordLanding($run, 'temoin@gmail.com', 'INBOX', $sent);
            $this->copies->claim($run, 'temoin@unite-scoute.be', $sent->modify('+1 hour'));
            $this->copies->recordLanding($run, 'temoin@unite-scoute.be', 'Junk', $sent->modify('+1 hour'));
        }

        $cache = new \Core\Mail\Transport\MailboxProviderRepository(
            $this->pdo,
            new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        );
        $cache->note('unite-scoute.be', $sent);
        $cache->recordResolved('unite-scoute.be', 'gmail.com', $sent);

        $rows = $this->copies->landingsPerRunSince(new \DateTimeImmutable('2026-09-01 00:00:00'));

        $this->assertSame(['gmail.com'], array_keys($rows), 'one provider, not two');
        $this->assertCount(2, $rows['gmail.com'], 'two mailings, four boxes');
        $this->assertSame([1, 1], array_column($rows['gmail.com'], 'sample'), 'a mailing is one unit');
        $this->assertSame([1, 1], array_column($rows['gmail.com'], 'hits'), 'one of the two boxes');
        $this->assertSame([2, 2], array_column($rows['gmail.com'], 'total'), 'both answered');
        $this->assertSame(
            '2026-09-21 09:00:00',
            $rows['gmail.com'][0]['at']->format('Y-m-d H:i:s'),
            'the earliest send, so a second domain\'s later row cannot move the week'
        );
    }

    /**
     * **Alphabetical after the fold, not in fold order**, because the chart's
     * legend follows this order and the ranking table beside it is sorted the
     * same way. The SQL sorts the STORED domains, so attributing
     * `zzz-unite.be` to `aaa-courrier.com` reorders them: the two orders
     * differ here on purpose.
     */
    public function testTheTrendReturnsProvidersAlphabeticallyAfterAttribution(): void
    {
        $sent = new \DateTimeImmutable('2026-09-21 09:00:00');
        foreach (['temoin@mmm-courrier.com', 'temoin@zzz-unite.be'] as $address) {
            $this->copies->claim('envoi-1', $address, $sent);
            $this->copies->recordLanding('envoi-1', $address, 'INBOX', $sent);
        }

        $cache = new \Core\Mail\Transport\MailboxProviderRepository(
            $this->pdo,
            new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        );
        $cache->note('zzz-unite.be', $sent);
        $cache->recordResolved('zzz-unite.be', 'aaa-courrier.com', $sent);

        $this->assertSame(
            ['aaa-courrier.com', 'mmm-courrier.com'],
            array_keys($this->copies->landingsPerRunSince(new \DateTimeImmutable('2026-09-01 00:00:00')))
        );
    }

    /** Mailings older than the window are not rows, which is what bounds the curve. */
    public function testAMailingOlderThanTheWindowIsNotReturned(): void
    {
        $old = new \DateTimeImmutable('2026-06-01 09:00:00');
        $this->copies->claim('envoi-vieux', 'a@gmail.com', $old);
        $this->copies->recordLanding('envoi-vieux', 'a@gmail.com', 'INBOX', $old->modify('+5 minutes'));

        $this->assertSame(
            [],
            $this->copies->landingsPerRunSince(new \DateTimeImmutable('2026-09-01 00:00:00'))
        );
    }

    /**
     * **A box on a domain Google hosts is counted under gmail.com** (issue
     * #422), history included: the attribution is folded in when the
     * results are READ, so copies measured before the domain was resolved
     * move with it — and the sample is still counted in mailings, not in
     * boxes.
     */
    public function testABoxOnAPersonalDomainIsCountedUnderItsMxProvider(): void
    {
        $sent = new \DateTimeImmutable('-1 day');
        foreach (['envoi-1', 'envoi-2'] as $run) {
            $this->copies->claim($run, 'temoin@gmail.com', $sent);
            $this->copies->recordLanding($run, 'temoin@gmail.com', 'INBOX', $sent);
            $this->copies->claim($run, 'temoin@unite-scoute.be', $sent);
            $this->copies->recordLanding($run, 'temoin@unite-scoute.be', 'Junk', $sent);
        }

        $cache = new \Core\Mail\Transport\MailboxProviderRepository(
            $this->pdo,
            new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        );
        $cache->note('unite-scoute.be', $sent);
        $cache->recordResolved('unite-scoute.be', 'gmail.com', $sent);

        $tally = $this->copies->tallyByProviderSince(new \DateTimeImmutable('-30 days'));
        $this->assertSame(['gmail.com'], array_column($tally, 'provider'));
        $this->assertSame(2, $tally[0]['runs'], 'Two mailings, whatever the number of boxes.');
        $this->assertSame(2, $tally[0]['inbox']);
        $this->assertSame(2, $tally[0]['spam']);

        foreach ($this->copies->runsSince(new \DateTimeImmutable('-30 days')) as $copies) {
            $this->assertSame(['gmail.com', 'gmail.com'], array_map(
                static fn(\Core\Mail\Feedback\Seed\SeedCopy $copy): string => $copy->provider,
                $copies
            ));
        }

        // The stored column is the question, not the answer.
        $this->assertSame(
            ['gmail.com', 'unite-scoute.be'],
            array_column($this->copies->measuredDomains(), 'domain')
        );
    }

    /** Not resolved yet, or resolved to nobody known: the domain is its own column, as before. */
    /**
     * A cache that cannot be read — not migrated yet, or another key —
     * must leave the results page as it was before the cache existed:
     * every copy under its own domain, never a 500.
     */
    public function testAnUnreadableCacheLeavesEveryCopyUnderItsOwnDomain(): void
    {
        $sent = new \DateTimeImmutable('-1 day');
        $this->copies->claim('envoi-1', 'temoin@famille-dupont.be', $sent);
        $this->copies->claim('envoi-1', 'temoin@gmail.com', $sent);
        $this->pdo->prepare('DROP TABLE mail_domain_providers')->execute();

        $tally = $this->copies->tallyByProviderSince(new \DateTimeImmutable('-30 days'));
        $runs = $this->copies->runsSince(new \DateTimeImmutable('-30 days'));

        $this->assertSame(['famille-dupont.be', 'gmail.com'], array_column($tally, 'provider'));
        $this->assertCount(1, $runs);
    }

    public function testAnUnattributedDomainKeepsItsOwnColumn(): void
    {
        $sent = new \DateTimeImmutable('-1 day');
        $this->copies->claim('envoi-1', 'temoin@ecole.be', $sent);

        $tally = $this->copies->tallyByProviderSince(new \DateTimeImmutable('-30 days'));

        $this->assertSame(['ecole.be'], array_column($tally, 'provider'));
    }

    /**
     * **The fold happens in PHP now, and must say what the SQL said**
     * (the domain is encrypted, so nothing can join on it): a mailing
     * answered by one box and still pending at the other is ONE run, a
     * mailing only pending is none, and within a run the columns follow
     * the provider a copy is counted under — « aaa-famille.be » sorts
     * after gmail.com once it is outlook.com.
     */
    public function testTheFoldCountsMailingsOnceAndOrdersByTheAttributedProvider(): void
    {
        $sent = new \DateTimeImmutable('-1 day');
        $this->copies->claim('envoi-1', 'temoin@hotmail.com', $sent);
        $this->copies->recordLanding('envoi-1', 'temoin@hotmail.com', 'INBOX', $sent);
        $this->copies->claim('envoi-1', 'temoin@aaa-famille.be', $sent);
        $this->copies->claim('envoi-1', 'temoin@gmail.com', $sent);
        $this->copies->claim('envoi-2', 'temoin@aaa-famille.be', $sent->modify('+1 hour'));

        $cache = new \Core\Mail\Transport\MailboxProviderRepository(
            $this->pdo,
            new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        );
        foreach (['aaa-famille.be', 'hotmail.com'] as $domain) {
            $cache->note($domain, $sent);
            $cache->recordResolved($domain, 'outlook.com', $sent);
        }

        $tally = $this->copies->tallyByProviderSince(new \DateTimeImmutable('-30 days'));
        $this->assertSame(['gmail.com', 'outlook.com'], array_column($tally, 'provider'));
        $this->assertSame(
            ['provider' => 'outlook.com', 'runs' => 1, 'inbox' => 1, 'spam' => 0, 'missing' => 0,
                'elsewhere' => 0, 'pending' => 2],
            $tally[1]
        );
        $this->assertSame(0, $tally[0]['runs'], 'Pending everywhere is not a mailing measured.');

        $runs = $this->copies->runsSince(new \DateTimeImmutable('-30 days'));
        $this->assertSame(['envoi-2', 'envoi-1'], array_keys($runs), 'Most recent first.');
        $this->assertSame(['gmail.com', 'outlook.com', 'outlook.com'], array_map(
            static fn(\Core\Mail\Feedback\Seed\SeedCopy $copy): string => $copy->provider,
            $runs['envoi-1']
        ));
        $this->assertSame(
            ['temoin@gmail.com', 'temoin@hotmail.com', 'temoin@aaa-famille.be'],
            array_map(
                static fn(\Core\Mail\Feedback\Seed\SeedCopy $copy): string => $copy->address,
                $runs['envoi-1']
            ),
            'Same provider: the order they were claimed in.'
        );
    }

    // ── Which relay carried the copy (#1831, C4) ──────────────────────

    /**
     * The relay is written after the send, on the row the claim wrote
     * before it; answered copies are counted per relay under the provider
     * they are attributed to, a copy without a relay under null, and a
     * pending copy not at all — it has measured nothing yet.
     */
    public function testTheRelayMixCountsAnsweredCopiesPerRelayUnderTheirProvider(): void
    {
        $sent = new \DateTimeImmutable('-1 day');
        foreach (['envoi-1', 'envoi-2', 'envoi-3'] as $run) {
            $this->copies->claim($run, 'temoin@hotmail.com', $sent);
            $this->copies->recordLanding($run, 'temoin@hotmail.com', 'INBOX', $sent);
        }
        $this->copies->recordRelay('envoi-1', 'temoin@hotmail.com', 4);
        $this->copies->recordRelay('envoi-2', 'temoin@hotmail.com', 4);
        // envoi-3 is an older copy: no relay.
        $this->copies->claim('envoi-1', 'temoin@outlook.com', $sent);
        $this->copies->recordLanding('envoi-1', 'temoin@outlook.com', 'Junk', $sent);
        $this->copies->recordRelay('envoi-1', 'temoin@outlook.com', 7);
        $this->copies->claim('envoi-4', 'temoin@outlook.com', $sent);
        $this->copies->recordRelay('envoi-4', 'temoin@outlook.com', 9);

        $cache = new \Core\Mail\Transport\MailboxProviderRepository(
            $this->pdo,
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        );
        $cache->note('hotmail.com', $sent);
        $cache->recordResolved('hotmail.com', 'outlook.com', $sent);

        $this->assertSame(
            ['outlook.com' => [
                ['relay_id' => 4, 'copies' => 2],
                ['relay_id' => 7, 'copies' => 1],
                ['relay_id' => null, 'copies' => 1],
            ]],
            $this->copies->relaysByProviderSince(new \DateTimeImmutable('-30 days'))
        );
    }

    /** The relay of one box's copy, and of nobody else's. */
    public function testRecordingTheRelayTouchesOnlyThatBoxsCopyOfThatRun(): void
    {
        $sent = new \DateTimeImmutable('-1 day');
        $this->copies->claim('envoi-1', 'temoin@gmail.com', $sent);
        $this->copies->claim('envoi-1', 'autre@gmail.com', $sent);
        $this->copies->claim('envoi-2', 'temoin@gmail.com', $sent);

        $this->copies->recordRelay('envoi-1', 'temoin@gmail.com', 0);

        $relays = $this->pdo->query(
            'SELECT run_reference, relay_id FROM mail_seed_copies ORDER BY id'
        )?->fetchAll(\PDO::FETCH_NUM);
        $this->assertEquals([['envoi-1', 0], ['envoi-1', null], ['envoi-2', null]], $relays);
    }
}

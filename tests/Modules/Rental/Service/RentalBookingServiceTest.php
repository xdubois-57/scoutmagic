<?php

declare(strict_types=1);

namespace Tests\Modules\Rental\Service;

use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use Core\Security\EncryptionService;
use Modules\Rental\Audit\BookingAudit;
use Modules\Rental\Booking\BookingReference;
use Modules\Rental\Booking\BookingStatus;
use Modules\Rental\Booking\HoldOrigin;
use Modules\Rental\Pricing\BillingUnit;
use Modules\Rental\Pricing\PriceLine;
use Modules\Rental\Pricing\PriceQuote;
use Modules\Rental\Repository\RentalBookingRepository;
use Modules\Rental\Service\RentalBookingService;
use Modules\Rental\Service\RentalException;
use PHPUnit\Framework\TestCase;
use Tests\Modules\Rental\RentalTestHelper;

/**
 * The booking aggregate: the reference, the encrypted renter identity, the
 * capability token, the price snapshot, the versioned acceptances, and the
 * single hold mechanism with its two origins (§6.13, §6.14, §6.15).
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class RentalBookingServiceTest extends TestCase
{
    private \PDO $pdo;
    private EncryptionService $encryption;
    private RentalBookingRepository $repository;
    private RentalBookingService $service;
    private \Modules\Rental\Repository\RentalModificationRepository $modifications;
    private int $assetId;

    /** @var array<int, array{type: string, description: string, context: ?string}> */
    private array $journalEntries = [];

    private const NOW = '2027-06-01 10:00:00';

    protected function setUp(): void
    {
        $this->pdo = new \PDO('sqlite::memory:');
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
        RentalTestHelper::createTables($this->pdo);

        $stmt = $this->pdo->prepare('INSERT INTO rental_assets (asset_type, name, slug) VALUES (?, ?, ?)');
        $stmt->execute(['Local', 'Local Saint-Georges', 'local-saint-georges']);
        $this->assetId = (int) $this->pdo->lastInsertId();

        $this->encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->repository = new RentalBookingRepository($this->pdo, $this->encryption);

        $entries = &$this->journalEntries;
        $journalRepository = new class ($entries) extends JournalRepository {
            /** @param array<int, array{type: string, description: string, context: ?string}> $entries */
            public function __construct(private array &$entries)
            {
            }

            public function insert(
                string $category,
                string $type,
                string $level,
                string $description,
                ?string $context = null,
                ?int $userId = null,
                ?string $ipAddress = null
            ): void {
                $this->entries[] = compact('type', 'description', 'context');
            }
        };

        $this->modifications = new \Modules\Rental\Repository\RentalModificationRepository($this->pdo);
        $this->service = new RentalBookingService(
            $this->repository,
            new JournalService($journalRepository),
            $this->modifications,
            RentalTestHelper::bookingAudit($this->pdo, $this->encryption)
        );
    }

    private function now(string $when = self::NOW): \DateTimeImmutable
    {
        return new \DateTimeImmutable($when);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array{booking: \Modules\Rental\Booking\RentalBooking, tracking_token: string}
     */
    private function submit(array $overrides = []): array
    {
        return $this->service->createFromPublicRequest(
            $overrides['asset_id'] ?? $this->assetId,
            $overrides['arrival'] ?? '2027-07-17',
            $overrides['departure'] ?? '2027-07-20',
            $overrides['units'] ?? 1,
            $overrides['persons'] ?? 35,
            $overrides['category_id'] ?? null,
            array_merge([
                'name' => 'Marie Dupont',
                'email' => 'marie@example.org',
                'phone' => '+32 470 12 34 56',
                'organisation' => 'Unité Saint-Michel',
                'purpose' => 'Camp de section',
                'comment' => 'Nous arriverons vers 18 h.',
            ], $overrides['renter'] ?? []),
            $overrides['price'] ?? null,
            array_merge([
                'conditions_version' => '2027-01',
                'conditions_text' => 'Les conditions de location.',
                'privacy_version' => '2027-01',
                'privacy_text' => 'La politique de confidentialité.',
            ], $overrides['acceptances'] ?? []),
            $this->now($overrides['now'] ?? self::NOW),
            // Two days unless a test says otherwise: the expiry tests below
            // run their clock a few days on, and read better against a short
            // hold than against the 30-day default, which has its own test.
            $overrides['hold_days'] ?? 2,
            null,
            $overrides['account'] ?? null,
            $overrides['source'] ?? null,
            $overrides['billing'] ?? null,
            $overrides['on_created'] ?? null
        );
    }

    // ── The billing coordinates, with the request (#1944) ───────────────

    /** @return array<string, ?string> */
    private static function billing(array $overrides = []): array
    {
        return array_merge([
            'address' => 'Rue Haute 12, 1000 Bruxelles', 'country' => 'BE', 'name' => null,
            'email' => null, 'vat_number' => null, 'enterprise_number' => null, 'reference' => null,
        ], $overrides);
    }

    private function bookingCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM rental_bookings')->fetchColumn();
    }

    public function testTheBillingCoordinatesAreWrittenWithTheBooking(): void
    {
        $created = $this->submit(['billing' => self::billing(['name' => 'ASBL Saint-Michel'])]);

        $stored = $this->repository->findBillingIdentity($created['booking']->id);
        $this->assertSame('Rue Haute 12, 1000 Bruxelles', $stored['address']);
        $this->assertSame('BE', $stored['country']);
        $this->assertSame('ASBL Saint-Michel', $stored['name']);
    }

    public function testIncompleteBillingIsRefusedBeforeAnythingIsWrittenOrJournalled(): void
    {
        try {
            $this->submit(['billing' => self::billing(['address' => null])]);
            $this->fail('a request without the address is refused');
        } catch (RentalException $e) {
            $this->assertStringContainsString('adresse de facturation est obligatoire', $e->getMessage());
        }

        $this->assertSame(0, $this->bookingCount());
        $this->assertSame([], $this->journalEntries);
    }

    /**
     * The booking and its coordinates are one write: when the second fails,
     * the first is rolled back, and the visitor reads the same French
     * sentence as for any failed write — never a PDO message.
     */
    public function testABillingWriteThatFailsLeavesNoBookingBehind(): void
    {
        $this->pdo->exec(
            "CREATE TRIGGER refuse_billing BEFORE UPDATE OF billing_address_encrypted ON rental_bookings
             BEGIN SELECT RAISE(ABORT, 'refused'); END"
        );

        try {
            $this->submit(['billing' => self::billing()]);
            $this->fail('the failed billing write fails the request');
        } catch (RentalException $e) {
            $this->assertStringNotContainsString('refused', $e->getMessage());
            $this->assertStringNotContainsString('SQLSTATE', $e->getMessage());
        }

        $this->assertSame(0, $this->bookingCount());
        $this->assertSame([], $this->journalEntries);
    }

    /**
     * The creation's claim is written with the booking (#2217): a failure
     * after the commit leaves a second send something to be led to, and a
     * rollback leaves neither.
     */
    public function testTheNewBookingIsAnnouncedInsideItsOwnTransaction(): void
    {
        $announced = [];

        $created = $this->submit(['on_created' => function (int $id) use (&$announced): void {
            $announced[] = [$id, $this->pdo->inTransaction()];
        }]);

        $this->assertSame([[$created['booking']->id, true]], $announced);
    }

    // ── Reference allocation ────────────────────────────────────────────

    public function testAReferenceIsSixCharactersOfTheDictationAlphabetWithoutAYear(): void
    {
        $booking = $this->submit()['booking'];

        $this->assertMatchesRegularExpression('/^LOC-[2-9A-HJKMNP-Z]{6}$/', $booking->reference);
    }

    public function testTwoRequestsDoNotGetNeighbouringReferences(): void
    {
        // The point of #720 step 9: one reference must not tell its holder
        // where the next one is. Twenty draws out of 740 million values
        // never repeat in practice, and never count up.
        $references = [];
        for ($i = 0; $i < 20; $i++) {
            $references[] = $this->submit()['booking']->reference;
        }

        $this->assertCount(20, array_unique($references));
        $this->assertNotSame(self::sorted($references), $references, 'The references must not come out in order.');
    }

    public function testACollidingReferenceIsDrawnAgainRatherThanShownToTheVisitor(): void
    {
        // A collision is one chance in 740 million, but it is the UNIQUE
        // index that decides, and the visitor on the public request form
        // must never meet the driver's "Integrity constraint violation" as
        // a 500.
        $this->serviceDrawing(self::TAKEN)->createFromPublicRequest(...$this->request());

        $result = $this->serviceDrawing([...self::TAKEN, 1, 1, 1, 1, 1, 9])
            ->createFromPublicRequest(...$this->request());

        $this->assertSame('LOC-33333B', $result['booking']->reference);
    }

    public function testARandomSourceStuckOnATakenReferenceRefusesInFrenchNeverWithAPdoException(): void
    {
        // Three collisions in a row is a broken random source, not bad
        // luck. The visitor still gets one French sentence, and the
        // driver's message goes to the journal through $previous.
        $this->serviceDrawing(self::TAKEN)->createFromPublicRequest(...$this->request());

        try {
            $this->serviceDrawing([...self::TAKEN, ...self::TAKEN, ...self::TAKEN])
                ->createFromPublicRequest(...$this->request());
            $this->fail('The third collision must be refused.');
        } catch (RentalException $e) {
            $this->assertStringContainsString("n'a pas pu être enregistrée", $e->getMessage());
            $this->assertInstanceOf(\PDOException::class, $e->getPrevious());
        }
    }

    public function testARandomSourceThatNeverYieldsAReferenceRefusesInFrench(): void
    {
        // A source stuck on one value only ever draws « 222222 », which is
        // no reference (`BookingReference`): the visitor is refused in one
        // French sentence, not left waiting on a loop.
        try {
            $this->serviceDrawing(array_fill(0, 200, 0))->createFromPublicRequest(...$this->request());
            $this->fail('A broken random source must be refused.');
        } catch (RentalException $e) {
            $this->assertStringContainsString("n'a pas pu être enregistrée", $e->getMessage());
            $this->assertInstanceOf(\RuntimeException::class, $e->getPrevious());
        }
    }

    public function testTheReferenceColumnIsUniqueSoAConcurrentDuplicateCannotLand(): void
    {
        $taken = $this->submit()['booking']->reference;

        $this->expectException(\PDOException::class);
        $stmt = $this->pdo->prepare(
            'INSERT INTO rental_bookings (asset_id, reference, arrival_date, departure_date,
                renter_name_encrypted, renter_email_encrypted, renter_email_blind_index, tracking_token_encrypted)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$this->assetId, $taken, '2027-08-01', '2027-08-03', 'x', 'y', 'z', 'h']);
    }

    /** The draws of `LOC-22222A`, the reference the collision tests spend first. */
    private const TAKEN = [0, 0, 0, 0, 0, 8];

    /**
     * A service whose reference draws follow $draws, so a collision can be
     * reproduced without waiting for one in 740 million.
     *
     * @param int[] $draws indexes into BookingReference::ALPHABET
     */
    private function serviceDrawing(array $draws): RentalBookingService
    {
        return new RentalBookingService(
            $this->repository,
            new JournalService($this->silentJournal()),
            null,
            null,
            new BookingReference(static function () use (&$draws): int {
                return (int) (array_shift($draws) ?? 30);
            })
        );
    }

    /**
     * The arguments of a valid public request, in order.
     *
     * @return list<mixed>
     */
    private function request(): array
    {
        return [
            $this->assetId,
            '2027-08-01',
            '2027-08-04',
            1,
            20,
            null,
            ['name' => 'Marie Dupont', 'email' => 'marie@example.org', 'phone' => '0470 12 34 56',
             'organisation' => null, 'purpose' => 'Week-end de section', 'comment' => null],
            null,
            ['conditions_version' => '2027-01', 'conditions_text' => 'x',
             'privacy_version' => '2027-01', 'privacy_text' => 'y'],
            $this->now(),
        ];
    }

    /**
     * @param string[] $values
     * @return string[]
     */
    private static function sorted(array $values): array
    {
        sort($values);

        return $values;
    }

    private function silentJournal(): JournalRepository
    {
        return new class extends JournalRepository {
            public function __construct()
            {
            }

            public function insert(
                string $category,
                string $type,
                string $level,
                string $description,
                ?string $context = null,
                ?int $userId = null,
                ?string $ipAddress = null
            ): void {
            }
        };
    }

    // ── Personal data is encrypted ──────────────────────────────────────

    public function testEveryRenterFieldIsStoredEncryptedNotInClear(): void
    {
        // A booking is about a NON-MEMBER, with no other trace in this
        // installation — so a database copy must not hand over who they are.
        $this->submit();

        $row = $this->pdo->query('SELECT * FROM rental_bookings')->fetch(\PDO::FETCH_ASSOC);
        $serialized = implode('|', array_map(
            static fn($value) => is_string($value) ? $value : (string) $value,
            array_filter($row, static fn($v) => $v !== null)
        ));

        foreach (['Marie', 'Dupont', 'marie@example.org', '470', 'Saint-Michel', 'Camp de section', '18 h'] as $secret) {
            $this->assertStringNotContainsString($secret, $serialized, "\"{$secret}\" must not appear in clear.");
        }
    }

    public function testEveryRenterFieldRoundTripsThroughDecryption(): void
    {
        $booking = $this->submit()['booking'];

        $reloaded = $this->repository->findById($booking->id);
        $this->assertNotNull($reloaded);
        $this->assertSame('Marie Dupont', $reloaded->renterName);
        $this->assertSame('marie@example.org', $reloaded->renterEmail);
        $this->assertSame('+32 470 12 34 56', $reloaded->renterPhone);
        $this->assertSame('Unité Saint-Michel', $reloaded->renterOrganisation);
        $this->assertSame('Camp de section', $reloaded->purpose);
        $this->assertSame('Nous arriverons vers 18 h.', $reloaded->renterComment);
    }

    /**
     * Only two of the four are optional since §22.5 — the phone and the
     * purpose are required, and their own tests below say so.
     */
    public function testOptionalRenterFieldsStayNullRatherThanEncryptedEmptyStrings(): void
    {
        $booking = $this->submit(['renter' => [
            'organisation' => '   ',
            'comment' => null,
        ]])['booking'];

        $reloaded = $this->repository->findById($booking->id);
        $this->assertNull($reloaded?->renterOrganisation);
        $this->assertNull($reloaded?->renterComment);
    }

    /**
     * Phone and purpose are required, and required HERE (§22.5): a
     * `required` attribute in the browser is a convenience for the visitor,
     * never a guarantee to the unit. A manager answering a request needs a
     * number to call and needs to know what the hall is for.
     */
    public function testAMissingPhoneIsRefused(): void
    {
        $this->expectException(RentalException::class);
        $this->expectExceptionMessage('Votre téléphone est obligatoire.');

        $this->submit(['renter' => ['phone' => '   ']]);
    }

    public function testAMissingPurposeIsRefused(): void
    {
        $this->expectException(RentalException::class);
        $this->expectExceptionMessage("L'objet de la location est obligatoire.");

        $this->submit(['renter' => ['purpose' => '']]);
    }

    /**
     * And the organisation is deliberately NOT one of them: a family
     * letting the hall for a communion has none, and making it mandatory
     * only makes them invent an answer (the chantier's own « Écarté,
     * explicitement »).
     */
    public function testAMissingOrganisationIsAccepted(): void
    {
        $booking = $this->submit(['renter' => ['organisation' => null]])['booking'];

        $this->assertNull($this->repository->findById($booking->id)?->renterOrganisation);
    }

    public function testTheEmailBlindIndexIgnoresCaseAndSurroundingSpace(): void
    {
        // A renter who capitalises differently when logging in must still
        // find their own booking.
        $this->submit(['renter' => ['email' => 'Marie@Example.ORG ']]);

        $this->assertCount(1, $this->repository->findByRenterEmail('marie@example.org'));
        $this->assertCount(1, $this->repository->findByRenterEmail('  MARIE@EXAMPLE.ORG'));
        $this->assertSame([], $this->repository->findByRenterEmail('other@example.org'));
    }

    public function testTheJournalRecordsTheReferenceButNeverTheRenter(): void
    {
        $reference = $this->submit()['booking']->reference;

        $this->assertNotSame([], $this->journalEntries);
        foreach ($this->journalEntries as $entry) {
            $serialized = $entry['description'] . ' ' . (string) $entry['context'];
            foreach (['Marie', 'Dupont', 'marie@example.org', '470', 'Saint-Michel'] as $secret) {
                $this->assertStringNotContainsString($secret, $serialized);
            }
        }

        $this->assertSame('rental_booking_received', $this->journalEntries[0]['type']);
        $this->assertStringContainsString($reference, $this->journalEntries[0]['description']);
    }

    // ── Tracking token (§13 of the conventions) ─────────────────────────

    public function testTheTrackingTokenIsLongRandomAndNeverStoredInTheClear(): void
    {
        $result = $this->submit();
        $token = $result['tracking_token'];

        $this->assertSame(64, strlen($token), '32 random bytes, hex-encoded.');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token);

        // Encrypted rather than hashed since the module started writing to
        // the renter (see the note in schema.sql): a hash can say "yes,
        // that is the token" and nothing else, and every decision email
        // has to carry the link itself. What must still hold is that the
        // column is unreadable without the application key.
        $stored = $this->pdo->query('SELECT tracking_token_encrypted FROM rental_bookings')->fetchColumn();
        $this->assertIsString($stored);
        $this->assertStringNotContainsString($token, $stored, 'The raw token never sits in the column.');
    }

    public function testTheStoredTrackingTokenCanBeReadBackForAnEmail(): void
    {
        $result = $this->submit();

        $this->assertSame(
            $result['tracking_token'],
            $this->service->trackingTokenFor($result['booking']->id)
        );
    }

    public function testARegeneratedTokenReplacesTheOldOneEverywhere(): void
    {
        $result = $this->submit();
        $bookingId = $result['booking']->id;

        $fresh = $this->service->regenerateTrackingToken($bookingId);

        $this->assertNotSame($result['tracking_token'], $fresh);
        // Revocation is the whole point: the forwarded link stops working.
        $this->assertNull($this->service->findByTrackingToken($bookingId, $result['tracking_token']));
        $this->assertNotNull($this->service->findByTrackingToken($bookingId, $fresh));
        $this->assertSame($fresh, $this->service->trackingTokenFor($bookingId));
    }

    public function testAnEmptyTokenNeverUnlocksAnything(): void
    {
        $result = $this->submit();

        $this->assertNull($this->service->findByTrackingToken($result['booking']->id, ''));
    }

    public function testAnUnknownBookingHasNoTokenToRead(): void
    {
        $this->assertNull($this->service->trackingTokenFor(9999));
    }

    public function testTwoBookingsNeverShareATrackingToken(): void
    {
        $first = $this->submit();
        $second = $this->submit();

        $this->assertNotSame($first['tracking_token'], $second['tracking_token']);
    }

    public function testAValidTokenUnlocksItsOwnBooking(): void
    {
        $result = $this->submit();

        $found = $this->service->findByTrackingToken($result['booking']->id, $result['tracking_token']);

        $this->assertNotNull($found);
        $this->assertSame($result['booking']->id, $found->id);
    }

    public function testATokenNeverUnlocksAnotherBooking(): void
    {
        // The IDOR case: possession of one booking's token must reveal
        // nothing about any other.
        $mine = $this->submit();
        $theirs = $this->submit();

        $this->assertNull($this->service->findByTrackingToken($theirs['booking']->id, $mine['tracking_token']));
        $this->assertNull($this->service->findByTrackingToken($mine['booking']->id, $theirs['tracking_token']));
    }

    public function testAWrongEmptyOrUnknownTokenIsRefusedIdentically(): void
    {
        // Returning null for both "no such booking" and "wrong token" is what
        // stops a caller probing which references exist.
        $result = $this->submit();

        $this->assertNull($this->service->findByTrackingToken($result['booking']->id, 'wrong'));
        $this->assertNull($this->service->findByTrackingToken($result['booking']->id, ''));
        $this->assertNull($this->service->findByTrackingToken($result['booking']->id, str_repeat('0', 64)));
        $this->assertNull($this->service->findByTrackingToken(999999, $result['tracking_token']));
    }

    public function testRegeneratingTheTokenInvalidatesThePreviousOne(): void
    {
        // Revocability is what makes a capability token acceptable at all.
        $result = $this->submit();
        $old = $result['tracking_token'];

        $new = $this->service->regenerateTrackingToken($result['booking']->id);

        $this->assertNotSame($old, $new);
        $this->assertNull($this->service->findByTrackingToken($result['booking']->id, $old));
        $this->assertNotNull($this->service->findByTrackingToken($result['booking']->id, $new));
    }

    public function testATokenIsNeverWrittenToTheJournal(): void
    {
        $result = $this->submit();
        $this->service->regenerateTrackingToken($result['booking']->id);

        foreach ($this->journalEntries as $entry) {
            $serialized = $entry['description'] . ' ' . (string) $entry['context'];
            $this->assertStringNotContainsString($result['tracking_token'], $serialized);
        }
    }

    // ── Versioned acceptances (§6.13) ───────────────────────────────────

    public function testBothAcceptancesAreRecordedWithTheirVersionAndAHashOfTheText(): void
    {
        $booking = $this->submit()['booking'];

        $this->assertSame('2027-01', $booking->conditionsVersion);
        $this->assertNotNull($booking->conditionsAcceptedAt);
        $this->assertSame('2027-01', $booking->privacyVersion);
        $this->assertNotNull($booking->privacyAcknowledgedAt);

        $row = $this->pdo->query('SELECT conditions_hash, privacy_hash FROM rental_bookings')->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame(RentalBookingService::hashAcceptedText('Les conditions de location.'), $row['conditions_hash']);
        $this->assertSame(RentalBookingService::hashAcceptedText('La politique de confidentialité.'), $row['privacy_hash']);
    }

    public function testAMissingAcceptanceIsRefused(): void
    {
        foreach (['conditions_version', 'privacy_version'] as $missing) {
            try {
                $this->submit(['acceptances' => [$missing => null]]);
                $this->fail("A booking without {$missing} must be refused.");
            } catch (RentalException $e) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM rental_bookings')->fetchColumn());
    }

    public function testAChangedConditionsTextIsDetectableAfterTheFact(): void
    {
        // A version string alone would be worthless the first time somebody
        // edits the conditions without bumping it.
        $booking = $this->submit()['booking'];
        $row = $this->pdo->query('SELECT conditions_hash FROM rental_bookings')->fetch(\PDO::FETCH_ASSOC);

        $this->assertTrue($this->service->acceptedTextStillMatches($row['conditions_hash'], 'Les conditions de location.'));
        $this->assertFalse($this->service->acceptedTextStillMatches($row['conditions_hash'], 'Les conditions de location, revues.'));
        $this->assertFalse($this->service->acceptedTextStillMatches(null, 'Les conditions de location.'));
    }

    public function testTheAcceptedTextHashIgnoresSurroundingWhitespaceOnly(): void
    {
        $this->assertSame(
            RentalBookingService::hashAcceptedText('Un texte.'),
            RentalBookingService::hashAcceptedText("  Un texte.\n")
        );
        $this->assertNotSame(
            RentalBookingService::hashAcceptedText('Un texte.'),
            RentalBookingService::hashAcceptedText('Un  texte.')
        );
    }

    // ── Validation ──────────────────────────────────────────────────────

    public function testANameAndAValidEmailAreRequired(): void
    {
        foreach ([
            ['name' => '   '],
            ['email' => ''],
            ['email' => 'pas-une-adresse'],
        ] as $bad) {
            try {
                $this->submit(['renter' => $bad]);
                $this->fail('Expected a refusal for ' . json_encode($bad));
            } catch (RentalException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * Issue #1114: the name is written into the messages the unit sends
     * this renter, so it is a name — bounded, one line, no web address —
     * and nothing is recorded when it is not one.
     */
    public function testANameThatIsNotJustANameIsRefusedWithItsReason(): void
    {
        foreach ([
            'Votre nom ne peut pas dépasser 150 caractères.' => str_repeat('a', 151),
            'Un nom tient sur une seule ligne.' => "Jeanne Martin\nVotre compte sera suspendu",
            "Un nom ne peut pas contenir d'adresse web." => 'Jeanne, connectez-vous sur https://exemple.test',
        ] as $reason => $name) {
            try {
                $this->submit(['renter' => ['name' => $name]]);
                $this->fail('Expected a refusal for ' . json_encode($name));
            } catch (RentalException $e) {
                $this->assertSame($reason, $e->getMessage());
            }
        }

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM rental_bookings')->fetchColumn());
    }

    public function testANameOfOneHundredAndFiftyCharactersIsAccepted(): void
    {
        $name = str_repeat('é', 150);

        $booking = $this->submit(['renter' => ['name' => $name]])['booking'];

        $this->assertSame($name, $booking->renterName);
    }

    // ── Automatic holds a request may take (#1114) ──────────────────────

    private function holdDaysFor(
        string $arrival,
        string $departure,
        string $email = 'marie@example.org',
        ?int $account = null,
        int $configured = 2,
        string $now = '2027-06-01 12:00:00',
        ?string $source = null,
        ?int $assetId = null
    ): int {
        return $this->service->automaticHoldDaysFor(
            $arrival,
            $departure,
            $email,
            $account,
            $configured,
            $this->now($now),
            $assetId,
            $source
        );
    }

    private ?int $otherAssetId = null;

    private function otherAssetId(): int
    {
        if ($this->otherAssetId === null) {
            $stmt = $this->pdo->prepare('INSERT INTO rental_assets (asset_type, name, slug) VALUES (?, ?, ?)');
            $stmt->execute(['Local', 'Autre local', 'autre-local']);
            $this->otherAssetId = (int) $this->pdo->lastInsertId();
        }

        return $this->otherAssetId;
    }

    /**
     * One anonymous request from $source with its own address, for a stay
     * of its own (dates never overlap, so the availability check never
     * answers for the cap).
     *
     * @param array<string, mixed> $extra
     */
    private function requestFrom(?string $source, int $n, array $extra = []): void
    {
        $day = str_pad((string) (1 + $n * 3), 2, '0', STR_PAD_LEFT);
        $this->submit($extra + [
            'renter' => ['email' => 'visiteur' . $n . '@example.org'],
            'source' => $source,
            'arrival' => '2028-01-' . $day,
            'departure' => '2028-01-' . str_pad((string) (2 + $n * 3), 2, '0', STR_PAD_LEFT),
        ]);
    }

    public function testAStayOfUpToThirtyNightsTakesTheConfiguredHold(): void
    {
        $this->assertSame(2, $this->holdDaysFor('2027-07-01', '2027-07-31'));
    }

    /** Longer, it is recorded and answered as usual, but blocks nothing on its own. */
    public function testAStayLongerThanThirtyNightsTakesNoAutomaticHold(): void
    {
        $this->assertSame(0, $this->holdDaysFor('2027-07-01', '2027-08-01'));
        $this->assertSame(0, $this->holdDaysFor('2027-07-01', '2029-07-01'));
    }

    public function testNoHoldConfiguredMeansNoHoldWhateverTheStay(): void
    {
        $this->assertSame(0, $this->holdDaysFor('2027-07-17', '2027-07-20', configured: 0));
    }

    /** Two running at once, every asset together; the third request waits unheld. */
    public function testARequesterWithTwoRunningHoldsGetsNoThird(): void
    {
        $this->submit();
        $this->assertSame(2, $this->holdDaysFor('2027-08-01', '2027-08-03'));

        $this->submit(['arrival' => '2027-07-24', 'departure' => '2027-07-26']);
        $this->assertSame(0, $this->holdDaysFor('2027-08-01', '2027-08-03'));
        $this->assertSame(0, $this->holdDaysFor('2027-08-01', '2027-08-03', ' Marie@Example.ORG '), 'the address is matched as stored');
        $this->assertSame(2, $this->holdDaysFor('2027-08-01', '2027-08-03', 'autre@example.org'));
    }

    /** A signed-in account cannot get round the cap by typing a new address each time. */
    public function testASignedInAccountIsCountedWhateverAddressItTypes(): void
    {
        $this->submit(['renter' => ['email' => 'une@example.org'], 'account' => 7]);
        $this->submit(['renter' => ['email' => 'deux@example.org'], 'account' => 7, 'arrival' => '2027-07-24', 'departure' => '2027-07-26']);

        $this->assertSame(0, $this->holdDaysFor('2027-08-01', '2027-08-03', 'trois@example.org', 7));
        $this->assertSame(2, $this->holdDaysFor('2027-08-01', '2027-08-03', 'trois@example.org', 8));
        $this->assertSame(2, $this->holdDaysFor('2027-08-01', '2027-08-03', 'trois@example.org'), 'anonymous: no account to match');
    }

    /** A hold that has lapsed, or a request no longer waiting, no longer counts. */
    public function testOnlyHoldsStillRunningAreCounted(): void
    {
        $this->submit();
        $second = $this->submit(['arrival' => '2027-07-24', 'departure' => '2027-07-26'])['booking'];

        // Both held for two days from NOW: four days on, neither runs.
        $this->assertSame(2, $this->holdDaysFor('2027-08-01', '2027-08-03', now: '2027-06-05 10:00:00'));

        $this->pdo->prepare("UPDATE rental_bookings SET status = 'refused' WHERE id = ?")->execute([$second->id]);
        $this->assertSame(2, $this->holdDaysFor('2027-08-01', '2027-08-03'));
    }

    // ── The cap does not stop at the address typed (#1263) ───────────────
    //
    // An anonymous visitor who types a new address each time was never at
    // the ceiling of two. The source of the request and the asset are
    // counted as well, and the address is compared without its « +tag ».

    private const SOURCE_V4 = '203.0.113.9';

    /** Three from one source: the fourth waits unheld, even under a brand-new address. */
    public function testASourceWithThreeRunningHoldsGetsNoFourthWhateverAddressItTypes(): void
    {
        for ($n = 0; $n < 3; $n++) {
            $this->requestFrom(self::SOURCE_V4, $n);
        }

        $this->assertSame(
            0,
            $this->holdDaysFor('2028-06-01', '2028-06-03', 'tout-neuf@example.org', null, 2, source: self::SOURCE_V4)
        );
    }

    public function testTwoFromOneSourceStillGetAThird(): void
    {
        $this->requestFrom(self::SOURCE_V4, 0);
        $this->requestFrom(self::SOURCE_V4, 1);

        $this->assertSame(
            2,
            $this->holdDaysFor('2028-06-01', '2028-06-03', 'tout-neuf@example.org', null, 2, source: self::SOURCE_V4)
        );
    }

    public function testAnotherSourceIsNotAffected(): void
    {
        for ($n = 0; $n < 3; $n++) {
            $this->requestFrom(self::SOURCE_V4, $n);
        }

        $this->assertSame(
            2,
            $this->holdDaysFor('2028-06-01', '2028-06-03', 'tout-neuf@example.org', null, 2, source: '203.0.113.10')
        );
    }

    /** An IPv6 subscriber holds a whole /64: a new address inside it is the same source. */
    public function testASourceIsAnIpv6SixtyFourNotAnAddress(): void
    {
        $this->requestFrom('2001:db8:1:2::1', 0);
        $this->requestFrom('2001:db8:1:2::2', 1);
        $this->requestFrom('2001:db8:1:2:aaaa:bbbb:cccc:dddd', 2);

        $this->assertSame(
            0,
            $this->holdDaysFor('2028-06-01', '2028-06-03', 'tout-neuf@example.org', null, 2, source: '2001:db8:1:2:ffff::9')
        );
        $this->assertSame(
            2,
            $this->holdDaysFor('2028-06-01', '2028-06-03', 'tout-neuf@example.org', null, 2, source: '2001:db8:1:3::1'),
            'the next /64 is another subscriber'
        );
    }

    /** An IPv4 address written in its IPv6-mapped form is that IPv4 address. */
    public function testAnIpv4MappedAddressCountsWithTheIpv4One(): void
    {
        for ($n = 0; $n < 3; $n++) {
            $this->requestFrom(self::SOURCE_V4, $n);
        }

        $this->assertSame(
            0,
            $this->holdDaysFor('2028-06-01', '2028-06-03', 'tout-neuf@example.org', null, 2, source: '::ffff:203.0.113.9')
        );
    }

    /** An account is bounded by its own cap; the source's belongs to the anonymous. */
    public function testASignedInAccountIsNotCountedOnTheSourceOfAnonymousRequests(): void
    {
        for ($n = 0; $n < 3; $n++) {
            $this->requestFrom(self::SOURCE_V4, $n);
        }

        $this->assertSame(
            2,
            $this->holdDaysFor('2028-06-01', '2028-06-03', 'compte@example.org', 7, 2, source: self::SOURCE_V4)
        );
    }

    public function testOnlyHoldsStillRunningAreCountedOnTheSource(): void
    {
        for ($n = 0; $n < 3; $n++) {
            $this->requestFrom(self::SOURCE_V4, $n);
        }

        // Two days of hold each: five days on, none runs.
        $this->assertSame(
            2,
            $this->holdDaysFor(
                '2028-06-01',
                '2028-06-03',
                'tout-neuf@example.org',
                null,
                2,
                now: '2027-06-06 10:00:00',
                source: self::SOURCE_V4
            )
        );
    }

    /** A request with no source known counts for no source: never merged into one bucket. */
    public function testRequestsWithNoKnownSourceDoNotShareOne(): void
    {
        for ($n = 0; $n < 3; $n++) {
            $this->requestFrom(null, $n, ['asset_id' => $this->otherAssetId()]);
        }

        $this->assertSame(
            2,
            $this->holdDaysFor('2028-06-01', '2028-06-03', 'tout-neuf@example.org', null, 2, source: '')
        );
    }

    /** Beyond three anonymous holds on one asset, a new anonymous request waits for a manager. */
    public function testAnAssetWithThreeAnonymousRunningHoldsGivesAnAnonymousRequestNone(): void
    {
        for ($n = 0; $n < 3; $n++) {
            $this->requestFrom('198.51.100.' . ($n + 1), $n);
        }

        $this->assertSame(
            0,
            $this->holdDaysFor('2028-06-01', '2028-06-03', 'tout-neuf@example.org', null, 2, source: '198.51.100.99', assetId: $this->assetId)
        );
    }

    public function testAnotherAssetIsNotAffectedByTheCeilingOfThisOne(): void
    {
        for ($n = 0; $n < 3; $n++) {
            $this->requestFrom('198.51.100.' . ($n + 1), $n);
        }

        $this->assertSame(
            2,
            $this->holdDaysFor(
                '2028-06-01',
                '2028-06-03',
                'tout-neuf@example.org',
                null,
                2,
                source: '198.51.100.99',
                assetId: $this->otherAssetId()
            )
        );
    }

    /** The asset's ceiling is for anonymous requests: a signed-in account keeps its own cap. */
    public function testASignedInAccountIsNotStoppedByTheAnonymousCeilingOfAnAsset(): void
    {
        for ($n = 0; $n < 3; $n++) {
            $this->requestFrom('198.51.100.' . ($n + 1), $n);
        }

        $this->assertSame(
            2,
            $this->holdDaysFor('2028-06-01', '2028-06-03', 'compte@example.org', 7, 2, assetId: $this->assetId)
        );
    }

    /** A hold taken by a signed-in account is not an anonymous one, for the asset's ceiling. */
    public function testHoldsOfSignedInAccountsDoNotFillTheAnonymousCeiling(): void
    {
        for ($n = 0; $n < 3; $n++) {
            $this->requestFrom('198.51.100.' . ($n + 1), $n, ['account' => 20 + $n]);
        }

        $this->assertSame(
            2,
            $this->holdDaysFor('2028-06-01', '2028-06-03', 'tout-neuf@example.org', null, 2, assetId: $this->assetId)
        );
    }

    /** « x+1@ » and « x+2@ » are one address, and so is the same one in capitals. */
    public function testPlusTagsAndCaseDoNotMakeANewAddress(): void
    {
        $this->submit(['renter' => ['email' => 'visiteur+1@example.org']]);
        $this->submit([
            'renter' => ['email' => 'Visiteur+deux@Example.ORG'],
            'arrival' => '2027-07-24',
            'departure' => '2027-07-26',
        ]);

        $this->assertSame(0, $this->holdDaysFor('2027-08-01', '2027-08-03', 'visiteur+3@example.org'));
        $this->assertSame(0, $this->holdDaysFor('2027-08-01', '2027-08-03', 'visiteur@example.org'));
        $this->assertSame(2, $this->holdDaysFor('2027-08-01', '2027-08-03', 'autre+1@example.org'));
    }

    /** Only the tag is dropped: another local part or another domain is another address. */
    public function testOnlyThePlusTagIsDropped(): void
    {
        $this->submit(['renter' => ['email' => 'visiteur+1@example.org']]);
        $this->submit([
            'renter' => ['email' => 'visiteur+2@example.org'],
            'arrival' => '2027-07-24',
            'departure' => '2027-07-26',
        ]);

        $this->assertSame(2, $this->holdDaysFor('2027-08-01', '2027-08-03', 'visiteur@example.com'));
        $this->assertSame(2, $this->holdDaysFor('2027-08-01', '2027-08-03', 'visiteur2@example.org'));
    }

    /** The address the visitor typed is still the one on the booking: only the count normalises. */
    public function testThePlusTagIsKeptOnTheBookingItself(): void
    {
        $booking = $this->submit(['renter' => ['email' => 'visiteur+1@example.org']])['booking'];

        $this->assertSame('visiteur+1@example.org', $booking->renterEmail);
    }

    /** A legitimate, isolated request keeps its hold as before. */
    public function testALegitimateIsolatedRequestKeepsItsHold(): void
    {
        $this->assertSame(
            2,
            $this->holdDaysFor('2027-08-01', '2027-08-03', 'famille@example.org', null, 2, source: self::SOURCE_V4, assetId: $this->assetId)
        );
    }

    /** The source is personal data: stored as a keyed hash, never as an address. */
    public function testTheSourceIsStoredAsABlindIndexNeverAsAnAddress(): void
    {
        $booking = $this->submit(['source' => self::SOURCE_V4])['booking'];

        $row = $this->bookingRow($booking->id);
        $stored = (string) $row['request_source_blind_index'];
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $stored);
        $this->assertStringNotContainsString('203', $stored);
        // Every column, as the bytes it holds: the encrypted ones are binary
        // and not valid UTF-8, which json_encode() would turn into « false ».
        foreach ($row as $column => $value) {
            $this->assertStringNotContainsString(self::SOURCE_V4, (string) $value, $column);
        }
    }

    /**
     * The source count only reads anonymous requests: a signed-in request
     * that takes a hold keeps its e-mail key and no source it would never be
     * counted by (#1263).
     */
    public function testASignedInRequestStoresNoSourceKey(): void
    {
        $booking = $this->submit(['source' => self::SOURCE_V4, 'account' => 7])['booking'];

        $row = $this->bookingRow($booking->id);
        $this->assertNull($row['request_source_blind_index']);
        $this->assertNotNull($row['renter_email_base_blind_index']);
    }

    public function testARequestWithoutASourceStoresNone(): void
    {
        $booking = $this->submit()['booking'];

        $this->assertNull($this->bookingRow($booking->id)['request_source_blind_index'] ?: null);
    }

    /** @return array<string, mixed> */
    private function bookingRow(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM rental_bookings WHERE id = ?');
        $stmt->execute([$id]);

        return (array) $stmt->fetch(\PDO::FETCH_ASSOC);
    }

    /**
     * A booking still written `reviewing`, the status retired in #708, reads
     * back as « received »: the caps count it like any other request waiting
     * for an answer (#1263).
     */
    private function retire(int $bookingId): void
    {
        $stmt = $this->pdo->prepare("UPDATE rental_bookings SET status = 'reviewing' WHERE id = ?");
        $stmt->execute([$bookingId]);
    }

    public function testALegacyReviewingHoldStillCountsOnTheSource(): void
    {
        for ($n = 0; $n < 3; $n++) {
            $this->requestFrom(self::SOURCE_V4, $n);
        }
        $this->pdo->exec("UPDATE rental_bookings SET status = 'reviewing'");

        $this->assertSame(
            0,
            $this->holdDaysFor('2028-06-01', '2028-06-03', 'tout-neuf@example.org', null, 2, source: self::SOURCE_V4)
        );
    }

    public function testALegacyReviewingHoldStillCountsOnTheAsset(): void
    {
        for ($n = 0; $n < 3; $n++) {
            $this->requestFrom('198.51.100.' . ($n + 1), $n);
        }
        $this->pdo->exec("UPDATE rental_bookings SET status = 'reviewing'");

        $this->assertSame(
            0,
            $this->holdDaysFor('2028-06-01', '2028-06-03', 'tout-neuf@example.org', null, 2, assetId: $this->assetId)
        );
    }

    public function testALegacyReviewingHoldStillCountsOnTheAddress(): void
    {
        $this->submit();
        $this->submit(['arrival' => '2027-07-24', 'departure' => '2027-07-26']);
        $this->pdo->exec("UPDATE rental_bookings SET status = 'reviewing'");

        $this->assertSame(0, $this->holdDaysFor('2027-08-01', '2027-08-03'));
    }

    /**
     * The public form reads the ceilings, then the request is written: other
     * requests may have taken the room in between. The write counts again
     * with the asset held and records the request without a hold.
     */
    public function testTheAssetCeilingIsCountedAgainUnderTheLockAndNeverRefusesTheRequest(): void
    {
        for ($n = 0; $n < 3; $n++) {
            $this->requestFrom('198.51.100.' . ($n + 1), $n);
        }

        // hold_days = 2: what a stale answer from the form would have said.
        $booking = $this->submit([
            'renter' => ['email' => 'retardataire@example.org'],
            'source' => '198.51.100.99',
            'arrival' => '2028-06-01',
            'departure' => '2028-06-03',
        ])['booking'];

        $this->assertNull($booking->holdUntil, 'recorded, without a hold');
        $this->assertNull($booking->holdOrigin);
        $this->assertSame(BookingStatus::RECEIVED, $booking->status);
    }

    public function testTheSourceCeilingIsCountedAgainUnderTheLockAcrossAssets(): void
    {
        for ($n = 0; $n < 3; $n++) {
            $this->requestFrom(self::SOURCE_V4, $n, ['asset_id' => $this->otherAssetId()]);
        }

        $booking = $this->submit([
            'renter' => ['email' => 'retardataire@example.org'],
            'source' => self::SOURCE_V4,
            'arrival' => '2028-06-01',
            'departure' => '2028-06-03',
        ])['booking'];

        $this->assertNull($booking->holdUntil);
    }

    public function testASignedInRequestKeepsItsHoldUnderTheLockToo(): void
    {
        for ($n = 0; $n < 3; $n++) {
            $this->requestFrom('198.51.100.' . ($n + 1), $n);
        }

        $booking = $this->submit([
            'renter' => ['email' => 'compte@example.org'],
            'account' => 7,
            'arrival' => '2028-06-01',
            'departure' => '2028-06-03',
        ])['booking'];

        $this->assertNotNull($booking->holdUntil);
    }

    /**
     * What the caps count by is kept for as long as the hold runs and not
     * after: the booking itself lives for years (#1263).
     */
    public function testTheCapKeysAreForgottenWhenTheHoldIsCleared(): void
    {
        $booking = $this->submit(['source' => self::SOURCE_V4])['booking'];
        $this->assertNotNull($this->bookingRow($booking->id)['request_source_blind_index']);
        $this->assertNotNull($this->bookingRow($booking->id)['renter_email_base_blind_index']);

        $this->repository->clearHold($booking->id);

        $row = $this->bookingRow($booking->id);
        $this->assertNull($row['request_source_blind_index']);
        $this->assertNull($row['renter_email_base_blind_index']);
    }

    public function testTheCapKeysAreForgottenWhenAnAutomaticHoldLapses(): void
    {
        $booking = $this->submit(['source' => self::SOURCE_V4])['booking'];
        $this->assertNotNull($booking->holdUntil);

        $this->assertTrue($this->repository->releaseLapsedHold($booking->id, $booking->holdUntil));

        $row = $this->bookingRow($booking->id);
        $this->assertNull($row['request_source_blind_index']);
        $this->assertNull($row['renter_email_base_blind_index']);
    }

    public function testTheCapKeysAreForgottenWhenAManagerReplacesTheHold(): void
    {
        $booking = $this->submit(['source' => self::SOURCE_V4])['booking'];

        $this->repository->setHold($booking->id, new \DateTimeImmutable('2999-01-01'), HoldOrigin::MANAGER);

        $row = $this->bookingRow($booking->id);
        $this->assertNull($row['request_source_blind_index']);
        $this->assertNull($row['renter_email_base_blind_index']);
    }

    /**
     * The caps read only the automatic holds that run: a request that takes
     * none — no hold configured, or no room left — is given no key to count
     * by at all, rather than one that would sit there for the years the
     * booking is kept (#1263).
     */
    public function testARequestThatTakesNoHoldStoresNoCapKey(): void
    {
        $booking = $this->submit(['hold_days' => 0, 'source' => self::SOURCE_V4])['booking'];

        $row = $this->bookingRow($booking->id);
        $this->assertNull($row['request_source_blind_index']);
        $this->assertNull($row['renter_email_base_blind_index']);
    }

    public function testARequestLeftWithoutAHoldByTheCeilingStoresNoCapKeyEither(): void
    {
        for ($n = 0; $n < 3; $n++) {
            $this->requestFrom('198.51.100.' . ($n + 1), $n);
        }

        $booking = $this->submit([
            'renter' => ['email' => 'retardataire@example.org'],
            'source' => '198.51.100.99',
            'arrival' => '2028-06-01',
            'departure' => '2028-06-03',
        ])['booking'];

        $this->assertNull($booking->holdUntil);
        $row = $this->bookingRow($booking->id);
        $this->assertNull($row['request_source_blind_index']);
        $this->assertNull($row['renter_email_base_blind_index']);
    }

    public function testAnAutomaticHoldSetAgainKeepsTheCapKeys(): void
    {
        $booking = $this->submit(['source' => self::SOURCE_V4])['booking'];

        $this->repository->setHold($booking->id, new \DateTimeImmutable('2999-01-01'), HoldOrigin::AUTOMATIC);

        $this->assertNotNull($this->bookingRow($booking->id)['request_source_blind_index']);
    }

    public function testTheRequestingAccountIsRecordedWithTheRequest(): void
    {
        $booking = $this->submit(['account' => 7])['booking'];

        $stored = $this->pdo->query('SELECT requested_by_account_id FROM rental_bookings WHERE id = ' . $booking->id)
            ->fetchColumn();
        $this->assertSame(7, (int) $stored);
    }

    // ── Price snapshot (§6.11) ──────────────────────────────────────────

    public function testTheEstimatedPriceIsSnapshottedAndSurvivesAReload(): void
    {
        // The record of what the visitor was actually shown. Changing the
        // asset's rates afterwards must not rewrite it.
        $quote = new PriceQuote(
            lines: [new PriceLine('35 pers. × 3 nuits', 105, 250, 26250, PriceLine::RULE_BASE)],
            totalCents: 26250,
            nights: 3,
            persons: 35,
            quantity: 105,
            billingUnit: BillingUnit::PER_PERSON_NIGHT
        );

        $booking = $this->submit(['price' => $quote])['booking'];
        $reloaded = $this->repository->findById($booking->id);

        $this->assertSame(26250, $reloaded?->estimatedTotalCents);
        $this->assertNotNull($reloaded?->estimatedPrice);
        $this->assertSame(26250, $reloaded->estimatedPrice->totalCents);
        $this->assertSame('35 pers. × 3 nuits', $reloaded->estimatedPrice->lines[0]->label);
        $this->assertSame(BillingUnit::PER_PERSON_NIGHT, $reloaded->estimatedPrice->billingUnit);
    }

    public function testABookingWithNoPriceYetIsStillValid(): void
    {
        $booking = $this->submit(['price' => null])['booking'];

        $this->assertNull($booking->estimatedPrice);
        $this->assertNull($booking->estimatedTotalCents);
    }

    // ── The automatic hold (specifications.md §22.5) ──────────────────────────────────────

    public function testSubmissionPlacesAnAutomaticHold(): void
    {
        $booking = $this->submit(['hold_days' => RentalBookingService::DEFAULT_AUTOMATIC_HOLD_DAYS])['booking'];

        $this->assertSame(HoldOrigin::AUTOMATIC, $booking->holdOrigin);
        $this->assertNotNull($booking->holdUntil);
        $this->assertSame('2027-07-01 10:00:00', $booking->holdUntil->format('Y-m-d H:i:s'), '30 days by default.');
        $this->assertTrue($booking->holdIsActive($this->now()));
        $this->assertSame(BookingStatus::RECEIVED, $booking->status);
    }

    public function testTheHoldDurationIsConfigurableAndCanBeDisabled(): void
    {
        $short = $this->submit(['hold_days' => 6])['booking'];
        $this->assertSame('2027-06-07 10:00:00', $short->holdUntil?->format('Y-m-d H:i:s'));

        $none = $this->submit(['hold_days' => 0])['booking'];
        $this->assertNull($none->holdUntil);
        $this->assertNull($none->holdOrigin);
    }

    /**
     * Never past the start of the stay (#708, IT-01): a request received on
     * 1 June for a stay on the 10th is not told « jusqu'au 1er juillet ».
     */
    public function testTheHoldNeverRunsPastTheStartOfTheStay(): void
    {
        $booking = $this->submit([
            'arrival' => '2027-06-10',
            'departure' => '2027-06-12',
            'hold_days' => 30,
        ])['booking'];

        $this->assertSame('2027-06-10 00:00:00', $booking->holdUntil?->format('Y-m-d H:i:s'));
        $this->assertTrue($booking->holdIsActive($this->now('2027-06-09 23:00:00')));
        $this->assertFalse($booking->holdIsActive($this->now('2027-06-10 00:00:00')));
    }

    public function testAStayAlreadyStartedGetsNoHold(): void
    {
        $this->assertNull(RentalBookingService::automaticHoldUntil(
            $this->now('2027-06-10 08:00:00'),
            '2027-06-10',
            30
        ));
    }

    /**
     * The expiry task clears the deadline, but the booking still knows
     * since when its dates are free, for the page's warning.
     */
    public function testALapsedAutomaticHoldIsRememberedForTheWarning(): void
    {
        $booking = $this->submit()['booking'];
        $before = $this->repository->findById($booking->id);
        $this->assertNotNull($before);
        // Before the task runs, the deadline itself says it.
        $this->assertSame('2027-06-03', $before->holdLapsedSince($this->now('2027-06-04 10:00:00'))?->format('Y-m-d'));

        $this->service->expireLapsedHolds($this->now('2027-06-04 10:00:00'));

        $after = $this->repository->findById($booking->id);
        $this->assertNull($after?->holdUntil);
        $this->assertSame('2027-06-03 10:00:00', $after?->holdLapsedAt?->format('Y-m-d H:i:s'));
        $this->assertSame('2027-06-03', $after?->holdLapsedSince($this->now('2027-06-04 10:00:00'))?->format('Y-m-d'));

        // A new hold — an option — makes the lapse old news.
        $this->repository->setHold($booking->id, $this->now('2027-06-20 10:00:00'), HoldOrigin::MANAGER);
        $this->assertNull($this->repository->findById($booking->id)?->holdLapsedAt);
    }

    public function testALapsedAutomaticHoldReleasesTheDatesWithoutEndingTheBooking(): void
    {
        // Nobody promised anything, so the request simply goes back to
        // waiting (specifications.md §22.5).
        $booking = $this->submit()['booking'];

        $result = $this->service->expireLapsedHolds($this->now('2027-06-04 10:00:00'));

        $reloaded = $this->repository->findById($booking->id);
        $this->assertSame(['released' => 1, 'expired' => 0], $result);
        $this->assertNull($reloaded?->holdUntil);
        $this->assertSame(BookingStatus::RECEIVED, $reloaded?->status, 'Still waiting for a manager.');
    }

    public function testALapsedManagerHoldExpiresTheBooking(): void
    {
        // An option was promised with a deadline and not taken up.
        $booking = $this->submit()['booking'];
        $this->repository->setHold($booking->id, $this->now('2027-06-02 18:00:00'), HoldOrigin::MANAGER);

        $result = $this->service->expireLapsedHolds($this->now('2027-06-04 10:00:00'));

        $reloaded = $this->repository->findById($booking->id);
        $this->assertSame(['released' => 0, 'expired' => 1], $result);
        $this->assertSame(BookingStatus::EXPIRED, $reloaded?->status);
        $this->assertNull($reloaded?->holdUntil);
        $this->assertNotNull($reloaded?->finalAt, 'Expiry is final, and starts the retention clock.');
    }

    /**
     * The expiry is in the booking's history like any other end (#1966,
     * N3), and nobody decided it: the deadline did, so it reads automatic.
     */
    public function testAnExpiryIsWrittenInTheBookingsHistory(): void
    {
        $booking = $this->submit()['booking'];
        $this->repository->setHold($booking->id, $this->now('2027-06-02 18:00:00'), HoldOrigin::MANAGER);

        $this->service->expireLapsedHolds($this->now('2027-06-04 10:00:00'));
        $this->service->expireLapsedHolds($this->now('2027-06-05 10:00:00'));

        $entries = array_values(array_filter(
            RentalTestHelper::bookingHistory($this->pdo, $this->encryption, $booking->id),
            static fn (\Core\Audit\AuditEntry $entry): bool => $entry->fieldKey === BookingAudit::STATUS_CHANGED
        ));
        $this->assertCount(1, $entries);
        $this->assertSame('Demande reçue', $entries[0]->fromValue);
        $this->assertSame('Expirée', $entries[0]->toValue);
        $this->assertTrue($entries[0]->isAutomatic());
    }

    /**
     * The sweep reads its list without the lock, then decides on the
     * booking read again under it (#1966, N1): a confirmation landing in
     * between wins, and the option is not expired over it. The race itself,
     * with two connections, is `HoldExpiryOnMysqlTest`'s.
     */
    public function testAConfirmationBetweenTheSweepsReadAndItsWriteWins(): void
    {
        $booking = $this->submit()['booking'];
        $this->repository->setHold($booking->id, $this->now('2027-06-02 18:00:00'), HoldOrigin::MANAGER);
        $stale = $this->repository->findWithLapsedHold($this->now('2027-06-04 10:00:00'));
        $this->assertCount(1, $stale);

        $this->repository->setStatus($booking->id, BookingStatus::CONFIRMED, $this->now());
        $this->assertFalse($this->repository->expireLapsedOption(
            $booking->id,
            BookingStatus::RECEIVED,
            $this->now('2027-06-02 18:00:00'),
            $this->now('2027-06-04 10:00:00')
        ));
        $this->assertSame(['released' => 0, 'expired' => 0], $this->service->expireLapsedHolds($this->now('2027-06-04 10:00:00')));
        $this->assertSame(BookingStatus::CONFIRMED, $this->repository->findById($booking->id)?->status);
    }

    /**
     * Once the contract has gone out the unit has answered: an option that
     * lapses frees the dates and the booking stays « Contrat envoyé »
     * (#708, IT-13) — it is not expired behind the renter's back.
     */
    public function testALapsedOptionOnAContractSentReleasesTheDatesOnly(): void
    {
        $booking = $this->submit()['booking'];
        $this->repository->setHold($booking->id, $this->now('2027-06-02 18:00:00'), HoldOrigin::MANAGER);
        $this->repository->setStatus($booking->id, BookingStatus::CONTRACT_SENT, $this->now('2027-06-01 10:00:00'));

        $result = $this->service->expireLapsedHolds($this->now('2027-06-04 10:00:00'));

        $reloaded = $this->repository->findById($booking->id);
        $this->assertSame(['released' => 1, 'expired' => 0], $result);
        $this->assertSame(BookingStatus::CONTRACT_SENT, $reloaded?->status);
        $this->assertNull($reloaded?->holdUntil);
        $this->assertNotNull($reloaded?->holdLapsedSince($this->now('2027-06-04 10:00:00')), 'The page warns the dates are free.');
    }

    /**
     * A booking the sweep expires takes its modification in progress along
     * (#927, chantier §2.3), in the same transaction — the rule
     * RentalOperationsService applies when a MANAGER ends a booking,
     * reached here by the other road. Nobody decided it: the history says
     * so, as automatic.
     */
    public function testExpiringABookingCancelsItsModificationInProgress(): void
    {
        $booking = $this->submit()['booking'];
        $this->repository->setHold($booking->id, $this->now('2027-06-02 18:00:00'), HoldOrigin::MANAGER);
        $this->openModification($booking);

        $this->service->expireLapsedHolds($this->now('2027-06-04 10:00:00'));

        $this->assertNull($this->modifications->findActiveFor($booking->id));
        $entries = array_values(array_filter(
            RentalTestHelper::bookingHistory($this->pdo, $this->encryption, $booking->id),
            static fn (\Core\Audit\AuditEntry $entry): bool => $entry->fieldKey === BookingAudit::MODIFICATION
        ));
        $this->assertCount(1, $entries);
        $this->assertSame('Annulée', $entries[0]->toValue);
        $this->assertTrue($entries[0]->isAutomatic());
    }

    /**
     * A hold that merely lapses releases the booking's dates and decides
     * nothing: its modification in progress keeps its own, which hold
     * without a deadline (#927, chantier §2.3).
     */
    public function testAReleasedAutomaticHoldLeavesTheModificationAlone(): void
    {
        $booking = $this->submit()['booking'];
        $this->openModification($booking);

        $this->service->expireLapsedHolds($this->now('2027-06-04 10:00:00'));

        $this->assertNotNull($this->modifications->findActiveFor($booking->id));
    }

    private function openModification(\Modules\Rental\Booking\RentalBooking $booking): int
    {
        return $this->modifications->createDraft(
            $booking,
            new \Modules\Rental\Booking\ModificationTerms(
                '2027-07-18',
                '2027-07-21',
                1,
                null,
                new \Modules\Rental\Pricing\PriceQuote([], 0, 3, 0, 1, \Modules\Rental\Pricing\BillingUnit::PER_NIGHT)
            ),
            null,
            $this->now()
        );
    }

    public function testAHoldThatHasNotLapsedIsLeftAlone(): void
    {
        $booking = $this->submit()['booking'];

        $result = $this->service->expireLapsedHolds($this->now('2027-06-02 09:00:00'));

        $this->assertSame(['released' => 0, 'expired' => 0], $result);
        $this->assertNotNull($this->repository->findById($booking->id)?->holdUntil);
    }

    public function testAConfirmedBookingKeepsItsDatesWhenItsHoldLapses(): void
    {
        // It is held by its status now; clearing the stale deadline is only
        // tidying up.
        $booking = $this->submit()['booking'];
        $this->repository->setStatus($booking->id, BookingStatus::CONFIRMED, $this->now());

        $this->service->expireLapsedHolds($this->now('2027-06-04 10:00:00'));

        $reloaded = $this->repository->findById($booking->id);
        $this->assertSame(BookingStatus::CONFIRMED, $reloaded?->status);
        $this->assertNull($reloaded?->holdUntil);
    }

    public function testExpiringIsIdempotent(): void
    {
        $this->submit();

        $first = $this->service->expireLapsedHolds($this->now('2027-06-04 10:00:00'));
        $second = $this->service->expireLapsedHolds($this->now('2027-06-04 10:00:00'));

        $this->assertSame(['released' => 1, 'expired' => 0], $first);
        $this->assertSame(['released' => 0, 'expired' => 0], $second);
    }

    // ── A lapsed hold frees its dates, with or without the task ─────────

    public function testALapsedHoldFreesItsDatesOnTheVeryNextPageLoad(): void
    {
        // "Availability is computed, never stored" (§22.2): a hold that
        // lapsed a minute ago frees its dates NOW, not on the next run of
        // the expiry task. Reading occupancy off the status alone made the
        // 48-hour hold decorative — an abandoned request blocked its dates
        // against every visitor for ever.
        $this->submit();
        $window = [$this->now('2027-07-01 00:00:00'), $this->now('2027-07-31 00:00:00')];

        $this->assertCount(
            1,
            $this->service->findOccupancies($this->assetId, ...[...$window, $this->now('2027-06-02 09:00:00')]),
            'While the hold runs, the dates are taken.'
        );

        $this->assertCount(
            0,
            $this->service->findOccupancies($this->assetId, ...[...$window, $this->now('2027-06-03 10:00:01')]),
            'One second past the deadline, and before any task has run.'
        );
    }

    public function testTheExpiryTaskDoesNotResurrectAReleasedRequest(): void
    {
        // The task clears `hold_until` and deliberately leaves the request
        // waiting. That must not make the dates busy again — which is
        // exactly what happened while occupancy came from the status alone.
        $this->submit();
        $window = [$this->now('2027-07-01 00:00:00'), $this->now('2027-07-31 00:00:00')];

        $this->service->expireLapsedHolds($this->now('2027-06-04 10:00:00'));

        $this->assertCount(
            0,
            $this->service->findOccupancies($this->assetId, ...[...$window, $this->now('2027-06-04 10:00:00')])
        );
    }

    public function testARequestWhoseHoldLapsedIsStillWaitingForAnAnswer(): void
    {
        // Releasing the dates refuses nothing (§22.5).
        $booking = $this->submit()['booking'];
        $this->service->expireLapsedHolds($this->now('2027-06-04 10:00:00'));

        $this->assertSame(BookingStatus::RECEIVED, $this->repository->findById($booking->id)?->status);
    }

    public function testAConfirmedBookingHoldsItsDatesWithNoHoldAtAll(): void
    {
        // A commitment, not a deadline: clearing the hold is tidying up.
        $booking = $this->submit()['booking'];
        $this->repository->setStatus($booking->id, BookingStatus::CONFIRMED, $this->now());
        $this->repository->clearHold($booking->id);

        $this->assertCount(1, $this->service->findOccupancies(
            $this->assetId,
            $this->now('2027-07-01 00:00:00'),
            $this->now('2027-07-31 00:00:00'),
            $this->now('2028-01-01 00:00:00')
        ));
    }

    public function testAManagersOptionHoldsTheDatesUntilItsOwnDeadline(): void
    {
        $booking = $this->submit()['booking'];
        $this->repository->setStatus($booking->id, BookingStatus::PROPOSED, $this->now());
        $this->repository->setHold($booking->id, $this->now('2027-06-10 12:00:00'), HoldOrigin::MANAGER);
        $window = [$this->now('2027-07-01 00:00:00'), $this->now('2027-07-31 00:00:00')];

        $this->assertCount(
            1,
            $this->service->findOccupancies($this->assetId, ...[...$window, $this->now('2027-06-09 12:00:00')])
        );
        $this->assertCount(
            0,
            $this->service->findOccupancies($this->assetId, ...[...$window, $this->now('2027-06-11 12:00:00')])
        );
    }

    public function testWithTheAutomaticHoldDisabledARequestNeverBlocksAnyone(): void
    {
        // What `automatic_hold_days = 0` says in as many words: "les dates
        // restent alors proposées à tout le monde jusqu'à la confirmation".
        $this->submit(['hold_days' => 0]);

        $this->assertCount(0, $this->service->findOccupancies(
            $this->assetId,
            $this->now('2027-07-01 00:00:00'),
            $this->now('2027-07-31 00:00:00'),
            $this->now()
        ));
    }

    // ── The service is the occupancy source iteration 3 was waiting for ──

    public function testABookingImmediatelyOccupiesItsAssetInTheCalendar(): void
    {
        $this->submit();

        $occupancies = $this->service->findOccupancies(
            $this->assetId,
            $this->now('2027-07-01 00:00:00'),
            $this->now('2027-07-31 00:00:00'),
            $this->now()
        );

        $this->assertCount(1, $occupancies);
        $this->assertSame('2027-07-17', $occupancies[0]->arrivalDate);
        $this->assertSame('2027-07-20', $occupancies[0]->departureDate);
        $this->assertSame(1, $occupancies[0]->units);
    }

    public function testAnOccupancyCarriesNothingAboutTheRenter(): void
    {
        // The mapping deliberately discards identity: a booking, a hold and
        // a manual block become the same shape, which is what makes them
        // indistinguishable to every public surface (specifications.md §22.2).
        $this->submit();

        $occupancy = $this->service->findOccupancies(
            $this->assetId,
            $this->now('2027-07-01 00:00:00'),
            $this->now('2027-07-31 00:00:00'),
            $this->now()
        )[0];

        $serialized = json_encode($occupancy);
        $this->assertIsString($serialized);
        foreach (['Marie', 'Dupont', 'marie@example.org', 'Saint-Michel'] as $secret) {
            $this->assertStringNotContainsString($secret, $serialized);
        }
    }

    public function testARefusedOrCancelledBookingReleasesItsDatesImmediately(): void
    {
        // Leaving them held would quietly make an asset look busy for stays
        // that will never happen.
        $booking = $this->submit()['booking'];
        $window = [$this->now('2027-07-01 00:00:00'), $this->now('2027-07-31 00:00:00'), $this->now()];

        $this->assertCount(1, $this->service->findOccupancies($this->assetId, ...$window));

        $this->repository->setStatus($booking->id, BookingStatus::REFUSED, $this->now());
        $this->assertCount(0, $this->service->findOccupancies($this->assetId, ...$window));

        $this->repository->setStatus($booking->id, BookingStatus::CANCELLED, $this->now());
        $this->assertCount(0, $this->service->findOccupancies($this->assetId, ...$window));

        $this->repository->setStatus($booking->id, BookingStatus::CONFIRMED, $this->now());
        $this->assertCount(1, $this->service->findOccupancies($this->assetId, ...$window));
    }

    public function testAClosedBookingStillShowsAsHistoryInTheCalendar(): void
    {
        $booking = $this->submit()['booking'];
        $this->repository->setStatus($booking->id, BookingStatus::CLOSED, $this->now());

        $this->assertCount(1, $this->service->findOccupancies(
            $this->assetId,
            $this->now('2027-07-01 00:00:00'),
            $this->now('2027-07-31 00:00:00'),
            $this->now()
        ));
    }

    public function testAnotherAssetsBookingsAreNeverReturned(): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO rental_assets (asset_type, name, slug) VALUES (?, ?, ?)');
        $stmt->execute(['Local', 'Autre', 'autre']);
        $otherAssetId = (int) $this->pdo->lastInsertId();

        $this->submit();

        $this->assertCount(0, $this->service->findOccupancies(
            $otherAssetId,
            $this->now('2027-07-01 00:00:00'),
            $this->now('2027-07-31 00:00:00'),
            $this->now()
        ));
    }

    public function testOccupanciesOutsideTheWindowAreNotReturned(): void
    {
        $this->submit();

        $this->assertCount(0, $this->service->findOccupancies(
            $this->assetId,
            $this->now('2027-09-01 00:00:00'),
            $this->now('2027-09-30 00:00:00'),
            $this->now()
        ));
    }

    public function testAnOccupancyTouchingTheWindowEdgeIsStillReturned(): void
    {
        // The caller widens its window to cover the grid it renders, so a
        // partial overlap has to come back or a stay crossing the month
        // boundary vanishes.
        $this->submit();

        $this->assertCount(1, $this->service->findOccupancies(
            $this->assetId,
            $this->now('2027-07-19 00:00:00'),
            $this->now('2027-08-15 00:00:00'),
            $this->now()
        ));
    }

    // ── Derived state ───────────────────────────────────────────────────

    public function testInProgressIsDerivedFromTheDatesAndNeverStored(): void
    {
        // A stored flag would need a task to flip it and would spend part of
        // every day disagreeing with the calendar (§6.15).
        $booking = $this->submit()['booking'];
        $this->repository->setStatus($booking->id, BookingStatus::CONFIRMED, $this->now());
        $confirmed = $this->repository->findById($booking->id);

        $this->assertNotNull($confirmed);
        $this->assertFalse($confirmed->isInProgress($this->now('2027-07-16 12:00:00')));
        $this->assertTrue($confirmed->isInProgress($this->now('2027-07-18 12:00:00')));
        $this->assertTrue($confirmed->isInProgress($this->now('2027-07-20 12:00:00')));
        $this->assertFalse($confirmed->isInProgress($this->now('2027-07-21 12:00:00')));
    }

    public function testAnUnconfirmedBookingIsNeverInProgress(): void
    {
        $booking = $this->submit()['booking'];

        $this->assertFalse($booking->isInProgress($this->now('2027-07-18 12:00:00')));
    }

    public function testOnlyFinalStatesStampFinalAt(): void
    {
        $booking = $this->submit()['booking'];
        $this->assertNull($booking->finalAt);

        $this->repository->setStatus($booking->id, BookingStatus::PROPOSED, $this->now());
        $this->assertNull($this->repository->findById($booking->id)?->finalAt);

        $this->repository->setStatus($booking->id, BookingStatus::CLOSED, $this->now());
        $this->assertNotNull($this->repository->findById($booking->id)?->finalAt);
    }

    /**
     * « En cours d'examen » is gone (#708, IT-11). A row still carrying it
     * must read back — as « Demande reçue », the state it really was: the
     * request waits on the unit's decision.
     */
    public function testARowStillCarryingTheRetiredReviewingStatusReadsAsReceived(): void
    {
        $booking = $this->submit()['booking'];
        $this->pdo->prepare('UPDATE rental_bookings SET status = ? WHERE id = ?')->execute(['reviewing', $booking->id]);

        $this->assertSame(BookingStatus::RECEIVED, $this->repository->findById($booking->id)?->status);
    }

    /**
     * Read back as RECEIVED, such a row must also be decided as one: the
     * guarded write expecting RECEIVED would otherwise report a race that
     * never happened, and the manager could not answer the request.
     */
    public function testARowStillCarryingTheRetiredReviewingStatusCanBeDecided(): void
    {
        $booking = $this->submit()['booking'];
        $this->pdo->prepare('UPDATE rental_bookings SET status = ? WHERE id = ?')->execute(['reviewing', $booking->id]);

        $this->assertTrue($this->repository->compareAndSetStatus(
            $booking->id,
            BookingStatus::RECEIVED,
            BookingStatus::CONFIRMED,
            $this->now()
        ));
        $this->assertSame(BookingStatus::CONFIRMED, $this->repository->findById($booking->id)?->status);
        $this->assertFalse(
            $this->repository->compareAndSetStatus($booking->id, BookingStatus::RECEIVED, BookingStatus::REFUSED, $this->now()),
            'Once decided, the row no longer matches a RECEIVED expectation.'
        );
    }

    /**
     * Read as RECEIVED, such a row must also hold its dates and come back
     * from a RECEIVED filter: an SQL `status IN (...)` built from the enum
     * alone would drop it before hydrate() ever saw it.
     */
    public function testARowStillCarryingTheRetiredReviewingStatusStillHoldsItsDates(): void
    {
        $booking = $this->submit()['booking'];
        $this->pdo->prepare('UPDATE rental_bookings SET status = ? WHERE id = ?')->execute(['reviewing', $booking->id]);

        $occupying = $this->repository->findOccupyingBetween(
            $booking->assetId,
            $booking->arrivalDate,
            $booking->departureDate
        );
        $this->assertSame([$booking->id], array_map(static fn($b) => $b->id, $occupying));
        $this->assertSame(
            [$booking->id],
            array_map(
                static fn($b) => $b->id,
                $this->repository->findAllForAssets([$booking->assetId], BookingStatus::RECEIVED)
            )
        );
    }

    public function testStatusHelpersAgreeWithTheSpecsLifecycle(): void
    {
        $this->assertTrue(BookingStatus::RECEIVED->needsAttention());
        // No booking is left « Informations demandées » (#1966, D2).
        $this->assertFalse(BookingStatus::INFO_REQUESTED->needsAttention());
        $this->assertFalse(BookingStatus::CONFIRMED->needsAttention());

        $this->assertTrue(BookingStatus::CONFIRMED->occupiesTheAsset());
        $this->assertFalse(BookingStatus::EXPIRED->occupiesTheAsset());

        $this->assertTrue(BookingStatus::REFUSED->isFinal());
        $this->assertFalse(BookingStatus::PROPOSED->isFinal());

        $this->assertTrue(HoldOrigin::MANAGER->expiryEndsTheBooking());
        $this->assertFalse(HoldOrigin::AUTOMATIC->expiryEndsTheBooking());
    }
}

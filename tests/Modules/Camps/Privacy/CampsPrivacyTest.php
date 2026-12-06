<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Camps\Privacy;

use Core\Audit\AuditEntry;
use Core\Audit\AuditRepository;
use Core\Audit\AuditService;
use Core\Audit\AuditSource;
use Core\Privacy\PrivacySubject;
use Modules\Camps\Privacy\CampsPersonalDataProvider;
use Modules\Camps\Privacy\CampsProcessingDeclarations;
use Modules\Camps\Repository\ContactRepository;
use Modules\Camps\Service\CampService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Privacy\ModulePrivacyTestCase;

/**
 * The camps module's answer to the RGPD contract (chantier #1672, IT-03):
 * a place's contacts are third parties found by their e-mail, a booker
 * and a review author are members — and none of them may linger in the
 * stays' change history once erased.
 */
#[Group('database')]
final class CampsPrivacyTest extends ModulePrivacyTestCase
{
    private int $placeId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pdo->exec("INSERT INTO camp_places (name) VALUES ('Ferme du Moulin')");
        $this->placeId = (int) $this->pdo->lastInsertId();
    }

    public function testTheDeclarationIsComplete(): void
    {
        $this->assertDeclarationsAreComplete(
            'camps',
            new CampsProcessingDeclarations(),
            new CampsPersonalDataProvider($this->context)
        );
    }

    public function testOnePersonsBookingsReviewsAndContactsAreReturnedAndNotAnothers(): void
    {
        $lea = $this->member('DESK-1');
        $tom = $this->member('DESK-2', 'Martin', 'Tom');
        $this->review($this->stay($lea, 'Léa Dupont'), $lea, 'Super accueil');
        $this->review($this->stay($tom, 'Tom Martin'), $tom, 'Trop petit');
        $this->contact($this->stay(null, null), 'Léa Dupont', 'LEA@example.org ');
        $this->contact($this->stay(null, null), 'Jean Propriétaire', 'jean@example.org');

        $export = (new CampsPersonalDataProvider($this->context))
            ->export(new PrivacySubject([$lea], [], ['lea@example.org']));

        $this->assertSame(['Léa Dupont'], array_column(self::block($export, 'Séjours réservés')->records, 'Nom noté comme réservant'));
        $this->assertSame(['Super accueil'], array_column(self::block($export, 'Avis sur un séjour')->records, 'Commentaire'));
        $this->assertSame(['Léa Dupont'], array_column(self::block($export, 'Contact d\'un lieu de camp')->records, 'Nom'));
    }

    public function testThePreviewCountsAndTheErasureScrubsTheHistoryButKeepsTheStays(): void
    {
        $lea = $this->member('DESK-1');
        $tom = $this->member('DESK-2', 'Martin', 'Tom');
        $booked = $this->stay($lea, 'Léa Dupont');
        $this->review($booked, $lea, 'Super accueil');
        $this->review($this->stay($tom, 'Tom Martin'), $tom, 'Trop petit');
        $withContacts = $this->stay(null, null);
        $this->contact($withContacts, 'Léa Dupont', 'lea@example.org');
        $this->contact($withContacts, 'Jean Propriétaire', 'jean@example.org');
        $subject = new PrivacySubject([$lea], [], ['lea@example.org']);
        $provider = new CampsPersonalDataProvider($this->context);

        $preview = $provider->erasurePreview($subject, self::erasureContext());
        $this->assertSame(1, self::lineCount($preview, 'camp_contacts'));
        $this->assertSame(1, self::lineCount($preview, 'camp_bookings'));
        $this->assertSame(1, self::lineCount($preview, 'camp_reviews'));

        $result = $this->eraseAsPreviewed($provider, $subject);

        $this->assertSame([0, 3], [$result->deleted, $result->anonymised]);
        $this->assertSame(1, $this->countWhere('camp_camps', 'id = ? AND booked_by_member_id IS NULL AND booked_by_name IS NULL', [$booked]));
        $this->assertSame(1, $this->countWhere('camp_reviews', "camp_id = ? AND author_member_id IS NULL AND comment = 'Super accueil'", [$booked]));
        $this->assertSame(1, $this->countWhere('camp_reviews', 'author_member_id = ?', [$tom]));
        $this->assertSame(2, $this->countWhere('camp_contacts', 'camp_id = ?', [$withContacts]), 'The row stays, anonymised.');
        $this->assertSame(1, $this->countWhere('camp_contacts', 'camp_id = ? AND email_blind_index IS NOT NULL', [$withContacts]));

        $history = $this->historyValues($booked) . $this->historyValues($withContacts);
        $this->assertStringNotContainsString('Léa Dupont', $history);
        $this->assertStringNotContainsString('lea@example.org', $history);
        $this->assertStringContainsString('Jean Propriétaire', $history, 'The other contact keeps their history.');
    }

    public function testABookersNameThatNoLongerDecryptsFailsThePreviewInsteadOfStayingInTheHistory(): void
    {
        $lea = $this->member('DESK-1');
        $campId = $this->stay($lea, 'Léa Dupont');
        $this->pdo->prepare('UPDATE camp_camps SET booked_by_name = ? WHERE id = ?')->execute(['not-a-ciphertext', $campId]);
        $provider = new CampsPersonalDataProvider($this->context);

        try {
            $provider->erasurePreview(new PrivacySubject([$lea]), self::erasureContext());
            $this->fail('The preview must fail: the name cannot be looked for in the history.');
        } catch (\UnexpectedValueException) {
            $this->assertStringContainsString('Léa Dupont', $this->historyValues($campId));
        }
    }

    private function stay(?int $memberId, ?string $name): int
    {
        $this->pdo->prepare('INSERT INTO camp_camps (place_id, year_only, booked_by_member_id, booked_by_name) VALUES (?, 2026, ?, ?)')
            ->execute([
                $this->placeId,
                $memberId,
                $name === null ? null : $this->encryption->encrypt($name, 'camp_camps.booked_by_name'),
            ]);
        $campId = (int) $this->pdo->lastInsertId();
        if ($name !== null) {
            $this->history()->record(CampService::ENTITY_TYPE, $campId, 'booked_by', null, $name, AuditSource::Human);
        }

        return $campId;
    }

    private function review(int $campId, int $memberId, string $comment): void
    {
        $this->pdo->prepare('INSERT INTO camp_reviews (camp_id, rating, comment, author_member_id) VALUES (?, 4, ?, ?)')
            ->execute([$campId, $comment, $memberId]);
    }

    private function contact(int $campId, string $name, string $email): void
    {
        (new ContactRepository($this->pdo, $this->encryption))->create($campId, $name, 'Propriétaire', $email, '0470 00 00 00', null);
        $this->history()->record(
            CampService::ENTITY_TYPE,
            $campId,
            'contact',
            null,
            $name . ', Propriétaire, ' . trim($email),
            AuditSource::Human
        );
    }

    private function history(): AuditService
    {
        return new AuditService(new AuditRepository($this->pdo, $this->encryption));
    }

    private function historyValues(int $campId): string
    {
        $entries = (new AuditRepository($this->pdo, $this->encryption))->findForEntity(CampService::ENTITY_TYPE, $campId, 50, 0);

        return implode('|', array_map(
            static fn(AuditEntry $e): string => $e->fromValue . ';' . $e->toValue . ';' . $e->summary,
            $entries
        ));
    }
}

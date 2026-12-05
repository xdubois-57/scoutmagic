<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Registration\Privacy;

use Core\Member\NameDobKey;
use Core\Privacy\CoreProvider\CorePersonalDataProvider;
use Core\Privacy\CoreProvider\CorePersonalDataRepository;
use Core\Privacy\PrivacySubject;
use Modules\Registration\Privacy\RegistrationPersonalDataProvider;
use Modules\Registration\Privacy\RegistrationProcessingDeclarations;
use Modules\Registration\Repository\RegistrationPrivacyRepository;
use Modules\Registration\Repository\RegistrationRequestRepository;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Privacy\ModulePrivacyTestCase;

/**
 * The registration module's answer to the RGPD contract (chantier #1672,
 * IT-03): a request is found three ways — the member it became, an
 * address, the child's name and birth date — and two `member_id` columns
 * without a cascade would otherwise block the core.
 */
#[Group('database')]
final class RegistrationPrivacyTest extends ModulePrivacyTestCase
{
    private RegistrationRequestRepository $requests;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requests = new RegistrationRequestRepository($this->pdo, $this->encryption);
    }

    public function testTheDeclarationIsComplete(): void
    {
        $this->assertDeclarationsAreComplete(
            'registration',
            new RegistrationProcessingDeclarations(),
            new RegistrationPersonalDataProvider($this->context)
        );
    }

    public function testOnePersonsRequestsAndReenrolmentsAreReturnedAndNotAnothers(): void
    {
        $lea = $this->member('DESK-1');
        $tom = $this->member('DESK-2', 'Martin', 'Tom');
        $this->request('Dupont', 'Léa', '2015-03-04', 'parent@example.org');
        $this->request('Martin', 'Tom', '2014-01-01', 'martin@example.org');
        $this->reenrollment($lea, 'On revient !');
        $this->reenrollment($tom, 'Tom aussi');

        $export = (new RegistrationPersonalDataProvider($this->context))
            ->export(new PrivacySubject([$lea], [], ['parent@example.org']));

        $this->assertSame(['Léa Dupont'], array_column(self::block($export, 'Demandes d\'inscription')->records, 'Enfant'));
        $this->assertSame(['On revient !'], array_column(self::block($export, 'Réinscriptions')->records, 'Commentaire de la famille'));
    }

    public function testTheStaffsNotesAreSaidToExistButNeverCopied(): void
    {
        $lea = $this->member('DESK-1');
        $request = $this->request('Dupont', 'Léa', '2015-03-04', 'parent@example.org');
        $this->requests->updateInternalNotes($request, 'Situation familiale délicate');
        $this->pdo->prepare('INSERT INTO registration_passage_notes (member_id, scout_year_id, staff_note_encrypted) VALUES (?, ?, ?)')
            ->execute([$lea, $this->yearId, $this->encryption->encrypt('Prête pour les Guides', 'registration_passage_notes.staff_note')]);

        $export = (new RegistrationPersonalDataProvider($this->context))
            ->export(new PrivacySubject([$lea], [], ['parent@example.org']));

        $this->assertSame(['oui'], array_column(self::block($export, 'Demandes d\'inscription')->records, 'Notes internes du Staff d\'unité'));
        $this->assertSame(['oui'], array_column(self::block($export, 'Notes de passage')->records, 'Note du Staff'));
        $copy = (string) json_encode($export->blocks, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('Situation familiale délicate', $copy);
        $this->assertStringNotContainsString('Prête pour les Guides', $copy);
    }

    public function testThePreviewCountsAndTheErasureLetsTheCoreDeleteTheMemberWhileOthersKeepTheirRows(): void
    {
        $lea = $this->member('DESK-1');
        $tom = $this->member('DESK-2', 'Martin', 'Tom');
        $linked = $this->request('Dupont', 'Léa', '2015-03-04', 'autre@example.org');
        $this->pdo->prepare('UPDATE registration_requests SET linked_member_id = ? WHERE id = ?')->execute([$lea, $linked]);
        $this->request('Dupont', 'Hugo', '2017-05-06', 'parent@example.org');
        $this->request('Dupont', 'Léa', '2015-03-04', 'grand-mere@example.org');
        $tomsRequest = $this->request('Martin', 'Tom', '2014-01-01', 'martin@example.org', [$lea]);
        $this->requestWish($tomsRequest, $lea);
        $this->reenrollment($lea, null);
        $this->wish($this->reenrollment($tom, null), $lea);
        $this->pdo->prepare('INSERT INTO registration_passage_notes (member_id, scout_year_id) VALUES (?, ?)')->execute([$lea, $this->yearId]);
        $subject = new PrivacySubject([$lea], [], ['parent@example.org'], [NameDobKey::normalize('Dupont', 'Léa', '2015-03-04')]);
        $provider = new RegistrationPersonalDataProvider($this->context);

        $preview = $provider->erasurePreview($subject, self::erasureContext());
        $this->assertSame(3, self::lineCount($preview, 'registration_requests'));
        $this->assertSame(1, self::lineCount($preview, 'sibling_links'));
        $this->assertSame(2, self::lineCount($preview, 'reenrollments_and_passages'));
        $this->assertSame(2, self::lineCount($preview, 'friend_wishes_naming'));

        $result = $this->eraseAsPreviewed($provider, $subject);
        $this->eraseAsPreviewed(new CorePersonalDataProvider(new CorePersonalDataRepository($this->pdo, $this->encryption)), $subject);

        $this->assertSame([6, 2], [$result->deleted, $result->anonymised]);
        $this->assertSame(0, $this->countWhere('members', 'id = ?', [$lea]));
        $this->assertSame(1, $this->countWhere('registration_requests', 'id = ?', [$tomsRequest]));
        $this->assertSame(1, $this->countWhere('registration_requests', '1 = 1'));
        $this->assertSame(1, $this->countWhere('registration_reenrollments', 'member_id = ?', [$tom]));
        $this->assertSame(2, $this->countWhere('registration_friend_wishes', "matched_member_id IS NULL AND match_state = 'none'")
            + $this->countWhere('registration_request_friend_wishes', "matched_member_id IS NULL AND match_state = 'none'"));
        $names = $this->pdo->query('SELECT raw_name_encrypted FROM registration_friend_wishes')->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame(
            [RegistrationPrivacyRepository::ANONYMISED_MARKER],
            array_map(fn(string $n): string => $this->encryption->decrypt($n, 'registration_friend_wishes.raw_name'), $names)
        );
    }

    /**
     * Maintainer decision of 5 December 2026: a family address finds a
     * brother's request too. Linked to the brother's member record, it is
     * his — listed to be checked by hand, never erased with his sister.
     */
    public function testASiblingsRequestFoundByTheFamilyAddressIsListedToCheckAndKept(): void
    {
        $lea = $this->member('DESK-1');
        $hugo = $this->member('DESK-3', 'Dupont', 'Hugo');
        $hugosRequest = $this->request('Dupont', 'Hugo', '2017-05-06', 'famille@example.org');
        $this->pdo->prepare('UPDATE registration_requests SET linked_member_id = ? WHERE id = ?')->execute([$hugo, $hugosRequest]);
        $leasRequest = $this->request('Dupont', 'Léa', '2015-03-04', 'famille@example.org');
        $neverAMember = $this->request('Dupont', 'Zoé', '2019-01-01', 'famille@example.org');
        $subject = new PrivacySubject([$lea], [], ['famille@example.org'], [NameDobKey::normalize('Dupont', 'Léa', '2015-03-04')]);
        $provider = new RegistrationPersonalDataProvider($this->context);

        $preview = $provider->erasurePreview($subject, self::erasureContext());
        $this->assertSame(2, self::lineCount($preview, 'registration_requests'), 'Léa\'s, and the child never taken in.');
        $toCheck = self::previewLine($preview, 'requests_on_shared_address');
        $this->assertSame(1, $toCheck->count);
        $this->assertTrue($toCheck->isToCheckByHand());

        $this->eraseAsPreviewed($provider, $subject);

        $this->assertSame(1, $this->countWhere('registration_requests', 'id = ?', [$hugosRequest]), 'The brother keeps his request.');
        $this->assertSame(0, $this->countWhere('registration_requests', 'id IN (?, ?)', [$leasRequest, $neverAMember]));
    }

    /** @param list<int> $siblings */
    private function request(string $last, string $first, string $birthDate, string $email, array $siblings = []): int
    {
        return $this->requests->create($this->yearId, [
            'parent_name' => 'Parent ' . $last, 'child_last_name' => $last, 'child_first_name' => $first,
            'gender' => 'F', 'birth_date' => $birthDate, 'street' => 'Rue du Bois', 'number' => '1',
            'postal_code' => '1340', 'city' => 'Ottignies', 'email' => $email,
            'phone1' => '0470 00 00 00', 'phone2' => null, 'remarks' => null,
        ], null, $siblings)['id'];
    }

    private function reenrollment(int $memberId, ?string $comment): int
    {
        $this->pdo->prepare("INSERT INTO registration_reenrollments (member_id, scout_year_id, decision, family_comment_encrypted) VALUES (?, ?, 'reenrolled', ?)")
            ->execute([
                $memberId,
                $this->yearId,
                $comment === null ? null : $this->encryption->encrypt($comment, 'registration_reenrollments.family_comment'),
            ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function wish(int $reenrollmentId, int $friendId): void
    {
        $this->pdo->prepare("INSERT INTO registration_friend_wishes (reenrollment_id, position, raw_name_encrypted, matched_member_id, match_state) VALUES (?, 1, ?, ?, 'unique')")
            ->execute([$reenrollmentId, $this->encryption->encrypt('Léa Dupont', 'registration_friend_wishes.raw_name'), $friendId]);
    }

    private function requestWish(int $requestId, int $friendId): void
    {
        $this->pdo->prepare("INSERT INTO registration_request_friend_wishes (registration_request_id, position, raw_name_encrypted, matched_member_id, match_state) VALUES (?, 1, ?, ?, 'unique')")
            ->execute([$requestId, $this->encryption->encrypt('Léa Dupont', 'registration_friend_wishes.raw_name'), $friendId]);
    }
}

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
use Core\Privacy\PersonalDataBlock;
use Core\Privacy\PersonalDataExport;
use Core\Privacy\PrivacySubject;
use Core\Privacy\PrivacySubjectRepository;
use Core\Privacy\PrivacySubjectResolver;
use Modules\Registration\Privacy\RegistrationPersonalDataProvider;
use Modules\Registration\Privacy\RegistrationProcessingDeclarations;
use Modules\Registration\Repository\RegistrationPrivacyRepository;
use Modules\Registration\Repository\RegistrationRequest;
use Modules\Registration\Repository\RegistrationRequestRepository;
use Modules\Registration\Repository\RegistrationSecondaryEmail;
use Modules\Registration\Repository\RegistrationSecondaryEmailRepository;
use PHPUnit\Framework\Attributes\DataProvider;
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

    /**
     * Issue #2103: a follow-up address the family typed and nobody ever
     * confirmed, or one deactivated since, is nobody the family's request
     * concerns. Its copy holds the address and nothing of the request, and
     * its erasure removes the address alone.
     *
     * @return iterable<string, array{string}>
     */
    public static function unconfirmedStatuses(): iterable
    {
        yield 'never confirmed' => [RegistrationSecondaryEmail::STATUS_PENDING];
        yield 'deactivated' => [RegistrationSecondaryEmail::STATUS_INACTIVE];
    }

    #[DataProvider('unconfirmedStatuses')]
    public function testAnUnconfirmedFollowUpAddressGetsNothingOfTheRequestAndErasesOnlyItself(string $status): void
    {
        $familyB = $this->request('Martin', 'Tom', '2016-02-03', 'famille-b@example.org');
        $address = $this->followUp($familyB, 'inconnu@example.org', $status);
        $subject = new PrivacySubject([], [], ['inconnu@example.org']);
        $provider = new RegistrationPersonalDataProvider($this->context);

        $export = $provider->export($subject);
        $this->assertNotContains('Demandes d\'inscription', self::titles($export));
        $unconfirmed = self::block($export, 'Adresses de suivi non confirmées sur la demande d\'une autre famille');
        $this->assertCount(1, $unconfirmed->records);
        $copy = (string) json_encode($export->blocks, JSON_UNESCAPED_UNICODE);
        foreach (['Tom', 'Martin', '2016-02-03', 'famille-b@example.org', 'Rue du Bois', '0470'] as $ofFamilyB) {
            $this->assertStringNotContainsString($ofFamilyB, $copy, 'Nothing of the other family\'s request.');
        }

        $preview = $provider->erasurePreview($subject, self::erasureContext());
        $this->assertSame(0, self::lineCount($preview, 'registration_requests'));
        $this->assertSame(1, self::lineCount($preview, 'follow_up_addresses'));

        $result = $this->eraseAsPreviewed($provider, $subject);

        $this->assertSame(1, $result->deleted);
        $this->assertSame(1, $this->countWhere('registration_requests', 'id = ?', [$familyB]), 'The request stays.');
        $this->assertSame(0, $this->countWhere('registration_secondary_emails', 'id = ?', [$address]));
    }

    /**
     * Issue #2103: a confirmed follow-up address is a party to the
     * request. Its copy holds it, under a heading that says it is another
     * family's, and its erasure removes the address alone.
     */
    public function testAConfirmedFollowUpAddressSeesTheRequestAsAnotherFamilysAndErasesOnlyItself(): void
    {
        $familyB = $this->request('Martin', 'Tom', '2016-02-03', 'famille-b@example.org');
        $address = $this->followUp($familyB, 'autre-parent@example.org', RegistrationSecondaryEmail::STATUS_VALID);
        $kept = $this->followUp($familyB, 'grand-pere@example.org', RegistrationSecondaryEmail::STATUS_VALID);
        $this->pdo
            ->prepare("UPDATE registration_requests SET status = 'refused', refusal_reason = 'other' WHERE id = ?")
            ->execute([$familyB]);
        $subject = new PrivacySubject([], [], ['autre-parent@example.org']);
        $provider = new RegistrationPersonalDataProvider($this->context);

        $export = $provider->export($subject);
        $this->assertNotContains('Demandes d\'inscription', self::titles($export), 'Not under the person\'s own.');
        $followed = self::block($export, 'Demandes d\'inscription d\'une autre famille dont vous êtes l\'adresse de suivi');
        $this->assertSame(['Tom Martin'], array_column($followed->records, 'Enfant'));
        // PR #2107 review: what is the staff's alone stays out — a family
        // never sees why it was refused, nor whether they wrote a note.
        $this->assertArrayNotHasKey('Motif du refus', $followed->records[0]);
        $this->assertArrayNotHasKey('Notes internes du Staff d\'unité', $followed->records[0]);

        $preview = $provider->erasurePreview($subject, self::erasureContext());
        $this->assertSame(0, self::lineCount($preview, 'registration_requests'));
        $this->assertSame(1, self::lineCount($preview, 'follow_up_addresses'));

        $this->eraseAsPreviewed($provider, $subject);

        $this->assertSame(1, $this->countWhere('registration_requests', 'id = ?', [$familyB]), 'The family keeps it.');
        $this->assertSame(0, $this->countWhere('registration_secondary_emails', 'id = ?', [$address]));
        $this->assertSame(1, $this->countWhere('registration_secondary_emails', 'id = ?', [$kept]), 'Only theirs.');
    }

    /** A follow-up address on the person's own request goes with the request, and is not counted twice. */
    public function testAFollowUpAddressOnTheirOwnRequestGoesWithIt(): void
    {
        $own = $this->request('Dupont', 'Zoé', '2019-01-01', 'parent@example.org');
        $this->followUp($own, 'parent@example.org', RegistrationSecondaryEmail::STATUS_VALID);
        $subject = new PrivacySubject([], [], ['parent@example.org']);
        $provider = new RegistrationPersonalDataProvider($this->context);

        $preview = $provider->erasurePreview($subject, self::erasureContext());
        $this->assertSame(1, self::lineCount($preview, 'registration_requests'));
        $this->assertSame(0, self::lineCount($preview, 'follow_up_addresses'));
        $this->assertSame(1, $this->eraseAsPreviewed($provider, $subject)->deleted);
        $this->assertSame(0, $this->countWhere('registration_requests', 'id = ?', [$own]));
    }

    /**
     * An erasure asked for a former member takes the requests about them
     * alone — linked to their record, or with their name and birth date —
     * never a sibling's request sent from the family address (the
     * maintainer's question of 26 December 2026 on #2103). The subject is
     * built the way a request builds it: the record, without any address.
     */
    public function testAFormerMembersErasureLeavesTheRequestsFiledFromTheFamilyAddressForSomeoneElse(): void
    {
        $lea = $this->member('DESK-1');
        $this->pdo->prepare('UPDATE member_years SET birth_date_encrypted = ?, email_blind_index = ? WHERE member_id = ?')
            ->execute([
                $this->encryption->encrypt('2015-03-04', 'member_years.birth_date'),
                $this->encryption->blindIndex('famille@example.org', 'email'),
                $lea,
            ]);
        $linked = $this->request('Dupont', 'Léa', '2015-03-04', 'autre@example.org');
        $this->pdo->prepare('UPDATE registration_requests SET linked_member_id = ? WHERE id = ?')->execute([$lea, $linked]);
        $sameChild = $this->request('Dupont', 'Léa', '2015-03-04', 'grand-mere@example.org');
        $sibling = $this->request('Dupont', 'Zoé', '2019-01-01', 'famille@example.org');
        $subject = (new PrivacySubjectResolver(new PrivacySubjectRepository($this->pdo, $this->encryption)))->forMember($lea);
        $this->assertNotNull($subject);
        $this->assertSame([], $subject->emailAddresses(), 'A member subject carries no address.');
        $provider = new RegistrationPersonalDataProvider($this->context);

        $this->assertSame(2, self::lineCount($provider->erasurePreview($subject, self::erasureContext()), 'registration_requests'));
        $this->eraseAsPreviewed($provider, $subject);

        $this->assertSame(0, $this->countWhere('registration_requests', 'id IN (?, ?)', [$linked, $sameChild]));
        $this->assertSame(1, $this->countWhere('registration_requests', 'id = ?', [$sibling]), 'Zoé\'s request stays.');
    }

    /**
     * Issue #2103: what keeps a person out of the retention purge — a
     * request of theirs in progress, whatever its age, or a closed one
     * received since the cutoff (maintainer's decisions of 26 December 2026).
     */
    public function testARequestInProgressOrEncodedSinceTheCutoffIsActivity(): void
    {
        $provider = new RegistrationPersonalDataProvider($this->context);
        $since = new \DateTimeImmutable('2026-01-01 00:00:00');
        $subject = new PrivacySubject([], [], ['parent@example.org']);

        $pending = $this->request('Dupont', 'Zoé', '2019-01-01', 'parent@example.org');
        $this->receivedAndClosed($pending, '2015-05-05 10:00:00', null);
        $this->assertTrue($provider->isActiveSince($subject, $since), 'In progress, however old.');

        $this->receivedAndClosed($pending, '2015-05-05 10:00:00', RegistrationRequest::STATUS_ACCEPTED);
        $this->assertTrue($provider->isActiveSince($subject, $since), 'Accepted, not yet encoded: still in progress.');

        $this->receivedAndClosed($pending, '2026-03-01 10:00:00', RegistrationRequest::STATUS_ENCODED);
        $this->assertTrue($provider->isActiveSince($subject, $since), 'Encoded since the cutoff.');

        $this->receivedAndClosed($pending, '2025-12-31 23:00:00', RegistrationRequest::STATUS_ENCODED);
        $this->assertFalse($provider->isActiveSince($subject, $since), 'Encoded before the cutoff.');

        // PR #2107 security review: the public form checks no address, so
        // a request anybody can file keeps nobody once the staff closed it.
        foreach ([RegistrationRequest::STATUS_REFUSED, RegistrationRequest::STATUS_WITHDRAWN] as $closed) {
            $this->receivedAndClosed($pending, '2026-12-20 10:00:00', $closed);
            $this->assertFalse($provider->isActiveSince($subject, $since), $closed . ' this week: nobody kept.');
        }

        $familyB = $this->request('Martin', 'Tom', '2016-02-03', 'famille-b@example.org');
        $address = $this->followUp($familyB, 'parent@example.org', RegistrationSecondaryEmail::STATUS_PENDING);
        $this->assertFalse($provider->isActiveSince($subject, $since), 'An address nobody confirmed is nobody\'s activity.');
        $this->pdo->prepare("UPDATE registration_secondary_emails SET status = 'valid' WHERE id = ?")->execute([$address]);
        $this->assertTrue($provider->isActiveSince($subject, $since), 'A confirmed follow-up address follows it.');

        $lea = $this->member('DESK-1');
        $linked = $this->request('Dupont', 'Léa', '2015-03-04', 'autre@example.org');
        $this->pdo->prepare('UPDATE registration_requests SET linked_member_id = ? WHERE id = ?')->execute([$lea, $linked]);
        $this->assertTrue($provider->isActiveSince(new PrivacySubject([$lea], [], []), $since), 'By the record.');
        $byName = new PrivacySubject([999999], [], [], [NameDobKey::normalize('Dupont', 'Léa', '2015-03-04')]);
        $this->assertTrue($provider->isActiveSince($byName, $since), 'By the name and birth date.');
        $this->assertFalse($provider->isActiveSince(new PrivacySubject([], [], ['personne@example.org']), $since));
    }

    /** @return list<string> */
    private static function titles(PersonalDataExport $export): array
    {
        return array_map(static fn(PersonalDataBlock $block): string => $block->title, $export->blocks);
    }

    private function followUp(int $requestId, string $email, string $status): int
    {
        $id = (new RegistrationSecondaryEmailRepository($this->pdo, $this->encryption))
            ->createImported($requestId, $email, RegistrationSecondaryEmail::STATUS_PENDING);
        $this->pdo->prepare('UPDATE registration_secondary_emails SET status = ? WHERE id = ?')->execute([$status, $id]);

        return $id;
    }

    private function receivedAndClosed(int $requestId, string $receivedAt, ?string $finalStatus): void
    {
        $this->pdo->prepare('UPDATE registration_requests SET received_at = ?, status = ?, final_at = ? WHERE id = ?')
            ->execute([
                $receivedAt,
                $finalStatus ?? RegistrationRequest::STATUS_PENDING,
                $finalStatus === null ? null : $receivedAt,
                $requestId,
            ]);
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

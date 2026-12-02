<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\SosStaff\Privacy;

use Core\Privacy\PrivacySubject;
use Modules\SosStaff\Privacy\SosStaffPersonalDataProvider;
use Modules\SosStaff\Privacy\SosStaffProcessingDeclarations;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Privacy\ModulePrivacyTestCase;

/**
 * The SOS module's answer to the RGPD contract (chantier #1672, IT-03).
 */
#[Group('database')]
final class SosStaffPrivacyTest extends ModulePrivacyTestCase
{
    public function testTheDeclarationIsComplete(): void
    {
        $this->assertDeclarationsAreComplete(
            'sos_staff',
            new SosStaffProcessingDeclarations(),
            new SosStaffPersonalDataProvider($this->context)
        );
    }

    public function testOnePersonsDutiesAreReturnedAndNotAnothers(): void
    {
        $lea = $this->member('DESK-1');
        $tom = $this->member('DESK-2', 'Martin', 'Tom');
        $this->duty($lea, '2026-12-05', 'oncall');
        $this->duty($tom, '2026-12-06', 'unavailable');
        $this->pdo->prepare('INSERT INTO sos_settings (default_number_member_id) VALUES (?)')->execute([$tom]);

        $export = (new SosStaffPersonalDataProvider($this->context))->export(new PrivacySubject([$lea]));

        $this->assertSame(
            [['Date' => '2026-12-05', 'État' => 'De garde']],
            self::block($export, 'Gardes du numéro d\'urgence')->records
        );
        $this->assertCount(1, $export->blocks, 'The default number is Tom\'s, not Léa\'s.');
    }

    public function testThePreviewCountsAndTheErasureDeletesTheDutiesAndForgetsTheDefaultNumber(): void
    {
        $lea = $this->member('DESK-1');
        $tom = $this->member('DESK-2', 'Martin', 'Tom');
        $this->duty($lea, '2026-12-05', 'oncall');
        $this->duty($lea, '2026-12-06', 'unavailable');
        $this->duty($tom, '2026-12-05', 'unavailable');
        $this->pdo->prepare('INSERT INTO sos_settings (default_number_member_id) VALUES (?)')->execute([$lea]);
        $provider = new SosStaffPersonalDataProvider($this->context);

        $preview = $provider->erasurePreview(new PrivacySubject([$lea]), self::erasureContext());

        $this->assertSame(2, self::lineCount($preview, 'oncall_assignments'));
        $this->assertSame(1, self::lineCount($preview, 'default_number'));

        $result = $this->eraseAsPreviewed($provider, new PrivacySubject([$lea]));

        $this->assertSame([2, 1], [$result->deleted, $result->anonymised]);
        $this->assertSame(1, $this->countWhere('sos_oncall_assignments', 'member_id = ?', [$tom]));
        $this->assertSame(1, $this->countWhere('sos_settings', 'default_number_member_id IS NULL'));
    }

    private function duty(int $memberId, string $date, string $state): void
    {
        $this->pdo->prepare('INSERT INTO sos_oncall_assignments (member_id, assignment_date, state) VALUES (?, ?, ?)')
            ->execute([$memberId, $date, $state]);
    }
}

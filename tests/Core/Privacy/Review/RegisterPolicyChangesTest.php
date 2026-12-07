<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Privacy\Review;

use Core\Privacy\Register\RegisterChange;
use Core\Privacy\Review\RegisterPolicyChanges;
use PHPUnit\Framework\TestCase;

/**
 * The register's changes the policy may have to follow (chantier RGPD,
 * IT-09): a change of purpose, data, recipient, transfer, duration or
 * legal basis is kept, by reference and field KEY only; a remark is not.
 */
final class RegisterPolicyChangesTest extends TestCase
{
    public function testOnlyTheFieldsThePolicyMayHaveToFollowAreKept(): void
    {
        $change = new RegisterChange(['notes', 'recipients', 'name', 'purpose', 'medium', 'security', 'data_subjects']);

        $this->assertSame(['purpose', 'recipients'], $change->policyFields());
        $changes = RegisterPolicyChanges::none()->with('unit:4', $change);
        $this->assertSame(['unit:4' => ['purpose', 'recipients']], $changes->entries());
    }

    public function testARemarkAloneChangesNothing(): void
    {
        $none = RegisterPolicyChanges::none();

        $this->assertSame($none, $none->with('declared:core/member_records', new RegisterChange(['notes'])));
        $this->assertTrue($none->isEmpty());
        $this->assertSame('', $none->toStored());
    }

    public function testAClearedListIsEmptyUnderAMarkThatSurvivesARemark(): void
    {
        $stored = RegisterPolicyChanges::cleared()->toStored();

        $this->assertNotSame('', $stored);
        $this->assertNotSame($stored, RegisterPolicyChanges::cleared()->toStored(), 'A fresh mark each time.');
        $read = RegisterPolicyChanges::fromStored($stored);
        $this->assertTrue($read->isEmpty());
        $this->assertSame([], $read->entries());
        $this->assertFalse($read->unreadable);
        $this->assertSame(
            $stored,
            $read->with('declared:core/member_records', new RegisterChange(['notes']))->toStored(),
            'A save that concerns no policy field leaves the mark alone.'
        );
    }

    public function testEveryKeyOfThePolicyIsKeptAndTheLegalBasisWithThem(): void
    {
        $this->assertSame(
            ['purpose', 'data_categories', 'recipients', 'transfers', 'retention', 'legal_basis'],
            (new RegisterChange(RegisterChange::POLICY_FIELDS))->policyFields()
        );
    }

    public function testChangesToTheSameProcessingAreMergedInTheOrderOfTheLabels(): void
    {
        $changes = RegisterPolicyChanges::none()
            ->with('declared:core/member_records', new RegisterChange(['retention']))
            ->with('unit:2', new RegisterChange(['purpose']))
            ->with('declared:core/member_records', new RegisterChange(['data_categories', 'retention']))
            ->withRemoved(2);

        $this->assertSame([
            'declared:core/member_records' => ['data_categories', 'retention'],
            'unit:2' => ['purpose', RegisterPolicyChanges::REMOVED],
        ], $changes->entries());
        $this->assertSame(['purpose', 'data_categories', 'retention', RegisterPolicyChanges::REMOVED], $changes->keys());
    }

    public function testTheStoredValueReadsBackAsItWasWritten(): void
    {
        $changes = RegisterPolicyChanges::none()
            ->with(RegisterPolicyChanges::declaredReference('owner', 'bookings'), new RegisterChange(['transfers']))
            ->with(RegisterPolicyChanges::unitReference(7), new RegisterChange(['purpose', 'legal_basis']));

        $stored = $changes->toStored();
        $this->assertSame($changes->entries(), RegisterPolicyChanges::fromStored($stored)->entries());
        $this->assertMatchesRegularExpression(
            '/^\{"entries":\{"declared:owner\/bookings":\["transfers"\],"unit:7":\["purpose","legal_basis"\]\},'
                . '"more":0,"mark":"[0-9a-f]{16}"\}$/',
            $stored,
            'References, keys and a random mark only: no text of the unit is ever stored here.'
        );
        $this->assertSame($stored, RegisterPolicyChanges::fromStored($stored)->toStored(), 'The mark reads back too.');
    }

    public function testTheSameFieldChangedAgainStillChangesTheStoredValue(): void
    {
        $once = RegisterPolicyChanges::none()->with('unit:7', new RegisterChange(['purpose']));
        $twice = RegisterPolicyChanges::fromStored($once->toStored())->with('unit:7', new RegisterChange(['purpose']));

        $this->assertSame($once->entries(), $twice->entries(), 'Nothing new to list…');
        $this->assertNotSame(
            RegisterPolicyChanges::token($once->toStored()),
            RegisterPolicyChanges::token($twice->toStored()),
            '…but a page shown before the second change no longer matches.'
        );
    }

    public function testAMarkThatIsNotOursIsDropped(): void
    {
        $changes = RegisterPolicyChanges::fromStored('{"entries":{"unit:3":["purpose"]},"more":0,"mark":"Jeanne Dupont"}');

        $this->assertStringNotContainsString('Jeanne', $changes->toStored());
    }

    public function testAValueNobodyCanReadIsAChangeNeverNoChange(): void
    {
        foreach (['not json', '{"entries":{"evil":["purpose"]}}', '[1,2]', '{"entries":"x"}'] as $stored) {
            $changes = RegisterPolicyChanges::fromStored($stored);
            $this->assertFalse($changes->isEmpty(), $stored);
            $this->assertTrue($changes->unreadable, $stored);
            // And it survives the next write, which cannot name it either.
            $next = $changes->with('unit:1', new RegisterChange(['purpose']));
            $this->assertSame(1, RegisterPolicyChanges::fromStored($next->toStored())->more, $stored);
        }
    }

    public function testUnknownKeysInAStoredValueAreDropped(): void
    {
        $changes = RegisterPolicyChanges::fromStored('{"entries":{"unit:3":["purpose","<script>"],"unit:4":["x"]},"more":0}');

        $this->assertSame(['unit:3' => ['purpose']], $changes->entries());
    }

    public function testPastTheBoundAnEntryIsCountedNotKept(): void
    {
        $changes = RegisterPolicyChanges::none();
        for ($id = 1; $id <= RegisterPolicyChanges::MAX_ENTRIES + 2; $id++) {
            $changes = $changes->with(RegisterPolicyChanges::unitReference($id), new RegisterChange(['purpose']));
        }
        // An entry already listed still grows.
        $changes = $changes->with(RegisterPolicyChanges::unitReference(1), new RegisterChange(['retention']));

        $this->assertCount(RegisterPolicyChanges::MAX_ENTRIES, $changes->entries());
        $this->assertSame(2, $changes->more);
        $this->assertSame(['purpose', 'retention'], $changes->entries()['unit:1']);
        $this->assertSame(2, RegisterPolicyChanges::fromStored($changes->toStored())->more);
    }

    public function testReferencesAreParsedStrictly(): void
    {
        $this->assertSame(['core', 'member_records'], RegisterPolicyChanges::parse('declared:core/member_records'));
        $this->assertSame(12, RegisterPolicyChanges::parse('unit:12'));
        foreach (['unit:0', 'unit:-1', 'unit:1a', 'declared:core', 'declared:/x', 'other:1', ''] as $reference) {
            $this->assertNull(RegisterPolicyChanges::parse($reference), $reference);
        }
        $this->assertTrue(RegisterPolicyChanges::none()->with('other:1', new RegisterChange(['purpose']))->isEmpty());
    }

    public function testTheCitationReadsAsASentence(): void
    {
        $this->assertSame('la finalité', RegisterPolicyChanges::cite(['purpose']));
        $this->assertSame(
            'la finalité, les destinataires et la durée de conservation',
            RegisterPolicyChanges::cite(['purpose', 'recipients', 'retention'])
        );
        $this->assertSame('', RegisterPolicyChanges::cite([]));
    }

    public function testTheTokenFollowsTheStoredValue(): void
    {
        $this->assertSame(RegisterPolicyChanges::token(''), RegisterPolicyChanges::token(''));
        $this->assertNotSame(RegisterPolicyChanges::token(''), RegisterPolicyChanges::token('{"entries":{},"more":1}'));
    }
}

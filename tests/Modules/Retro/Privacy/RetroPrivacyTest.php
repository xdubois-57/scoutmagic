<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Retro\Privacy;

use Core\Privacy\CoreProvider\CorePersonalDataProvider;
use Core\Privacy\CoreProvider\CorePersonalDataRepository;
use Core\Privacy\PrivacySubject;
use Modules\Retro\Privacy\RetroPersonalDataProvider;
use Modules\Retro\Privacy\RetroProcessingDeclarations;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Privacy\ModulePrivacyTestCase;

/**
 * The retrospectives' answer to the RGPD contract (chantier #1672, IT-03):
 * a board loses its creator, and its closing notice stops going to an
 * erased address.
 */
#[Group('database')]
final class RetroPrivacyTest extends ModulePrivacyTestCase
{
    public function testTheDeclarationIsComplete(): void
    {
        $this->assertDeclarationsAreComplete('retro', new RetroProcessingDeclarations(), new RetroPersonalDataProvider($this->context));
    }

    public function testOneAccountsBoardsAreReturnedAndNotAnothers(): void
    {
        $chef = $this->account('chef@example.org');
        $other = $this->account('autre@example.org');
        $this->board('Camp d\'été', $chef, ' Chef@Example.org ');
        $this->board('Week-end', $other, 'autre@example.org');

        $export = (new RetroPersonalDataProvider($this->context))->export(new PrivacySubject([], [$chef], ['chef@example.org']));

        $this->assertSame(['Camp d\'été'], array_column(self::block($export, 'Rétrospectives que vous avez créées')->records, 'Rétrospective'));
        $this->assertSame(
            ['Camp d\'été'],
            array_column(self::block($export, 'Rétrospectives qui vous préviennent à leur clôture')->records, 'Rétrospective'),
            'The stored address is compared normalised.'
        );
    }

    public function testThePreviewCountsAndTheBoardsStayWithoutTheirCreator(): void
    {
        $chef = $this->account('chef@example.org');
        $other = $this->account('autre@example.org');
        $board = $this->board('Camp d\'été', $chef, 'chef@example.org');
        $notified = $this->board('Week-end', $other, 'chef@example.org');
        $kept = $this->board('Hike', $other, 'autre@example.org');
        $subject = new PrivacySubject([], [$chef], ['chef@example.org']);
        $provider = new RetroPersonalDataProvider($this->context);

        $preview = $provider->erasurePreview($subject, self::erasureContext());
        $this->assertSame(1, self::lineCount($preview, 'board_authorship'));
        $this->assertSame(2, self::lineCount($preview, 'closing_notice_addresses'));

        $result = $this->eraseAsPreviewed($provider, $subject);
        $this->eraseAsPreviewed(new CorePersonalDataProvider(new CorePersonalDataRepository($this->pdo, $this->encryption)), $subject);

        $this->assertSame([0, 3], [$result->deleted, $result->anonymised]);
        $this->assertSame(1, $this->countWhere('retro_boards', 'id = ? AND created_by IS NULL AND close_notify_email IS NULL', [$board]));
        $this->assertSame(1, $this->countWhere('retro_boards', 'id = ? AND created_by = ? AND close_notify_email IS NULL', [$notified, $other]));
        $this->assertSame(1, $this->countWhere('retro_boards', 'id = ? AND close_notify_email = ?', [$kept, 'autre@example.org']));
    }

    private function board(string $title, int $creator, string $notify): int
    {
        $token = bin2hex(random_bytes(8));
        $this->pdo->prepare(
            "INSERT INTO retro_boards (title, board_date, token_encrypted, token_blind_index, created_by, close_notify_email)
             VALUES (?, '2026-10-10', ?, ?, ?, ?)"
        )->execute([$title, $this->encryption->encrypt($token, 'retro_boards.token'), hash('sha256', $token), $creator, $notify]);

        return (int) $this->pdo->lastInsertId();
    }
}

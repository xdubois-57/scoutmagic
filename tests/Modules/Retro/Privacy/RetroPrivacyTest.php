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
use Modules\Retro\Repository\NotifyAddressCarryOver;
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
    private const NO_ADDRESS = 'close_notify_email_encrypted IS NULL AND close_notify_email_blind_index IS NULL';

    protected function setUp(): void
    {
        parent::setUp();
        self::resetCarryOver();
    }

    protected function tearDown(): void
    {
        self::resetCarryOver();
        parent::tearDown();
    }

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
        $this->assertSame(1, $this->countWhere('retro_boards', 'id = ? AND created_by IS NULL AND ' . self::NO_ADDRESS, [$board]));
        $this->assertSame(1, $this->countWhere('retro_boards', 'id = ? AND created_by = ? AND ' . self::NO_ADDRESS, [$notified, $other]));
        $this->assertSame(1, $this->countWhere('retro_boards', 'id = ? AND close_notify_email_blind_index = ?', [$kept, $this->addressIndex('autre@example.org')]));
    }

    /**
     * An upgraded installation still carries the retired plaintext column:
     * a value still in it is found, copied and erased like an encrypted
     * one, and the erasure leaves nothing in either column.
     */
    public function testAnAddressStillInTheRetiredClearColumnIsFoundAndErased(): void
    {
        $this->pdo->exec('ALTER TABLE retro_boards ADD COLUMN close_notify_email VARCHAR(255) NULL');
        try {
            $chef = $this->account('chef@example.org');
            $legacy = $this->board('Ancien camp', $chef, null);
            $this->pdo->prepare('UPDATE retro_boards SET close_notify_email = ? WHERE id = ?')
                ->execute([' Chef@Example.org ', $legacy]);
            $subject = new PrivacySubject([], [$chef], ['chef@example.org']);
            $provider = new RetroPersonalDataProvider($this->context);

            $export = $provider->export($subject);
            $this->assertSame(
                ['Ancien camp'],
                array_column(self::block($export, 'Rétrospectives qui vous préviennent à leur clôture')->records, 'Rétrospective')
            );

            $this->eraseAsPreviewed($provider, $subject);

            $this->assertSame(1, $this->countWhere('retro_boards', 'id = ? AND ' . self::NO_ADDRESS . ' AND close_notify_email IS NULL', [$legacy]));
        } finally {
            $this->pdo->exec('ALTER TABLE retro_boards DROP COLUMN close_notify_email');
        }
    }

    private function board(string $title, int $creator, ?string $notify): int
    {
        $token = bin2hex(random_bytes(8));
        [$encrypted, $index] = (new NotifyAddressCarryOver($this->pdo, $this->encryption))->seal($notify);
        $this->pdo->prepare(
            "INSERT INTO retro_boards (title, board_date, token_encrypted, token_blind_index, created_by,
                                       close_notify_email_encrypted, close_notify_email_blind_index)
             VALUES (?, '2026-10-10', ?, ?, ?, ?, ?)"
        )->execute([$title, $this->encryption->encrypt($token, 'retro_boards.token'), hash('sha256', $token), $creator, $encrypted, $index]);

        return (int) $this->pdo->lastInsertId();
    }

    private function addressIndex(string $address): string
    {
        return (new NotifyAddressCarryOver($this->pdo, $this->encryption))->blindIndex($address);
    }

    private static function resetCarryOver(): void
    {
        (new \ReflectionProperty(NotifyAddressCarryOver::class, 'carriedOver'))->setValue(null, false);
        (new \ReflectionProperty(NotifyAddressCarryOver::class, 'legacyColumnPresent'))->setValue(null, null);
    }
}

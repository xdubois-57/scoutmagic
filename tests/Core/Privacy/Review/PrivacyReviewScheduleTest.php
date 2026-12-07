<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Privacy\Review;

use Core\Config\SettingService;
use Core\Privacy\Review\PrivacyReview;
use Core\Privacy\Review\PrivacyReviewService;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * When the annual review is due (chantier RGPD, IT-09): from the review
 * month — January by default — until the year's review is confirmed, and
 * a review missed last year is still due. Read from the settings only, so
 * the settings are a stub here; the writes are proven on the production
 * engine (PrivacyReviewOnMysqlTest).
 */
final class PrivacyReviewScheduleTest extends TestCase
{
    /** @var array<string, string> */
    private array $values = [];

    public function testJanuaryIsTheDefaultAndAMonthThatIsNotOneToTwelveReadsAsIt(): void
    {
        $this->assertSame(1, $this->service()->reviewMonth());
        foreach (['0', '13', 'juin', '6 ', '-1', '06'] as $month) {
            $this->values[PrivacyReviewService::REVIEW_MONTH_SETTING] = $month;
            $this->assertSame(1, $this->service()->reviewMonth(), $month);
        }
        $this->values[PrivacyReviewService::REVIEW_MONTH_SETTING] = '12';
        $this->assertSame(12, $this->service()->reviewMonth());
    }

    public function testNeverConfirmedIsDue(): void
    {
        $this->assertNull($this->service()->lastReview());
        $this->assertTrue($this->service()->isDue(new \DateTimeImmutable('2026-12-07 10:00:00')));
    }

    /**
     * @return array<string, array{string, string, string, bool}> month, confirmed year, today, due
     */
    public static function cases(): array
    {
        return [
            'January, confirmed this year' => ['1', '2026', '2026-12-07', false],
            'January, confirmed last year, January has come' => ['1', '2025', '2026-01-01', true],
            'January, confirmed last year, still on 31 December' => ['1', '2025', '2025-12-31', false],
            'June, confirmed last year, before June' => ['6', '2025', '2026-05-31', false],
            'June, confirmed last year, June has come' => ['6', '2025', '2026-06-01', true],
            'June, last year missed, before June: still due' => ['6', '2024', '2026-03-01', true],
            'December, confirmed last year, in November' => ['12', '2025', '2026-11-30', false],
            'December, confirmed last year, in December' => ['12', '2025', '2026-12-01', true],
        ];
    }

    #[DataProvider('cases')]
    public function testTheReviewIsDueFromItsMonthUntilItIsConfirmed(
        string $month,
        string $confirmedYear,
        string $today,
        bool $due
    ): void {
        $this->values[PrivacyReviewService::REVIEW_MONTH_SETTING] = $month;
        $this->values[PrivacyReviewService::CONFIRMED_YEAR_SETTING] = $confirmedYear;

        $this->assertSame($due, $this->service()->isDue(new \DateTimeImmutable($today . ' 09:00:00')));
    }

    public function testTheYearOfAReviewRunsFromItsMonth(): void
    {
        $this->values[PrivacyReviewService::REVIEW_MONTH_SETTING] = '6';

        $this->assertSame(2025, $this->service()->dueYear(new \DateTimeImmutable('2026-05-31 23:59:59')));
        $this->assertSame(2026, $this->service()->dueYear(new \DateTimeImmutable('2026-06-01 00:00:00')));
    }

    public function testTheLastReviewKeepsItsDateAndItsAuthor(): void
    {
        $this->values[PrivacyReviewService::CONFIRMED_YEAR_SETTING] = '2026';
        $this->values[PrivacyReviewService::CONFIRMED_AT_SETTING] = '2026-01-15 18:30:00';
        $this->values[PrivacyReviewService::CONFIRMED_BY_SETTING] = '7';

        $review = $this->service()->lastReview();

        $this->assertNotNull($review);
        $this->assertSame(2026, $review->year);
        $this->assertSame('2026-01-15 18:30:00', $review->confirmedAt?->format('Y-m-d H:i:s'));
        $this->assertSame(7, $review->confirmedBy);
    }

    public function testADateOrAnAuthorThatCannotBeReadIsNullNeverInvented(): void
    {
        $this->values[PrivacyReviewService::CONFIRMED_YEAR_SETTING] = '2026';
        $this->values[PrivacyReviewService::CONFIRMED_AT_SETTING] = 'hier';
        $this->values[PrivacyReviewService::CONFIRMED_BY_SETTING] = '0';

        $review = $this->service()->lastReview();

        $this->assertNotNull($review);
        $this->assertNull($review->confirmedAt);
        $this->assertNull($review->confirmedBy);
        $this->assertSame('un compte inconnu', $this->service()->authorName($review));
    }

    public function testTheAuthorIsNamedByTheAccountNeverByItsAddress(): void
    {
        $accounts = $this->createStub(UserAccountRepository::class);
        $accounts->method('findNamesByIds')->willReturnCallback(static fn (array $ids): array => match ($ids) {
            [7] => [7 => ['first_name' => 'Akela', 'last_name' => 'Loup']],
            [8] => [8 => ['first_name' => null, 'last_name' => null]],
            default => [],
        });
        $service = new PrivacyReviewService($this->settings(), $accounts);

        $this->assertSame('Akela Loup', $service->authorName(new PrivacyReview(2026, null, 7)));
        $this->assertSame('un compte sans nom', $service->authorName(new PrivacyReview(2026, null, 8)));
        $this->assertSame('un compte supprimé', $service->authorName(new PrivacyReview(2026, null, 9)));
    }

    private function service(): PrivacyReviewService
    {
        return new PrivacyReviewService($this->settings());
    }

    private function settings(): SettingService
    {
        $settings = $this->createStub(SettingService::class);
        $settings->method('get')->willReturnCallback(
            fn (string $key, ?string $moduleId = null, mixed $default = null): mixed => $this->values[$key] ?? $default
        );

        return $settings;
    }
}

<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Privacy\Retention;

use Core\Privacy\Retention\RetentionSetting;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Issue #2103: a purge's duration is a whole number of at least one, never
 * a cast — `0.5` read as 0 or `-1` as a cutoff in the future purged
 * everything at once.
 */
final class RetentionSettingTest extends TestCase
{
    /** @return iterable<string, array{mixed}> */
    public static function invalidValues(): iterable
    {
        yield 'zero' => ['0'];
        yield 'zeros' => ['00'];
        yield 'a fraction' => ['0.5'];
        yield 'a decimal above one' => ['2.5'];
        yield 'negative' => ['-1'];
        yield 'a word' => ['deux'];
        yield 'a fractional exponent' => ['5e-1'];
        yield 'not a number' => ['NAN'];
        yield 'an array' => [['3']];
    }

    #[DataProvider('invalidValues')]
    public function testAValueThatIsNotAWholeNumberOfAtLeastOneIsTheDefaultAndSaidInvalid(mixed $value): void
    {
        $setting = RetentionSetting::read($value, 90, 36500);

        $this->assertSame(90, $setting->amount);
        $this->assertTrue($setting->invalid);
    }

    public function testAnAbsentOrEmptyValueIsTheDefaultSilently(): void
    {
        foreach ([null, '', '   '] as $value) {
            $setting = RetentionSetting::read($value, 24, 2400);
            $this->assertSame([24, false], [$setting->amount, $setting->invalid]);
        }
    }

    public function testAWholeNumberIsReadAsWrittenAndCappedAtTheMaximum(): void
    {
        $this->assertSame([3, false], [RetentionSetting::read(' 3 ', 2, 200)->amount, RetentionSetting::read('3', 2, 200)->invalid]);
        $this->assertSame(7, RetentionSetting::read('007', 2, 200)->amount);
        $this->assertSame(1, RetentionSetting::read(1, 2, 200)->amount);
        $this->assertSame(200, RetentionSetting::read('9999', 2, 200)->amount);
        $this->assertSame(200, RetentionSetting::read(str_repeat('9', 40), 2, 200)->amount, 'Past PHP_INT_MAX too.');
    }

    /**
     * PR #2107 review: a cast read these as the whole number they write;
     * an upgrade must not shorten a duration nobody changed.
     */
    public function testAWholeNumberWrittenAnotherWayIsReadAsItWasBefore(): void
    {
        foreach (['180.0', '+180', '18e1', '180.000', ' 1.8E2 '] as $value) {
            $setting = RetentionSetting::read($value, 90, 36500);
            $this->assertSame([180, false], [$setting->amount, $setting->invalid], $value);
        }
        $this->assertSame(36500, RetentionSetting::read('1e30', 90, 36500)->amount, 'Capped, never wrapped.');
    }

    public function testADefaultBelowOneIsAProgrammingError(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        RetentionSetting::read('3', 0, 10);
    }

    /**
     * The save refuses what the task would not read: each purge duration
     * of #2103 carries a `validation_regex` that SettingService applies
     * before it stores a value.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function purgeDurations(): iterable
    {
        yield 'registration' => ['registration', 'registration_purge_retention_years'];
        yield 'groups inactivity' => ['groups', 'groups_inactivity_close_months'];
        yield 'groups posts' => ['groups', 'groups_post_retention_months'];
        yield 'groups closed' => ['groups', 'groups_closed_purge_months'];
        yield 'inbound mail' => ['inbound_mail', 'inbound_mail_unlinked_retention_days'];
        yield 'carpools' => ['covoiturage', 'covoiturage_retention_days'];
    }

    #[DataProvider('purgeDurations')]
    public function testTheSettingRefusesOnSaveWhatTheTaskWouldNotRead(string $module, string $key): void
    {
        $manifest = json_decode(
            (string) file_get_contents(dirname(__DIR__, 4) . '/modules/' . $module . '/module.json'),
            true,
            flags: JSON_THROW_ON_ERROR
        );
        $settings = array_column($manifest['settings'], null, 'key');
        $this->assertArrayHasKey($key, $settings);
        $regex = (string) ($settings[$key]['validation_regex'] ?? '');
        $this->assertNotSame('', $regex, $key . ' declares what it accepts.');

        foreach (['0', '00', '0.5', '-1', '1.5', 'deux', '1e3'] as $refused) {
            $this->assertSame(0, preg_match('/' . $regex . '/', $refused), $key . ' must refuse « ' . $refused . ' ».');
        }
        $this->assertSame(1, preg_match('/' . $regex . '/', (string) $settings[$key]['default_value']), 'Its default.');
        $this->assertSame(1, preg_match('/' . $regex . '/', '1'));
    }
}

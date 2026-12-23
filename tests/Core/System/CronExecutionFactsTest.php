<?php

declare(strict_types=1);

namespace Tests\Core\System;

use Core\Config\SettingRepository;
use Core\Config\SettingService;
use Core\System\CronExecutionFacts;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * What the cron's PHP can execute (#700): stored with its time by
 * public/cron.php, refreshed at most every ten minutes, read back by the
 * web — and « never measured » until it has been.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class CronExecutionFactsTest extends TestCase
{
    private SettingRepository $repository;
    private SettingService $settings;

    protected function setUp(): void
    {
        $pdo = DatabaseTestHelper::createTestDatabase();
        $this->repository = new SettingRepository($pdo);
        $this->settings = new SettingService($this->repository);
        CronExecutionFacts::register($this->settings);
    }

    private static function facts(int $at, bool $works = true): CronExecutionFacts
    {
        return new CronExecutionFacts(
            $at,
            'cli',
            true,
            $works,
            'exec',
            $works ? 'code 0' : 'aucune sortie, code 127',
            $works ? '/usr/bin/ffmpeg' : null,
            $works ? '/usr/bin/ffprobe' : null
        );
    }

    private static function withPdf(?bool $procOpen, ?string $backend): CronExecutionFacts
    {
        return new CronExecutionFacts(
            1_800_000_000, 'cli', true, true, 'exec', 'code 0', '/usr/bin/ffmpeg', '/usr/bin/ffprobe', $procOpen, $backend
        );
    }

    private function read(): ?CronExecutionFacts
    {
        return CronExecutionFacts::read(new SettingService($this->repository));
    }

    public function testNothingIsKnownBeforeTheCronHasMeasured(): void
    {
        $this->assertNull($this->read());
    }

    public function testTheCronStoresWhatItFoundWithTheTime(): void
    {
        CronExecutionFacts::recordIfDue(
            $this->repository,
            1_800_000_000,
            static fn(int $now): CronExecutionFacts => self::facts($now, false)
        );

        $facts = $this->read();
        $this->assertNotNull($facts);
        $this->assertSame(1_800_000_000, $facts->probedAt);
        $this->assertFalse($facts->shellWorks);
        $this->assertSame('exec', $facts->shellFunction);
        $this->assertSame('aucune sortie, code 127', $facts->shellDetail);
        $this->assertFalse($facts->videoReady());
    }

    /** #804: proc_open, not exec, is what PdfCompressor uses — measured by the cron itself. */
    public function testThePdfCompressionToolAndProcOpenAreStoredAndReadBack(): void
    {
        CronExecutionFacts::recordIfDue(
            $this->repository,
            1_800_000_000,
            static fn(int $now): CronExecutionFacts => self::withPdf(true, 'ghostscript')
        );

        $facts = $this->read();
        $this->assertNotNull($facts);
        $this->assertTrue($facts->pdfMeasured());
        $this->assertTrue($facts->pdfProcOpen);
        $this->assertSame('ghostscript', $facts->pdfBackend);
        $this->assertTrue($facts->pdfReady());
    }

    /**
     * #1358: the cron's own versions of PHP, OpenSSL and cURL, stored with
     * the rest and read back — what the weekly host security check compares
     * for the « tâches planifiées » context. A row stored before the field
     * existed reads as not measured.
     */
    public function testTheCronsOwnVersionsAreStoredAndReadBack(): void
    {
        CronExecutionFacts::recordIfDue(
            $this->repository,
            1_800_000_000,
            static fn(int $now): CronExecutionFacts => new CronExecutionFacts(
                $now, 'cli', true, true, 'exec', 'code 0', null, null, true, 'none',
                new \Core\Maintenance\Health\Security\RuntimeVersions('8.3.6-1ubuntu1.2', 'OpenSSL 3.0.13 30 Jan 2024', '8.5.0', 'OpenSSL/3.0.13')
            )
        );

        $runtime = $this->read()?->runtime;
        $this->assertNotNull($runtime);
        $this->assertSame(
            ['8.3.6-1ubuntu1.2', 'OpenSSL 3.0.13 30 Jan 2024', '8.5.0', 'OpenSSL/3.0.13'],
            [$runtime->php, $runtime->openssl, $runtime->curl, $runtime->curlSsl]
        );
        $this->assertContains('Version de PHP (PHP du cron) : 8.3.6-1ubuntu1.2', $this->read()?->report() ?? []);

        $this->assertNull(self::facts(1_800_000_000)->runtime, 'an older measurement has none');
    }

    /**
     * Issue #1528, PR #1645 review: whether the cron reads a received PDF in
     * a child process is what the reader itself decides, stored and read
     * back; a row stored before it existed reads as not measured.
     */
    public function testWhetherPdfsAreReadInAChildIsStoredAndReadBack(): void
    {
        CronExecutionFacts::recordIfDue(
            $this->repository,
            1_800_000_000,
            static fn(int $now): CronExecutionFacts => new CronExecutionFacts(
                $now, 'cli', true, true, 'exec', 'code 0', null, null, true, 'none', null, false
            )
        );

        $this->assertFalse($this->read()?->pdfTextIsolated);
        $this->assertContains(
            'PDF reçus lus dans un processus séparé (PHP du cron) : NON',
            $this->read()?->report() ?? []
        );
        $this->assertNull(self::facts(1_800_000_000)->pdfTextIsolated, 'an older measurement has none');
        $this->assertSame(
            (new \Core\File\PdfTextExtractor())->isolates(),
            CronExecutionFacts::probe(1_800_000_000)->pdfTextIsolated,
            'the probe asks the reader itself'
        );
    }

    /**
     * Issue #1901: whether the cron's PHP can draw a PDF page under a time
     * limit is what the rasterizer itself says, stored and read back; a row
     * stored before it existed reads as not measured.
     */
    public function testWhetherPdfPagesAreDrawnUnderALimitIsStoredAndReadBack(): void
    {
        CronExecutionFacts::recordIfDue(
            $this->repository,
            1_800_000_000,
            static fn(int $now): CronExecutionFacts => new CronExecutionFacts(
                $now, 'cli', true, true, 'exec', 'code 0', null, null, true, 'none', null, true, false
            )
        );

        $this->assertFalse($this->read()?->pdfRasterBounded);
        $this->assertContains(
            'PDF sans texte transformés en image sous limite de temps (PHP du cron) : NON',
            $this->read()?->report() ?? []
        );
        $this->assertNull(self::facts(1_800_000_000)->pdfRasterBounded, 'an older measurement has none');
        $this->assertSame(
            (new \Core\File\PdfRasterizer())->isBounded(),
            CronExecutionFacts::probe(1_800_000_000)->pdfRasterBounded,
            'the probe asks the rasterizer itself'
        );
    }

    /** Issue #1922: whether the cron's commands run under a time limit, stored and read back. */
    public function testWhetherCommandsAreUnderATimeLimitIsStoredAndReadBack(): void
    {
        CronExecutionFacts::recordIfDue(
            $this->repository,
            1_800_000_000,
            static fn(int $now): CronExecutionFacts => new CronExecutionFacts(
                $now, 'cli', true, true, 'exec', 'code 0', null, null, true, 'none', null, true, true, false
            )
        );

        $this->assertFalse($this->read()?->commandsBounded);
        $this->assertContains(
            'Commandes externes limitées dans le temps (PHP du cron) : NON',
            $this->read()?->report() ?? []
        );
        $this->assertNull(self::facts(1_800_000_000)->commandsBounded, 'an older measurement has none');
        $probed = CronExecutionFacts::probe(1_800_000_000);
        $this->assertSame(
            $probed->shellWorks ? \Core\System\ShellExecutor::isBounded() : null,
            $probed->commandsBounded,
            'the probe asks the executor itself, and says nothing where no command runs'
        );
    }

    /** The probe measures this very process: the cron's PHP_VERSION, exactly. */
    public function testTheProbeRecordsThisProcesssExactPhpVersion(): void
    {
        $this->assertSame(PHP_VERSION, CronExecutionFacts::probe(1_800_000_000)->runtime?->php);
    }

    /** What was stored before the cron looked at PDFs: « not measured yet », never a verdict. */
    public function testAFactsRowStoredBeforeTheCronMeasuredPdfsReadsAsNotMeasured(): void
    {
        $legacy = json_encode([
            'probed_at' => 1_800_000_000, 'sapi' => 'cli', 'shell_declared' => true, 'shell_works' => true,
            'shell_function' => 'exec', 'shell_detail' => 'code 0',
            'ffmpeg' => '/usr/bin/ffmpeg', 'ffprobe' => '/usr/bin/ffprobe',
        ]);
        $this->repository->updateValue(null, CronExecutionFacts::SETTING, (string) $legacy);

        $facts = $this->read();

        $this->assertNotNull($facts, 'the old format still reads');
        $this->assertTrue($facts->videoReady(), 'what it did say is kept');
        $this->assertFalse($facts->pdfMeasured());
        $this->assertNull($facts->pdfProcOpen);
        $this->assertNull($facts->pdfBackend);
        $this->assertFalse($facts->pdfReady());
    }

    /**
     * @return iterable<string, array{?bool, ?string, bool, bool}>
     */
    public static function pdfCombinations(): iterable
    {
        yield 'never measured' => [null, null, false, false];
        yield 'proc_open off' => [false, 'none', true, false];
        yield 'proc_open on, no tool' => [true, 'none', true, false];
        yield 'ghostscript' => [true, 'ghostscript', true, true];
        yield 'qpdf' => [true, 'qpdf', true, true];
        yield 'pdftocairo' => [true, 'pdftocairo', true, true];
        // Cannot happen from the probe (a tool needs proc_open), but a hand-edited row must not read as ready.
        yield 'a tool without proc_open' => [false, 'ghostscript', true, false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('pdfCombinations')]
    public function testPdfReadyForEveryCombination(?bool $procOpen, ?string $backend, bool $measured, bool $ready): void
    {
        $facts = CronExecutionFacts::parse((string) json_encode(self::withPdf($procOpen, $backend)->toArray()));

        $this->assertNotNull($facts);
        $this->assertSame($measured, $facts->pdfMeasured());
        $this->assertSame($ready, $facts->pdfReady());
    }

    /**
     * #804: a stale « ready » must not decide that an upload is left to the
     * cron — a cron that stopped keeps its last facts for ever.
     */
    public function testAMeasurementIsBelievedOnlyWhileItIsRecent(): void
    {
        $facts = self::withPdf(true, 'ghostscript');
        $at = $facts->probedAt;

        $this->assertTrue($facts->pdfReadyAt($at));
        $this->assertTrue($facts->pdfReadyAt($at + CronExecutionFacts::PDF_TRUST_SECONDS));
        $this->assertFalse($facts->pdfReadyAt($at + CronExecutionFacts::PDF_TRUST_SECONDS + 1));
        // A clock that reads earlier than the probe (skew) does not make it stale.
        $this->assertTrue($facts->pdfReadyAt($at - 60));
        // And no age makes a cron that cannot compress able to.
        $this->assertFalse(self::withPdf(true, 'none')->pdfReadyAt($at));
        $this->assertFalse(self::withPdf(null, null)->pdfReadyAt($at));
    }

    public function testItMeasuresAgainOnlyOnceTheRefreshIntervalHasPassed(): void
    {
        $probes = 0;
        $probe = static function (int $now) use (&$probes): CronExecutionFacts {
            $probes++;

            return self::facts($now);
        };

        $this->assertTrue(CronExecutionFacts::recordIfDue($this->repository, 1_800_000_000, $probe));
        $this->assertFalse(
            CronExecutionFacts::recordIfDue($this->repository, 1_800_000_000 + 60, $probe),
            'a throttled pass says it stored nothing — the host security watch waits for true (#1632)'
        );
        $this->assertSame(1, $probes);

        CronExecutionFacts::recordIfDue(
            $this->repository,
            1_800_000_000 + CronExecutionFacts::REFRESH_SECONDS,
            $probe
        );
        $this->assertSame(2, $probes);
        $this->assertTrue($this->read()?->videoReady());
    }

    /**
     * A refusal in a legacy charset (here Latin-1 « é ») is not valid
     * UTF-8: it must neither wipe the stored facts nor switch the
     * throttle off by leaving an empty row.
     */
    public function testARefusalInALegacyCharsetIsStoredAndKeepsTheThrottle(): void
    {
        $probes = 0;
        $probe = static function (int $now) use (&$probes): CronExecutionFacts {
            $probes++;

            return new CronExecutionFacts($now, 'cli', true, false, 'exec', "acc\xE8s refus\xE9", null, null);
        };

        CronExecutionFacts::recordIfDue($this->repository, 1_800_000_000, $probe);
        CronExecutionFacts::recordIfDue($this->repository, 1_800_000_000 + 60, $probe);

        $facts = $this->read();
        $this->assertNotNull($facts, 'the facts were stored');
        $this->assertSame(1_800_000_000, $facts->probedAt);
        $this->assertTrue(mb_check_encoding($facts->shellDetail, 'UTF-8'));
        $this->assertSame(1, $probes, 'the second pass is still throttled');
    }

    /** A diagnostic must never be why a cron pass fails. */
    public function testAFailingProbeIsSwallowed(): void
    {
        $this->assertFalse(CronExecutionFacts::recordIfDue($this->repository, 1_800_000_000, static function (): CronExecutionFacts {
            throw new \RuntimeException('boom');
        }));

        $this->assertNull($this->read());
    }

    public function testAMalformedRowReadsAsNeverMeasured(): void
    {
        $this->assertNull(CronExecutionFacts::parse('{"probed_at":"yesterday"}'));
        $this->assertNull(CronExecutionFacts::parse('not json'));
    }

    /**
     * Issue #1632: a fresh measurement is what the host security check's
     * version watch compares, so it runs right after one, in the cron.
     */
    public function testCronPhpComparesTheHostVersionsRightAfterAFreshMeasurement(): void
    {
        $cron = (string) file_get_contents(dirname(__DIR__, 3) . '/public/cron.php');

        $record = strpos($cron, '$cronFactsRecorded = \Core\System\CronExecutionFacts::recordIfDue(');
        $watch = strpos($cron, 'HostSecurityVersionWatch::afterCronProbe(');
        $this->assertNotFalse($record);
        $this->assertNotFalse($watch);
        $this->assertGreaterThan($record, $watch);
        $this->assertStringContainsString(
            "if (\$cronFactsRecorded) {\n    \\Core\\Maintenance\\Task\\HostSecurityVersionWatch::afterCronProbe(",
            $cron,
            'only after a pass that measured'
        );
    }

    public function testCronPhpRecordsItOnEveryPass(): void
    {
        $cron = (string) file_get_contents(dirname(__DIR__, 3) . '/public/cron.php');

        $record = strpos($cron, '\Core\System\CronExecutionFacts::recordIfDue($cronSettingRepository, time());');
        $this->assertNotFalse($record);
        // After the scheduled work: a stalled probe never delays a task.
        $work = strpos($cron, '$runner->processOverdue();');
        $this->assertNotFalse($work);
        $this->assertGreaterThan($work, $record);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Modules\Gallery\Service;

use Core\System\ShellExecutor;
use Modules\Gallery\Api\GalleryException;
use Modules\Gallery\Service\VideoProcessingService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Issue #1584: every ffprobe/ffmpeg command is bounded and constrained.
 *
 * The runner is a stand-in that records what it was asked, so the commands
 * and their limits are asserted without a host that has ffmpeg; the last
 * tests run the real binaries where they exist, because options that are
 * right on paper and refused by ffmpeg would fail every video.
 */
final class VideoProcessingServiceTest extends TestCase
{
    /** @var list<array{command: string, timeout: int}> */
    private array $calls = [];

    private string $directory;

    protected function setUp(): void
    {
        $this->calls = [];
        $this->directory = sys_get_temp_dir() . '/video_processing_test_' . uniqid();
        mkdir($this->directory, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    /**
     * @param array{returnCode: int, output: string} $answer
     */
    private function service(string $mimeType, int $maxDuration, array $answer): VideoProcessingService
    {
        return new VideoProcessingService($mimeType, $maxDuration, function (string $command, int $timeout) use ($answer): array {
            $this->calls[] = ['command' => $command, 'timeout' => $timeout];

            return $answer;
        });
    }

    private function probeJson(): string
    {
        return (string) json_encode(['streams' => [['width' => 1920, 'height' => 1080]], 'format' => ['duration' => '12.4']]);
    }

    public function testProbeIsBoundedAndReadsWhatTheRunnerReturned(): void
    {
        $service = $this->service('video/mp4', 1800, ['returnCode' => 0, 'output' => $this->probeJson()]);

        $this->assertSame(['width' => 1920, 'height' => 1080, 'durationSeconds' => 12], $service->probe('/work/source'));
        $this->assertCount(1, $this->calls);
        $this->assertSame(VideoProcessingService::PROBE_TIMEOUT_SECONDS, $this->calls[0]['timeout']);
        $this->assertSame(30, $this->calls[0]['timeout']);
    }

    public function testPosterIsBoundedToSixtySeconds(): void
    {
        $service = $this->service('video/mp4', 1800, ['returnCode' => 0, 'output' => '']);
        $poster = $this->directory . '/poster.jpg';
        touch($poster);

        $service->extractPoster('/work/source', $poster);

        $this->assertSame(60, $this->calls[0]['timeout']);
    }

    #[DataProvider('transcodeLimits')]
    public function testATranscodingIsBoundedByTwiceTheLongestVideoButNeverUnderTenMinutes(int $maxDuration, int $expected): void
    {
        $service = $this->service('video/mp4', $maxDuration, ['returnCode' => 0, 'output' => '']);
        $output = $this->directory . '/med.mp4';
        touch($output);

        $service->transcode('/work/source', $output, 720);

        $this->assertSame($expected, $this->calls[0]['timeout']);
        $this->assertSame($expected, $service->transcodeTimeoutSeconds());
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function transcodeLimits(): iterable
    {
        yield 'a short maximum keeps the ten-minute floor' => [60, 600];
        yield 'exactly at the floor' => [300, 600];
        yield 'the default thirty minutes' => [1800, 3600];
        yield 'a day' => [86400, 172800];
    }

    public function testEveryCommandIsConstrainedToTheDetectedFormatAndToLocalFiles(): void
    {
        $service = $this->service('video/mp4', 1800, ['returnCode' => 0, 'output' => $this->probeJson()]);
        $poster = $this->directory . '/poster.jpg';
        $medium = $this->directory . '/med.mp4';
        touch($poster);
        touch($medium);

        $service->probe('/work/source');
        $service->extractPoster('/work/source', $poster);
        $service->transcode('/work/source', $medium, 720);

        $this->assertCount(3, $this->calls);
        foreach ($this->calls as $call) {
            $command = $call['command'];
            // Input options come before `-i`, where ffmpeg applies them to the input.
            $this->assertStringContainsString("-protocol_whitelist file -f 'mov'", $command);
            if (str_starts_with($command, 'ffmpeg')) {
                $this->assertStringContainsString('-nostdin', $command);
                $this->assertLessThan(strpos($command, ' -i '), strpos($command, '-protocol_whitelist'));
                $this->assertLessThan(strpos($command, ' -i '), strpos($command, "-f 'mov'"));
            }
        }
    }

    public function testTheTranscodedOutputIsCutAtTheLongestDurationTheUnitAllows(): void
    {
        $service = $this->service('video/mp4', 900, ['returnCode' => 0, 'output' => '']);
        $medium = $this->directory . '/med.mp4';
        touch($medium);

        $service->transcode('/work/source', $medium, 720);

        $this->assertStringContainsString(' -t 900 ', $this->calls[0]['command']);
        // An output option: after the input, so it cuts what is written.
        $this->assertGreaterThan(strpos($this->calls[0]['command'], ' -i '), strpos($this->calls[0]['command'], ' -t 900 '));
    }

    #[DataProvider('demuxers')]
    public function testTheDemultiplexerIsImposedFromTheDetectedType(string $mimeType, string $demuxer): void
    {
        $service = $this->service($mimeType, 1800, ['returnCode' => 0, 'output' => $this->probeJson()]);

        $service->probe('/work/source');

        $this->assertStringContainsString("-f '{$demuxer}'", $this->calls[0]['command']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function demuxers(): iterable
    {
        yield 'mp4' => ['video/mp4', 'mov'];
        yield 'quicktime' => ['video/quicktime', 'mov'];
        yield 'webm' => ['video/webm', 'matroska'];
    }

    public function testAFormatTheUploadDoesNotAcceptIsRefusedWithoutRunningAnything(): void
    {
        $service = $this->service('application/octet-stream', 1800, ['returnCode' => 0, 'output' => $this->probeJson()]);

        try {
            $service->probe('/work/source');
            $this->fail('A type with no demultiplexer must be refused.');
        } catch (GalleryException $e) {
            $this->assertSame("Ce format de vidéo n'est pas pris en charge.", $e->getMessage());
        }
        $this->assertSame([], $this->calls);
    }

    public function testEveryStepThatOutrunsItsLimitFailsWithTheSentenceTheAnimateurReads(): void
    {
        $timedOut = ['returnCode' => ShellExecutor::TIMED_OUT_RETURN_CODE, 'output' => ''];
        $service = $this->service('video/mp4', 1800, $timedOut);
        $steps = [
            'probe' => fn() => $service->probe('/work/source'),
            'poster' => fn() => $service->extractPoster('/work/source', $this->directory . '/poster.jpg'),
            'transcode' => fn() => $service->transcode('/work/source', $this->directory . '/med.mp4', 720),
        ];

        foreach ($steps as $name => $step) {
            try {
                $step();
                $this->fail("The {$name} step must fail when it times out.");
            } catch (GalleryException $e) {
                $this->assertSame(VideoProcessingService::TIMED_OUT_MESSAGE, $e->getMessage(), $name);
            }
        }
    }

    public function testAnOutputFileLeftBehindByAnInterruptedTranscodingIsNotTakenForSuccess(): void
    {
        // The interrupted ffmpeg may have written a partial file before it was stopped.
        $medium = $this->directory . '/med.mp4';
        touch($medium);
        $service = $this->service('video/mp4', 1800, ['returnCode' => ShellExecutor::TIMED_OUT_RETURN_CODE, 'output' => '']);

        $this->expectException(GalleryException::class);
        $this->expectExceptionMessage(VideoProcessingService::TIMED_OUT_MESSAGE);
        $service->transcode('/work/source', $medium, 720);
    }

    public function testAFailedTranscodingWithoutATimeoutKeepsItsOwnMessage(): void
    {
        $service = $this->service('video/mp4', 1800, ['returnCode' => 1, 'output' => 'whatever ffmpeg said']);

        $this->expectExceptionMessage('Échec du transcodage vidéo.');
        $service->transcode('/work/source', $this->directory . '/missing.mp4', 720);
    }

    public function testTheDefaultRunnerIsTheBoundedShellExecutor(): void
    {
        // The default runner is ShellExecutor::run(), whose bound is proven by
        // ShellExecutorTest; and the class calls no execution function itself.
        $source = file_get_contents(dirname(__DIR__, 4) . '/modules/gallery/src/Service/VideoProcessingService.php');

        $this->assertStringContainsString('ShellExecutor::run($command, $timeoutSeconds)', (string) $source);
        $this->assertDoesNotMatchRegularExpression('/\b(shell_exec|exec|passthru|system|proc_open)\s*\(/', (string) preg_replace('~/\*.*?\*/|//[^\n]*~s', '', (string) $source));
    }

    public function testRealBinariesAcceptTheOptionsAndProduceTheRenditions(): void
    {
        $this->requireFfmpeg();
        $source = $this->directory . '/source.mp4';
        $this->makeVideo($source);
        $service = new VideoProcessingService('video/mp4', 60);

        $probe = $service->probe($source);
        $service->extractPoster($source, $this->directory . '/poster.jpg');
        $service->transcode($source, $this->directory . '/med.mp4', 720);

        $this->assertSame(['width' => 640, 'height' => 360, 'durationSeconds' => 2], $probe);
        $this->assertGreaterThan(0, filesize($this->directory . '/poster.jpg'));
        $this->assertGreaterThan(0, filesize($this->directory . '/med.mp4'));
    }

    /** Issue #1937: where a video was filmed never reaches a converted file. */
    public function testRealBinariesLeaveNoPositionOrTitleInWhatTheyWrite(): void
    {
        $this->requireFfmpeg();
        $source = $this->directory . '/source.mp4';
        $this->makeVideo($source);
        $located = $this->directory . '/located.mp4';
        $result = ShellExecutor::run(sprintf(
            'ffmpeg -nostdin -y -loglevel error -i %s -c copy -metadata location=+50.8466+004.3528/ '
                . '-metadata title=Camp %s 2>&1',
            escapeshellarg($source),
            escapeshellarg($located)
        ), 60);
        $this->assertSame(0, $result['returnCode'], $result['output']);
        $this->assertStringContainsString('+50.8466', $this->formatTags($located));
        $service = new VideoProcessingService('video/mp4', 60);

        $service->transcode($located, $this->directory . '/med.mp4', 360);
        $service->stripMetadata($located, $this->directory . '/stripped.mp4');

        foreach (['med.mp4', 'stripped.mp4'] as $name) {
            $tags = $this->formatTags($this->directory . '/' . $name);
            $this->assertStringNotContainsString('+50.8466', $tags, $name);
            $this->assertStringNotContainsString('Camp', $tags, $name);
        }
    }

    private function formatTags(string $path): string
    {
        $result = ShellExecutor::run(
            'ffprobe -v error -show_entries format_tags -of json ' . escapeshellarg($path) . ' 2>&1',
            60
        );
        $this->assertSame(0, $result['returnCode'], $result['output']);

        return $result['output'];
    }

    public function testRealBinariesCutTheOutputAtTheLongestDuration(): void
    {
        $this->requireFfmpeg();
        $source = $this->directory . '/source.mp4';
        $this->makeVideo($source, 4);
        // The unit allows one second: the file declares four, and what is written stops at one.
        $service = new VideoProcessingService('video/mp4', 1);

        $service->transcode($source, $this->directory . '/med.mp4', 360);
        $out = (new VideoProcessingService('video/mp4', 60))->probe($this->directory . '/med.mp4');

        $this->assertLessThanOrEqual(2, $out['durationSeconds']);
    }

    public function testRealBinariesRefuseAFileThatIsNotTheDetectedFormat(): void
    {
        $this->requireFfmpeg();
        $source = $this->directory . '/source.mp4';
        $this->makeVideo($source);
        // An MP4 handed over as WebM: the imposed demultiplexer does not guess.
        $service = new VideoProcessingService('video/webm', 60);

        $this->expectException(GalleryException::class);
        $service->probe($source);
    }

    private function requireFfmpeg(): void
    {
        ShellExecutor::forceTimeoutUtility(null);
        $found = ShellExecutor::run('command -v ffmpeg && command -v ffprobe');
        if ($found['returnCode'] !== 0) {
            $this->markTestSkipped('ffmpeg and ffprobe are not installed here.');
        }
    }

    private function makeVideo(string $path, int $seconds = 2): void
    {
        $result = ShellExecutor::run(sprintf(
            'ffmpeg -nostdin -y -loglevel error -f lavfi -i %s -c:v libx264 -pix_fmt yuv420p %s 2>&1',
            escapeshellarg("testsrc=duration={$seconds}:size=640x360:rate=10"),
            escapeshellarg($path)
        ), 60);
        $this->assertSame(0, $result['returnCode'], $result['output']);
    }
}

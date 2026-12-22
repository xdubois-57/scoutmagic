<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Gallery\Service;

use Core\System\ShellExecutor;
use Modules\Gallery\Api\GalleryException;

/**
 * FFmpeg/FFprobe wrapper (Service\FfmpegAvailability guards every call
 * site — this class assumes the binaries exist). Operates on filesystem
 * paths, not in-memory strings: ffmpeg has no meaningful in-memory API
 * from PHP, so Task\ProcessVideoHandler writes the source to a temp file
 * first. Every argument reaching the shell goes through escapeshellarg().
 *
 * EVERY COMMAND HAS A TIME LIMIT (issue #1584, after #791). The processing
 * runs in the scheduler pass, which holds the « one pass at a time » lock:
 * a video whose header announces ten seconds and whose stream holds hours of
 * frames would otherwise keep every other task of the unit — mailings,
 * mailbox reads, the emergency-phone check — waiting for ffmpeg. The
 * duration the file DECLARES is the only other guard, and a file chooses it.
 * So each step runs through {@see ShellExecutor::run()} with its own limit,
 * and the output is also cut at the longest duration the unit allows
 * (`-t`), so ffmpeg stops by itself rather than only being stopped.
 *
 * What is NOT here, on purpose: a host without a working `timeout` utility
 * runs the command unbounded, as before — the maintainer's decision on #1584,
 * the same as every other command of the application
 * ({@see ShellExecutor}).
 *
 * The input is also constrained to what the upload established: the
 * demultiplexer is imposed from the detected type (`-f`), so ffmpeg does not
 * pick a format from the file's content, and only the `file` protocol is
 * allowed (`-protocol_whitelist file`), so a playlist-like file cannot make
 * it open a network location. `-nostdin` keeps it from waiting on a terminal.
 */
class VideoProcessingService
{
    /** ffprobe only reads a header: a file it cannot read in this time is not a video. */
    public const PROBE_TIMEOUT_SECONDS = 30;

    /** One frame, seeked to: seconds, not minutes, unless the container is broken. */
    public const POSTER_TIMEOUT_SECONDS = 60;

    /** The shortest limit a transcoding gets, whatever the unit's duration setting. */
    public const MINIMUM_TRANSCODE_TIMEOUT_SECONDS = 600;

    /** What the animateur reads on the tile of a video that took too long. */
    public const TIMED_OUT_MESSAGE = 'Le traitement de cette vidéo a pris trop de temps et a été abandonné.';

    /**
     * The demultiplexer ffmpeg is told to use, by the type the upload
     * detected (Service\MediaService::VIDEO_MIMES). `mov` is the one for both
     * MP4 and QuickTime; `matroska` is WebM's.
     *
     * @var array<string, string>
     */
    private const DEMUXERS = [
        'video/mp4' => 'mov',
        'video/quicktime' => 'mov',
        'video/webm' => 'matroska',
    ];

    /** @var \Closure(string, int): array{returnCode: int, output: string} */
    private \Closure $run;

    /**
     * @param string        $mimeType           the type detected at upload
     * @param int           $maxDurationSeconds the longest video the unit accepts
     *                                          (`gallery_max_video_duration_sec`)
     * @param \Closure|null $run                runs a command with a limit in seconds;
     *                                          ShellExecutor::run() unless a test passes its own
     */
    public function __construct(
        private string $mimeType,
        private int $maxDurationSeconds,
        ?\Closure $run = null
    ) {
        $this->run = $run ?? static fn(string $command, int $timeoutSeconds): array
            => ShellExecutor::run($command, $timeoutSeconds);
    }

    /**
     * The limit of one transcoding: twice the longest video the unit allows,
     * because a shared host transcodes slower than real time, and never under
     * ten minutes.
     */
    public function transcodeTimeoutSeconds(): int
    {
        return max(self::MINIMUM_TRANSCODE_TIMEOUT_SECONDS, 2 * $this->maxDurationSeconds);
    }

    /**
     * @return array{width: int, height: int, durationSeconds: int}
     * @throws GalleryException when ffprobe fails, takes too long or returns no video stream
     */
    public function probe(string $sourcePath): array
    {
        $cmd = sprintf(
            'ffprobe -v error -protocol_whitelist file -f %s -select_streams v:0 -show_entries stream=width,height '
                . '-show_entries format=duration -of json %s '
                . '2>/dev/null',
            escapeshellarg($this->demuxer()),
            escapeshellarg($sourcePath)
        );
        $result = ($this->run)($cmd, self::PROBE_TIMEOUT_SECONDS);
        $this->refuseWhenTimedOut($result);
        $data = json_decode($result['output'], true);

        $stream = is_array($data) ? ($data['streams'][0] ?? null) : null;
        if (!is_array($stream) || !isset($stream['width'], $stream['height'])) {
            throw new GalleryException('Impossible de lire les informations de cette vidéo.');
        }

        $duration = (float) ($data['format']['duration'] ?? 0);

        return [
            'width' => (int) $stream['width'],
            'height' => (int) $stream['height'],
            'durationSeconds' => (int) round($duration),
        ];
    }

    /**
     * Transcodes to H.264/AAC MP4, scaled so its height is $targetHeight
     * (width auto, even-number-safe for yuv420p). Bitrate follows the
     * module spec's rough targets (~2 Mbps@720p, ~5 Mbps@1080p). The output
     * stops at the longest duration the unit allows.
     */
    public function transcode(string $sourcePath, string $outputPath, int $targetHeight): void
    {
        $bitrate = $targetHeight >= 1080 ? '5M' : '2M';
        $cmd = sprintf(
            'ffmpeg -nostdin -y -hide_banner -nostats -loglevel error -protocol_whitelist file -f %s -i %s -t %d '
                . '-vf %s -map_metadata -1 -map_chapters -1 -c:v libx264 -preset medium -b:v %s '
                . '-c:a aac -b:a 128k -movflags +faststart %s 2>&1',
            escapeshellarg($this->demuxer()),
            escapeshellarg($sourcePath),
            $this->maxDurationSeconds,
            escapeshellarg("scale=-2:{$targetHeight}"),
            escapeshellarg($bitrate),
            escapeshellarg($outputPath)
        );
        $result = ($this->run)($cmd, $this->transcodeTimeoutSeconds());
        $this->refuseWhenTimedOut($result);

        if ($result['returnCode'] !== 0 || !is_file($outputPath)) {
            throw new GalleryException('Échec du transcodage vidéo.');
        }
    }

    /**
     * Copies a converted rendition's streams without the metadata and the
     * chapters they carry — no re-encoding (issue #1937).
     */
    public function stripMetadata(string $sourcePath, string $outputPath): void
    {
        $cmd = sprintf(
            'ffmpeg -nostdin -y -hide_banner -nostats -loglevel error -protocol_whitelist file -f %s -i %s '
                . '-map 0:v -map 0:a? -map_metadata -1 -map_chapters -1 -c copy -movflags +faststart %s 2>&1',
            escapeshellarg($this->demuxer()),
            escapeshellarg($sourcePath),
            escapeshellarg($outputPath)
        );
        $result = ($this->run)($cmd, self::MINIMUM_TRANSCODE_TIMEOUT_SECONDS);
        $this->refuseWhenTimedOut($result);

        if ($result['returnCode'] !== 0 || !is_file($outputPath)) {
            throw new GalleryException('Échec du retrait des métadonnées de la vidéo.');
        }
    }

    /**
     * Extracts a single JPEG frame at $atSecond into the poster thumbnail.
     */
    public function extractPoster(string $sourcePath, string $outputPath, float $atSecond = 1.0): void
    {
        $cmd = sprintf(
            'ffmpeg -nostdin -y -hide_banner -nostats -loglevel error -protocol_whitelist file -f %s -ss %s -i %s '
                . '-frames:v 1 -q:v 3 %s 2>&1',
            escapeshellarg($this->demuxer()),
            escapeshellarg((string) $atSecond),
            escapeshellarg($sourcePath),
            escapeshellarg($outputPath)
        );
        $result = ($this->run)($cmd, self::POSTER_TIMEOUT_SECONDS);
        $this->refuseWhenTimedOut($result);

        if ($result['returnCode'] !== 0 || !is_file($outputPath)) {
            throw new GalleryException("Échec de l'extraction de la vignette vidéo.");
        }
    }

    /**
     * @throws GalleryException for a type the upload does not accept: ffmpeg
     *                          is never left to guess the format of a file
     */
    private function demuxer(): string
    {
        return self::DEMUXERS[$this->mimeType]
            ?? throw new GalleryException("Ce format de vidéo n'est pas pris en charge.");
    }

    /**
     * @param array{returnCode: int, output: string} $result
     */
    private function refuseWhenTimedOut(array $result): void
    {
        if ($result['returnCode'] === ShellExecutor::TIMED_OUT_RETURN_CODE) {
            throw new GalleryException(self::TIMED_OUT_MESSAGE);
        }
    }
}

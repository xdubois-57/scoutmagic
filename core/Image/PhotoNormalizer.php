<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Image;

use Core\File\ChildPhp;

/**
 * Turns a photograph, as a phone sends it, into the one form the site
 * keeps: a JPEG at most 2 400 px on its longest side, quality 85, with its
 * orientation applied where the server reads EXIF, and carrying **no
 * metadata at all** — no EXIF, no GPS position, no camera serial number.
 *
 * **It refuses rather than keeps.** `Core\File\UploadHandler` stores a file
 * it cannot re-encode as it came (an HEIC photo, an image GD fails to
 * decode), metadata included. That is acceptable for a scanned contract;
 * it is not for a photograph taken inside a rented hall, whose EXIF carries
 * the coordinates of the place and the time to the second. So every path
 * here either produces fresh pixels or throws a `PhotoNormalizationException`
 * with a French sentence: there is no "keep the original" branch to fall
 * into.
 *
 * **HEIC is read only where the server can.** GD does not decode it.
 * Imagick does when its ImageMagick was built with libheif, which
 * `Imagick::queryFormats('HEIC')` is the only reliable way to tell
 * (`forThisServer()`). Without it the photo is refused with the sentence
 * that tells an iPhone owner what to change; a browser that converts HEIC
 * before sending (Safari does, and iOS transcodes when the file input asks
 * for JPEG) never reaches that branch.
 *
 * **What could end this process is decoded in another one** (issue #2102):
 * every HEIC photo, since libheif allocates what the file tells it to and
 * PHP's `memory_limit` does not see it, and an image GD would need more
 * memory for than this process has left. The child
 * (`photo_worker.php`) has its own memory, its own address space and a
 * deadline; whatever it dies of refuses the photo. Where no child can be
 * started — `proc_open` disabled, or no PHP command line to run — an HEIC
 * photo is refused as on a server that cannot read it, and so is an image
 * too large for the memory left. The child refuses HEIC too when the kernel
 * does not hold it to a size (`posix_setrlimit()` missing or disabled).
 *
 * Used before `UploadHandler::handle()`, on the model of
 * `Core\Photo\PhotoIngestionService` (process, then store). A caller that
 * budgets these final bytes stores them with image re-encoding disabled.
 */
final class PhotoNormalizer
{
    /** Longest side of a stored photo, in pixels. */
    public const MAX_LONG_SIDE = 2400;

    /** JPEG quality of a stored photo. */
    public const JPEG_QUALITY = 85;

    /** The child's own `memory_limit`: a 50-megapixel PNG, decoded then turned. */
    public const CHILD_MEMORY_LIMIT = '640M';

    /** What the child may map in all, libheif and ImageMagick included. */
    public const CHILD_ADDRESS_SPACE = 1536 * 1024 * 1024;

    /** How long a child may take over one photo before it is killed. */
    public const CHILD_TIMEOUT_SECONDS = 8;

    /** The child's answers: a marker, then the JPEG or the French sentence. */
    public const ANSWER_JPEG = 'J';
    public const ANSWER_REFUSED = 'R';

    private const CHILD_MAX_OUTPUT_BYTES = 16 * 1024 * 1024;

    /** The stored copy's canvas, the compressed bytes, and room to work in. */
    private const DECODE_OVERHEAD_BYTES = 12 * 1024 * 1024;

    /** What GD decodes directly. */
    private const GD_MIMES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    /** What a phone may send that only the HEIC converter reads. */
    private const HEIC_MIMES = ['image/heic', 'image/heif', 'image/heic-sequence', 'image/heif-sequence'];

    private const PNG_EXIF = [
        'start' => 8, 'size_offset' => 0, 'type_offset' => 4,
        'size_format' => 'N', 'overhead' => 12, 'alignment' => 1, 'tag' => 'eXIf',
    ];

    private const WEBP_EXIF = [
        'start' => 12, 'size_offset' => 4, 'type_offset' => 0,
        'size_format' => 'V', 'overhead' => 8, 'alignment' => 2, 'tag' => 'EXIF',
    ];

    public const HEIC_UNREADABLE = "Cette photo est au format HEIC, que ce serveur ne sait pas lire : réglez "
        . "l'appareil photo sur « Le plus compatible » ou choisissez une autre photo.";

    public const NOT_A_PHOTO = "Ce fichier n'est pas une photo que le site sait lire : choisissez une photo "
        . 'JPEG, PNG ou WebP.';

    public const UNREADABLE = "Cette photo n'a pas pu être lue : elle est peut-être abîmée. Choisissez-en "
        . 'une autre.';

    public const TOO_LARGE_HERE = "Cette photo est trop grande pour la mémoire de ce serveur : choisissez-en une "
        . 'plus petite.';

    /**
     * @param (\Closure(string): string)|null $heicToJpeg Turns HEIC bytes
     *        into upright JPEG bytes. Null on a server that cannot read
     *        HEIC: such a photo is then refused, never kept as it came.
     */
    public function __construct(
        private ?\Closure $heicToJpeg = null,
        /** Decodes what could end this process; null decodes everything here. */
        private ?ChildPhp $child = null,
        /** The PHP a child runs under; null finds it, '' never starts one. */
        private ?string $phpBinary = null
    ) {
    }

    /**
     * The normaliser this server can offer: HEIC through Imagick when its
     * ImageMagick reads that format, refused otherwise; and in a child
     * process whatever could end this one.
     *
     * @param string|null $phpBinary null finds it, '' never starts a child
     */
    public static function forThisServer(?string $phpBinary = null): self
    {
        return new self(
            self::serverReadsHeic() ? self::imagickToJpeg(...) : null,
            new ChildPhp(
                __DIR__ . '/photo_worker.php',
                self::CHILD_MEMORY_LIMIT,
                self::CHILD_TIMEOUT_SECONDS,
                self::CHILD_MAX_OUTPUT_BYTES
            ),
            $phpBinary
        );
    }

    /**
     * What the child itself runs: the same reading, with no child of its own.
     *
     * @param bool $isBounded whether the kernel holds this process to a size;
     *        without that, HEIC is refused as on a server that cannot read it
     */
    public static function inThisProcess(bool $isBounded): self
    {
        return new self($isBounded && self::serverReadsHeic() ? self::imagickToJpeg(...) : null);
    }

    public static function serverReadsHeic(): bool
    {
        if (!class_exists(\Imagick::class)) {
            return false;
        }

        try {
            return \Imagick::queryFormats('HEIC') !== [];
        } catch (\Throwable) {
            // @catch-unreachable queryFormats() filters the coder list compiled into ImageMagick: it
            // takes no input, opens nothing, and answers an empty array rather than throwing.
            return false;
        }
    }

    public function readsHeic(): bool
    {
        return $this->heicToJpeg !== null;
    }

    /**
     * The photo, as the JPEG the site keeps.
     *
     * The bound and the quality default to what is stored; a caller that
     * needs a smaller copy of a stored photo for one use — the 1 600 px
     * JPEG an inventory's PDF embeds and never keeps (#989) — passes its
     * own, and gets the same decode, guard, orientation and fresh canvas.
     *
     * @throws PhotoNormalizationException
     */
    public function normalize(
        string $bytes,
        int $maxLongSide = self::MAX_LONG_SIDE,
        int $quality = self::JPEG_QUALITY
    ): string {
        $mimeType = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);

        if (in_array($mimeType, self::HEIC_MIMES, true)) {
            if ($this->heicToJpeg === null) {
                throw new PhotoNormalizationException(self::HEIC_UNREADABLE);
            }
            if ($this->child !== null) {
                // Never decoded here: what a tile really holds is known to
                // the decoder alone, and nothing bounds it in this process.
                // A server that starts no child does not read HEIC.
                $php = $this->child->binary($this->phpBinary);
                if ($php === null) {
                    throw new PhotoNormalizationException(self::HEIC_UNREADABLE);
                }
                // Refused here when the file says enough: no child started.
                HeifStructure::assertDecodable($bytes);

                return $this->normalizeInChild($this->child, $php, $bytes, $maxLongSide, $quality);
            }
            try {
                $bytes = ($this->heicToJpeg)($bytes);
            } catch (PhotoNormalizationException $e) {
                throw $e;
            } catch (\Throwable $e) {
                throw new PhotoNormalizationException(self::UNREADABLE, 0, $e);
            }
            $mimeType = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        }

        if (!in_array($mimeType, self::GD_MIMES, true)) {
            throw new PhotoNormalizationException(self::NOT_A_PHOTO);
        }

        // A decompression bomb is refused before GD allocates for it
        // (SECURITY.md §25). The guard's own sentence is French and
        // written for the visitor, so it is passed on as it is.
        try {
            ImageDimensionGuard::assertWithinCeilingFromString($bytes);
        } catch (ImageDimensionException $e) {
            throw new PhotoNormalizationException($e->getMessage(), 0, $e);
        }

        $orientation = self::orientationOf($bytes, $mimeType);
        if ($this->child !== null && !self::fitsInMemory($bytes, $mimeType, $orientation)) {
            $php = $this->child->binary($this->phpBinary);
            if ($php === null) {
                throw new PhotoNormalizationException(self::TOO_LARGE_HERE);
            }

            return $this->normalizeInChild($this->child, $php, $bytes, $maxLongSide, $quality);
        }
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            throw new PhotoNormalizationException(self::UNREADABLE);
        }

        $image = self::upright($image, $orientation);

        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1.0, max(1, $maxLongSide) / max($width, $height));
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));

        // A fresh canvas every time, even at full size: the pixels are
        // copied onto it, nothing else is, and a transparent PNG lands on
        // white rather than on JPEG's black.
        $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
        imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);
        imagedestroy($image);

        ob_start();
        $written = imagejpeg($canvas, null, max(1, min(100, $quality)));
        $jpeg = (string) ob_get_clean();
        imagedestroy($canvas);

        if (!$written || $jpeg === '') {
            throw new PhotoNormalizationException(self::UNREADABLE);
        }

        return $jpeg;
    }

    /**
     * The same reading, in a child that dies in this process's place.
     *
     * @throws PhotoNormalizationException
     */
    private function normalizeInChild(
        ChildPhp $child,
        string $php,
        string $bytes,
        int $maxLongSide,
        int $quality
    ): string {
        $run = $child->run($php, pack('NN', max(1, $maxLongSide), max(1, min(100, $quality))) . $bytes);
        $answer = $run !== null && $run[1] === null ? $run[0] : '';
        if (str_starts_with($answer, self::ANSWER_JPEG)) {
            return substr($answer, 1);
        }

        throw new PhotoNormalizationException(
            str_starts_with($answer, self::ANSWER_REFUSED) ? substr($answer, 1) : self::UNREADABLE
        );
    }

    /**
     * Whether GD can decode this image in what `memory_limit` leaves this
     * process. Running out of it is a fatal error no caller can catch.
     */
    private static function fitsInMemory(string $bytes, string $mimeType, int $orientation): bool
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        $size = @getimagesizefromstring($bytes);
        if ($limit <= 0 || $size === false) {
            return true;
        }
        // Four bytes a pixel; a PNG is first read whole beside it, and
        // turning an image (3 and above, see upright()) holds both at once.
        $copies = $mimeType === 'image/png' || $orientation >= 3 ? 2 : 1;
        $canvas = 4 * min($size[0] * $size[1], self::MAX_LONG_SIDE ** 2);

        return $size[0] * $size[1] * 4 * $copies + $canvas + self::DECODE_OVERHEAD_BYTES
            <= $limit - memory_get_usage();
    }

    /**
     * An uploaded file (`$_FILES` entry) normalised into a temporary JPEG,
     * returned as an entry of the same shape that `UploadHandler::handle()`
     * then stores. The caller deletes the temporary file it points at
     * (`discard()`), stored or not.
     *
     * @param array<string, mixed> $uploadedFile
     * @return array{name: string, type: string, tmp_name: string, error: int, size: int}
     * @throws PhotoNormalizationException
     */
    public function normalizeUpload(array $uploadedFile, int $maxSizeBytes): array
    {
        $tmpName = $uploadedFile['tmp_name'] ?? '';
        $error = (int) ($uploadedFile['error'] ?? UPLOAD_ERR_OK);
        if ($error !== UPLOAD_ERR_OK || !is_string($tmpName) || $tmpName === '' || !is_file($tmpName)) {
            throw new PhotoNormalizationException("La photo n'est pas arrivée : envoyez-la à nouveau.");
        }

        $size = (int) ($uploadedFile['size'] ?? filesize($tmpName));
        if ($size > $maxSizeBytes) {
            throw new PhotoNormalizationException(
                'La photo dépasse la taille maximale autorisée (' . round($maxSizeBytes / 1024 / 1024, 1) . ' Mo).'
            );
        }

        $jpeg = $this->normalize((string) file_get_contents($tmpName));

        $path = tempnam(sys_get_temp_dir(), 'photo_');
        if ($path === false || file_put_contents($path, $jpeg) === false) {
            throw new PhotoNormalizationException("La photo n'a pas pu être préparée : réessayez.");
        }

        $name = pathinfo((string) ($uploadedFile['name'] ?? ''), PATHINFO_FILENAME);

        return [
            'name' => ($name !== '' ? $name : 'photo') . '.jpg',
            'type' => 'image/jpeg',
            'tmp_name' => $path,
            'error' => UPLOAD_ERR_OK,
            'size' => strlen($jpeg),
        ];
    }

    /**
     * Deletes the temporary file of an entry normalizeUpload() returned.
     *
     * @param array<string, mixed> $normalized
     */
    public static function discard(array $normalized): void
    {
        $path = $normalized['tmp_name'] ?? '';
        if (is_string($path) && $path !== '' && is_file($path)) {
            @unlink($path);
        }
    }

    /**
     * HEIC to an upright JPEG with no metadata, under the resource ceilings `Core\File\PdfRasterizer`
     * uses, after a header-only read refused anything over the pixel
     * ceiling (SECURITY.md §25).
     *
     * **The decoder is forced** (#2017). Left to itself, ImageMagick picks
     * one from the content, and `finfo` having said HEIC decides nothing
     * about that: bytes opening with `%!` and carrying `ftypheic` at offset
     * 4 are HEIC to the first and PostScript to the second, which hands them
     * to Ghostscript inside this process, with no time limit. Under
     * `setFormat('heic')` only libheif reads them, and it refuses.
     *
     * @throws PhotoNormalizationException
     */
    public static function imagickToJpeg(string $bytes): string
    {
        // What each image of the file really assembles, not only what the
        // first one announces (#2102).
        HeifStructure::assertDecodable($bytes);

        $imagick = new \Imagick();
        $imagick->setResourceLimit(\Imagick::RESOURCETYPE_MEMORY, 256 * 1024 * 1024);
        $imagick->setResourceLimit(\Imagick::RESOURCETYPE_MAP, 512 * 1024 * 1024);
        $imagick->setResourceLimit(\Imagick::RESOURCETYPE_DISK, 1024 * 1024 * 1024);

        // Before the first read, the header-only one included.
        $imagick->setFormat('heic');
        $imagick->pingImageBlob($bytes);
        // Every image, not the wand's current one: reading decodes them all,
        // and the first is the one kept (#2102).
        foreach ($imagick as $image) {
            if ($image->getImageWidth() * $image->getImageHeight() > ImageDimensionGuard::MAX_PIXELS) {
                throw new PhotoNormalizationException(sprintf(
                    'Image trop grande (%d×%d pixels) : la limite est de %d mégapixels.',
                    $image->getImageWidth(),
                    $image->getImageHeight(),
                    intdiv(ImageDimensionGuard::MAX_PIXELS, 1_000_000)
                ));
            }
        }
        $imagick->clear();

        // `clear()` drops the forced format with the rest of the wand.
        $imagick->setFormat('heic');
        $imagick->readImageBlob($bytes);
        $imagick->setIteratorIndex(0);
        $imagick->autoOrient();
        $imagick->stripImage();
        // The wand's format still says HEIC, and would win over the image's.
        $imagick->setFormat('jpeg');
        $imagick->setImageFormat('jpeg');
        $imagick->setImageCompressionQuality(95);
        $jpeg = $imagick->getImageBlob();
        $imagick->clear();

        return $jpeg;
    }

    /** The EXIF orientation of an accepted image, 1 when there is none. */
    private static function orientationOf(string $bytes, string $mimeType): int
    {
        if (in_array($mimeType, ['image/png', 'image/webp'], true)) {
            $payload = self::embeddedExif($bytes, $mimeType);
            if ($payload === null) {
                return 1;
            }
            // WebP writers use either bare TIFF or the JPEG EXIF preamble.
            if ($mimeType === 'image/webp' && str_starts_with($payload, "Exif\x00\x00")) {
                $payload = substr($payload, 6);
            }
            return self::readOrientation($payload, true);
        }

        return $mimeType === 'image/jpeg' ? self::readOrientation($bytes, false) : 1;
    }

    /** Read embedded TIFF without copying the image's compressed pixel data. */
    private static function embeddedExif(string $bytes, string $mimeType): ?string
    {
        $png = $mimeType === 'image/png';
        $layout = $png ? self::PNG_EXIF : self::WEBP_EXIF;
        $limit = strlen($bytes);
        if (!$png) {
            $limit = self::webpContainerEnd($bytes);
        }

        $offset = $layout['start'];
        while ($offset <= $limit - $layout['overhead']) {
            $size = unpack($layout['size_format'], substr($bytes, $offset + $layout['size_offset'], 4));
            $length = (int) ($size[1] ?? -1);
            if ($length < 0 || $length > $limit - $offset - $layout['overhead']) {
                throw new PhotoNormalizationException(self::UNREADABLE);
            }
            $type = substr($bytes, $offset + $layout['type_offset'], 4);
            if ($type === $layout['tag']) {
                $payload = substr($bytes, $offset + 8, $length);
                if ($png && hash('crc32b', $type . $payload, true) !== substr($bytes, $offset + 8 + $length, 4)) {
                    throw new PhotoNormalizationException(self::UNREADABLE);
                }
                return $payload;
            }
            if ($png && $type === 'IEND') {
                return null;
            }
            // RIFF chunks are padded to an even size; PNG chunks are not.
            $offset += $layout['overhead'] + $length + ($length % $layout['alignment']);
        }

        return null;
    }

    private static function webpContainerEnd(string $bytes): int
    {
        $size = unpack('V', substr($bytes, 4, 4));
        $end = (int) ($size[1] ?? -1) + 8;
        if ($end < 12 || $end > strlen($bytes)) {
            throw new PhotoNormalizationException(self::UNREADABLE);
        }
        return $end;
    }

    private static function readOrientation(string $bytes, bool $required): int
    {
        // EXIF is optional: losing the reader loses orientation, not the
        // photo. A fresh canvas still removes its metadata below.
        if (!function_exists('exif_read_data')) {
            return 1;
        }

        $stream = @fopen('php://memory', 'r+b');
        if ($stream === false) {
            return 1;
        }
        fwrite($stream, $bytes);
        rewind($stream);
        $exif = @exif_read_data($stream);
        fclose($stream);

        if ($required && !is_array($exif)) {
            throw new PhotoNormalizationException(self::UNREADABLE);
        }

        $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;

        return $orientation >= 1 && $orientation <= 8 ? $orientation : 1;
    }

    /**
     * Bakes an EXIF orientation into the pixels, the eight values
     * included: the tag that would have told a viewer to turn the photo
     * goes with the rest of the metadata.
     */
    private static function upright(\GdImage $image, int $orientation): \GdImage
    {
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        }

        // GD turns counter-clockwise: -90 is a quarter turn clockwise.
        $angle = match ($orientation) {
            3, 4 => 180,
            6, 7 => -90,
            5, 8 => 90,
            default => 0,
        };
        if ($angle === 0) {
            return $image;
        }

        $rotated = imagerotate($image, $angle, 0);
        if ($rotated === false) {
            return $image;
        }
        imagedestroy($image);

        return $rotated;
    }
}

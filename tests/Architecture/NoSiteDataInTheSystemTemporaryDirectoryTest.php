<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * Issue #1581: the operations that hold the whole database or a member's
 * media in a working file do not put it in the system's temporary directory.
 *
 * A restore extracted the dump of an ENCRYPTED archive, in clear, to
 * `/tmp` with the default mode; a full reset kept its safety copy in a
 * 0755 directory there; a video was transcoded in another. On a shared
 * host `/tmp` is listable by every other account. They now work under
 * `storage/temp` (`Core\\File\\TemporaryFile`, `Core\\File\\TemporaryDirectory`:
 * modes 0600 and 0700), which no archive contains and the web does not
 * serve.
 *
 * Read from the tokens, so a mention in a comment is not a call. This is
 * the list of the files audited; it is no ban on the rest of the code base,
 * whose working copies are `tempnam()` files (mode 0600) of one request.
 */
final class NoSiteDataInTheSystemTemporaryDirectoryTest extends TestCase
{
    private const FORBIDDEN = ['sys_get_temp_dir', 'tempnam', 'tmpfile'];

    /** The files, and how many times each may name the system's directory. */
    private const AUDITED = [
        'core/Maintenance/Task/RestoreBackupHandler.php' => 0,
        'core/Maintenance/Task/FullResetHandler.php' => 0,
        'modules/gallery/src/Task/ProcessVideoHandler.php' => 0,
        // The one fallback of a controller built without its directory.
        'modules/gallery/src/Controller/GalleryController.php' => 1,
    ];

    public function testTheAuditedFilesDoNotCallTheSystemsTemporaryDirectory(): void
    {
        $root = dirname(__DIR__, 2);
        $found = [];
        foreach (self::AUDITED as $relative => $allowed) {
            $calls = [];
            foreach (token_get_all((string) file_get_contents($root . '/' . $relative)) as $token) {
                // `sys_get_temp_dir()` and `\sys_get_temp_dir()` are two
                // different tokens (T_STRING, T_NAME_FULLY_QUALIFIED).
                $named = is_array($token) && in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true);
                if ($named && in_array(strtolower(ltrim($token[1], '\\')), self::FORBIDDEN, true)) {
                    $calls[] = $relative . ':' . $token[2] . ' ' . $token[1];
                }
            }
            if (count($calls) > $allowed) {
                array_push($found, ...$calls);
            }
        }

        $this->assertSame(
            [],
            $found,
            'Work under storage/temp with Core\File\TemporaryFile / TemporaryDirectory (issue #1581).'
        );
    }

    public function testTheAuditedFilesExist(): void
    {
        foreach (array_keys(self::AUDITED) as $relative) {
            $this->assertFileExists(dirname(__DIR__, 2) . '/' . $relative);
        }
    }
}

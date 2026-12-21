<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 *
 * Writes core/files.manifest into the tree given as argument (issue #1938).
 * Called by scripts/build-artifact.sh just before the archive is zipped.
 */

declare(strict_types=1);

require __DIR__ . '/../core/Exception/UserFacingException.php';
require __DIR__ . '/../core/Maintenance/UpdateException.php';
require __DIR__ . '/../core/Maintenance/FileManifest.php';

use Core\Maintenance\FileManifest;

$root = $argv[1] ?? '';
if ($root === '' || !is_dir($root)) {
    fwrite(STDERR, "usage: php scripts/build-file-manifest.php <directory>\n");
    exit(2);
}

FileManifest::write($root, FileManifest::serialize(FileManifest::build($root)));
echo 'Manifest written: ' . count(FileManifest::build($root)) . " files\n";

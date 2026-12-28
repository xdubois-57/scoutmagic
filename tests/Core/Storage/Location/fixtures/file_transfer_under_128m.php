<?php

/**
 * Run by FileTransferTest in its own process, at memory_limit=128M: stores
 * a file larger than the limit, hashes the stored copy, reads it back.
 * Prints the two digests and the size read back, one per line.
 */

declare(strict_types=1);

require $argv[1];

use Core\Storage\Location\Backend\LocalStorageBackend;
use Core\Storage\Location\FileTransfer;

$backend = new LocalStorageBackend($argv[3]);
FileTransfer::upload($backend, '1/lg_1.mp4', $argv[2], 'video/mp4');
echo FileTransfer::md5($backend, '1/lg_1.mp4'), "\n";

$copy = $argv[3] . '/read-back.mp4';
$size = FileTransfer::download($backend, '1/lg_1.mp4', $copy);
echo md5_file($copy), "\n", $size, "\n";

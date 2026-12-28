<?php

/**
 * Router for PHP's built-in server, used by WebDavClientStreamTest: records
 * how a PUT arrived — its length header, whether it was chunked, and the
 * MD5 of the body — in the file named by RECORD_TO, then answers 201.
 */

declare(strict_types=1);

$body = (string) file_get_contents('php://input');
file_put_contents((string) getenv('RECORD_TO'), json_encode([
    'method' => $_SERVER['REQUEST_METHOD'] ?? '',
    'content_length' => $_SERVER['CONTENT_LENGTH'] ?? null,
    'transfer_encoding' => $_SERVER['HTTP_TRANSFER_ENCODING'] ?? null,
    'md5' => md5($body),
    'bytes' => strlen($body),
]));
http_response_code(201);

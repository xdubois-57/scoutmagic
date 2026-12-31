<?php

declare(strict_types=1);

/**
 * Served by SessionReopenKeepsTheCookieTest through PHP's built-in server:
 * headers only exist under a web SAPI. Opens the session, optionally extends
 * its cookie as the installed application does, closes it as public/index.php
 * does early, then reopens it as a later session write would.
 */

require dirname(__DIR__, 4) . '/vendor/autoload.php';

use Core\Security\SessionManager;

SessionManager::start();
$_SESSION['_csrf_token'] = 'synthetic';
if (isset($_GET['extend'])) {
    SessionManager::sendExtendedCookie(time());
}
session_write_close();

if (isset($_GET['reopen'])) {
    SessionManager::start();
    $_SESSION['later_write'] = 1;
    session_write_close();
}

echo 'ok';

<?php

declare(strict_types=1);

namespace Tests\Core\Security;

use Core\Security\SessionManager;
use Core\Security\SessionStore;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Issue #1537: a request served without a session that writes one after
 * all opens it with the site's hardened settings — never PHP's defaults,
 * which would set PHPSESSID without HttpOnly, Secure or SameSite and write
 * the file where the session purge never looks.
 */
class SessionStoreTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testALazyWriteOpensTheSessionThroughSessionManager(): void
    {
        $this->assertNotSame(PHP_SESSION_ACTIVE, session_status());
        ini_set('session.use_cookies', '0');
        ini_set('session.cache_limiter', '');

        SessionStore::set('probe', 1);

        $this->assertSame(PHP_SESSION_ACTIVE, session_status());
        $this->assertSame('SM_SESSION', session_name());
        $this->assertSame(SessionManager::savePath(), ini_get('session.save_path'));
        $this->assertSame('1', ini_get('session.cookie_httponly'));
        $this->assertSame('Lax', ini_get('session.cookie_samesite'));
        $this->assertSame('1', ini_get('session.use_strict_mode'));

        session_destroy();
    }
}

<?php

declare(strict_types=1);

namespace Tests\Core\Security;

use Core\Http\Request;
use Core\Security\Role;
use Core\Security\StrongAuthGate;
use Core\Security\StrongAuthStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The limited session of an account the unit requires the connexion
 * renforcée of, while a piece is missing (issue #2261, decision D14).
 */
final class StrongAuthGateTest extends TestCase
{
    private static function get(string $path): Request
    {
        return new Request('GET', $path, [], [], [], []);
    }

    public function testNobodySignedInIsNeverLimited(): void
    {
        $gate = StrongAuthGate::forStatus(null);

        $this->assertFalse($gate->isLimited());
        $this->assertFalse($gate->blocks(self::get('/members'), 'chief'));
    }

    /** @return array<string, array{StrongAuthStatus, bool}> */
    public static function statuses(): array
    {
        return [
            'off' => [new StrongAuthStatus(false, null, false, false), false],
            'chosen, complete' => [new StrongAuthStatus(true, null, true, true), false],
            'required, complete' => [new StrongAuthStatus(false, Role::CHIEF, true, true), false],
            'required, no app' => [new StrongAuthStatus(false, Role::CHIEF, true, false), true],
            'required, no password' => [new StrongAuthStatus(false, Role::ADMIN, false, true), true],
            'required, nothing yet' => [new StrongAuthStatus(false, Role::IDENTIFIED, false, false), true],
        ];
    }

    #[DataProvider('statuses')]
    public function testOnlyAnIncompleteAccountIsLimited(StrongAuthStatus $status, bool $limited): void
    {
        $this->assertSame($limited, StrongAuthGate::forStatus($status)->isLimited());
    }

    /** @return array<string, array{string, string, bool}> */
    public static function routes(): array
    {
        return [
            'the members list' => ['/members', 'chief', true],
            'the account page' => ['/account', 'identified', true],
            'the home page, signed in' => ['/', 'identified', true],
            'a public page that may read the session' => ['/agenda', 'public', true],
            'a file, served by the session\'s role' => ['/files/12', 'public', true],
            'a file\'s thumbnail' => ['/files/12/thumbnail', 'public', true],
            'the sign-in page, for a recent sign-in' => ['/login', 'public', false],
            'the password sign-in' => ['/login/password', 'public', false],
            'the e-mail link' => ['/auth/verify', 'public', false],
            'the icons' => ['/pwa/icon-64.png', 'public', false],
            'the manifest' => ['/manifest.webmanifest', 'public', false],
            'the privacy notice' => ['/rgpd', 'public', false],
            'the cookie choice' => ['/cookies/save', 'public', false],
            'the cookie preferences page' => ['/cookies', 'public', false],
            'a prefix is not a path' => ['/loginx', 'public', true],
            'the profile, whose gate runs first' => ['/account/complete-profile', 'identified', false],
            'the assistant' => [StrongAuthGate::PATH, 'identified', false],
            'logging out' => ['/logout', 'identified', false],
            'the key options' => ['/account/passkey/register-options', 'identified', false],
            'the key itself' => ['/account/passkey/register', 'identified', false],
        ];
    }

    #[DataProvider('routes')]
    public function testALimitedSessionReachesTheAssistantAndLittleElse(string $path, string $roleMin, bool $blocked): void
    {
        $gate = new StrongAuthGate(true);

        $this->assertSame($blocked, $gate->blocks(self::get($path), $roleMin));
    }
}

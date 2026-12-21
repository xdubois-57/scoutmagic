<?php

declare(strict_types=1);

namespace Tests\Core\Mail;

use Core\Mail\SenderAuthentication;
use PHPUnit\Framework\TestCase;

/**
 * Issue #1964: what the badge says about a sender nobody vouched for, and
 * what a stored row stands for.
 */
final class SenderAuthenticationTest extends TestCase
{
    public function testEveryStateHasItsOwnWordsAndAnExplanation(): void
    {
        $labels = [];
        foreach (SenderAuthentication::cases() as $state) {
            $labels[] = $state->label();
            $this->assertNotSame('', $state->explanation(), $state->value);
        }

        $this->assertSame($labels, array_values(array_unique($labels)), 'two states must not read the same');
        $this->assertSame('Authentification non renseignée', SenderAuthentication::Unreported->label());
        $this->assertSame('Authentification non concluante', SenderAuthentication::Inconclusive->label());
        $this->assertSame('Échec d\'authentification', SenderAuthentication::Failed->label());
        $this->assertSame('Expéditeur non vérifié', SenderAuthentication::Unknown->label());
    }

    public function testOnlyAnExplicitFailureIsRed(): void
    {
        foreach (SenderAuthentication::cases() as $state) {
            $this->assertSame(
                $state === SenderAuthentication::Failed ? 'text-bg-danger' : 'text-bg-warning',
                $state->badgeClass(),
                $state->value
            );
        }
    }

    public function testAStoredRowReadsAsWhatItWasWrittenAs(): void
    {
        $this->assertSame(SenderAuthentication::Failed, SenderAuthentication::fromStorage(false, 'failed'));
        $this->assertSame(SenderAuthentication::Unreported, SenderAuthentication::fromStorage(false, 'unreported'));
        $this->assertSame(SenderAuthentication::Inconclusive, SenderAuthentication::fromStorage(false, 'inconclusive'));
    }

    /** A message stored before the reading existed: no cause is deduced from the old flag. */
    public function testAHistoricalRowIsUnknownAndNeverAFailure(): void
    {
        $this->assertSame(SenderAuthentication::Unknown, SenderAuthentication::fromStorage(false, null));
    }

    /** The flag is the source of truth for trust: the reading cannot contradict it either way. */
    public function testTheFlagWinsOverTheStoredReading(): void
    {
        $this->assertSame(SenderAuthentication::Verified, SenderAuthentication::fromStorage(true, null));
        $this->assertSame(SenderAuthentication::Verified, SenderAuthentication::fromStorage(true, 'failed'));
        $this->assertSame(SenderAuthentication::Unknown, SenderAuthentication::fromStorage(false, 'verified'));
        $this->assertSame(SenderAuthentication::Unknown, SenderAuthentication::fromStorage(false, 'garbage'));
    }
}

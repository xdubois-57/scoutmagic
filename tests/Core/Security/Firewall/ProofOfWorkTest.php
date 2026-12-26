<?php

declare(strict_types=1);

namespace Tests\Core\Security\Firewall;

use Core\Security\EncryptionService;
use Core\Security\Firewall\ProofOfWork;
use Core\Security\Firewall\PuzzleVerdict;
use Core\Security\Firewall\UsedPuzzleRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

#[Group('database')]
final class ProofOfWorkTest extends TestCase
{
    private ProofOfWork $proof;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->proof = new ProofOfWork(
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32)),
            new UsedPuzzleRepository(DatabaseTestHelper::createTestDatabase())
        );
        $this->now = new \DateTimeImmutable('2027-01-10 12:00:00');
    }

    public function testASolvedPuzzlePassesOnce(): void
    {
        $answer = FirewallHarness::proof($this->proof->issue('source', 0, $this->now));
        $this->assertSame(PuzzleVerdict::Valid, $this->proof->verify($answer, 'source', $this->now));
        $this->assertSame(PuzzleVerdict::Reused, $this->proof->verify($answer, 'source', $this->now));
    }

    public function testItExpiresAfterFiveMinutes(): void
    {
        $answer = FirewallHarness::proof($this->proof->issue('source', 0, $this->now));
        $this->assertSame(
            PuzzleVerdict::Expired,
            $this->proof->verify($answer, 'source', $this->now->modify('+300 seconds'))
        );
        $this->assertSame(
            PuzzleVerdict::Valid,
            $this->proof->verify($answer, 'source', $this->now->modify('+299 seconds'))
        );
    }

    public function testAPuzzleSolvedElsewhereIsToldApartFromAForgedOne(): void
    {
        $answer = FirewallHarness::proof($this->proof->issue('source', 0, $this->now));
        $this->assertSame(PuzzleVerdict::Elsewhere, $this->proof->verify($answer, 'other', $this->now));
    }

    /** @return iterable<string, array{\Closure(array<string, mixed>): mixed}> */
    public static function forgeries(): iterable
    {
        yield 'a wrong number' => [static fn(array $a): array => ['number' => $a['number'] + 1] + $a];
        yield 'a number as text' => [static fn(array $a): array => ['number' => (string) $a['number']] + $a];
        yield 'a negative number' => [static fn(array $a): array => ['number' => -1] + $a];
        yield 'a later expiry' => [static fn(array $a): array => [
            'salt' => preg_replace('/expires=\d+/', 'expires=1999999999', $a['salt']),
        ] + $a];
        yield 'another source' => [static fn(array $a): array => [
            'salt' => preg_replace('/source=[0-9a-f]+/', 'source=0123456789abcdef', $a['salt']),
        ] + $a];
        // CVE-2025-68113: digits moved between the salt and the number.
        yield 'digits moved' => [static fn(array $a): array => [
            'salt' => rtrim($a['salt'], '&'),
        ] + $a];
        yield 'a puzzle of one\'s own' => [static fn(array $a): array => [
            'number' => $a['number'] + 1, 'challenge' => hash('sha256', $a['salt'] . ($a['number'] + 1)),
        ] + $a];
        yield 'no signature' => [static function (array $a): array {
            unset($a['signature']);

            return $a;
        }];
        yield 'not an object' => [static fn(array $a): string => 'text'];
    }

    /** @param \Closure(array<string, mixed>): mixed $forge */
    #[DataProvider('forgeries')]
    public function testAForgeryIsRefused(\Closure $forge): void
    {
        $answer = json_decode(
            (string) base64_decode(FirewallHarness::proof($this->proof->issue('source', 0, $this->now)), true),
            true
        );
        $this->assertSame(
            PuzzleVerdict::Invalid,
            $this->proof->verify(base64_encode((string) json_encode($forge($answer))), 'source', $this->now)
        );
    }

    public function testWhatIsNotAnAnswerIsRefused(): void
    {
        foreach (['', '%%%', base64_encode('{'), str_repeat('A', 100000)] as $payload) {
            $this->assertSame(PuzzleVerdict::Invalid, $this->proof->verify($payload, 'source', $this->now));
        }
    }

    public function testTheDifficultyRisesAndStops(): void
    {
        $this->assertSame(
            [200_000, 200_000, 400_000, 800_000, 800_000],
            array_map(ProofOfWork::maxNumber(...), [-1, 0, 1, 2, 9])
        );
        $this->assertSame(400_000, $this->proof->issue('source', 1, $this->now)['maxnumber']);
    }
}

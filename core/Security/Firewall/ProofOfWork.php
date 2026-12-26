<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall;

use Core\Security\EncryptionService;

/**
 * The puzzle of the check page (#2108, D7), speaking the ALTCHA protocol:
 * `challenge = SHA-256(salt . number)`, signed by HMAC, the browser finding
 * `number` by trying them in turn, the server checking with ONE hash.
 *
 * Written here rather than taken from the ALTCHA library: what is needed is
 * this file and a worker of a hundred lines, against a PHP package and a web
 * component with a design and a language of its own (AGENTS.md § CSS /
 * frontend; ARCHITECTURE.md § 8.133).
 *
 * Two points the protocol leaves open and this settles:
 *
 * - **the salt ends with `&`.** Salt and number are hashed end to end; without
 *   a delimiter, `…expires=170` + `0123` and `…expires=1700` + `123` are the
 *   same bytes, and a solved puzzle could be given a later expiry
 *   (CVE-2025-68113);
 * - **the salt names the source**, as an index of its own, so a puzzle solved
 *   elsewhere is told apart from a forged one: it passes nobody, and is held
 *   against nobody — a phone changes address between two pages.
 *
 * **Difficulty.** The number is drawn from 0..BASE_MAX_NUMBER. The worker
 * computes some 150 000 to 300 000 hashes a second on a modest phone, so
 * 200 000 is at worst about 1.3 s there and half of it on average — under
 * the « 2 to 3 seconds » asked for. A source that insists doubles it, then
 * doubles it again, and no further: the price must stay one a person behind
 * a shared connection can pay.
 */
final class ProofOfWork
{
    public const VALIDITY_SECONDS = 300;
    public const BASE_MAX_NUMBER = 200_000;
    public const HIGHEST_LEVEL = 2;

    private const PURPOSE = 'firewall_puzzle';

    public function __construct(private EncryptionService $encryption, private UsedPuzzleRepository $used)
    {
    }

    public static function maxNumber(int $level): int
    {
        return self::BASE_MAX_NUMBER * 2 ** max(0, min(self::HIGHEST_LEVEL, $level));
    }

    /** @return array{algorithm: string, challenge: string, salt: string, signature: string, maxnumber: int} */
    public function issue(string $sourceHash, int $level, \DateTimeImmutable $now): array
    {
        $maxNumber = self::maxNumber($level);
        $salt = bin2hex(random_bytes(12))
            . '?expires=' . ($now->getTimestamp() + self::VALIDITY_SECONDS)
            . '&source=' . $this->sourceMark($sourceHash) . '&';
        $challenge = hash('sha256', $salt . random_int(0, $maxNumber));

        return [
            'algorithm' => 'SHA-256',
            'challenge' => $challenge,
            'salt' => $salt,
            'signature' => $this->sign($challenge),
            'maxnumber' => $maxNumber,
        ];
    }

    /**
     * @param string $payload base64 of the JSON the browser sends back:
     *   algorithm, challenge, number, salt, signature
     */
    public function verify(string $payload, string $sourceHash, \DateTimeImmutable $now): PuzzleVerdict
    {
        $answer = json_decode((string) base64_decode(substr($payload, 0, 2048), true), true);
        if (!is_array($answer)
            || !is_string($answer['challenge'] ?? null)
            || !is_string($answer['salt'] ?? null)
            || !is_string($answer['signature'] ?? null)
            || !is_int($answer['number'] ?? null)
            || $answer['number'] < 0
            || preg_match('/^[0-9a-f]{24}\?expires=(\d{10})&source=([0-9a-f]{16})&$/D', $answer['salt'], $salt) !== 1
        ) {
            return PuzzleVerdict::Invalid;
        }

        if (!hash_equals($this->sign($answer['challenge']), $answer['signature'])
            || !hash_equals($answer['challenge'], hash('sha256', $answer['salt'] . $answer['number']))
        ) {
            return PuzzleVerdict::Invalid;
        }

        // From here on it is a puzzle of ours, solved.
        if (!hash_equals($this->sourceMark($sourceHash), $salt[2])) {
            return PuzzleVerdict::Elsewhere;
        }
        $expiresAt = (int) $salt[1];
        if ($expiresAt <= $now->getTimestamp()) {
            return PuzzleVerdict::Expired;
        }

        try {
            return $this->used->spend($answer['challenge'], $now->setTimestamp($expiresAt))
                ? PuzzleVerdict::Valid
                : PuzzleVerdict::Reused;
        } catch (\Throwable $e) {
            // Solved and genuine; only its memory failed. Never a refusal on
            // a breakdown (#2108).
            error_log('ScoutMagic firewall: a spent puzzle could not be recorded (' . $e::class . ').');

            return PuzzleVerdict::Valid;
        }
    }

    /** The challenge is a hash of the whole salt: signing it signs the expiry and the source too. */
    private function sign(string $challenge): string
    {
        return $this->encryption->blindIndex($challenge, self::PURPOSE);
    }

    /** Never the source's own index: this one is shown to the browser. */
    private function sourceMark(string $sourceHash): string
    {
        return substr($this->encryption->blindIndex($sourceHash, 'firewall_puzzle_source'), 0, 16);
    }
}

<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall;

use Core\Http\InsecureBrowserAccess;
use Core\Http\Request;
use Core\Http\Response;
use Core\Http\SafeRedirect;
use Core\Security\HumanCheck\HumanCheckService;
use Twig\Environment;

/**
 * The two pages a source held back is answered with (#2108): « Vérification
 * rapide » and « Accès momentanément suspendu ». Both a 403, neither opening
 * a session nor setting a cookie, neither naming the rule that was
 * triggered nor showing an e-mail address.
 */
final class CheckPage
{
    /** Where the check is handed in. Answered by the firewall itself, before the router. */
    public const PATH = '/verification-rapide';

    public const FORM_KEY = 'firewall_check';
    private const PROOF_FIELD = 'proof';
    private const RETURN_FIELD = 'return';

    /**
     * @param \Closure(): Environment $twig built on demand, with the globals
     *   the pages need: an ordinary request never pays for it
     */
    public function __construct(
        private \Closure $twig,
        private ProofOfWork $proofOfWork,
        private HumanCheckService $humanCheck,
        private int $minDelaySeconds
    ) {
    }

    public function renderCheck(
        string $sourceHash,
        ?FirewallSource $source,
        string $returnTo,
        \DateTimeImmutable $now
    ): Response {
        return $this->respond('firewall/check.html.twig', [
            'puzzle' => $this->proofOfWork->issue($sourceHash, self::level($source, $now), $now),
            'human_check' => $this->humanCheck->generateChallenge(self::FORM_KEY),
            // The button waits for this too: a proof found in half a second
            // would otherwise be refused by the minimum delay.
            'min_delay_seconds' => $this->minDelaySeconds,
            'return_to' => $returnTo,
            'form_action' => self::PATH,
        ]);
    }

    public function renderSuspended(?\DateTimeImmutable $until): Response
    {
        $response = $this->respond('firewall/suspended.html.twig', ['until' => $until]);
        if ($until !== null) {
            $end = $until->setTimezone(new \DateTimeZone('UTC'));
            $response->setHeader('Retry-After', $end->format('D, d M Y H:i:s') . ' GMT');
        }

        return $response;
    }

    /**
     * The proof first, HumanCheck second: only a source that did the work
     * gets as far as a write and a journal line.
     *
     * Held against the source: a proof that is not one of ours, a filled
     * honeypot, a made-up token. Everything a person can meet — a reload, a
     * second click, a tab left open, another network — shows the page again.
     * So does a form another site made the browser send: it proves nothing
     * about the person whose browser it is.
     */
    public function judge(Request $request, string $sourceHash, \DateTimeImmutable $now): CheckOutcome
    {
        $origin = $request->getServer('HTTP_ORIGIN');
        if (is_string($origin) && $origin !== ''
            && !InsecureBrowserAccess::isSameOrigin($origin, (string) $request->getServer('HTTP_HOST', ''))
        ) {
            return CheckOutcome::TryAgain;
        }

        $proof = $request->getBody(self::PROOF_FIELD);
        $verdict = $this->proofOfWork->verify(is_string($proof) ? $proof : '', $sourceHash, $now);
        if ($verdict !== PuzzleVerdict::Valid) {
            return $verdict === PuzzleVerdict::Invalid ? CheckOutcome::Failed : CheckOutcome::TryAgain;
        }

        $result = $this->humanCheck->verify(
            self::FORM_KEY,
            false,
            $request->getBodyAll(),
            (string) $request->getServer('REMOTE_ADDR', '')
        );
        if ($result->accepted) {
            return CheckOutcome::Passed;
        }

        // Too fast, too late or too many tries is never held against anybody
        // (D5); a honeypot filled in or a token made up is.
        return in_array($result->reason, ['submitted_too_fast', 'form_expired', 'rate_limited'], true)
            ? CheckOutcome::TryAgain
            : CheckOutcome::Failed;
    }

    /** Where the check sends the visitor back: inside this site, whatever the form says. */
    public function returnTarget(Request $request): string
    {
        $target = $request->getBody(self::RETURN_FIELD);
        $target = SafeRedirect::internalPath(is_string($target) ? $target : '');

        return str_starts_with($target, self::PATH) ? '/' : $target;
    }

    /** A source that kept probing while the check waited pays more for it, and so does one with a past. */
    private static function level(?FirewallSource $source, \DateTimeImmutable $now): int
    {
        if ($source === null) {
            return 0;
        }

        return max(0, intdiv($source->score, SourceLedger::OFFENCE_SCORE) - 1)
            + max(0, $source->offencesInMemory($now) - 1);
    }

    /** @param array<string, mixed> $context */
    private function respond(string $template, array $context): Response
    {
        return (new Response(($this->twig)()->render($template, $context), 403))
            ->setHeader('Content-Type', 'text/html; charset=utf-8')
            ->setHeader('Cache-Control', 'no-store')
            // The service worker drops a copy it is not told the scope of.
            ->setHeader('X-Offline-Scope', 'guest');
    }
}

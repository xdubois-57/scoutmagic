<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security\Firewall;

use Core\Http\Request;
use Core\Http\Response;
use Core\Http\SafeRedirect;
use Core\Journal\JournalService;
use Core\Security\EncryptionService;
use Core\Security\RateLimitAddress;

/**
 * The application firewall (#2108, ARCHITECTURE.md § 8.133, SECURITY.md § 42):
 * spots the robots that probe the site and slows them down.
 *
 * **It protects nothing by itself.** Prepared statements, escaping, CSRF
 * tokens and the role guard are the defence. This one lowers the noise.
 *
 * Asked twice per request: intercept() before the session and the router,
 * recordOutcome() once the answer has left. An ordinary request costs ONE
 * read on a primary key, no write, no network. Only a source that already
 * behaved like a robot gets a second opinion (SecondOpinion\SecondOpinion),
 * and only if the superadmin set one up.
 *
 * **It never blocks because something broke**: every failure, wherever it
 * comes from, lets the request through and is said in the journal, once an
 * hour.
 */
class Firewall
{
    private const SOURCE_PURPOSE = 'firewall_source';

    /** What intercept() found out about this request, for recordOutcome(). */
    private ?string $sourceHash = null;
    /** Whether its refusal counts towards a burst: not when its signature already did. */
    private bool $isCounted = false;
    /**
     * Whether another site's page asked for it: then it is only a figure.
     * Null when the request was not looked at.
     */
    private ?bool $isForeign = null;
    private bool $isHoneypotFilled = false;
    /** The visitor's address, for the second opinion only; never stored. */
    private string $address = '';

    /** @param \Closure(): \DateTimeImmutable $clock */
    public function __construct(
        private FirewallSettings $settings,
        private FirewallExemptions $exemptions,
        private FirewallSourceRepository $sources,
        private SourceLedger $ledger,
        private CheckPage $page,
        private EncryptionService $encryption,
        private JournalService $journal,
        private FailureNotice $failures,
        private \Closure $clock
    ) {
    }

    /** The blind index a source is known by: an IPv4 address, or an IPv6 /64. */
    public static function sourceHash(EncryptionService $encryption, string $address): string
    {
        return $encryption->blindIndex(RateLimitAddress::key($address), self::SOURCE_PURPOSE);
    }

    /**
     * The answer to give instead of the page, or null to carry on.
     *
     * @param bool $identified whether somebody is signed in: then nothing is
     *   looked at (D1). NOT « has a session cookie », which any robot can send.
     */
    public function intercept(Request $request, bool $identified): ?Response
    {
        try {
            return $this->decide($request, $identified, ($this->clock)());
        } catch (\Throwable $e) {
            $this->failures->report($this->journal, $e);

            return null;
        }
    }

    /**
     * HumanCheckService found a form's honeypot filled. Only noted: what
     * follows may ask a service, and waits for the answer to have left.
     */
    public function noteFilledHoneypot(): void
    {
        $this->isHoneypotFilled = true;
    }

    /**
     * After the answer: a 404 on an address the site does not have, or a
     * refused form, counts towards a burst; a filled honeypot asks for the
     * second opinion.
     */
    public function recordOutcome(bool $unknownAddress, bool $csrfRefused): void
    {
        $isHoneypot = $this->isHoneypotFilled && $this->isForeign !== null;
        $isRefusal = $this->isCounted && ($unknownAddress || $csrfRefused);
        if ($this->sourceHash === null || (!$isHoneypot && !$isRefusal)) {
            return;
        }
        try {
            $now = ($this->clock)();
            if ($this->isForeign === true) {
                $this->ledger->recordForeign($now);

                return;
            }
            $mode = $this->settings->mode();
            if ($isHoneypot) {
                $this->ledger->recordHoneypot($this->sourceHash, $mode, $now, $this->address);
            }
            if ($isRefusal) {
                $this->ledger->recordRefusal(
                    $this->sourceHash,
                    $csrfRefused ? FirewallRule::CsrfBurst : FirewallRule::NotFoundBurst,
                    $mode,
                    $now,
                    $this->address
                );
            }
        } catch (\Throwable $e) {
            $this->failures->report($this->journal, $e);
        }
    }

    private function decide(Request $request, bool $identified, \DateTimeImmutable $now): ?Response
    {
        $mode = $this->settings->mode();
        $isCheck = $request->getPath() === CheckPage::PATH;
        if ($mode === FirewallMode::Off || $identified || $this->exemptions->covers($request)) {
            return $isCheck ? $this->sendBack($request) : null;
        }

        $this->address = (string) $request->getServer('REMOTE_ADDR', '');
        $sourceHash = self::sourceHash($this->encryption, $this->address);
        $this->sourceHash = $sourceHash;
        $source = $this->sources->find($sourceHash);

        if ($isCheck) {
            return $this->answerCheck($request, $sourceHash, $source, $mode, $now);
        }

        // Asked for by a page of ANOTHER site: whoever sits behind this
        // address did not choose it, and an image tag must not be enough to
        // get a visitor held back. A tier already reached still applies.
        $this->isForeign = self::comesFromAnotherSite($request);
        $this->isCounted = !ProbePaths::isLeftover($request->getPath());

        $probe = ProbePaths::match($request->getPath());
        $rules = [...($probe === null ? [] : [FirewallRule::ProbePath]), ...AttackSignatures::match($request)];
        if ($rules !== []) {
            $this->isCounted = false;
            if ($this->isForeign) {
                $this->ledger->recordForeign($now);
            } else {
                $source = $this->ledger->recordSignatures(
                    $sourceHash,
                    $source,
                    $rules,
                    $probe,
                    $mode,
                    $now,
                    $this->address
                );
            }
        }

        $tier = $source?->activeTier($now) ?? FirewallTier::None;
        if ($mode !== FirewallMode::Active || $tier === FirewallTier::None) {
            return null;
        }

        return $tier->isSuspension()
            ? $this->page->renderSuspended($source?->tierUntil)
            : $this->page->renderCheck($sourceHash, $source, self::pageAskedFor($request, $rules), $now);
    }

    private function answerCheck(
        Request $request,
        string $sourceHash,
        ?FirewallSource $source,
        FirewallMode $mode,
        \DateTimeImmutable $now
    ): Response {
        $tier = $source?->activeTier($now) ?? FirewallTier::None;
        if ($source === null || $tier === FirewallTier::None || $mode !== FirewallMode::Active) {
            return $this->sendBack($request);
        }
        if ($tier->isSuspension()) {
            return $this->page->renderSuspended($source->tierUntil);
        }

        $returnTo = $this->page->returnTarget($request);
        if ($request->getMethod() !== 'POST') {
            return $this->page->renderCheck($sourceHash, $source, $returnTo, $now);
        }

        switch ($this->page->judge($request, $sourceHash, $now)) {
            case CheckOutcome::Passed:
                $this->ledger->checkPassed($sourceHash, $now);

                return $this->sendBack($request);
            case CheckOutcome::TryAgain:
                // The first of two clicks may have lifted it meanwhile.
                $source = $this->sources->find($sourceHash);
                if ($source?->activeTier($now) !== FirewallTier::Check) {
                    return $this->sendBack($request);
                }

                return $this->page->renderCheck($sourceHash, $source, $returnTo, $now);
            default:
                return $this->page->renderSuspended(
                    $this->ledger->checkFailed($source, $mode, $now)?->tierUntil
                );
        }
    }

    /**
     * A browser says it in `Sec-Fetch-Site`, except over the plain `http://`
     * some installations tolerate, and before 2023 on an iPhone: there the
     * page it names in `Origin` or `Referer` is read instead. A page can hide
     * those too; what is left is a limit (SECURITY.md § 42).
     */
    private static function comesFromAnotherSite(Request $request): bool
    {
        $site = (string) $request->getServer('HTTP_SEC_FETCH_SITE', '');
        if ($site !== '') {
            return $site === 'cross-site';
        }
        $host = parse_url('http://' . $request->getServer('HTTP_HOST', ''), PHP_URL_HOST);
        foreach (['HTTP_ORIGIN', 'HTTP_REFERER'] as $header) {
            $from = parse_url((string) $request->getServer($header, ''), PHP_URL_HOST);
            if (is_string($from) && is_string($host) && strcasecmp($from, $host) !== 0) {
                return true;
            }
        }

        return false;
    }

    private function sendBack(Request $request): Response
    {
        return (new Response('', 303))
            ->setHeader('Location', $this->page->returnTarget($request))
            ->setHeader('Cache-Control', 'no-store');
    }

    /**
     * Where a passed check returns to: the page asked for, less whatever set
     * the firewall off — coming back to it would set it off again.
     *
     * @param list<FirewallRule> $rules
     */
    private static function pageAskedFor(Request $request, array $rules): string
    {
        if (in_array(FirewallRule::ProbePath, $rules, true)) {
            return '/';
        }
        if (!in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            // The form itself is lost; its page is the closest there is.
            $referer = SafeRedirect::internalPathFromUrl($request->getReferer() ?? '');

            return $rules === [] ? $referer : (string) strtok($referer, '?');
        }
        if ($rules !== []) {
            $path = SafeRedirect::internalPath($request->getPath());

            return AttackSignatures::match(new Request('GET', $path, [], [], [], [])) === [] ? $path : '/';
        }

        return SafeRedirect::internalPath((string) $request->getServer('REQUEST_URI', '/'));
    }
}

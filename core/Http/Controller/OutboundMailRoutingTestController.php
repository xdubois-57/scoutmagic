<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Http\Controller;

use Core\Http\Request;
use Core\Http\Response;
use Core\Mail\Transport\RoutingDiagnostic;
use Twig\Environment;

/**
 * « Tester une adresse » on Configuration > Courrier sortant > Acheminement
 * (issue #1831, analysis §3.5).
 *
 * A controller of its own rather than one more action on
 * `OutboundMailController`: it needs nothing that controller holds but the
 * diagnostic, and the diagnostic needs nothing the page holds.
 *
 * **The address typed goes no further than this request.** It arrives in a
 * JSON body — never a query string, which every access log on the way would
 * keep — is reduced to its domain at once, and is written nowhere: not in
 * the journal, not in the session, not in a flash message. The answer is
 * marked `no-store` so no cache keeps it either (SECURITY.md §11).
 */
final class OutboundMailRoutingTestController extends AbstractController
{
    public const URL = '/config/courrier-sortant/acheminement/tester';

    public function __construct(Environment $twig, private RoutingDiagnostic $diagnostic)
    {
        parent::__construct($twig);
    }

    /**
     * POST /config/courrier-sortant/acheminement/tester — `{address}` in,
     * the diagnosis of its domain out.
     *
     * The CSRF check comes before the body is judged, so a request with no
     * token is refused the same way whatever it carries (SECURITY.md §36).
     *
     * @param array<string, string> $params
     */
    public function diagnose(Request $request, array $params): Response
    {
        $payload = json_decode($request->getRawBody(), true);
        $payload = is_array($payload) ? $payload : null;
        $token = $payload['_csrf_token'] ?? null;

        if (($guard = $this->guardCsrfJson($request, is_string($token) ? $token : null)) !== null) {
            return $guard;
        }

        if ($payload === null) {
            return $this->answer(['success' => false, 'error' => 'Requête invalide.'], 400);
        }

        $input = $payload['address'] ?? null;
        $domain = is_string($input) ? RoutingDiagnostic::domainOf($input) : null;
        if ($domain === null) {
            return $this->answer(['success' => false, 'error' => RoutingDiagnostic::INVALID_INPUT], 422);
        }

        return $this->answer(['success' => true] + $this->diagnostic->diagnose($domain));
    }

    /** @param array<string, mixed> $data */
    private function answer(array $data, int $status = 200): Response
    {
        return $this->json($data, $status)->setHeader('Cache-Control', 'no-store');
    }
}

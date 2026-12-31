<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Http\Controller;

use Core\Http\Request;
use Core\Http\Response;
use Core\Security\LoginReturn;
use Core\Security\PasskeyOffer;
use Core\Security\PasskeyOfferCookie;

/**
 * « Connectez-vous d'un geste » (issue #2261, decision D15): the page
 * between a sign-in by link or password and the page asked for, that
 * proposes a digital key for this device.
 *
 * - `GET /connexion/cle-numerique` shows it once, when the sign-in armed
 *   it (PasskeyOffer); otherwise it goes straight on. The page asks the
 *   browser whether the device can create a key (passkey-offer.js) and,
 *   when it cannot, goes on by itself. The key is created through the same
 *   endpoints as « Mon compte » (passkey-register.js), with their recent
 *   sign-in, CSRF and security e-mail.
 * - `POST /connexion/cle-numerique` records « Plus tard » or « Ne plus me
 *   demander sur cet appareil » in a strictly necessary cookie
 *   (PasskeyOfferCookie) and goes on.
 *
 * Both are `identified`. Where it goes on to is the sign-in's own target,
 * kept in the session, never a parameter of the request.
 */
class PasskeyOfferController extends AbstractController
{
    /** @param array<string, string> $params */
    public function show(Request $request, array $params): Response
    {
        if (!PasskeyOffer::isArmed()) {
            $asked = LoginReturn::consume();

            return $this->redirect(PasskeyOffer::keptTarget() ?? (PasskeyOffer::isThisPage($asked) ? '/' : $asked));
        }
        PasskeyOffer::take(LoginReturn::consume());

        return $this->render('auth/passkey_offer.html.twig', [
            'continue_to' => PasskeyOffer::continueTo(),
        ])->setHeader('Cache-Control', 'private, no-store');
    }

    /** @param array<string, string> $params */
    public function answer(Request $request, array $params): Response
    {
        $continueTo = PasskeyOffer::continueTo();
        if (($guard = $this->guardCsrf($request, $continueTo)) !== null) {
            return $guard;
        }

        $choice = $request->getBody('choice');
        if ($choice === 'never') {
            PasskeyOfferCookie::decline();
        } elseif ($choice === 'later') {
            PasskeyOfferCookie::postpone(time());
        }
        // The target stays: another tab of the same sign-in still goes on
        // there. The next sign-in forgets it (AuthController::admit()).

        return $this->redirect($continueTo);
    }
}

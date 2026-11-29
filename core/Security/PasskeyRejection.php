<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Security;

/**
 * Why WebAuthnService::verifyAuthentication() turned an assertion down —
 * the closed set of the `reason` context of `passkey_assertion_rejected`
 * (issue #1458). One case per failure branch of that method, so the
 * journal answers « pourquoi X n'arrive pas à se connecter par passkey ? »
 * while the visitor keeps the one answer they always had.
 *
 * Never shown to the visitor: telling an outsider which check failed would
 * help them build the assertion that passes.
 */
enum PasskeyRejection: string
{
    /** The body could not be read at all (WebAuthnMalformedRequest, a 400). */
    case MalformedRequest = 'malformed_request';
    /** No challenge was pending in this session: options never fetched, or already spent. */
    case NoPendingChallenge = 'no_pending_challenge';
    /** The challenge lapsed, or predates the issue time (WebAuthnChallengeExpired). */
    case ChallengeExpired = 'challenge_expired';
    /** No registered passkey has this credential id (deleted, or never registered here). */
    case UnknownCredential = 'unknown_credential';
    /** clientDataJSON.type is not `webauthn.get`. */
    case WrongCeremonyType = 'wrong_ceremony_type';
    /** The signed challenge is not the one this session was given. */
    case ChallengeMismatch = 'challenge_mismatch';
    /** The origin is not the site's own (SECURITY.md §2). */
    case OriginMismatch = 'origin_mismatch';
    /** The authenticator data is for another relying party. */
    case RelyingPartyMismatch = 'relying_party_mismatch';
    /** The authenticator proved presence only, never verification. */
    case UserNotVerified = 'user_not_verified';
    /** The signature does not verify against the stored public key. */
    case BadSignature = 'bad_signature';
    /** The signature counter did not move forward: a possibly cloned key. */
    case CounterRegression = 'counter_regression';
    /** The credential verified but its account no longer exists. */
    case AccountNotFound = 'account_not_found';
}

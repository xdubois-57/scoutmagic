<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Mail\Transport;

/**
 * A manual routing exception the table refused (issue #1831). The message
 * is French because it is what the page shows — hence the
 * {@see \Core\Exception\UserFacingException} marker, without which
 * `UserFacingMessage::from()` would swap it for its generic fallback.
 */
final class MailRoutingRuleException extends \RuntimeException implements \Core\Exception\UserFacingException
{
    public static function limitReached(): self
    {
        return new self(
            'Le nombre maximal d’exceptions (' . MailRoutingRuleRepository::MANUAL_MAXIMUM
            . ') est atteint : supprimez-en une avant d’en ajouter une autre.'
        );
    }

    /**
     * A target or a relay the form should not have sent: the sentence is
     * the caller's, written in French for the page.
     */
    public static function refused(string $sentence): self
    {
        return new self($sentence);
    }

    /** Another exception is being saved at this very moment (#1844). */
    public static function busy(): self
    {
        return new self('Une autre exception est en cours d’enregistrement : réessayez dans un instant.');
    }

    public static function duplicate(): self
    {
        return new self('Une exception existe déjà pour ce destinataire : modifiez-la plutôt.');
    }
}

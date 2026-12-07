<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Request;

/**
 * An erasure asked for a request that was not executed — nothing was
 * erased (chantier RGPD, IT-11): the request is closed or of another type,
 * the confirmation is missing, the preview confirmed is not the data as
 * they are now, another erasure of it is under way, or the engine refused
 * (Core\Privacy\Erasure\ErasureRefusedException::frenchMessage()).
 *
 * Marked user-facing because every message is a French sentence written at
 * its `throw` site or by the engine's own French refusals, and names no
 * person, no count of theirs beyond the preview's, and no value.
 */
class PrivacyRequestErasureException extends \RuntimeException implements \Core\Exception\UserFacingException
{
    /**
     * Whether the page should show the preview again as it is now, rather
     * than the one that was confirmed.
     */
    public function __construct(string $message, public readonly bool $stale = false, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public static function stale(): self
    {
        return new self(
            'La demande ou les données de cette personne ont changé depuis l\'affichage de l\'aperçu : rien n\'a été '
                . 'effacé. Relisez l\'aperçu tel qu\'il est maintenant, puis confirmez à nouveau.',
            true
        );
    }
}

<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Request\Copy;

/**
 * A copy of somebody's data that cannot be prepared, downloaded or kept as
 * asked (chantier RGPD, IT-11): a request of another type or closed, a
 * person whose record is gone, a host whose ZIP library cannot encrypt, an
 * archive already on its way, a review that no longer matches the data.
 *
 * Marked user-facing because every message is a French sentence written at
 * its `throw` site, naming what to do and never a person, a passage or a
 * value: the review it refuses names third parties.
 */
class PrivacyExportException extends \RuntimeException implements \Core\Exception\UserFacingException
{
    /** The data changed since the review was shown: the page shows them as they are now. */
    public static function stale(): PrivacyExportStaleException
    {
        return new PrivacyExportStaleException(
            'Les données de cette personne ont changé depuis l\'affichage de la relecture : rien n\'a été préparé. '
                . 'Relisez-les telles qu\'elles sont maintenant, puis recommencez.'
        );
    }

    /**
     * The review arrived cut short ({@see PrivacyExportReview::COMPLETE_FIELD}):
     * what was discarded or masked past the cut would be in the copy.
     */
    public static function incompleteReview(): self
    {
        return new self(
            'La relecture n\'est pas arrivée entière au serveur (le formulaire est trop long pour sa configuration) : '
                . 'rien n\'a été préparé. Demandez à l\'hébergeur d\'augmenter la limite max_input_vars de PHP, puis '
                . 'recommencez.'
        );
    }

    /**
     * No clear-text fallback, ever (roadmap IT-11, « Pièges »): an archive
     * the host cannot encrypt is not produced.
     */
    public static function encryptionUnavailable(): self
    {
        return new self(
            'Ce serveur ne sait pas chiffrer une archive ZIP (sa bibliothèque libzip n\'a pas le chiffrement AES) : '
                . 'la copie des données ne peut pas être préparée, et elle n\'est jamais produite sans chiffrement. '
                . 'Demandez à l\'hébergeur d\'activer le chiffrement des archives ZIP.'
        );
    }
}

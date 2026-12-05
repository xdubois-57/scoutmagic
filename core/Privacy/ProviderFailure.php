<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy;

/**
 * A module that should have answered and could not.
 *
 * The roadmap's warning for IT-02 is `TaskContext::getOptional()`, which
 * answers null for an unregistered interface **in silence** — how the
 * catch-up tickets lost their `.ics` (#1476). An erasure that skips a
 * module in silence leaves a person in its tables while saying it erased
 * them. So every way a provider can be missing is one of these, carried in
 * the report, and a report holding one is incomplete
 * ({@see ErasurePreviewReport::isComplete()}): the engine of IT-04 refuses
 * to execute it.
 *
 * The message is French and fixed per reason, for the superadmin's screen;
 * the exception class, when there was one, is for the journal. Never the
 * exception's message, which can carry anything.
 */
final class ProviderFailure
{
    public const NO_MODULE_SOURCE = 'no_module_source';
    public const UNREADABLE_MANIFEST = 'unreadable_manifest';
    public const MISSING_CLASS = 'missing_class';
    public const WRONG_INTERFACE = 'wrong_interface';
    public const CONSTRUCTION_FAILED = 'construction_failed';
    public const MODULE_MISMATCH = 'module_mismatch';
    public const PROVIDER_FAILED = 'provider_failed';
    public const REFERENCES_NOT_SETTLED = 'references_not_settled';
    public const SUBJECT_INCOMPLETE = 'subject_incomplete';

    private const MESSAGES = [
        self::NO_MODULE_SOURCE => 'La liste des modules installés n\'a pas pu être lue : '
            . 'seul le cœur du site a répondu.',
        self::UNREADABLE_MANIFEST => 'Le fichier de description de ce module est absent ou illisible : '
            . 'il n\'a pas pu être interrogé.',
        // Raised for either class a module declares (its processing
        // declarations or its data provider): the text names neither.
        self::MISSING_CLASS => 'Ce module déclare, pour le RGPD, une classe qui n\'existe pas.',
        self::WRONG_INTERFACE => 'Ce module déclare, pour le RGPD, une classe qui ne respecte pas le contrat.',
        self::CONSTRUCTION_FAILED => 'La classe RGPD de ce module n\'a pas pu être préparée.',
        self::MODULE_MISMATCH => 'La classe RGPD de ce module se présente sous un autre nom de module.',
        self::PROVIDER_FAILED => 'Ce module a rencontré une erreur en répondant.',
        self::REFERENCES_NOT_SETTLED => 'Les dossiers supprimés d\'un module à l\'autre n\'ont pas pu être établis : '
            . 'l\'aperçu est incomplet.',
        self::SUBJECT_INCOMPLETE => 'Une partie de l\'identité de cette personne n\'a pas pu être déchiffrée '
            . '(une année de membre ou l\'adresse e-mail de son compte) : les données qu\'un module '
            . 'retrouve par le nom, la date de naissance ou l\'adresse peuvent manquer.',
    ];

    public function __construct(
        public readonly string $moduleId,
        public readonly string $moduleName,
        public readonly string $reason,
        public readonly ?string $errorClass = null
    ) {
        if (!isset(self::MESSAGES[$reason])) {
            throw new \InvalidArgumentException('Unknown provider failure reason: ' . $reason);
        }
    }

    /** French, for the superadmin; names nothing internal. */
    public function message(): string
    {
        return self::MESSAGES[$this->reason];
    }
}

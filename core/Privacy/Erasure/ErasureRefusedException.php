<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Privacy\Erasure;

/**
 * An erasure that did not happen, and nothing of it was written: the
 * transaction was rolled back. The message is fixed per reason and names
 * nobody — internal words only, like every exception of an erasure.
 */
final class ErasureRefusedException extends \RuntimeException
{
    /** A module could not answer: the person would stay in its tables. */
    public const INCOMPLETE = 'incomplete';

    /** The rows changed since the preview that was approved. */
    public const PREVIEW_CHANGED = 'preview_changed';

    /** A provider failed while erasing. */
    public const PROVIDER_FAILED = 'provider_failed';

    /** The record to erase no longer exists: nothing tells it from a later one under its id. */
    public const SUBJECT_GONE = 'subject_gone';

    /** The retention rule that selected the subject no longer holds (a sign-in, a new scout year). */
    public const NO_LONGER_ELIGIBLE = 'no_longer_eligible';

    private function __construct(public readonly string $reason, string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public static function incomplete(): self
    {
        return new self(self::INCOMPLETE, 'The erasure preview is incomplete; nothing was erased.');
    }

    public static function previewChanged(): self
    {
        return new self(self::PREVIEW_CHANGED, 'The data changed since the approved preview; nothing was erased.');
    }

    public static function subjectGone(): self
    {
        return new self(self::SUBJECT_GONE, 'The record to erase no longer exists; nothing was erased.');
    }

    public static function noLongerEligible(): self
    {
        return new self(self::NO_LONGER_ELIGIBLE, 'The subject is no longer past its retention; nothing was erased.');
    }

    public static function providerFailed(\Throwable $previous): self
    {
        return new self(self::PROVIDER_FAILED, 'A provider failed while erasing; nothing was erased.', $previous);
    }

    /** French, for the superadmin's screen. */
    public function frenchMessage(): string
    {
        return match ($this->reason) {
            self::INCOMPLETE => 'Un module n\'a pas pu répondre : rien n\'a été effacé.',
            self::PREVIEW_CHANGED => 'Les données ont changé depuis l\'aperçu : rien n\'a été effacé. '
                . 'Affichez l\'aperçu à nouveau.',
            self::SUBJECT_GONE => 'La fiche ou le compte n\'existe plus : rien n\'a été effacé.',
            self::NO_LONGER_ELIGIBLE => 'La personne n\'est plus concernée par l\'effacement : rien n\'a été effacé.',
            default => 'Un module a rencontré une erreur pendant l\'effacement : rien n\'a été effacé.',
        };
    }
}

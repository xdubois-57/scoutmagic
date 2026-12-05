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
            default => 'Un module a rencontré une erreur pendant l\'effacement : rien n\'a été effacé.',
        };
    }
}

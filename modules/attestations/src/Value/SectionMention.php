<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Attestations\Value;

/**
 * What a certificate says about the section it concerns (issue #2156): no
 * section, one Desk code, or several that contradict each other.
 *
 * « Several » keeps no code: none of them can be used, and the cut PDF is one
 * click away for whoever needs to read them.
 */
final class SectionMention
{
    private function __construct(
        public readonly ?string $code,
        public readonly bool $several
    ) {
    }

    public static function none(): self
    {
        return new self(null, false);
    }

    /**
     * @param list<string> $codes every code the certificate's own pages
     *                            print; the same one twice is one mention
     */
    public static function of(array $codes): self
    {
        $codes = array_values(array_unique($codes));

        return count($codes) > 1 ? new self(null, true) : new self($codes[0] ?? null, false);
    }

    public static function fromStorage(?string $code, bool $several): self
    {
        return $several ? new self(null, true) : new self($code === '' ? null : $code, false);
    }
}

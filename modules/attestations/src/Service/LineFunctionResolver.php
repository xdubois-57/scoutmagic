<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Modules\Attestations\Service;

use Modules\Attestations\Repository\MemberFunctionRepository;
use Modules\Attestations\Value\FunctionSource;
use Modules\Attestations\Value\HeldFunction;
use Modules\Attestations\Value\LineFunction;
use Modules\Attestations\Value\SectionMention;

/**
 * Which function a certificate is about (issue #2156) — the one rule behind
 * the filter, its counts, the function on each row and the ticks set in
 * advance.
 *
 * Read in the year of the batch, never in today's: somebody who was a Scout
 * that year and leads since is a Scout here. A section named by the
 * certificate decides, even against the main function; without one, the main
 * function does.
 *
 * **A doubt is said, never settled.** Several functions in the section named
 * resolve only when the main one is among them: the order Desk listed the
 * others in means nothing.
 */
class LineFunctionResolver
{
    public function __construct(private MemberFunctionRepository $functions)
    {
    }

    /**
     * @param array<int, array{memberId: int, section: SectionMention}> $lines
     *
     * @return array<int, LineFunction> under the same keys
     */
    public function resolve(int $scoutYearId, array $lines): array
    {
        $held = $this->functions->findForYear(
            $scoutYearId,
            array_values(array_unique(array_column($lines, 'memberId')))
        );
        $codes = [];
        foreach ($lines as $line) {
            if ($line['section']->code !== null) {
                $codes[] = $line['section']->code;
            }
        }
        $known = $this->functions->knownSectionCodes(array_values(array_unique($codes)));

        return array_map(
            static fn(array $line): LineFunction => self::resolveOne(
                $line['section'],
                $held[$line['memberId']] ?? [],
                $known
            ),
            $lines
        );
    }

    /** The same rule for one certificate. */
    public function resolveLine(int $scoutYearId, int $memberId, SectionMention $section): LineFunction
    {
        return $this->resolve($scoutYearId, [['memberId' => $memberId, 'section' => $section]])[0];
    }

    /**
     * @param list<HeldFunction>  $held  the main one first
     * @param array<string, true> $known
     */
    private static function resolveOne(SectionMention $section, array $held, array $known): LineFunction
    {
        $code = $section->code;
        if ($section->several) {
            return new LineFunction(FunctionSource::SeveralSections, null);
        }
        if ($code !== null && !isset($known[$code])) {
            return new LineFunction(FunctionSource::UnknownSection, null, $code);
        }
        if ($held === []) {
            return new LineFunction(FunctionSource::NoFunction, null, $code);
        }
        if ($code === null) {
            return new LineFunction(FunctionSource::Main, $held[0]);
        }

        $inSection = array_values(array_filter(
            $held,
            static fn(HeldFunction $function): bool => $function->sectionCode === $code
        ));
        if ($inSection === []) {
            return new LineFunction(FunctionSource::NotInSection, null, $code);
        }

        $distinct = array_unique(array_map(
            static fn(HeldFunction $function): int => $function->functionId,
            $inSection
        ));

        return $inSection[0]->isMain || count($distinct) === 1
            ? new LineFunction(FunctionSource::Section, $inSection[0], $code)
            : new LineFunction(FunctionSource::SeveralFunctions, null, $code);
    }
}

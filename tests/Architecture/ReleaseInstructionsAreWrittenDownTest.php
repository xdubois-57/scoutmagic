<?php

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * Two sentences from the maintainer start everything a release needs, and
 * what each one means is written in exactly one place.
 *
 * Decided on 2026-12-07: « Je veux que toute la préparation d'une release
 * soit faite quand je dis "prepare the release" et qu'elle soit lancée
 * quand je dis "release now". » Until then a release was prepared by
 * knowing which sections of AGENTS.md to combine — the gates left green,
 * the cloud procedure, the merge rules — and an agent given three words
 * had to guess where one job ended and the other began.
 *
 * The boundary is the part worth a test, because both ways of getting it
 * wrong are expensive and neither is visible until it has happened:
 *
 *  - « prepare the release » read as permission to ship publishes to
 *    production on a sentence that asked for no such thing;
 *  - « release now » read as permission to repair turns a refused gate
 *    into a bypass flag, or into an hour of unreviewed fixes merged on the
 *    way to a tag.
 *
 * Like Tests\Architecture\ReleaseGatesAreLeftGreenTest, this proves only
 * that the rule is still written where the next agent reads it. No test
 * can check that anybody obeyed it.
 */
final class ReleaseInstructionsAreWrittenDownTest extends TestCase
{
    private static function read(string $relativePath): string
    {
        $contents = file_get_contents(dirname(__DIR__, 2) . '/' . $relativePath);
        self::assertIsString($contents, $relativePath . ' is unreadable');

        return $contents;
    }

    /**
     * One subsection of the section, from its heading to the next heading
     * of the same or a higher level. Guarded: a heading that is gone must
     * fail the test that reads it, not hand it the whole file.
     */
    private static function part(string $heading): string
    {
        $rules = self::read('AGENTS.md');
        $start = strpos($rules, "\n" . $heading . "\n");
        self::assertNotFalse($start, 'AGENTS.md no longer has the heading: ' . $heading);
        $level = strspn($heading, '#');
        $matched = preg_match('/\n#{1,' . $level . '} /', $rules, $next, PREG_OFFSET_CAPTURE, $start + 1);

        return $matched === 1 ? substr($rules, $start, $next[0][1] - $start) : substr($rules, $start);
    }

    private static function flat(string $text): string
    {
        return (string) preg_replace('/\s+/', ' ', $text);
    }

    public function testBothInstructionsAreNamedInTheMaintainersWords(): void
    {
        $section = self::flat(self::part('## The two release instructions: « prepare the release » and « release now »'));

        // Needles the heading does not contain: part() returns the heading
        // with its section, so the two phrases as the heading spells them
        // would be found whatever the body said.
        foreach ([
            'quand je dis "prepare the release"',
            'quand je dis "release now"',
            '« prépare la release »',
            '« release maintenant »',
        ] as $words) {
            $this->assertStringContainsString($words, $section);
        }
        $this->assertStringContainsString('neither implying the other', $section, 'the two instructions are no longer said to be separate');
    }

    public function testPreparingEndsOnAGreenRehearsalAndNeverOnARelease(): void
    {
        $prepare = self::flat(self::part('### « Prepare the release »'));

        // The proof is a run, not a belief.
        $this->assertStringContainsString('`gates_only=true`', $prepare);
        $this->assertStringContainsString('green from the first gate to the last', $prepare);
        // It merges what it produces — the maintainer is not called back
        // for each pull request of a job they asked for whole.
        $this->assertStringContainsString('**is** the maintainer\'s instruction to merge every pull request it produces', $prepare);
        // And it stops.
        $this->assertStringContainsString('**Report, and stop.**', $prepare);
        $this->assertStringContainsString(
            'What it never does: bump `VERSION`, dispatch `release-cut.yml` without `gates_only`, or pass a `skip_*` input',
            $prepare,
            'nothing says any more that a preparation does not ship'
        );
    }

    public function testThePreparationReadsEveryGateAnAgentCanRead(): void
    {
        $prepare = self::flat(self::part('### « Prepare the release »'));

        foreach ([
            'scripts/sonar-evidence.php',
            'composer outdated --direct',
            'composer audit',
            'npm audit',
            'scripts/check-external-sources.php',
            'CodeQL and Dependabot',
        ] as $source) {
            $this->assertStringContainsString($source, $prepare, 'the preparation no longer says where to read ' . $source);
        }
        // The commands it names exist.
        foreach (['scripts/sonar-evidence.php', 'scripts/check-external-sources.php', '.github/workflows/release-cut.yml'] as $file) {
            $this->assertFileExists(dirname(__DIR__, 2) . '/' . $file);
        }
        $this->assertStringContainsString("      gates_only:\n", self::read('.github/workflows/release-cut.yml'));
    }

    public function testReleasingBumpsVersionItselfAndDoesNotRepair(): void
    {
        $release = self::flat(self::part('### « Release now »'));

        $this->assertStringContainsString('The maintainer\'s instruction to release, and the only one.', $release);
        $this->assertStringContainsString('**The bump is `patch`** unless the maintainer names another', $release);
        $this->assertStringContainsString('**`VERSION` is bumped here and not during the preparation**', $release);
        $this->assertStringContainsString('**It does not repair.**', $release);
        $this->assertStringContainsString('reaching for a `skip_*` input is never the answer to a refusal', $release);
    }

    /**
     * CLAUDE.md is what a session reads first; it points here rather than
     * restating the rules, which would drift.
     */
    public function testTheEntryPointNamesBothInstructionsAndPointsAtTheRules(): void
    {
        $entry = self::flat(self::read('CLAUDE.md'));

        $this->assertStringContainsString('« Prepare the release »', $entry);
        $this->assertStringContainsString('« Release now »', $entry);
        $this->assertStringContainsString('`AGENTS.md` § The two release instructions', $entry);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Modules\Attestations\Service;

use Modules\Attestations\Service\LineFunctionResolver;
use Modules\Attestations\Value\FunctionSource;
use Modules\Attestations\Value\LineFunction;
use Modules\Attestations\Value\SectionMention;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Attestations\AttestationsTestHelper;

/**
 * Which function a certificate is about (issue #2156), on the ticket's own
 * example: Scout in section A and Candidat intendant in section B in
 * 2025-2026, Animateur in 2026-2027.
 */
#[Group('database')]
class LineFunctionResolverTest extends TestCase
{
    private \PDO $pdo;
    private LineFunctionResolver $resolver;
    private int $year;
    private int $nextYear;
    private int $member;

    /** @var array<string, int> */
    private array $functions = [];

    /** @var array<string, int> */
    private array $sections = [];

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        AttestationsTestHelper::createTables($this->pdo);
        $this->resolver = AttestationsTestHelper::functionResolver($this->pdo);
        // The later year first, so its id is the smaller one.
        $this->nextYear = AttestationsTestHelper::createScoutYear($this->pdo, '2026-2027');
        $this->year = AttestationsTestHelper::createScoutYear($this->pdo, '2025-2026');

        $this->functions = [
            'scout' => AttestationsTestHelper::createFunction($this->pdo, 'SCOUT', 'Scout'),
            'helper' => AttestationsTestHelper::createFunction($this->pdo, 'CINT', 'Candidat intendant', 'intendant'),
            'leader' => AttestationsTestHelper::createFunction($this->pdo, 'ANIM', 'Animateur', 'chief'),
            'guessed' => AttestationsTestHelper::createFunction($this->pdo, 'NEW', 'Nouveau', 'identified', false),
        ];
        $this->sections = [
            'A' => AttestationsTestHelper::createSection($this->pdo, 'SV025E1', 'Troupe A'),
            'B' => AttestationsTestHelper::createSection($this->pdo, 'SV025L1'),
        ];

        $this->member = AttestationsTestHelper::createMember($this->pdo, $this->year, 'Margaux', 'Vandenbrande');
        AttestationsTestHelper::addMemberYear($this->pdo, $this->member, $this->nextYear, 'Margaux', 'Vandenbrande');
        $this->hold('scout', 'A', main: true);
        $this->hold('helper', 'B');
        AttestationsTestHelper::attachFunction(
            $this->pdo,
            $this->member,
            $this->nextYear,
            $this->functions['leader'],
            $this->sections['A'],
            true
        );
    }

    private function hold(string $function, ?string $section, bool $main = false): void
    {
        AttestationsTestHelper::attachFunction(
            $this->pdo,
            $this->member,
            $this->year,
            $this->functions[$function],
            $section === null ? null : $this->sections[$section],
            $main
        );
    }

    /** @param string ...$codes */
    private function resolve(string ...$codes): LineFunction
    {
        return $this->resolver->resolveLine($this->year, $this->member, SectionMention::of(array_values($codes)));
    }

    public function testTheSectionNamedDecidesEvenAgainstTheMainFunction(): void
    {
        $inA = $this->resolve('SV025E1');
        $inB = $this->resolve('SV025L1');

        $this->assertSame(['Scout', 'Troupe A', true], [$inA->function?->label, $inA->sectionLabel(), $inA->isAnime()]);
        $this->assertSame(
            ['Candidat intendant', 'SV025L1', false],
            [$inB->function?->label, $inB->sectionLabel(), $inB->isAnime()]
        );
        $this->assertNull($inB->doubt('2025-2026'));
    }

    public function testWithoutASectionTheMainFunctionOfThatYearDecides(): void
    {
        $found = $this->resolve();

        $this->assertSame(FunctionSource::Main, $found->source);
        $this->assertSame('Scout', $found->function?->label);
        $this->assertNull($found->sectionLabel());

        $later = $this->resolver->resolveLine($this->nextYear, $this->member, SectionMention::none());
        $this->assertSame('Animateur', $later->function?->label);
        $this->assertFalse($later->isAnime());
    }

    public function testSeveralFunctionsInTheSectionResolveOnlyOntoTheMainOne(): void
    {
        $this->hold('helper', 'A');
        $this->assertSame('Scout', $this->resolve('SV025E1')->function?->label);

        $this->hold('helper', 'B');
        $this->assertSame('Candidat intendant', $this->resolve('SV025L1')->function?->label, 'twice the same is one');

        $this->hold('scout', 'B');
        $doubt = $this->resolve('SV025L1');
        $this->assertSame(FunctionSource::SeveralFunctions, $doubt->source);
        $this->assertNull($doubt->function);
        $this->assertFalse($doubt->isAnime());
        $this->assertSame(
            'Ce membre a plusieurs fonctions dans la section SV025L1 en 2025-2026.',
            $doubt->doubt('2025-2026')
        );
    }

    public function testEveryOtherDoubtNamesItsReasonAndNoFunction(): void
    {
        AttestationsTestHelper::createSection($this->pdo, 'SV025P1');
        $stranger = AttestationsTestHelper::createMember($this->pdo, $this->nextYear, 'Zoé', 'Herremans');

        $doubts = [
            'several_sections' => $this->resolve('SV025E1', 'SV025L1'),
            'unknown_section' => $this->resolve('SV025B9'),
            'not_in_section' => $this->resolve('SV025P1'),
            'no_function' => $this->resolver->resolveLine($this->year, $stranger, SectionMention::none()),
        ];

        foreach ($doubts as $source => $found) {
            $this->assertSame($source, $found->source->value);
            $this->assertNull($found->function);
            $this->assertFalse($found->isAnime());
            $this->assertNotNull($found->doubt('2025-2026'));
        }
    }

    public function testAnUnconfirmedRoleIsNotAnAnimes(): void
    {
        $member = AttestationsTestHelper::createMemberWithFunction(
            $this->pdo,
            $this->year,
            'Sacha',
            'Meunier',
            $this->functions['guessed']
        );

        $found = $this->resolver->resolveLine($this->year, $member, SectionMention::none());

        $this->assertSame('Nouveau', $found->function?->label);
        $this->assertTrue($found->awaitsRoleConfirmation());
        $this->assertFalse($found->isAnime());
    }

    /** The whole batch in one go, each line under its own key. */
    public function testABatchIsResolvedLineByLine(): void
    {
        $found = $this->resolver->resolve($this->year, [
            40 => ['memberId' => $this->member, 'section' => SectionMention::of(['SV025L1'])],
            7 => ['memberId' => $this->member, 'section' => SectionMention::none()],
        ]);

        $this->assertSame([40, 7], array_keys($found));
        $this->assertSame('Candidat intendant', $found[40]->function?->label);
        $this->assertSame('Scout', $found[7]->function?->label);
        $this->assertSame([], $this->resolver->resolve($this->year, []));
    }
}

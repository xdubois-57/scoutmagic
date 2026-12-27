<?php

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * The browser suite runs in parts, one CI job each (issue #2096), and the
 * list of parts is written by hand in checks.yml. Drop one line of it, or
 * change « 1/3 » to « 1/4 » on some of them only, and every remaining job is
 * green while part of the suite never ran: nothing turns red on its own.
 */
final class E2ePartsAreCompleteTest extends TestCase
{
    private const WORKFLOW = '.github/workflows/checks.yml';

    /**
     * @return array{evidence: list<string>, push: list<string>}
     */
    private function parts(): array
    {
        $workflow = (string) file_get_contents(dirname(__DIR__, 2) . '/' . self::WORKFLOW);
        $matched = preg_match(
            "/part: >-\n\s+\\$\{\{ fromJSON\(inputs\.evidence\n\s+&& '(\[[^']+\])'\n\s+\|\| '(\[[^']+\])'\) \}\}/",
            $workflow,
            $lists
        );
        $this->assertSame(1, $matched, self::WORKFLOW . ' no longer lists the parts of the browser suite as this test reads them.');

        $decoded = [];
        foreach ([$lists[1], $lists[2]] as $list) {
            $parts = json_decode($list, true, flags: JSON_THROW_ON_ERROR);
            $this->assertIsArray($parts);
            $names = [];
            foreach ($parts as $part) {
                $this->assertIsString($part);
                $names[] = $part;
            }
            $decoded[] = $names;
        }

        return ['evidence' => $decoded[0], 'push' => $decoded[1]];
    }

    /**
     * @param list<string> $parts
     * @return array<string, list<string>> tier => its shards
     */
    private function byTier(array $parts): array
    {
        $tiers = [];
        foreach ($parts as $part) {
            [$tier, $shard] = explode(' ', $part, 2) + [1 => ''];
            $tiers[$tier][] = $shard;
        }

        return $tiers;
    }

    public function testEveryTierRunsAllItsShardsOnce(): void
    {
        foreach ($this->parts() as $run => $parts) {
            foreach ($this->byTier($parts) as $tier => $shards) {
                $total = count($shards);
                $expected = array_map(static fn (int $index): string => $index . '/' . $total, range(1, $total));

                $this->assertSame($expected, $shards, "The {$run} run does not run the whole « {$tier} » tier.");
            }
        }
    }

    public function testAReleaseRunsWhatAPushRunsAndTheRestOfTheFullTier(): void
    {
        ['evidence' => $evidence, 'push' => $push] = $this->parts();

        $this->assertSame(['confidence'], array_keys($this->byTier($push)));
        $this->assertSame(['confidence', 'full'], array_keys($this->byTier($evidence)));

        $scripts = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2) . '/package.json'),
            true,
            flags: JSON_THROW_ON_ERROR
        );
        $this->assertIsArray($scripts);
        $this->assertIsArray($scripts['scripts']);
        // One tag, excluded by the first tier and selected by the second:
        // together they are every test.
        $this->assertSame('./scripts/e2e.sh --grep-invert @full', $scripts['scripts']['e2e']);
        $this->assertSame('./scripts/e2e.sh', $scripts['scripts']['e2e:full']);
        $this->assertStringContainsString(
            'npm run e2e:full -- --grep @full --shard=',
            (string) file_get_contents(dirname(__DIR__, 2) . '/' . self::WORKFLOW)
        );
    }
}

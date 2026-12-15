<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Help;

use Core\Help\HelpFrontMatterParser;
use Core\Help\HelpRegistry;
use Core\Help\HelpTopic;
use Core\Page\TextPage;
use PHPUnit\Framework\TestCase;

/**
 * Mechanical guards over the SHIPPED help corpus — docs/help/ plus every
 * module's help directory, enabled or not (same scan-the-real-sources
 * philosophy as tests/Core/View/UxConventionsTest.php).
 *
 * The two structural invariants come straight from the feature's design
 * (ARCHITECTURE.md §8.64):
 *
 * - Every declared `paths` entry corresponds to a route actually
 *   registered in the Router (core + all modules). Without this, one typo
 *   makes a topic silently invisible on the page it documents — the
 *   close-to-undebuggable failure mode this whole test file exists for.
 * - Every topic id is unique across core + modules (loading via
 *   HelpRegistry also re-validates every file through the real parser).
 *
 * The rest pins the editorial charter (design.md §7.11) where a rule is
 * mechanically checkable: topic length, at most one warning callout, no
 * external link except the federation's site, and — since the corpus was
 * enriched — two to four `question:` lines per topic, each unique across
 * the whole corpus.
 *
 * The other half of "the corpus still describes the real screens" is
 * Tests\Core\Help\HelpLabelDriftTest, which checks the labels the bodies
 * quote against the interface itself.
 */
final class HelpInvariantsTest extends TestCase
{
    private const FEDERATION_HOST_SUFFIX = 'lesscouts.be';
    private const MAX_BODY_WORDS = 500; // charter says ~400 — hard stop with headroom

    /**
     * A `question:` line is what someone would type into the search box,
     * not a section heading: it ends with a question mark and stays short
     * enough to read in a result list.
     */
    private const MAX_QUESTION_LENGTH = 80;
    private const MIN_QUESTIONS_PER_TOPIC = 2;
    private const MAX_QUESTIONS_PER_TOPIC = 4;

    /** @return string repo root */
    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /**
     * The whole shipped corpus through the real registry/parser.
     */
    private static function shippedRegistry(): HelpRegistry
    {
        $registry = new HelpRegistry(self::root() . '/docs/help');

        foreach (glob(self::root() . '/modules/*/module.json') ?: [] as $manifestPath) {
            $moduleDir = dirname($manifestPath);
            $moduleId = basename($moduleDir);
            $data = json_decode((string) file_get_contents($manifestPath), true);
            $helpDirName = is_array($data) && isset($data['help']['dir']) && is_string($data['help']['dir'])
                ? $data['help']['dir']
                : 'help';
            $helpDir = $moduleDir . '/' . $helpDirName;
            if (is_dir($helpDir)) {
                $registry->registerModuleTopics($moduleId, $helpDir);
            }
            // The tip audiences the module answers for (#1813), as
            // ModuleManager registers them — without them every topic that
            // names one would read as a load error.
            $audiences = is_array($data) ? ($data['help']['audiences'] ?? []) : [];
            if (is_array($audiences) && $audiences !== []) {
                $names = array_values(array_filter($audiences, 'is_string'));
                $registry->registerModuleAudiences($moduleId, $names);
            }
        }

        return $registry;
    }

    /**
     * @return array<string, HelpTopic>
     */
    private static function shippedTopics(): array
    {
        return self::shippedRegistry()->all();
    }

    /**
     * Every GET route pattern the application registers: core ones read
     * from public/index.php (the Router keeps its table private, so this
     * reads the source the way tests/Security/FileAccessAuditTest.php
     * already does), module ones from every module.json.
     *
     * @return string[]
     */
    private static function registeredGetRoutePatterns(): array
    {
        $patterns = [];

        $indexSource = (string) file_get_contents(self::root() . '/public/index.php');
        if (preg_match_all("/->addRoute\\(\\s*'GET'\\s*,\\s*'([^']+)'/", $indexSource, $m) > 0) {
            $patterns = $m[1];
        }
        self::assertNotEmpty($patterns, 'No core GET route found in public/index.php — the extraction regex broke.');

        foreach (glob(self::root() . '/modules/*/module.json') ?: [] as $manifestPath) {
            $data = json_decode((string) file_get_contents($manifestPath), true);
            if (!is_array($data) || !isset($data['routes']) || !is_array($data['routes'])) {
                continue;
            }
            foreach ($data['routes'] as $route) {
                if (!is_array($route) || !isset($route['path']) || !is_string($route['path'])) {
                    continue;
                }
                $method = strtoupper((string) ($route['method'] ?? 'GET'));
                if ($method === 'GET') {
                    $patterns[] = $route['path'];
                }
            }
        }

        // The one family of GET routes that is not written anywhere to be
        // read: a free-text page's route is built from a database row at
        // boot (ARCHITECTURE.md §8.116), so it appears in neither
        // public/index.php nor a module manifest, and a topic covering
        // those pages would look like a typo to the check above.
        //
        // Taken from the value object that builds those paths rather than
        // written out here, so this cannot go on asserting a shape the
        // application stopped serving.
        $patterns[] = TextPage::PATH_PREFIX . '{slug}';

        return $patterns;
    }

    /**
     * Core\Http\Router::matchPath()'s semantics, re-stated: a {param}
     * segment matches any one concrete segment.
     */
    private static function patternMatches(string $pattern, string $path): bool
    {
        $regex = preg_replace('/\{[a-zA-Z_]+\}/', '[^/]+', $pattern);

        return preg_match('#^' . $regex . '$#', $path) === 1;
    }

    public function testTheShippedCorpusLoadsAndEveryIdIsUnique(): void
    {
        // The registry no longer throws on a bad topic — it drops that one
        // and keeps the site up (HelpRegistry::load()). So the invariant is
        // now stated directly, and says which file broke rather than
        // failing on the first one: every shipped topic must load, and no
        // two may claim the same id.
        $registry = self::shippedRegistry();

        $this->assertSame(
            [],
            $registry->loadErrors(),
            'Every shipped help topic must parse and carry a unique id.'
        );
        $this->assertNotEmpty($registry->all(), 'docs/help/ must ship at least the /aide topic.');
    }

    public function testEveryDeclaredPathCorrespondsToARegisteredGetRoute(): void
    {
        $patterns = self::registeredGetRoutePatterns();

        foreach (self::shippedTopics() as $topic) {
            foreach ($topic->paths as $rule) {
                // An exact rule must match a registered pattern as a real
                // request path would; a child rule ('/x/*', stored as
                // '/x/') must have a route serving its parent plus exactly
                // one segment — probe with a synthetic child.
                $candidate = match ($rule['match']) {
                    'child' => $rule['path'] . 'x-probe',
                    // Each `*` stands for one segment; a probe value in
                    // each is what a real request path looks like.
                    'pattern' => str_replace('/*', '/x-probe', $rule['path']),
                    default => $rule['path'],
                };

                $matched = false;
                foreach ($patterns as $pattern) {
                    if (self::patternMatches($pattern, $candidate)) {
                        $matched = true;
                        break;
                    }
                }

                $declared = $rule['match'] === 'child' ? $rule['path'] . '*' : $rule['path'];
                $this->assertTrue(
                    $matched,
                    "Help topic '{$topic->id}' ({$topic->filePath}) declares path '{$declared}', which no registered GET route serves — a typo here makes the topic silently invisible."
                );
            }
        }
    }

    /**
     * Every topic carries 2 to 4 `question:` lines, and each one has the
     * shape of a question.
     *
     * This was deliberately not mandatory while the corpus was being
     * enriched category by category — a rule that fails on 120 files the
     * day it lands teaches nobody anything. All four passes are done
     * (docs/chantiers/aide-recherche-assistant.md, IT-03 to IT-06), so it
     * is mandatory now: a topic arriving without questions is invisible
     * to the instant search for every word its title does not happen to
     * use, which is the failure this whole field exists to prevent.
     *
     * The floor of two is the real rule, not a formality. If a second
     * genuine question cannot be written for a topic, the topic is
     * describing a screen instead of documenting a task, and it wants
     * rewriting rather than enriching (design.md §7.11).
     */
    public function testEveryTopicCarriesTwoToFourQuestions(): void
    {
        $topics = self::shippedTopics();
        $this->assertNotEmpty($topics, 'The shipped corpus must not be empty.');

        foreach ($topics as $topic) {
            $count = count($topic->questions);
            $this->assertNotSame(
                0,
                $count,
                "Help topic '{$topic->id}' ({$topic->filePath}) declares no `question:` line. Write two to four, in the words somebody searching would type — and if a second real one cannot be written, the topic describes a screen instead of documenting a task."
            );
            $this->assertGreaterThanOrEqual(
                self::MIN_QUESTIONS_PER_TOPIC,
                $count,
                "Help topic '{$topic->id}' declares {$count} question(s) — a topic worth enriching carries at least " . self::MIN_QUESTIONS_PER_TOPIC . ". One real question means the topic answers one thing; if a second cannot be written, the topic describes a screen instead of documenting a task."
            );
            $this->assertLessThanOrEqual(
                self::MAX_QUESTIONS_PER_TOPIC,
                $count,
                "Help topic '{$topic->id}' declares {$count} questions — the charter allows at most " . self::MAX_QUESTIONS_PER_TOPIC . ". Past that the topic is covering several tasks and should be split."
            );

            foreach ($topic->questions as $question) {
                $this->assertStringEndsWith(
                    '?',
                    $question,
                    "Help topic '{$topic->id}' declares a `question` that is not one: \"{$question}\". Write it as the person searching would type it, question mark included."
                );
                $length = mb_strlen($question);
                $this->assertLessThanOrEqual(
                    self::MAX_QUESTION_LENGTH,
                    $length,
                    "Help topic '{$topic->id}' declares a {$length}-character question — the limit is " . self::MAX_QUESTION_LENGTH . ", so it stays readable in a result list: \"{$question}\"."
                );
            }
        }
    }

    /**
     * Two topics claiming the same question is a real ambiguity, not a
     * duplication to tolerate: the local search would have to rank them
     * arbitrarily, and so would the assistant's selection step. Compared
     * on the same folded form the search uses, so « Comment inviter un
     * animateur ? » and « Comment inviter un animateur? » collide.
     */
    public function testNoQuestionIsClaimedByTwoTopics(): void
    {
        $seen = [];
        $declared = 0;
        foreach (self::shippedTopics() as $topic) {
            foreach ($topic->questions as $question) {
                $declared++;
                $key = self::foldQuestion($question);
                $this->assertArrayNotHasKey(
                    $key,
                    $seen,
                    "Help topics '" . ($seen[$key] ?? '') . "' and '{$topic->id}' both claim the question \"{$question}\" — two topics answering the same question is an ambiguity to resolve in the corpus, not a tie for the search to break."
                );
                $seen[$key] = $topic->id;
            }
        }

        // Stated as a total as well, so the invariant is asserted even
        // while the corpus is still being enriched and the loop above has
        // nothing to compare.
        $this->assertCount($declared, $seen, 'Every declared question must be unique across the whole corpus.');
    }

    /**
     * Lowercased, accents folded, punctuation and runs of whitespace
     * collapsed — enough that two spellings of one question compare
     * equal without pulling in a normalizer this test does not own.
     */
    private static function foldQuestion(string $question): string
    {
        $folded = strtr(mb_strtolower($question, 'UTF-8'), [
            'à' => 'a', 'â' => 'a', 'ä' => 'a',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'î' => 'i', 'ï' => 'i',
            'ô' => 'o', 'ö' => 'o',
            'ù' => 'u', 'û' => 'u', 'ü' => 'u',
            'ç' => 'c', 'œ' => 'oe', 'æ' => 'ae',
            '’' => "'",
        ]);

        return trim((string) preg_replace('/[^a-z0-9]+/u', ' ', $folded));
    }

    public function testEveryTopicRespectsTheMechanicallyCheckableCharterRules(): void
    {
        foreach (self::shippedTopics() as $topic) {
            $body = HelpFrontMatterParser::extractBody($topic->filePath);

            // ~400 words per topic, two topics beyond that (design.md
            // §7.11) — hard stop with headroom so a normal edit never
            // trips it but a runaway topic does.
            $wordCount = str_word_count(strip_tags($body), 0, 'àâäéèêëîïôöùûüçœæÀÂÄÉÈÊËÎÏÔÖÙÛÜÇŒÆ-\'’');
            $this->assertLessThanOrEqual(
                self::MAX_BODY_WORDS,
                $wordCount,
                "Help topic '{$topic->id}' is {$wordCount} words long — past ~400 words it should be two topics (design.md §7.11)."
            );

            // At most one warning callout per topic — counted as blocks
            // of consecutive '>' lines.
            $lines = preg_split('/\R/', $body) ?: [];
            $blocks = 0;
            $inQuote = false;
            foreach ($lines as $line) {
                $isQuote = str_starts_with(ltrim($line), '>');
                if ($isQuote && !$inQuote) {
                    $blocks++;
                }
                $inQuote = $isQuote;
            }
            $this->assertLessThanOrEqual(
                1,
                $blocks,
                "Help topic '{$topic->id}' has {$blocks} warning callouts — the charter allows at most one (design.md §7.11)."
            );

            // Never a level-1 heading: the topic's <h1> is its title
            // (page_header / the panel header), and the body renders with
            // heading_base_level 1 (HelpController::RENDER_OPTIONS), so a
            // lone '#' would put a second <h1> on the page — design.md
            // §7.6's one-<h1> rule. Sections start at '##'.
            $this->assertDoesNotMatchRegularExpression(
                '/^#\s/m',
                $body,
                "Help topic '{$topic->id}' uses a level-1 '#' heading — start sections at '##' (the title already is the <h1>)."
            );

            // No external link except the federation's own site.
            if (preg_match_all('#https?://([^/\s)\]]+)#i', $body, $m) > 0) {
                foreach ($m[1] as $host) {
                    $this->assertTrue(
                        $host === self::FEDERATION_HOST_SUFFIX || str_ends_with($host, '.' . self::FEDERATION_HOST_SUFFIX),
                        "Help topic '{$topic->id}' links to external host '{$host}' — only the federation's site is allowed (design.md §7.11)."
                    );
                }
            }
        }
    }
}

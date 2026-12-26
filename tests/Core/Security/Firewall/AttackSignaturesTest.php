<?php

declare(strict_types=1);

namespace Tests\Core\Security\Firewall;

use Core\Http\Request;
use Core\Security\Firewall\AttackSignatures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class AttackSignaturesTest extends TestCase
{
    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $body
     * @return list<string>
     */
    private static function match(array $query = [], array $body = [], string $path = '/news'): array
    {
        return array_map(
            static fn($rule): string => $rule->value,
            AttackSignatures::match(new Request($body === [] ? 'GET' : 'POST', $path, $query, $body, [], []))
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function attacks(): iterable
    {
        yield 'climbing' => ['path_traversal', '../../../etc/passwd'];
        yield 'climbing, Windows' => ['path_traversal', '..\\..\\windows\\win.ini'];
        yield 'climbing, encoded twice' => ['path_traversal', '%2e%2e%2f%2e%2e%2fconfig'];
        yield 'system file' => ['path_traversal', '/etc/passwd'];
        yield 'PHP filter' => ['stream_wrapper', 'php://filter/convert.base64-encode/resource=index'];
        yield 'data wrapper' => ['stream_wrapper', 'data:text/plain;base64,PD9waHA='];
        yield 'Log4Shell' => ['jndi_lookup', '${jndi:ldap://example.org/a}'];
        yield 'Log4Shell, disguised' => ['jndi_lookup', '${${lower:j}ndi:ldap://example.org}'];
        yield 'null byte' => ['null_byte', "image.php\0.jpg"];
        yield 'SQL' => ['sql_union', '1 UNION ALL SELECT NULL,NULL'];
        // The shape of what scanners really send.
        yield 'SQL, by error' => [
            'sql_function',
            'a1b2" and extractvalue(1,concat(1,(select concat(0x7e,exp(1)))))-- -',
        ];
        yield 'SQL, by time' => ['sql_function', "1' AND SLEEP(5)-- -"];
        yield 'SQL, by error, otherwise' => ['sql_function', "1 and updatexml(1,concat(0x7e,version()),1)"];
        yield 'template arithmetic' => ['template_expression', 'a1b2{{1.3591409142295225*2.0}}'];
        yield 'SQL, commented' => ['sql_union', "1/**/uNiOn/**/SeLeCt/**/1"];
    }

    #[DataProvider('attacks')]
    public function testAnAttackIsRecognisedInAnAddressAndInAForm(string $rule, string $value): void
    {
        $this->assertContains($rule, self::match(['id' => $value]));
        $this->assertContains($rule, self::match(['a' => ['b' => $value]]));
        $this->assertContains($rule, self::match([], ['section_id' => $value]));
    }

    public function testAScriptTagCountsInAnAddressOnly(): void
    {
        $this->assertSame(['script_tag'], self::match(['q' => '<script>alert(1)</script>']));
        $this->assertSame([], self::match([], ['label' => '<script>']));
    }

    public function testWhatPeopleTypeIsLeftAlone(): void
    {
        $this->assertSame([], self::match([], ['password' => "' OR 1=1 UNION SELECT ../../etc/passwd"]));
        $this->assertSame([], self::match([], ['email' => "o'brien+select@example.org"]));
        $this->assertSame([], self::match([], [
            'body_html' => '<p>Un <script> et php://input, « ../../etc/passwd »</p>',
        ]));
        // A renter, in a field that is read.
        $this->assertSame([], self::match([], [
            'purpose' => 'La Western Union, pour un camp select : union des sections, selection des lits.',
        ]));

        $this->assertSame([], self::match([], [
            'purpose' => 'Bonjour {{ prenom }}, benchmark (3 devis) ; sleep-over du 12/07, extractvalue. 2*3 tentes',
        ]));
        $this->assertSame([], self::match(['return' => '/locations/chalet?mois=2027-01', 'q' => "l'été & l'hiver"]));
    }

    /** What is excluded is a field of a form: a scanner does not get to name its parameter `message`. */
    public function testNoFieldIsExcludedInAnAddress(): void
    {
        $this->assertSame(['path_traversal'], self::match(['message' => '../../etc/passwd']));
    }

    /**
     * A field added tomorrow for people to write in must be covered too, or
     * the check would one day greet somebody for what they wrote.
     */
    public function testEveryFieldAPersonWritesInIsExcluded(): void
    {
        $root = dirname(__DIR__, 4);
        $files = [
            ...(glob($root . '/core/View/templates/*.twig') ?: []),
            ...(glob($root . '/core/View/templates/**/*.twig') ?: []),
            ...(glob($root . '/modules/*/views/*.twig') ?: []),
            ...(glob($root . '/modules/*/views/**/*.twig') ?: []),
        ];
        $read = 0;
        $missing = [];
        foreach ($files as $file) {
            $source = (string) file_get_contents($file);
            preg_match_all('/<textarea\b[^>]*>|<input\b[^>]*type="(?:password|email)"[^>]*>/s', $source, $tags);
            foreach ($tags[0] as $tag) {
                // A name the template receives whole is checked below.
                if (preg_match('/\sname="([^"]+)"/', $tag, $name) !== 1 || str_starts_with($name[1], '{{')) {
                    continue;
                }
                $read++;
                // The parts of a[b][c], as the walk sees them.
                $parts = preg_split('/[\[\]]+/', $name[1], -1, PREG_SPLIT_NO_EMPTY) ?: [];
                if (array_filter($parts, AttackSignatures::isExcluded(...)) === []) {
                    $missing[$name[1]] = basename($file);
                }
            }
        }
        $this->assertGreaterThan(30, $read);
        $this->assertSame([], $missing);

        // partials/password_field.html.twig, and the answers of a news form.
        foreach (['password_confirm', 'new_password', 'field_12'] as $name) {
            $this->assertTrue(AttackSignatures::isExcluded($name), $name);
        }
    }

    /**
     * Without the JIT, which some hosts switch off. The engine's own limit
     * starts again at each position, so it is the time that tells: the
     * quickest of three, against a bound several times what is needed.
     */
    #[RunInSeparateProcess]
    public function testNoValueMakesAnExpressionSlow(): void
    {
        ini_set('pcre.jit', '0');
        $patterns = array_merge(...array_values(array_filter(
            (new \ReflectionClass(AttackSignatures::class))->getConstants(),
            static fn(mixed $value, string $name): bool => in_array($name, ['COMMON', 'QUERY_ONLY'], true),
            ARRAY_FILTER_USE_BOTH
        )));
        $this->assertArrayHasKey('sql_union', $patterns);
        foreach ([
            '../a', '../', '..\\', 'union/**/', 'union/*', '/**/', 'union ', 'union all ', 'union+', '${', '${${', '${ ',
            'sleep(', 'sleep( ', 'extractvalue(', 'extractvalue(a', 'benchmark(1', '{{', '{{1', '{{1 ', '<', '< ',
            'data:text/', 'data:text/a', 'waitfor ', ' ', '1', 'a', '=/', '/etc/',
        ] as $piece) {
            foreach (['', 'union', '{{', 'sleep(', 'extractvalue(', '${', '../', '<'] as $start) {
                $value = substr($start . str_repeat($piece, 8192), 0, 8192);
                foreach ($patterns as $rule => $pattern) {
                    $quickest = INF;
                    for ($try = 0; $try < 3 && $quickest > 0.08; $try++) {
                        $began = hrtime(true);
                        $this->assertNotFalse(preg_match($pattern, $value), $rule . ' on ' . $start . $piece);
                        $quickest = min($quickest, (hrtime(true) - $began) / 1e9);
                    }
                    $this->assertLessThan(0.08, $quickest, $rule . ' on ' . $start . $piece);
                }
            }
        }
    }

    public function testAHugeFormStaysCheap(): void
    {
        $body = ['last' => '../../etc/passwd'];
        for ($i = 0; $i < 400; $i++) {
            $body = ['f' . $i => str_repeat('a', 100)] + $body;
        }
        $this->assertSame([], self::match([], $body), 'the values past the budget are not read');
        $this->assertSame([], self::match(['q' => str_repeat('../a', 100000)]));

        $long = array_fill(0, 40, str_repeat('a', 9000)) + ['last' => '../../etc/passwd'];
        $this->assertSame([], self::match([], $long), 'forty long values use the budget up');
    }
}

<?php

/*
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Url\Redirect;

use Core\Config\AppConfig;
use Core\Http\Controller\AbstractController;
use Core\Http\FrontController;
use Core\Http\Request;
use Core\Http\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\TestTwig;

/**
 * A visitor's request through the real front controller: an old link leads
 * to its page, and a page of the site is never hidden by a rule — even one
 * written straight into the table.
 *
 * @group database
 */
#[Group('database')]
final class LastResortTest extends TestCase
{
    private RedirectSite $site;
    private FrontController $frontController;

    protected function setUp(): void
    {
        $_SESSION = [];
        $this->site = new RedirectSite(DatabaseTestHelper::createTestDatabase());

        $twig = TestTwig::create();
        foreach (['site_name' => 'Test', 'is_authenticated' => false, 'current_user_role' => 'public'] as $k => $v) {
            $twig->addGlobal($k, $v);
        }
        foreach (['current_user_email' => null, 'menus' => null, 'cookie_consent_given' => true] as $k => $v) {
            $twig->addGlobal($k, $v);
        }
        $config = sys_get_temp_dir() . '/redirect_app_config_' . uniqid() . '.php';
        file_put_contents($config, "<?php\nreturn ['site_name' => 'Test', 'debug' => false];");

        $this->frontController = new FrontController(
            $this->site->router,
            $twig,
            new AppConfig($config),
            redirectResolver: $this->site->resolver
        );
        unlink($config);
        $this->frontController->registerController('Stub', new class ($twig) extends AbstractController {
            /** @param array<string, string> $params */
            public function index(Request $request, array $params): Response
            {
                return new Response('la liste');
            }

            /** @param array<string, string> $params */
            public function show(Request $request, array $params): Response
            {
                return $this->notFound();
            }

            /** @param array<string, string> $params */
            public function send(Request $request, array $params): Response
            {
                return new Response('envoyé');
            }
        });
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    public function testAnOldLinkLeadsToItsPageAndPassesNothingOn(): void
    {
        $id = $this->site->insert('/v4/nouvelles.php', ['uuid' => 'A']);

        foreach (['GET', 'HEAD'] as $method) {
            $response = $this->ask($method, '/v4/nouvelles.php', 'xsrf_token=secret&uuid=A');

            $this->assertSame(302, $response->getStatusCode());
            $this->assertSame(RedirectSite::ORIGIN . '/articles/12', $response->getHeaders()['Location']);
            $this->assertSame('no-store', $response->getHeaders()['Cache-Control']);
            $this->assertSame('', $response->getBody());
            $this->site->resolver->recordUse(new \DateTimeImmutable('2026-12-28 21:10'));
        }

        $rule = $this->site->service->find($id);
        $this->assertSame(2, $rule->useCount);
        $this->assertSame('2026-12-28', $rule->lastUsedOn);
    }

    public function testARuleWithoutParametersIgnoresThemAll(): void
    {
        $this->site->insert('/v4/');

        $this->assertSame(302, $this->ask('GET', '/v4/')->getStatusCode());
        $this->assertSame(302, $this->ask('GET', '/v4/', 'a=1&a=2')->getStatusCode());
        $this->assertSame(404, $this->ask('GET', '/v4')->getStatusCode());
    }

    #[DataProvider('otherLinks')]
    public function testAnythingElseAnswersNotFound(string $method, string $path, string $query): void
    {
        $id = $this->site->insert('/v4/nouvelles.php', ['uuid' => 'A']);

        $this->assertSame(404, $this->ask($method, $path, $query)->getStatusCode());
        $this->site->resolver->recordUse(new \DateTimeImmutable());
        $this->assertSame(0, $this->site->service->find($id)->useCount);
    }

    /** @return array<string, array{string, string, string}> */
    public static function otherLinks(): array
    {
        return [
            'parameter missing' => ['GET', '/v4/nouvelles.php', ''],
            'another value' => ['GET', '/v4/nouvelles.php', 'uuid=B'],
            'repeated' => ['GET', '/v4/nouvelles.php', 'uuid=A&uuid=B'],
            'as a list' => ['GET', '/v4/nouvelles.php', 'uuid[]=A'],
            'bytes that are not UTF-8' => ['GET', '/v4/nouvelles.php', 'uuid=%E9'],
            'a path that is not UTF-8' => ['GET', '/v4/Andr%E9', 'uuid=A'],
            'a longer path' => ['GET', '/v4/nouvelles.php/2', 'uuid=A'],
            'another case' => ['GET', '/V4/nouvelles.php', 'uuid=A'],
            'a form' => ['POST', '/v4/nouvelles.php', 'uuid=A'],
            'a change' => ['PUT', '/v4/nouvelles.php', 'uuid=A'],
        ];
    }

    public function testAnInactiveRuleAnswersNothing(): void
    {
        $this->site->insert('/v4', [], '/articles', false);

        $this->assertSame(404, $this->ask('GET', '/v4')->getStatusCode());
    }

    public function testARowWrittenByHandHidesNoPage(): void
    {
        foreach (['/articles', '/articles/7', '/articles/7/export', '/envoi', '/news', '/api/x', '/s/x'] as $path) {
            $this->site->insert($path, [], '/articles/12');
        }

        // The page answers, and its own refusals stay refusals.
        $this->assertSame('la liste', $this->ask('GET', '/articles')->getBody());
        $this->assertSame(404, $this->ask('GET', '/articles/7')->getStatusCode());
        $this->assertSame('/login', $this->ask('GET', '/articles/7/export')->getHeaders()['Location']);
        // Known for another method, or to a module that is off: nothing.
        foreach (['/envoi', '/news', '/api/x', '/s/x'] as $path) {
            $this->assertSame(404, $this->ask('GET', $path)->getStatusCode(), $path);
        }
        $this->assertSame(404, $this->ask('HEAD', '/articles')->getStatusCode());
    }

    #[DataProvider('badDestinations')]
    public function testARowWrittenByHandLeadsNowhereElse(string $destination): void
    {
        $this->site->insert('/v4', [], $destination);

        $this->assertSame(404, $this->ask('GET', '/v4')->getStatusCode());
    }

    /** @return array<string, array{string}> */
    public static function badDestinations(): array
    {
        return [
            'another host behind the prefix' => ['@evil.example/articles'],
            'a longer host behind the prefix' => ['.evil.example/articles'],
            'another host' => ['//evil.example/articles'],
            'a whole address' => ['https://evil.example/articles'],
            'a header' => ["/articles\r\nX-A: b"],
            'a header in the query' => ["/articles?a=\r\nX-A: b"],
            'itself' => ['/v4'],
            'a private link' => ['/prive/abc'],
            'a page that is gone' => ['/disparue'],
        ];
    }

    public function testTwoAnswersAreNoAnswer(): void
    {
        $this->site->insert('/v4', ['a' => '1'], '/articles');
        $this->site->insert('/v4', ['b' => '1'], '/articles/12');

        $this->assertSame(302, $this->ask('GET', '/v4', 'a=1')->getStatusCode());
        $this->assertSame(404, $this->ask('GET', '/v4', 'a=1&b=1')->getStatusCode());
    }

    public function testAnUnreadableTableAnswersNotFound(): void
    {
        $this->site->pdo->exec('DROP TABLE url_redirects');
        $log = ini_set('error_log', '/dev/null');
        try {
            $this->assertSame(404, $this->ask('GET', '/v4')->getStatusCode());
        } finally {
            ini_set('error_log', (string) $log);
        }
    }

    public function testACounterThatCannotBeWrittenIsSilent(): void
    {
        $this->site->insert('/v4');
        $this->assertSame(302, $this->ask('GET', '/v4')->getStatusCode());
        $this->site->pdo->exec('DROP TABLE url_redirects');

        $log = ini_set('error_log', '/dev/null');
        try {
            $this->site->resolver->recordUse(new \DateTimeImmutable());
        } finally {
            ini_set('error_log', (string) $log);
        }
        $this->addToAssertionCount(1);
    }

    private function ask(string $method, string $path, string $query = ''): Response
    {
        return $this->frontController->handle(
            new Request($method, $path, [], [], [], ['QUERY_STRING' => $query, 'REMOTE_ADDR' => '203.0.113.5'])
        );
    }
}

<?php

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The endpoints Core\Security\SessionlessRequest serves without a session
 * (issue #1537) must not use one: no identity, no CSRF token, no flash
 * message, no direct $_SESSION. Reading the session there would silently
 * find it empty; writing would open one after all and leave the very file
 * the list exists to avoid.
 *
 * Checked per method for the controllers that also serve pages, per file
 * for those that serve nothing else.
 */
final class SessionlessRoutesDoNotTouchTheSessionTest extends TestCase
{
    private const FORBIDDEN = ['AuthSession', 'CsrfGuard', 'SessionStore', 'FlashMessage', '$_SESSION', 'guardCsrf'];

    /** @return iterable<string, array{class-string, list<string>|null}> */
    public static function endpoints(): iterable
    {
        yield 'GitHub webhook' => [\Core\Http\Controller\WebhookController::class, null];
        yield 'statistics intake' => [\Modules\SupportDashboard\Controller\StatisticsIntakeController::class, null];
        yield 'ticket intake' => [\Modules\SupportDashboard\Controller\TicketIntakeController::class, null];
        yield 'triage extract' => [\Modules\SupportDashboard\Controller\TriageExtractController::class, null];
        yield 'CardDAV' => [\Core\Contact\CardDav\Controller\CardDavController::class, null];
        yield 'calendar feeds' => [
            \Modules\Calendar\Controller\CalendarPublicController::class,
            ['calendarFeed', 'unitFeed', 'personalFeed', 'icsResponse', 'virtualEventsFor'],
        ];
        yield 'renter feed' => [\Modules\Rental\Controller\RentalRequestController::class, ['renterFeed']];
        yield 'robots.txt' => [\Core\Http\Controller\RobotsController::class, null];
        yield 'sitemap.xml' => [\Core\Http\Controller\SitemapController::class, null];
    }

    /**
     * @param class-string $class
     * @param list<string>|null $methods null for the whole class
     */
    #[DataProvider('endpoints')]
    public function testTheEndpointNeverTouchesTheSession(string $class, ?array $methods): void
    {
        $reflection = new \ReflectionClass($class);
        $file = (string) $reflection->getFileName();
        $lines = file($file) ?: [];

        $sources = [];
        if ($methods === null) {
            $sources[$class] = implode('', $lines);
        } else {
            foreach ($methods as $method) {
                $m = $reflection->getMethod($method);
                $sources[$class . '::' . $method] = implode(
                    '',
                    array_slice($lines, $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1)
                );
            }
        }

        foreach ($sources as $name => $source) {
            $source = self::withoutComments($source);
            foreach (self::FORBIDDEN as $token) {
                $this->assertStringNotContainsString(
                    $token,
                    $source,
                    $name . ' is served without a session (Core\Security\SessionlessRequest) and uses ' . $token
                );
            }
        }
    }

    /** The code alone: a docblock may well say why the session is not used. */
    private static function withoutComments(string $source): string
    {
        $code = '';
        foreach (token_get_all('<?php ' . $source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }

        return $code;
    }

    /** The front controller asks the list before it starts a session. */
    public function testTheFrontControllerConsultsTheListBeforeStartingASession(): void
    {
        $index = (string) file_get_contents(dirname(__DIR__, 2) . '/public/index.php');
        $check = strpos($index, 'SessionlessRequest::applies(');
        $start = strpos($index, 'SessionManager::start();');

        $this->assertNotFalse($check);
        $this->assertNotFalse($start);
        $this->assertLessThan($start, $check);
    }
}

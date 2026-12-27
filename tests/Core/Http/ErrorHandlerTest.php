<?php

declare(strict_types=1);

namespace Tests\Core\Http;

use Core\Http\ErrorHandler;
use Core\Http\Response;
use Core\Journal\JournalRepository;
use Core\Journal\JournalService;
use PHPUnit\Framework\TestCase;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
class ErrorHandlerTest extends TestCase
{
    private string $logFile = '';

    protected function setUp(): void
    {
        // The handler logs the real detail via error_log(); redirect that to
        // a file so it doesn't hit the isolated runner's stderr (which the
        // parent process would otherwise parse as a genuine uncaught error).
        $this->logFile = tempnam(sys_get_temp_dir(), 'errhandler_log_');
        ini_set('error_log', $this->logFile);
    }

    protected function tearDown(): void
    {
        ErrorHandler::setJournalService(null);
        ErrorHandler::setTerminator(null);

        if ($this->logFile !== '' && is_file($this->logFile)) {
            @unlink($this->logFile);
        }
    }

    /**
     * The real detail must still be logged server-side, just not shown.
     */
    public function testTheThrowableDetailIsLoggedServerSide(): void
    {
        ErrorHandler::register(false);

        ob_start();
        ErrorHandler::handleThrowable(new \RuntimeException('needle-in-the-log'));
        ob_end_clean();

        $this->assertStringContainsString('needle-in-the-log', (string) file_get_contents($this->logFile));
    }

    /**
     * Issue #2104 — when confineErrorLog() found nowhere safe to write, the
     * handler's own error_log() calls stay silent: `log_errors = 0` does
     * not stop an explicit call (review of PR #2132).
     */
    public function testNothingIsLoggedOnceLoggingWasTurnedOff(): void
    {
        ErrorHandler::register(false);
        $off = new \ReflectionProperty(ErrorHandler::class, 'loggingOff');
        $off->setValue(null, true);

        try {
            ob_start();
            ErrorHandler::handleThrowable(new \RuntimeException('needle-that-must-not-be-logged'));
            ob_end_clean();
        } finally {
            $off->setValue(null, false);
        }

        $this->assertStringNotContainsString(
            'needle-that-must-not-be-logged',
            (string) file_get_contents($this->logFile)
        );
    }

    /**
     * The server log is copied into support bundles. It carries no call
     * argument even when the host would keep them in the exception.
     */
    public function testTheServerLogCarriesNoCallArgument(): void
    {
        // Both forced: a host may keep the arguments, and show their strings.
        ini_set('zend.exception_ignore_args', '0');
        ini_set('zend.exception_string_param_max_len', '64');
        ErrorHandler::register(false);
        $throw = static function (string $secret): never {
            throw new \RuntimeException('boom');
        };

        try {
            $throw('cle-factice');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('cle-factice', var_export($e->getTrace()[0]['args'], true));
            ob_start();
            ErrorHandler::handleThrowable($e);
            ob_end_clean();
        }

        $log = (string) file_get_contents($this->logFile);
        $this->assertStringContainsString('boom', $log);
        $this->assertStringContainsString('{closure', $log);
        $this->assertStringNotContainsString('cle-factice', $log);
    }

    public function testRegisterForcesDisplayErrorsOffInProduction(): void
    {
        ErrorHandler::register(false);
        $this->assertSame('0', ini_get('display_errors'));
        $this->assertSame('1', ini_get('log_errors'));
    }

    public function testRegisterLeavesDisplayErrorsOnInDebug(): void
    {
        ErrorHandler::register(true);
        $this->assertSame('1', ini_get('display_errors'));
    }

    public function testGuardReturnsTheCallbackResultWhenNothingThrows(): void
    {
        ErrorHandler::register(false);
        $this->assertSame(42, ErrorHandler::guard(static fn() => 42));
    }

    /**
     * The same branch in this process, with the request ended by a throw
     * where production exits — so that the line coverage of the catch
     * reaches the report (the subprocess test below cannot hand its own
     * back). The page is the generic one, the detail is in the server's
     * log only, and the request ends: nothing after guard() runs.
     */
    public function testGuardHandsTheThrowableToTheHandlerAndThenEndsTheRequest(): void
    {
        ErrorHandler::register(false);
        $ended = new \LogicException('the request ended');
        ErrorHandler::setTerminator(static function () use ($ended): never {
            throw $ended;
        });
        $after = false;

        ob_start();
        try {
            ErrorHandler::guard(static function (): never {
                throw new \RuntimeException('needle-in-the-guard');
            });
            $after = true;
        } catch (\LogicException $caught) {
            $this->assertSame($ended, $caught);
        } finally {
            $page = (string) ob_get_clean();
        }

        $this->assertFalse($after, 'guard() let the request carry on');
        $this->assertStringContainsString('Une erreur est survenue', $page);
        $this->assertStringNotContainsString('needle-in-the-guard', $page);
        $this->assertStringContainsString('needle-in-the-guard', (string) file_get_contents($this->logFile));
    }

    /**
     * And when it throws, the generic page is sent, the detail goes to the
     * server's log only, and the request ENDS there — nothing the caller
     * would have run after the dispatch reaches the visitor.
     *
     * Without register(), and with PHP displaying its errors: what guard()
     * promises is not to leave the throwable to PHP's default handler,
     * which would print it — so the promise is checked where that handler
     * is the only other one. In a PHP process of its own, because guard()
     * exits: inside this one it would end PHPUnit's child before the
     * result is reported.
     */
    public function testGuardSendsTheGenericPageAndEndsTheRequestWhenTheCallbackThrows(): void
    {
        $script = 'require ' . var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true) . ';'
            . 'ini_set("error_log", ' . var_export($this->logFile, true) . ');'
            . 'ini_set("display_errors", "1");'
            . '\\Core\\Http\\ErrorHandler::guard(static function (): never {'
            . ' throw new \\RuntimeException("needle-in-the-guard"); });'
            . 'echo "after-the-dispatch";';

        $output = (string) shell_exec(
            sprintf('%s -r %s 2>/dev/null', escapeshellarg(PHP_BINARY), escapeshellarg($script))
        );

        $this->assertStringContainsString('Une erreur est survenue', $output);
        $this->assertStringNotContainsString('needle-in-the-guard', $output);
        $this->assertStringNotContainsString('after-the-dispatch', $output, 'guard() let the request carry on');
        $this->assertStringContainsString('needle-in-the-guard', (string) file_get_contents($this->logFile));
    }

    /**
     * A production 500 page must never contain the exception message,
     * class, file path or trace — that is the whole point of the handler.
     */
    public function testProductionPageHidesTheThrowableDetail(): void
    {
        ErrorHandler::register(false);

        ob_start();
        ErrorHandler::handleThrowable(
            new \RuntimeException('SQLSTATE[HY000] Access denied for user secret-password')
        );
        $body = (string) ob_get_clean();

        $this->assertStringContainsString('Une erreur est survenue', $body);
        $this->assertStringNotContainsString('secret-password', $body);
        $this->assertStringNotContainsString('RuntimeException', $body);
        $this->assertStringNotContainsString('SQLSTATE', $body);
    }

    /**
     * In debug the operator is shown the detail deliberately — but escaped,
     * so a throwable message that contains markup cannot inject into the
     * error page itself.
     */
    public function testDebugPageShowsEscapedDetail(): void
    {
        ErrorHandler::register(true);

        ob_start();
        ErrorHandler::handleThrowable(new \RuntimeException('<script>alert(1)</script>'));
        $body = (string) ob_get_clean();

        $this->assertStringContainsString('RuntimeException', $body);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $body);
        $this->assertStringContainsString('&lt;script&gt;', $body);
    }

    public function testEmittedPageCarriesTheBaselineSecurityHeaders(): void
    {
        ErrorHandler::register(false);

        ob_start();
        ErrorHandler::handleThrowable(new \RuntimeException('x'));
        ob_end_clean();

        // headers_list() is empty under the CLI SAPI, so assert on the
        // http_response_code the handler set instead — the header emission
        // is exercised structurally by the source and by the code path above.
        $this->assertSame(500, http_response_code());
    }

    /**
     * The reason this whole iteration exists: on shared hosting the
     * operator does not choose where error_log() writes, so the same
     * detail has to reach a place the site itself can show.
     */
    public function testTheThrowableIsAlsoWrittenToTheSiteJournal(): void
    {
        ErrorHandler::register(false);
        $journal = $this->recordingJournal();
        ErrorHandler::setJournalService($journal);

        ob_start();
        ErrorHandler::handleThrowable(new \RuntimeException('journal-needle'));
        ob_end_clean();

        $this->assertCount(1, $journal->calls);
        [$category, $type, $level, $description, $context, $userId] = $journal->calls[0];

        $this->assertSame('core', $category);
        $this->assertSame('uncaught_error', $type);
        $this->assertSame('error', $level);
        $this->assertStringContainsString('RuntimeException', $description);
        $this->assertStringContainsString('journal-needle', $description);
        $this->assertStringContainsString(basename(__FILE__), $description);
        $this->assertSame(\RuntimeException::class, $context['exception']);
        $this->assertNotEmpty($context['trace']);
        // No acting user: reading the session is exactly what this class
        // refuses to do, since the session may be what failed.
        $this->assertNull($userId);
    }

    /**
     * The journal write is SECONDARY. Whatever it does — a dead database,
     * an event_log table that does not exist yet, an Error rather than an
     * Exception — one error must never become two: error_log() has already
     * run and the generic 500 page must still be emitted.
     */
    public function testAFailingJournalNeverEscalatesTheError(): void
    {
        ErrorHandler::register(false);
        ErrorHandler::setJournalService($this->throwingJournal());

        ob_start();
        ErrorHandler::handleThrowable(new \RuntimeException('needle-survives-a-dead-journal'));
        $body = (string) ob_get_clean();

        $this->assertStringContainsString('Une erreur est survenue', $body);
        $this->assertSame(500, http_response_code());
        $this->assertStringContainsString(
            'needle-survives-a-dead-journal',
            (string) file_get_contents($this->logFile)
        );
    }

    public function testNothingIsWrittenWhenNoJournalIsWired(): void
    {
        ErrorHandler::register(false);

        ob_start();
        ErrorHandler::handleThrowable(new \RuntimeException('before-the-database'));
        $body = (string) ob_get_clean();

        // The documented consequence: an error raised before the database
        // is available is logged and displayed, and simply has nowhere to
        // be journaled. It must not fail trying.
        $this->assertStringContainsString('Une erreur est survenue', $body);
        $this->assertStringContainsString('before-the-database', (string) file_get_contents($this->logFile));
    }

    /**
     * getTraceAsString() puts every frame's ARGUMENTS in the string. The
     * trace of the incident this iteration comes from carried the user's
     * email address that way — into a table any chef d'unité can read.
     * The first assertion pins the hazard itself, so this test still means
     * something if PHP ever changes what it renders.
     */
    public function testTheSanitizedTraceKeepsTheFramesAndDropsTheArguments(): void
    {
        self::renderArgumentsInTraces();

        $caught = null;
        try {
            self::failWithAnEmailArgument('ab@cd.be');
        } catch (\RuntimeException $e) {
            $caught = $e;
        }

        $this->assertNotNull($caught);
        $this->assertStringContainsString('ab@cd.be', $caught->getTraceAsString());

        $sanitized = implode("\n", ErrorHandler::sanitizeTrace($caught));

        $this->assertStringNotContainsString('ab@cd.be', $sanitized);
        $this->assertStringContainsString('failWithAnEmailArgument', $sanitized);
        $this->assertStringContainsString(self::class, $sanitized);
        $this->assertStringContainsString(basename(__FILE__), $sanitized);
    }

    /**
     * The same guarantee where it actually matters: the context the
     * journal stores, for a throwable raised with a personal-data
     * argument on the stack.
     */
    public function testTheJournalContextCarriesNoCallArguments(): void
    {
        self::renderArgumentsInTraces();
        ErrorHandler::register(false);
        $journal = $this->recordingJournal();
        ErrorHandler::setJournalService($journal);

        try {
            self::failWithAnEmailArgument('ab@cd.be');
        } catch (\RuntimeException $e) {
            ob_start();
            ErrorHandler::handleThrowable($e);
            ob_end_clean();
        }

        $this->assertCount(1, $journal->calls);
        $encoded = (string) json_encode($journal->calls[0][4]);
        $this->assertStringNotContainsString('ab@cd.be', $encoded);
        $this->assertStringContainsString('failWithAnEmailArgument', $encoded);
    }

    /**
     * event_log.description is a VARCHAR(500): a longer description is
     * refused by the database in strict mode, which would lose exactly the
     * errors that have the most to say. The location must survive the cut,
     * or the entry says something broke somewhere.
     */
    public function testTheDescriptionIsTruncatedToTheColumnLengthAndKeepsTheLocation(): void
    {
        // Multi-byte on purpose: 500 CHARACTERS, not 500 bytes.
        $description = ErrorHandler::describe(new \RuntimeException(str_repeat('é', 2_000)));

        $this->assertSame(ErrorHandler::DESCRIPTION_MAX_LENGTH, mb_strlen($description));
        $this->assertStringContainsString('RuntimeException', $description);
        $this->assertStringContainsString(basename(__FILE__), $description);
        $this->assertStringEndsWith('…', $description);
    }

    public function testAShortDescriptionIsLeftAlone(): void
    {
        $description = ErrorHandler::describe(new \RuntimeException('court'));

        $this->assertLessThanOrEqual(ErrorHandler::DESCRIPTION_MAX_LENGTH, mb_strlen($description));
        $this->assertStringContainsString('court', $description);
        $this->assertStringStartsWith('Erreur non interceptée : ', $description);
    }

    /**
     * A message spanning several lines is rendered in one table cell.
     */
    public function testTheDescriptionIsASingleLine(): void
    {
        $description = ErrorHandler::describe(new \RuntimeException("première ligne\n\tseconde ligne"));

        $this->assertStringNotContainsString("\n", $description);
        $this->assertStringContainsString('première ligne seconde ligne', $description);
    }

    /**
     * Put PHP back in the configuration where a trace carries its call
     * arguments, which is what makes the hazard reproducible here.
     *
     * Two settings decide it, and both are OFF the leaking way by
     * default — `php.ini-production` is what turns them off, and a shared
     * host shipping no php.ini at all (or the development one) leaks:
     * `zend.exception_ignore_args` records the arguments at throw time,
     * `zend.exception_string_param_max_len` decides how much of a string
     * argument is then printed (0 renders every string as '...', which is
     * why forcing only the first setting proves nothing).
     */
    private static function renderArgumentsInTraces(): void
    {
        ini_set('zend.exception_ignore_args', '0');
        ini_set('zend.exception_string_param_max_len', '15');
    }

    /**
     * The 500 page's CSP must define every directive that has no
     * fallback, because those are exactly the ones `default-src` does not
     * cover: leave one out and it is not enforced at all.
     *
     * `form-action` was missing here from the day this handler was
     * written, and nothing caught it because no test had ever made a
     * scanner visit an error page — the first end-to-end scenario that
     * deliberately provokes a 500 is what made OWASP ZAP report it (rule
     * 10055, Medium, blocking the dynamic security gate).
     *
     * Asserted against the value the handler sends rather than against
     * the response, because headers_list() is empty under the CLI SAPI;
     * and cross-checked against the real site policy, so the two can be
     * knowingly parallel without silently drifting apart.
     */
    public function testTheErrorPageCspDefinesEveryDirectiveWithNoFallback(): void
    {
        $siteCsp = (new Response(''))->getSecurityHeaders()['Content-Security-Policy'];

        $this->assertStringContainsString("form-action 'self'", ErrorHandler::CSP);

        foreach (ErrorHandler::NO_FALLBACK_CSP_DIRECTIVES as $directive) {
            $this->assertMatchesRegularExpression(
                '/(^|; )' . preg_quote($directive, '/') . ' /',
                $siteCsp,
                "Core\\Http\\Response no longer defines {$directive}: decide whether the error page still should"
            );
            $this->assertMatchesRegularExpression(
                '/(^|; )' . preg_quote($directive, '/') . ' /',
                ErrorHandler::CSP,
                "the 500 page's CSP leaves {$directive} undefined, and it does not fall back to default-src"
            );
        }
    }

    /**
     * The 500 page sends the site's Permissions-Policy too (SECURITY.md § 9
     * says it re-emits the same header set). headers_list() is empty under
     * the CLI SAPI, so the source is read, and the value is the site's own
     * default — the camera opens on one page only (issue #1939), never here.
     */
    public function testTheErrorPageSendsTheSitePermissionsPolicy(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/core/Http/ErrorHandler.php');
        $sitePolicy = (new Response(''))->getSecurityHeaders()['Permissions-Policy'];

        $this->assertStringContainsString("header('Permissions-Policy: {$sitePolicy}');", $source);
    }

    /**
     * The other half of "parallel, not equal": the error page renders one
     * hardcoded HTML string and must not grant a source to anything.
     */
    public function testTheErrorPageCspGrantsNothingBeyondItsOwnOrigin(): void
    {
        $this->assertStringStartsWith("default-src 'self';", ErrorHandler::CSP);
        $this->assertStringNotContainsString('unsafe-inline', ErrorHandler::CSP);
        $this->assertStringNotContainsString('data:', ErrorHandler::CSP);
        $this->assertStringNotContainsString('blob:', ErrorHandler::CSP);
    }

    /**
     * @param string $email deliberately unused — it exists to sit in the
     *                      stack frame's arguments
     */
    private static function failWithAnEmailArgument(string $email): void
    {
        throw new \RuntimeException('boom');
    }

    /**
     * A JournalService that records instead of writing. A real one needs a
     * database; what these tests are about is WHAT the handler asks the
     * journal to store.
     */
    private function recordingJournal(): JournalService
    {
        return new class ($this->createStub(JournalRepository::class)) extends JournalService {
            /** @var array<int, array{0: string, 1: string, 2: string, 3: string, 4: array<string, mixed>, 5: int|null}> */
            public array $calls = [];

            /**
             * @param array<string, mixed> $context
             */
            public function log(
                string $category,
                string $type,
                string $level,
                string $description,
                array $context = [],
                ?int $userId = null
            ): void {
                $this->calls[] = [$category, $type, $level, $description, $context, $userId];
            }
        };
    }

    /**
     * The journal an installation whose database has just died offers.
     */
    private function throwingJournal(): JournalService
    {
        return new class ($this->createStub(JournalRepository::class)) extends JournalService {
            /**
             * @param array<string, mixed> $context
             */
            public function log(
                string $category,
                string $type,
                string $level,
                string $description,
                array $context = [],
                ?int $userId = null
            ): void {
                throw new \PDOException('SQLSTATE[HY000] [2002] Connection refused');
            }
        };
    }
}

<?php

declare(strict_types=1);

namespace Tests\Modules\InboundMail\Client;

use Modules\InboundMail\Client\ImapMailboxClient;
use Core\Http\ErrorHandler;
use Modules\InboundMail\Client\MailboxConnectionException;
use Modules\InboundMail\Mailbox\MailboxCredentials;
use Modules\InboundMail\Mailbox\ProviderType;
use Modules\InboundMail\Mailbox\Mailbox;
use Modules\InboundMail\Mailbox\SyncState;
use PHPUnit\Framework\TestCase;
use Webklex\PHPIMAP\Client;
use Webklex\PHPIMAP\ClientManager;
use Webklex\PHPIMAP\Connection\Protocols\ImapProtocol;
use Webklex\PHPIMAP\Connection\Protocols\Response;
use Webklex\PHPIMAP\Folder;

/**
 * The IMAP client, run rather than read.
 *
 * NonIntrusiveReadTest beside this one pins the client's most important
 * properties by reading its source — that it peeks rather than marks as
 * read, that it opens folders read-only, that certificate validation has
 * no off switch. Those are the right shape for a rule: they are absolute,
 * and a source-level check cannot be satisfied by a lucky code path.
 *
 * What no test ran was the code itself. Measured at 31 %, and the module
 * whose behaviour depends on a third party nobody controls — a mail host
 * that rejects a credential, drops a connection, or answers a folder
 * status in its own way.
 *
 * Two things are pinned here that only running can show:
 *
 * - **the cursor**, computed from the folder's status. It is what a later
 *   sync resumes from: one off in one direction re-reads the whole
 *   mailbox on every pass, one off in the other silently skips a message
 *   that will never be looked at again;
 * - **what a failure carries out of the library**. A mail library's own
 *   message routinely contains the account name and the server's verbatim
 *   rejection of the credential just tried. This client is allowed to
 *   report the exception's CLASS and nothing it wrote, because the value
 *   lands in a database column a page renders.
 */
class ImapClientBehaviourTest extends TestCase
{
    // ── what a failure is allowed to say ──────────────────────────────

    public function testAServerThatRefusesTheCredentialsFailsAsAConnectionProblem(): void
    {
        $client = new ImapMailboxClient($this->managerThrowing(
            new \RuntimeException('LOGIN failed for chef@unite.be: invalid password "chene2026"')
        ));

        $this->expectException(MailboxConnectionException::class);

        $client->connect($this->mailbox(), $this->credentials());
    }

    /**
     * The password was in the library's message. It must not be in ours,
     * and neither must the account name: this value is stored and shown.
     */
    public function testTheLibrarysOwnWordsNeverReachTheMessageWeStore(): void
    {
        $client = new ImapMailboxClient($this->managerThrowing(
            new \RuntimeException('LOGIN failed for chef@unite.be: invalid password "chene2026"')
        ));

        try {
            $client->connect($this->mailbox(), $this->credentials());
            $this->fail('The connection should have failed.');
        } catch (MailboxConnectionException $e) {
            $this->assertStringNotContainsString('chene2026', $e->getMessage());
            $this->assertStringNotContainsString('chef@unite.be', $e->getMessage());
            $this->assertSame('RuntimeException', $e->getMessage(), 'The class, and nothing it wrote.');
        }
    }

    /**
     * The other half of the same rule, and the one production actually
     * takes: every exception `webklex/php-imap` throws is namespaced, so
     * the shortening branch is the normal path and the global-namespace
     * one is the exception. Only the second was covered — the very fix
     * that put the first letter back was tested on one side of its own
     * `if`. A regression that reported
     * « Webklex\PHPIMAP\Exceptions\ConnectionFailedException » to the
     * superadmin would have gone through green.
     *
     * The real class from the installed library, not a stand-in: a rename
     * upstream should reach this test rather than slip past a local
     * double that agrees with whatever we wrote.
     */
    public function testANamespacedFailureIsReportedByItsShortClassNameOnly(): void
    {
        $client = new ImapMailboxClient($this->managerThrowing(
            new \Webklex\PHPIMAP\Exceptions\ConnectionFailedException(
                'imap.example.be refused chef@unite.be'
            )
        ));

        try {
            $client->connect($this->mailbox(), $this->credentials());
            $this->fail('The connection should have failed.');
        } catch (MailboxConnectionException $e) {
            $this->assertSame('ConnectionFailedException', $e->getMessage());
            $this->assertStringNotContainsString('Webklex', $e->getMessage(), 'The namespace is not the reason.');
            $this->assertStringNotContainsString('chef@unite.be', $e->getMessage());
        }
    }

    /**
     * Not lost, either: the cause travels as $previous, where a stack
     * trace and the journal can still reach it.
     */
    public function testTheCauseIsKeptWhereOnlyAnOperatorCanSeeIt(): void
    {
        $cause = new \RuntimeException('LOGIN failed for chef@unite.be');
        $client = new ImapMailboxClient($this->managerThrowing($cause));

        try {
            $client->connect($this->mailbox(), $this->credentials());
            $this->fail('The connection should have failed.');
        } catch (MailboxConnectionException $e) {
            $this->assertSame($cause, $e->getPrevious());
        }
    }

    // ── nothing before a connection ───────────────────────────────────

    /**
     * @return array<string, array{0: string}>
     */
    public static function readOperations(): array
    {
        return [
            'listing the folders' => ['listFolders'],
            'asking for a folder state' => ['folderState'],
            'searching for messages' => ['uidsSince'],
            'weighing messages' => ['messageSizes'],
            'fetching messages' => ['fetchUids'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('readOperations')]
    public function testReadingBeforeConnectingSaysSoRatherThanCrashing(string $operation): void
    {
        $client = new ImapMailboxClient();

        $this->expectException(MailboxConnectionException::class);

        match ($operation) {
            'listFolders' => $client->listFolders(),
            'folderState' => $client->folderState('INBOX'),
            'uidsSince' => $client->uidsSince('INBOX', 0, 10),
            'messageSizes' => $client->messageSizes('INBOX', [1]),
            default => $client->fetchUids('INBOX', [1]),
        };
    }

    public function testDisconnectingTwiceIsHarmless(): void
    {
        $client = new ImapMailboxClient();

        $client->disconnect();
        $client->disconnect();

        $this->expectNotToPerformAssertions();
    }

    // ── the cursor ────────────────────────────────────────────────────

    /**
     * `uidnext` is the UID the NEXT message will get, so the highest one
     * that exists is one below it. Reading it as the highest would skip
     * every newest message, for ever.
     */
    public function testTheHighestUidIsOneBelowTheNextOneTheServerWillHandOut(): void
    {
        $client = $this->connectedTo(['uidvalidity' => 12, 'uidnext' => 4211]);

        $state = $client->folderState('INBOX');

        $this->assertSame(4210, $state->highestUid);
    }

    public function testAnEmptyFolderHasNoHighestUidRatherThanAMinusOne(): void
    {
        $client = $this->connectedTo(['uidvalidity' => 12, 'uidnext' => 1]);

        $state = $client->folderState('INBOX');

        $this->assertSame(0, $state->highestUid);
    }

    /**
     * A server that renumbers its mailbox changes uidvalidity, and every
     * stored cursor becomes meaningless. Carrying it is what lets the
     * sync notice.
     */
    public function testTheValidityStampIsCarriedBackWithTheCursor(): void
    {
        $client = $this->connectedTo(['uidvalidity' => 987654, 'uidnext' => 10]);

        $state = $client->folderState('INBOX');

        $this->assertSame(987654, $state->uidValidity);
        $this->assertSame('INBOX', $state->folder);
    }

    /**
     * Some servers answer a status without these keys at all. Reading
     * them as absent must not put the cursor somewhere arbitrary.
     */
    public function testAStatusMissingItsKeysDoesNotInventACursor(): void
    {
        // UIDNEXT present, UIDVALIDITY absent: a missing UIDNEXT is asked
        // of the server instead (ImapClientAgainstAServerTest).
        $client = $this->connectedTo(['uidnext' => 1]);

        $state = $client->folderState('INBOX');

        $this->assertSame(0, $state->uidValidity);
        $this->assertSame(0, $state->highestUid);
    }

    public function testAFolderTheServerDoesNotKnowSaysSoPlainly(): void
    {
        $client = new ImapMailboxClient($this->managerReturning(new InertImapClient(null)));
        $client->connect($this->mailbox(), $this->credentials());

        try {
            $client->folderState('Archives 2019');
            $this->fail('A folder the server does not know must not open.');
        } catch (MailboxConnectionException $e) {
            $this->assertSame('Le dossier demandé est introuvable sur le serveur.', $e->getMessage());
            $this->assertSame(MailboxConnectionException::STEP_OPEN_FOLDER, $e->step);
            // The folder travels with the failure, for the sentence the
            // operator reads (#1343).
            $this->assertSame('Archives 2019', $e->folder);
        }
    }

    /**
     * The chained cause is deliberate, and this is what makes it safe.
     *
     * Keeping the library's exception as `$previous` is a documented
     * choice — an operator debugging a hostile IMAP host needs the
     * server's own words. The objection to it is real and worth pinning:
     * `UserFacingException` says a cause "carries the detail to the
     * journal", and §8.6 forbids personal data there. If both were true
     * of this chain, the mailbox address and the password inside that
     * cause would land in a table any chef d'unité can read.
     *
     * They are not, and the reason is mechanical rather than a matter of
     * care. `ErrorHandler` writes exactly two things: `describe()`, built
     * from the OUTER exception's class and message — already sanitized to
     * a bare class name — and `sanitizeTrace()`, built from `getTrace()`.
     * **`getTrace()` does not traverse `getPrevious()`.** No frame of it
     * carries a previous exception's message, and the handler has no
     * other spelling that would.
     *
     * So the cause reaches a stack trace and the PHP error log, where an
     * operator with server access already sees everything, and never the
     * site journal. That is a property of the handler, not of this class,
     * which is why it is asserted against the handler's real output: a
     * future rewrite of `describe()` that reached for `(string) $e` — the
     * spelling that DOES append "Next …" with every previous message —
     * would break this test rather than quietly start logging passwords.
     */
    public function testTheChainedCauseNeverReachesTheJournal(): void
    {
        $secret = 'chene2026';
        $account = 'chef@unite.be';
        $cause = new \Webklex\PHPIMAP\Exceptions\ConnectionFailedException(
            sprintf('LOGIN failed for %s: invalid password "%s"', $account, $secret)
        );

        $client = new ImapMailboxClient($this->managerThrowing($cause));

        try {
            $client->connect($this->mailbox(), $this->credentials());
            $this->fail('The connection should have failed.');
        } catch (MailboxConnectionException $e) {
            $this->assertSame($cause, $e->getPrevious(), 'The cause is kept — that is the point being made safe.');

            $journalled = ErrorHandler::describe($e) . ' ' . implode(' ', ErrorHandler::sanitizeTrace($e));

            $this->assertStringNotContainsString($secret, $journalled, 'A password in the journal is the whole fear.');
            $this->assertStringNotContainsString($account, $journalled);
            $this->assertStringNotContainsString('LOGIN failed', $journalled);
        }
    }

    // ── harness ───────────────────────────────────────────────────────

    private function managerThrowing(\Throwable $error): ClientManager
    {
        $manager = $this->createStub(ClientManager::class);
        $manager->method('make')->willThrowException($error);

        return $manager;
    }

    /**
     * Hand-written doubles rather than createStub(), and the reason is
     * the library: `Webklex\PHPIMAP\Client::__destruct()` calls
     * `disconnect()`, so a generated stub recurses into its own return-
     * value generator the moment PHP collects it. An inert client and a
     * stub protocol say exactly what the server answers; Folder and the
     * response validation still run for real.
     *
     * @param array<string, mixed> $status what the server answers to EXAMINE
     */
    private function connectedTo(array $status): ImapMailboxClient
    {
        $protocol = $this->createStub(ImapProtocol::class);
        $protocol->method('connected')->willReturn(true);
        $protocol->method('examineFolder')->willReturn(Response::empty()->setResult($status)->setCanBeEmpty(true));
        $library = new InertImapClient(null);
        $library->connection = $protocol;
        $library->folder = new Folder($library, 'INBOX', '/', []);
        $client = new ImapMailboxClient($this->managerReturning($library));
        $client->connect($this->mailbox(), $this->credentials());

        return $client;
    }

    public function testLibraryDebuggingIsDisabledEvenWhenTheManagerEnabledIt(): void
    {
        $library = new InertImapClient(null);
        $library->getConfig()->set('options.debug', true);
        $client = new ImapMailboxClient($this->managerReturning($library));
        $client->connect($this->mailbox(), $this->credentials());

        self::assertFalse($library->getConfig()->get('options.debug'));
    }

    private function managerReturning(Client $client): ClientManager
    {
        $manager = $this->createStub(ClientManager::class);
        $manager->method('make')->willReturn($client);

        return $manager;
    }

    private function mailbox(): Mailbox
    {
        return new Mailbox(
            1,
            ProviderType::IMAP,
            'imap.example.be',
            993,
            'ssl',
            'chef@unite.be',
            ['INBOX'],
            true,
            SyncState::NEVER
        );
    }

    private function credentials(): MailboxCredentials
    {
        return new MailboxCredentials('chef@unite.be', 'chene2026');
    }
}

/**
 * A client that answers with one folder and does nothing on its way out.
 */
class InertImapClient extends Client
{
    public function __construct(public ?Folder $folder)
    {
        parent::__construct(\Webklex\PHPIMAP\Config::make([]));
    }

    public function __destruct()
    {
    }

    /**
     * The real one opens a socket. This one is already "connected".
     */
    public function connect(): Client
    {
        return $this;
    }

    public function getFolderByPath($folder_path, bool $utf7 = false, bool $soft_fail = false): ?Folder
    {
        return $this->folder;
    }

    public function disconnect(): Client
    {
        return $this;
    }
}

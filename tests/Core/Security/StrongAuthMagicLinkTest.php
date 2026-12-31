<?php

declare(strict_types=1);

namespace Tests\Core\Security;

use Core\Database\Connection;
use Core\Mail\MailPurpose;
use Core\Mail\MailService;
use Core\Security\AuthService;
use Core\Security\EncryptionService;
use Core\Security\UserAccountRepository;
use PHPUnit\Framework\TestCase;
use Tests\Core\Mail\Template\EmailTemplateRendererFactory;
use Tests\DatabaseTestHelper;
use Tests\TestTwig;

/**
 * The magic link of an account in connexion renforcée (issue #2261,
 * decision D11): the same answer on screen, the same row and the same cap,
 * but an e-mail without any link in place of the link — and every other
 * account still gets its link.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class StrongAuthMagicLinkTest extends TestCase
{
    private \PDO $pdo;
    private UserAccountRepository $accounts;
    private AuthService $auth;
    /** @var list<array{to: string, subject: string, html: string, text: string, purpose: MailPurpose}> */
    private array $sent = [];
    /** @var list<int> */
    private array $enforced = [];

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));
        $this->accounts = new UserAccountRepository($this->pdo, $encryption);
        $connection = $this->createStub(Connection::class);
        $connection->method('getPdo')->willReturn($this->pdo);
        $mail = $this->createStub(MailService::class);
        $mail->method('send')->willReturnCallback(
            /**
             * @param array<int, array{path: string, name: string}> $attachments
             * @param array<string, string> $extraHeaders
             */
            function (
                string $to,
                string $subject,
                string $bodyHtml,
                string $bodyText,
                ?string $replyTo = null,
                array $attachments = [],
                ?string $fromAddressOverride = null,
                ?string $fromNameOverride = null,
                array $extraHeaders = [],
                MailPurpose $purpose = MailPurpose::Ordinary
            ): void {
                $this->sent[] = [
                    'to' => $to, 'subject' => $subject, 'html' => $bodyHtml, 'text' => $bodyText, 'purpose' => $purpose,
                ];
            }
        );
        $this->auth = new AuthService(
            $connection,
            $encryption,
            $mail,
            EmailTemplateRendererFactory::overTestDatabase($this->pdo, TestTwig::create()),
            'https://25sv.example.org',
            '25 SV'
        );
        $this->auth->setStrongAuthCheck(fn(int $id, string $email): bool => in_array($id, $this->enforced, true));
    }

    public function testAnAccountInItGetsAnEmailWithoutAnyLink(): void
    {
        $id = $this->accounts->create('sacha@example.org')->id;
        $this->enforced = [$id];

        $result = $this->auth->requestMagicLink('sacha@example.org');

        $this->assertTrue($result->success, 'The same answer on screen as for anybody.');
        $this->assertNotNull($result->magicLinkId, 'The same row, for the same cap and the same waiting screen.');
        $this->assertCount(1, $this->sent);
        $mail = $this->sent[0];
        $this->assertSame('Votre connexion au site', $mail['subject']);
        $this->assertStringContainsString('La connexion renforcée est active sur votre compte', $mail['text']);
        $this->assertStringContainsString('25sv.example.org', $mail['text'], 'The address, to be typed.');
        $this->assertStringNotContainsString('/auth/verify', $mail['html']);
        $this->assertStringNotContainsString('token=', $mail['html']);
        $this->assertStringNotContainsString('https://25sv.example.org', $mail['text']);
        $this->assertStringNotContainsString('href=', $this->contentOf($mail['html']), 'No link at all in its text.');
        $this->assertSame(MailPurpose::AccountAccess, $mail['purpose'], 'Never exempted from the sandbox capture.');
    }

    public function testEveryOtherAccountStillGetsItsLink(): void
    {
        $this->accounts->create('sacha@example.org');

        $this->auth->requestMagicLink('sacha@example.org');

        $this->assertCount(1, $this->sent);
        $this->assertStringContainsString('/auth/verify', $this->sent[0]['html']);
        $this->assertSame(MailPurpose::MagicLink, $this->sent[0]['purpose']);
    }

    /** The cap counts these requests like any other: the form must not tell them apart. */
    public function testTheSendingCapIsTheSame(): void
    {
        $id = $this->accounts->create('sacha@example.org')->id;
        $this->enforced = [$id];

        $answers = [];
        for ($i = 0; $i < 6; $i++) {
            $answers[] = $this->auth->requestMagicLink('sacha@example.org')->success;
        }
        $plain = [];
        $this->enforced = [];
        $this->accounts->create('alex@example.org');
        for ($i = 0; $i < 6; $i++) {
            $plain[] = $this->auth->requestMagicLink('alex@example.org')->success;
        }

        $this->assertSame($plain, $answers);
    }

    /** The part of the HTML the template writes, without the shared frame. */
    private function contentOf(string $html): string
    {
        $start = strpos($html, 'Votre connexion à');

        return $start === false ? $html : substr($html, $start, (int) strpos($html, 'personne ne peut', $start) - $start);
    }
}

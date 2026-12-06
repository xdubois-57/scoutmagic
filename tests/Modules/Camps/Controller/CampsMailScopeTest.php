<?php

declare(strict_types=1);

namespace Tests\Modules\Camps\Controller;

use Core\File\FileRepository;
use Core\Http\Request;
use Core\Security\AuthSession;
use Core\Security\EncryptionService;
use Core\View\TwigFactory;
use Modules\Camps\Controller\CampsMailController;
use Modules\Camps\Mail\CampsMessageConsumer;
use Modules\Camps\Repository\Camp;
use Modules\Camps\Repository\CampRepository;
use Modules\Camps\Repository\PlaceRepository;
use Modules\InboundMail\Api\MailboxPurpose;
use Modules\InboundMail\Mailbox\ProviderType;
use Modules\InboundMail\Repository\InboundMailboxRepository;
use Modules\InboundMail\Repository\InboundMessageRepository;
use Modules\InboundMail\Service\InboundMailService;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Camps\CampsTestHelper;
use Tests\Modules\InboundMail\InboundMailTestHelper;

/**
 * Issue #1519 (A3-02): « Rattacher » on the camps' mail took any message
 * number. An animateur walking the ids filed the unit's whole archive under
 * a stay — the general box, the rentals' and the finances' reserved boxes —
 * and read it there. Through the real inbound_mail service: only a message
 * the camps' list shows is filed, anything else answers as an unknown one.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
final class CampsMailScopeTest extends TestCase
{
    private \PDO $pdo;
    private CampsMailController $controller;
    private InboundMessageRepository $messages;
    private int $campId;
    private int $generalBox;
    private int $campsBox;
    private int $rentalBox;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        CampsTestHelper::createTables($this->pdo);
        InboundMailTestHelper::createTables($this->pdo);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        $this->messages = new InboundMessageRepository($this->pdo, $encryption);
        $mailboxes = new InboundMailboxRepository($this->pdo, $encryption);
        $this->generalBox = $mailboxes->create(ProviderType::FAKE, 'h', 993, 'ssl', 'unite@x.be', 's', [], true);
        $this->campsBox = $mailboxes->create(ProviderType::FAKE, 'h', 993, 'ssl', 'camps@x.be', 's', [], true);
        $mailboxes->setPurpose($this->campsBox, MailboxPurpose::DEDICATED, CampsMessageConsumer::CONSUMER_ID);
        $this->rentalBox = $mailboxes->create(ProviderType::FAKE, 'h', 993, 'ssl', 'loc@x.be', 's', [], true);
        $mailboxes->setPurpose($this->rentalBox, MailboxPurpose::DEDICATED, 'rental');

        $camps = new CampRepository($this->pdo, $encryption);
        $placeId = (new PlaceRepository($this->pdo, new \Core\Security\EncryptionService(str_repeat('a', 32), str_repeat('b', 32))))->create('Domaine', null, null, 'Mozet', null, null);
        $this->campId = $camps->create(
            $placeId,
            Camp::STAY_GRAND_CAMP,
            '2028-07-12',
            '2028-07-19',
            null,
            Camp::STATUS_CONFIRMED,
            null,
            null,
            null,
            null,
            []
        );

        $root = dirname(__DIR__, 4);
        $this->controller = new CampsMailController(
            TwigFactory::create(
                $root . '/core/View/templates',
                false,
                ['camps' => $root . '/modules/camps/views', 'inbound_mail' => $root . '/modules/inbound_mail/views']
            ),
            $camps,
            new InboundMailService(
                $this->messages,
                $mailboxes,
                new FileRepository($this->pdo),
                null,
                null,
                null,
                null,
                new \Core\Journal\JournalService(new \Core\Journal\JournalRepository($this->pdo))
            )
        );

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        AuthSession::login(1, 'chief@test.com', 'chief');
    }

    protected function tearDown(): void
    {
        AuthSession::logout();
    }

    private function store(int $mailboxId): int
    {
        static $uid = 500;

        return $this->messages->create(
            mailboxId: $mailboxId,
            folder: 'INBOX',
            uidValidity: 1,
            imapUid: ++$uid,
            messageId: '<m' . $uid . '@x>',
            inReplyTo: null,
            subject: 'Sujet',
            fromEmail: 'quelqu.un@example.be',
            fromName: null,
            bodyText: 'Bonjour',
            bodyHtml: '',
            sentAt: new \DateTimeImmutable('2027-07-12 09:30:00')
        );
    }

    private function attach(int $messageId): \Core\Http\Response
    {
        $body = ['camp_id' => (string) $this->campId, '_csrf_token' => \Core\Security\CsrfGuard::generateToken()];

        return $this->controller->attach(
            new Request('POST', '/chefs/camps/courrier/' . $messageId . '/rattacher', [], $body, [], []),
            ['id' => (string) $messageId]
        );
    }

    public function testAMessageOutsideTheCampsListIsNeverFiled(): void
    {
        foreach ([$this->store($this->generalBox), $this->store($this->rentalBox), 999999] as $messageId) {
            $response = $this->attach($messageId);

            $location = $response->getHeaders()['Location'] ?? null;
            $this->assertSame('/chefs/camps/courrier', $location, (string) $messageId);
            $this->assertSame([], $this->messages->findLinksForMessage($messageId), (string) $messageId);
        }

        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM inbound_message_links')->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM event_log')->fetchColumn());
    }

    public function testAMessageOfTheCampsOwnBoxIsFiledAndJournalled(): void
    {
        $messageId = $this->store($this->campsBox);

        $response = $this->attach($messageId);

        $this->assertSame('/chefs/camps/sejours/' . $this->campId, $response->getHeaders()['Location'] ?? null);
        $this->assertCount(1, $this->messages->findLinksForMessage($messageId));
        $this->assertSame(
            'inbound_link_added',
            $this->pdo->query("SELECT event_type FROM event_log WHERE category = 'inbound_mail'")->fetchColumn()
        );
    }
}

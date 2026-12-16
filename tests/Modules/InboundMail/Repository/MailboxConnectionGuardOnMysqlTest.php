<?php

declare(strict_types=1);

namespace Tests\Modules\InboundMail\Repository;

use Core\Security\EncryptionService;
use Modules\InboundMail\Mailbox\ProviderType;
use Modules\InboundMail\Repository\InboundMailboxRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\UsesProductionEngine;

/**
 * The guarded write of a kept mailbox password (#1542 review), on the
 * engine production runs. MySQL and MariaDB report the rows an UPDATE
 * changed, not the rows it matched, so a save that changes nothing must
 * still be told apart from a row whose password was replaced meanwhile —
 * which SQLite, counting matched rows, can never show.
 */
#[Group('database')]
final class MailboxConnectionGuardOnMysqlTest extends TestCase
{
    use UsesProductionEngine;

    private const ADDRESS = 'contact@unite.be';

    public function testAGuardedSaveTellsAnUnchangedRowFromAReplacedPassword(): void
    {
        $mailboxes = new InboundMailboxRepository(
            $this->productionEngine(),
            new EncryptionService(str_repeat('a', 32), str_repeat('b', 32))
        );
        $id = $mailboxes->create(ProviderType::FAKE, 'imap.test', 993, 'ssl', self::ADDRESS, 'secret', ['INBOX'], true);
        $seen = $mailboxes->findWithPasswordCiphertext($id)[1] ?? null;
        self::assertNotNull($seen);

        // Twice: the second write changes nothing, whatever the clock says.
        $keep = fn (): bool
            => $mailboxes->updateConnection($id, 'imap.test', 993, 'ssl', self::ADDRESS, ['INBOX'], null, $seen);
        self::assertTrue($keep());
        self::assertTrue($keep());

        $mailboxes->updateConnection($id, 'imap.autre.test', 993, 'ssl', self::ADDRESS, ['INBOX'], 'autre');
        self::assertFalse($keep());
        self::assertSame('imap.autre.test', $mailboxes->findById($id)?->host);
        self::assertSame('autre', $mailboxes->findCredentials($id)?->password);
    }
}

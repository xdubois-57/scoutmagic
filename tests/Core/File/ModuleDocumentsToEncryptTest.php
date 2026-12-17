<?php

declare(strict_types=1);

namespace Tests\Core\File;

use Core\File\Task\EncryptStoredDocumentsHandler;
use Modules\Camps\Task\EncryptDocumentsHandler as CampsEncryptDocumentsHandler;
use Modules\InboundMail\Task\EncryptAttachmentsHandler as InboundEncryptAttachmentsHandler;
use Modules\MassMail\Task\EncryptAttachmentsHandler as MassMailEncryptAttachmentsHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Which files each module's migration of issue #1733 takes: the ones its
 * table points at, still in clear, once each even when two rows share one,
 * after the cursor. The rental module's, which leaves photos alone, has a
 * test of its own (Tests\Modules\Rental\Task\EncryptDocumentsHandlerTest).
 */
#[Group('database')]
final class ModuleDocumentsToEncryptTest extends TestCase
{
    /** @return iterable<string, array{EncryptStoredDocumentsHandler, string}> */
    public static function handlers(): iterable
    {
        yield 'camps' => [new CampsEncryptDocumentsHandler(), 'camp_documents'];
        yield 'mass_mail' => [new MassMailEncryptAttachmentsHandler(), 'mass_mail_attachments'];
        yield 'inbound_mail' => [new InboundEncryptAttachmentsHandler(), 'inbound_message_attachments'];
    }

    #[DataProvider('handlers')]
    public function testOnlyTheModulesFilesStillInClearAreTaken(EncryptStoredDocumentsHandler $handler, string $table): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE files (id INTEGER PRIMARY KEY AUTOINCREMENT, encrypted INTEGER NOT NULL DEFAULT 0)');
        foreach (['camp_documents', 'mass_mail_attachments', 'inbound_message_attachments'] as $name) {
            $pdo->exec("CREATE TABLE {$name} (id INTEGER PRIMARY KEY AUTOINCREMENT, file_id INTEGER)");
        }

        $first = $this->file($pdo, false);
        $encrypted = $this->file($pdo, true);
        $another = $this->file($pdo, false);
        $someoneElses = $this->file($pdo, false);
        // The table names come from the provider's fixed list; values are bound.
        $insert = $pdo->prepare("INSERT INTO {$table} (file_id) VALUES (?)");
        foreach ([$first, $first, $encrypted, $another] as $fileId) {
            $insert->execute([$fileId]);
        }
        $other = $table === 'camp_documents' ? 'mass_mail_attachments' : 'camp_documents';
        $pdo->prepare("INSERT INTO {$other} (file_id) VALUES (?)")->execute([$someoneElses]);

        self::assertSame([$first, $another], $this->selected($handler, $pdo, 0));
        self::assertSame([$another], $this->selected($handler, $pdo, $first));
        self::assertSame([$first], $this->selected($handler, $pdo, 0, 1), 'a batch is at most its limit');
    }

    /** @return list<int> */
    private function selected(EncryptStoredDocumentsHandler $handler, \PDO $pdo, int $after, int $limit = 50): array
    {
        /** @var list<int> */
        return (new \ReflectionMethod($handler, 'plainDocumentIdsAfter'))->invoke($handler, $pdo, $after, $limit);
    }

    private function file(\PDO $pdo, bool $encrypted): int
    {
        $pdo->prepare('INSERT INTO files (encrypted) VALUES (?)')->execute([$encrypted ? 1 : 0]);

        return (int) $pdo->lastInsertId();
    }
}

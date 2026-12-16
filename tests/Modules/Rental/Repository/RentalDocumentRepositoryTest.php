<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Modules\Rental\Repository;

use Modules\Rental\Audit\ActingAccount;
use Modules\Rental\Document\DocumentType;
use Modules\Rental\Repository\RentalDocumentRepository;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;
use Tests\Modules\Rental\RentalTestHelper;

/**
 * A document's source text that cannot be written (`saveText()`): the
 * transaction the method opened is closed behind it, and the caller
 * receives the database's own refusal — never a second error about the
 * clean-up.
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class RentalDocumentRepositoryTest extends TestCase
{
    private \PDO $pdo;
    private RentalDocumentRepository $repository;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        RentalTestHelper::createTables($this->pdo);
        $this->repository = new RentalDocumentRepository($this->pdo);

        // The first save inserts; only the second one takes the
        // transaction this class is about.
        $this->assertTrue($this->repository->saveText(1, DocumentType::CONTRACT, '<p>Version 1</p>'));
    }

    /**
     * An update the database refuses rolls back the transaction it opened:
     * the connection is not left inside it, and the text is the one before.
     */
    public function testARefusedUpdateLeavesNoTransactionOpenAndTheTextAsItWas(): void
    {
        $this->pdo->exec(
            "CREATE TRIGGER refuse_text_update BEFORE UPDATE ON rental_booking_document_texts
             BEGIN SELECT RAISE(ABORT, 'texte refusé'); END"
        );

        try {
            $this->repository->saveText(1, DocumentType::CONTRACT, '<p>Version 2</p>');
            $this->fail('a refused update must reach the caller');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('texte refusé', $e->getMessage());
        }

        $this->assertFalse($this->pdo->inTransaction(), 'the transaction saveText() opened is left open');
        $this->assertSame('<p>Version 1</p>', $this->repository->findText(1, DocumentType::CONTRACT));
    }

    /**
     * An engine that already rolled the transaction back itself — a
     * deadlock on MySQL, `RAISE(ROLLBACK)` here — leaves nothing for
     * `rollBack()` to do, and it throws. The caller still receives the
     * refusal that happened, not « There is no active transaction ».
     */
    public function testATransactionTheEngineAlreadyRolledBackStillReportsTheOriginalRefusal(): void
    {
        $this->pdo->exec(
            "CREATE TRIGGER abandon_text_update BEFORE UPDATE ON rental_booking_document_texts
             BEGIN SELECT RAISE(ROLLBACK, 'transaction abandonnée par le moteur'); END"
        );

        try {
            $this->repository->saveText(1, DocumentType::CONTRACT, '<p>Version 2</p>');
            $this->fail('a refused update must reach the caller');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('transaction abandonnée par le moteur', $e->getMessage());
        }

        $this->assertFalse($this->pdo->inTransaction());
        $this->assertSame('<p>Version 1</p>', $this->repository->findText(1, DocumentType::CONTRACT));
    }

    /**
     * A signed copy's review copy (#1532): kept on the copy with whether
     * Ghostscript drew it, and handed to the booking the copy moves to —
     * its `files` row is what the ownership checker reads.
     */
    /** A superadmin files a document as their account, never as a member (issue #1418). */
    public function testWithNoMemberTheDocumentNamesTheActingAccount(): void
    {
        $acting = new ActingAccount();
        $acting->actAs(9);
        $repository = new RentalDocumentRepository($this->pdo, $acting);

        $id = $repository->create(1, 1, DocumentType::SIGNED_COPY, 1, false, null, null);

        $statement = $this->pdo->prepare('SELECT created_by_account_id FROM rental_documents WHERE id = ?');
        $statement->execute([$id]);
        $this->assertSame(9, (int) $statement->fetchColumn());
    }

    public function testAReviewCopyIsKeptAndFollowsItsCopyToAnotherBooking(): void
    {
        $files = new \Core\File\FileRepository($this->pdo);
        $copyFile = $files->create('a.pdf', 'a.pdf', 'application/pdf', 8, 'identified', 'rental', null);
        $review = $files->create(
            'rental/documents/b.pdf',
            'copie-relue.pdf',
            'application/pdf',
            8,
            'identified',
            'rental',
            null,
            false,
            null,
            'rental_document',
            1
        );
        $id = $this->repository->create(1, $copyFile, DocumentType::SIGNED_COPY, 1, false, null, null);
        $this->assertNull($this->repository->findById($id)?->reviewFileId);

        $this->repository->setReview($id, $review, false);
        $kept = $this->repository->findById($id);
        $this->assertSame($review, $kept?->reviewFileId);
        $this->assertFalse($kept->reviewFlattened);
        $this->repository->setReview($id, $review, true);
        $this->assertTrue($this->repository->findById($id)?->reviewFlattened);

        $this->repository->moveToBooking($id, 2);

        $this->assertSame(2, $this->repository->findById($id)?->bookingId);
        $this->assertSame(2, $files->findById($review)?->ownerId);
        $this->assertNull($files->findById($copyFile)?->ownerId, 'the copy\'s own file is not this method\'s');
    }

    /**
     * A move whose second write is refused moves nothing: the copy stays on
     * its booking with its review file, rather than leaving the file owned
     * by the booking the copy left (#1532). Linking is held to the same rule.
     */
    public function testAMoveOrLinkWhoseReviewOwnerCannotFollowChangesNothing(): void
    {
        $files = new \Core\File\FileRepository($this->pdo);
        $copyFile = $files->create('a.pdf', 'a.pdf', 'application/pdf', 8, 'identified', 'rental', null);
        $review = $files->create(
            'rental/documents/b.pdf',
            'copie-relue.pdf',
            'application/pdf',
            8,
            'identified',
            'rental',
            null,
            false,
            null,
            'rental_document',
            1
        );
        $id = $this->repository->create(1, $copyFile, DocumentType::SIGNED_COPY, 1, false, null, null);
        $this->repository->setReview($id, $review, true);
        $other = $files->create(
            'rental/documents/c.pdf',
            'autre.pdf',
            'application/pdf',
            8,
            'identified',
            'rental',
            null,
            false,
            null,
            'rental_document',
            1
        );
        $this->pdo->exec(
            "CREATE TRIGGER refuse_owner BEFORE UPDATE OF owner_id ON files
             BEGIN SELECT RAISE(ABORT, 'propriétaire refusé'); END"
        );

        foreach ([
            'move' => fn() => $this->repository->moveToBooking($id, 2),
            'link' => fn() => $this->repository->setReview($id, $other, false),
        ] as $what => $write) {
            try {
                $write();
                $this->fail("the refused owner change was not reported ({$what})");
            } catch (\PDOException $e) {
                $this->assertStringContainsString('propriétaire refusé', $e->getMessage());
            }
            $this->assertFalse($this->pdo->inTransaction(), "{$what}: transaction left open");
        }

        $kept = $this->repository->findById($id);
        $this->assertSame(1, $kept?->bookingId, 'the copy did not move without its review file');
        $this->assertSame($review, $kept->reviewFileId, 'the refused link left the review copy as it was');
        $this->assertTrue($kept->reviewFlattened);
        $this->assertSame(1, $files->findById($review)?->ownerId);
    }
}

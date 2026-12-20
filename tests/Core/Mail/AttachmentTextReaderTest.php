<?php

declare(strict_types=1);

namespace Tests\Core\Mail;

use Core\File\EncryptedFileStorageService;
use Core\File\FileRepository;
use Core\File\StoredFileReader;
use Core\Security\EncryptionService;
use Core\Mail\AttachmentTextReader;
use Modules\InboundMail\Api\InboundAttachment;
use Modules\LlmConnector\Api\LlmConnectorInterface;
use Modules\LlmConnector\Api\LlmException;
use Modules\LlmConnector\Api\LlmRequest;
use Modules\LlmConnector\Api\LlmResponse;
use Modules\LlmConnector\Api\LlmTier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\DatabaseTestHelper;

/**
 * A booking is almost never written in the body of the e-mail that carries
 * it — the real ones are a one-word covering note and a PDF contract.
 *
 * @group database
 */
#[\PHPUnit\Framework\Attributes\Group('database')]
class AttachmentTextReaderTest extends TestCase
{
    private \PDO $pdo;
    private string $storagePath;
    private FileRepository $files;
    private AttachmentTextReader $reader;

    protected function setUp(): void
    {
        $this->pdo = DatabaseTestHelper::createTestDatabase();
        $this->storagePath = sys_get_temp_dir() . '/attachmenttext_' . uniqid();
        mkdir($this->storagePath . '/inbound', 0700, true);
        $this->files = new FileRepository($this->pdo);
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        $this->reader = new AttachmentTextReader(new StoredFileReader(
            $this->files,
            new EncryptedFileStorageService($this->files, $encryption, $this->storagePath),
            $this->storagePath
        ));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->storagePath . '/inbound/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->storagePath . '/inbound');
        @rmdir($this->storagePath);
    }

    public function testAContractsDatesComeOutOfThePdfAndNotOutOfTheBody(): void
    {
        $attachment = $this->store(
            'contrat.pdf',
            'application/pdf',
            (string) file_get_contents(dirname(__DIR__, 2) . '/fixtures/pdf/camp_booking_contract.pdf')
        );

        $text = $this->reader->read([$attachment]);

        $this->assertStringContainsString('Arrivee: 18-09-26', $text);
        $this->assertStringContainsString('LE GRAND PRE', $text);
    }

    public function testAPlainTextPartIsReadAsItIs(): void
    {
        $attachment = $this->store('note.txt', 'text/plain', 'Du 12 au 19 juillet 2028.');

        $this->assertSame('Du 12 au 19 juillet 2028.', $this->reader->read([$attachment]));
    }

    public function testWithoutAConnectorAScannedContractStillReadsAsNothing(): void
    {
        // §7.5 degradation: no connector, no transcription, and the same
        // silence this reader had before the OCR door existed.
        $attachment = $this->store('scan.jpg', 'image/jpeg', str_repeat('x', 60000));

        $this->assertSame('', $this->reader->read([$attachment]));
    }

    // ── The scanned contract: the model transcribes it ──────────────────

    public function testAPhotographedContractIsTranscribedByTheModel(): void
    {
        $attachment = $this->store('scan.jpg', 'image/jpeg', str_repeat('x', 60000));

        $text = $this->readerWith($this->llmTranscribing('Arrivee: 18-09-26 Depart: 20-09-26'))
            ->read([$attachment]);

        $this->assertSame('Arrivee: 18-09-26 Depart: 20-09-26', $text);
        $this->assertSame('image/jpeg', $this->asked[0]->attachments[0]['mime_type']);
        $this->assertStringContainsString('Transcris', $this->asked[0]->prompt);
    }

    public function testAScannedPdfIsRasterisedThenTranscribed(): void
    {
        // A photograph of a contract saved as a PDF: no text layer to try,
        // so the first page is rendered and the picture is what the model
        // reads — the same path a photographed receipt already takes.
        $attachment = $this->store('scan.pdf', 'application/pdf', 'not a real pdf, so no text layer');

        $text = $this->readerWith($this->llmTranscribing('Arrivee: 18-09-26 Depart: 20-09-26'))
            ->read([$attachment]);

        $this->assertSame('Arrivee: 18-09-26 Depart: 20-09-26', $text);
        $this->assertSame('image/jpeg', $this->asked[0]->attachments[0]['mime_type']);
    }

    public function testAPdfWithATextLayerNeverCostsATranscription(): void
    {
        // The expensive door is the last one, not the first.
        $attachment = $this->store(
            'contrat.pdf',
            'application/pdf',
            (string) file_get_contents(dirname(__DIR__, 2) . '/fixtures/pdf/camp_booking_contract.pdf')
        );

        $this->readerWith($this->llmTranscribing('jamais appelé'))->read([$attachment]);

        $this->assertSame([], $this->asked);
    }

    public function testOneReadableAttachmentSparesTheOtherItsTranscription(): void
    {
        // A message carrying a contract AND a scanned access plan: the
        // contract answers, so the plan is never sent anywhere.
        $contract = $this->store('note.txt', 'text/plain', 'Du 12 au 19 juillet 2028.');
        $scan = $this->store('plan.jpg', 'image/jpeg', str_repeat('x', 60000));

        $text = $this->readerWith($this->llmTranscribing('plan'))->read([$contract, $scan]);

        $this->assertSame('Du 12 au 19 juillet 2028.', $text);
        $this->assertSame([], $this->asked);
    }

    public function testAtMostOneTranscriptionPerMessage(): void
    {
        $scans = [];
        foreach (range(1, 3) as $n) {
            $scans[] = $this->store("scan{$n}.jpg", 'image/jpeg', str_repeat('x', 60000));
        }

        $this->readerWith($this->llmTranscribing('page'))->read($scans);

        $this->assertCount(AttachmentTextReader::MAX_OCR_CALLS, $this->asked);
    }

    public function testASignatureLogoIsNeverWorthATranscription(): void
    {
        // Almost every message carries one, there is nothing written on it,
        // and without the size floor each would buy itself a provider call.
        $logo = $this->store('signature.png', 'image/png', str_repeat('x', 4000));

        $this->assertSame('', $this->readerWith($this->llmTranscribing('logo'))->read([$logo]));
        $this->assertSame([], $this->asked);
    }

    public function testAProviderThatIsDownCostsTheStayAndNothingElse(): void
    {
        $attachment = $this->store('scan.jpg', 'image/jpeg', str_repeat('x', 60000));

        $llm = $this->createStub(LlmConnectorInterface::class);
        $llm->method('isTierAvailable')->willReturn(true);
        $llm->method('complete')->willThrowException(new LlmException('provider down'));

        $this->assertSame('', $this->readerWith($llm)->read([$attachment]));
    }

    // ── « rien à lire » is not « je n'ai pas pu lire » (#172) ───────────

    /**
     * The distinction the whole of #172 hangs on.
     *
     * Empty text is what a provider outage and an empty envelope both look
     * like from outside, and the deferred pass reads each message once for
     * ever — so a booking contract read on the provider's bad minute was
     * marked « aucune période de séjour lisible » permanently, on a
     * document whose dates the identical reading found the moment a chief
     * pressed the button by hand.
     */
    public function testAProviderThatIsDownSaysTheReadingFailed(): void
    {
        $attachment = $this->store('scan.jpg', 'image/jpeg', str_repeat('x', 60000));

        $llm = $this->createStub(LlmConnectorInterface::class);
        $llm->method('isTierAvailable')->willReturn(true);
        $llm->method('complete')->willThrowException(new LlmException('provider down'));

        $reader = $this->readerWith($llm);
        $reader->read([$attachment]);

        $this->assertTrue($reader->readingFailed());
    }

    /**
     * The other side, and the one that keeps the retry from becoming a
     * loop: a model that looked at the picture and found nothing written
     * on it has ANSWERED. Reading it again costs another provider call for
     * the same empty string, every hour, for as long as the mailbox lives.
     */
    public function testAModelThatFoundNothingHasStillAnswered(): void
    {
        $attachment = $this->store('scan.jpg', 'image/jpeg', str_repeat('x', 60000));

        $reader = $this->readerWith($this->llmTranscribing(''));
        $this->assertSame('', $reader->read([$attachment]));

        $this->assertFalse($reader->readingFailed());
    }

    /**
     * No connector is a configuration, not an outage. Retrying it would
     * spend every message's budget on an installation that has simply
     * never had an OCR model, and change nothing at the end of it.
     */
    public function testNoConnectorIsNotAFailedReading(): void
    {
        $attachment = $this->store('scan.jpg', 'image/jpeg', str_repeat('x', 60000));

        $this->reader->read([$attachment]);

        $this->assertFalse($this->reader->readingFailed());
    }

    /**
     * The flag is about the LAST read. The deferred pass runs a batch
     * through one reader, and a failure on the first message must not
     * follow the second one out of the loop.
     */
    public function testTheFlagBelongsToTheReadJustDone(): void
    {
        $scan = $this->store('scan.jpg', 'image/jpeg', str_repeat('x', 60000));
        $note = $this->store('note.txt', 'text/plain', 'Du 12 au 19 juillet 2028.');

        $llm = $this->createStub(LlmConnectorInterface::class);
        $llm->method('isTierAvailable')->willReturn(true);
        $llm->method('complete')->willThrowException(new LlmException('provider down'));
        $reader = $this->readerWith($llm);

        $reader->read([$scan]);
        $this->assertTrue($reader->readingFailed());

        $reader->read([$note]);
        $this->assertFalse($reader->readingFailed(), 'the next message must not inherit the last one\'s outage');
    }

    /**
     * #1835: a spent daily budget is neither an outage nor a document that
     * says nothing. The reader remembers WHEN the budget comes back so the
     * message can be asked for again then, stops at the first refusal (the
     * following attachments would be refused too), and forgets it on the
     * next read.
     */
    public function testASpentDailyBudgetIsDeferredToTomorrowAndStopsTheReading(): void
    {
        $first = $this->store('a.jpg', 'image/jpeg', str_repeat('x', 60000));
        $second = $this->store('b.jpg', 'image/jpeg', str_repeat('y', 60000));
        $tomorrow = new \DateTimeImmutable('tomorrow');

        $llm = $this->createMock(LlmConnectorInterface::class);
        $llm->method('isTierAvailable')->willReturn(true);
        $llm->expects($this->once())->method('complete')
            ->willThrowException(LlmException::dailyBudgetReached($tomorrow));

        $reader = $this->readerWith($llm);
        $reader->read([$first, $second]);

        $this->assertTrue($reader->readingFailed());
        $this->assertEquals($tomorrow, $reader->deferredUntil());

        $reader->read([$this->store('note.txt', 'text/plain', 'Du 12 au 19 juillet 2028.')]);
        $this->assertNull($reader->deferredUntil(), 'the next message must not inherit the last one\'s deferral');
    }

    public function testAnOrdinaryOutageCarriesNoDeferral(): void
    {
        $llm = $this->createStub(LlmConnectorInterface::class);
        $llm->method('isTierAvailable')->willReturn(true);
        $llm->method('complete')->willThrowException(new LlmException('provider down'));

        $reader = $this->readerWith($llm);
        $reader->read([$this->store('scan.jpg', 'image/jpeg', str_repeat('x', 60000))]);

        $this->assertTrue($reader->readingFailed());
        $this->assertNull($reader->deferredUntil());
    }

    public function testAConnectorWithNoModelForTheJobIsNotAsked(): void
    {
        $attachment = $this->store('scan.jpg', 'image/jpeg', str_repeat('x', 60000));

        $llm = $this->createStub(LlmConnectorInterface::class);
        $llm->method('isTierAvailable')->willReturn(false);
        $llm->method('complete')->willReturnCallback(function (LlmRequest $request): LlmResponse {
            $this->asked[] = $request;

            return new LlmResponse('', null, 0, 0);
        });

        $this->assertSame('', $this->readerWith($llm)->read([$attachment]));
        $this->assertSame([], $this->asked);
    }

    public static function scannedDocuments(): iterable
    {
        yield 'photograph' => ['scan.jpg', 'image/jpeg', str_repeat('x', 60000)];
        yield 'scanned PDF' => ['scan.pdf', 'application/pdf', 'no embedded text'];
    }

    #[DataProvider('scannedDocuments')]
    public function testCheapModelAloneDoesNotAttemptTranscription(string $name, string $mime, string $bytes): void
    {
        $attachment = $this->store($name, $mime, $bytes);
        $llm = $this->createStub(LlmConnectorInterface::class);
        $llm->method('isTierAvailable')->willReturnCallback(
            static fn (LlmTier $tier): bool => $tier === LlmTier::CHEAP
        );
        $llm->method('complete')->willReturnCallback(function (LlmRequest $request): LlmResponse {
            $this->asked[] = $request;
            throw LlmException::noModel(LlmTier::OCR);
        });
        $rasterizer = new class extends \Core\File\PdfRasterizer {
            public int $calls = 0;
            public function firstPageToJpeg(string $pdfContent, array $context = []): ?string
            {
                $this->calls++;
                return 'jpeg-bytes';
            }
        };
        $reader = $this->readerWith($llm, $rasterizer);
        $reader->read([$attachment]);

        self::assertSame([0, [], false], [
            $rasterizer->calls,
            array_map(static fn (LlmRequest $request): string => $request->tier->value, $this->asked),
            $reader->readingFailed(),
        ]);
    }

    /**
     * **The mail of issue #1901.** A PDF with no text whose page draws
     * without end: the render is abandoned at its limit, the model is never
     * asked, the reading is reported as failed (an installation having a bad
     * moment, not a document saying nothing) — and the call returns, which
     * is what lets the pass go on to the tasks behind it.
     */
    public function testAPdfThatKeepsGhostscriptBusyEndsTheReadingWithoutCallingTheModel(): void
    {
        $rasterizer = new \Core\File\PdfRasterizer(null, 2);
        if (!$rasterizer->isBounded()) {
            $this->markTestSkipped('imagick, Ghostscript and a working timeout are required.');
        }
        $attachment = $this->store('piege.pdf', 'application/pdf', \Tests\Support\FanOutPdf::build(40));
        $llm = $this->createStub(LlmConnectorInterface::class);
        $llm->method('isTierAvailable')->willReturn(true);
        $llm->method('complete')->willReturnCallback(function (LlmRequest $request): LlmResponse {
            $this->asked[] = $request;
            return new LlmResponse('texte', null, 100, 10);
        });
        $reader = $this->readerWith($llm, $rasterizer);

        $started = microtime(true);
        $texts = $reader->readEach([$attachment]);

        self::assertSame([[], [], true], [$texts, $this->asked, $reader->readingFailed()]);
        self::assertLessThan(10, microtime(true) - $started);
    }

    /** The journal line of a refused PDF names the message and the attachment, not the file. */
    public function testTheRasterizerIsToldWhichMessageAndAttachmentItIsReading(): void
    {
        $attachment = $this->store('scan.pdf', 'application/pdf', 'no text layer');
        $llm = $this->createStub(LlmConnectorInterface::class);
        $llm->method('isTierAvailable')->willReturn(true);
        $llm->method('complete')->willReturn(new LlmResponse('texte', null, 100, 10));
        $rasterizer = new class extends \Core\File\PdfRasterizer {
            /** @var array<string, int|string> */
            public array $received = [];
            public function firstPageToJpeg(string $pdfContent, array $context = []): ?string
            {
                $this->received = $context;
                return 'jpeg-bytes';
            }
        };

        $this->readerWith($llm, $rasterizer)->readEach([$attachment]);

        self::assertSame(
            ['message_id' => $attachment->messageId, 'attachment_id' => $attachment->id],
            $rasterizer->received
        );
    }

    public function testATranscriptionIsBounded(): void
    {
        $attachment = $this->store('scan.jpg', 'image/jpeg', str_repeat('x', 60000));

        $text = $this->readerWith($this->llmTranscribing(str_repeat('a', AttachmentTextReader::MAX_OCR_CHARS * 2)))
            ->read([$attachment]);

        $this->assertSame(AttachmentTextReader::MAX_OCR_CHARS, mb_strlen($text));
    }

    public function testAHugeAttachmentIsNotEvenFetched(): void
    {
        $attachment = new InboundAttachment(
            1,
            1,
            9999,
            'annexes.pdf',
            'application/pdf',
            AttachmentTextReader::MAX_FILE_BYTES + 1,
            'hash'
        );

        // File id 9999 does not exist: reaching the disk at all would be
        // the bug, and the size check is what stops it.
        $this->assertSame('', $this->reader->read([$attachment]));
    }

    public function testOnlyTheFirstFewAttachmentsAreRead(): void
    {
        $attachments = [];
        foreach (range(1, AttachmentTextReader::MAX_ATTACHMENTS + 2) as $n) {
            $attachments[] = $this->store("piece{$n}.txt", 'text/plain', "piece {$n}");
        }

        $text = $this->reader->read($attachments);

        $this->assertStringContainsString('piece 1', $text);
        $this->assertStringNotContainsString(
            'piece ' . (AttachmentTextReader::MAX_ATTACHMENTS + 1),
            $text
        );
    }

    public function testTheTextHandedBackIsBounded(): void
    {
        $attachment = $this->store('long.txt', 'text/plain', str_repeat('a', AttachmentTextReader::MAX_CHARS * 2));

        $this->assertSame(AttachmentTextReader::MAX_CHARS, mb_strlen($this->reader->read([$attachment])));
    }

    public function testAMissingFileIsNotAnError(): void
    {
        $attachment = $this->store('parti.pdf', 'application/pdf', 'x');
        @unlink($this->storagePath . '/inbound/parti.pdf');

        $this->assertSame('', $this->reader->read([$attachment]));
    }

    public function testAMessageWithNoAttachmentsReadsAsNothing(): void
    {
        $this->assertSame('', $this->reader->read([]));
    }

    // ── One text per attachment (finance, #1342) ─────────────────────

    public function testEachAttachmentKeepsItsOwnText(): void
    {
        $receipt = $this->store(
            'ticket.pdf',
            'application/pdf',
            (string) file_get_contents(dirname(__DIR__, 2) . '/fixtures/pdf/text_receipt.pdf')
        );
        $note = $this->store('note.txt', 'text/plain', 'Merci pour les courses.');

        $texts = $this->reader->readEach([$receipt, $note]);

        $this->assertStringContainsString('Total: 42.50 EUR', $texts[$receipt->id]);
        $this->assertSame('Merci pour les courses.', $texts[$note->id]);
    }

    /**
     * A text attachment says nothing about a different document: the
     * photographed ticket next to a PDF of conditions is still transcribed —
     * which read() deliberately does not do.
     */
    public function testAPictureIsTranscribedEvenWhenAnotherAttachmentHadText(): void
    {
        $note = $this->store('conditions.txt', 'text/plain', 'Conditions générales.');
        $photo = $this->store('ticket.jpg', 'image/jpeg', str_repeat('x', 60000));

        $texts = $this->readerWith($this->llmTranscribing('TOTAL 12,50'))->readEach([$note, $photo]);

        $this->assertSame('TOTAL 12,50', $texts[$photo->id]);
        $this->assertCount(1, $this->asked);
    }

    public function testStillOneTranscriptionPerMessageWhenReadOneByOne(): void
    {
        $scans = [];
        foreach (range(1, 3) as $n) {
            $scans[] = $this->store("ticket{$n}.jpg", 'image/jpeg', str_repeat('x', 60000));
        }

        $texts = $this->readerWith($this->llmTranscribing('TOTAL 12,50'))->readEach($scans);

        $this->assertCount(AttachmentTextReader::MAX_OCR_CALLS, $this->asked);
        $this->assertSame([$scans[0]->id], array_keys($texts));
    }

    public function testASignatureLogoIsNotReadOneByOneEither(): void
    {
        $logo = $this->store('logo.png', 'image/png', str_repeat('x', 4000));

        $this->assertSame([], $this->readerWith($this->llmTranscribing('jamais appelé'))->readEach([$logo]));
        $this->assertSame([], $this->asked);
    }

    public function testAFailedTranscriptionIsSaidOnTheOneByOneReadingToo(): void
    {
        $llm = $this->createStub(LlmConnectorInterface::class);
        $llm->method('isTierAvailable')->willReturn(true);
        $llm->method('complete')->willThrowException(new LlmException('panne'));
        $photo = $this->store('ticket.jpg', 'image/jpeg', str_repeat('x', 60000));
        $reader = $this->readerWith($llm);

        $this->assertSame([], $reader->readEach([$photo]));
        $this->assertTrue($reader->readingFailed());
    }

    /** @var list<LlmRequest> */
    private array $asked = [];

    /** A connector that answers one transcription, and remembers what it was asked. */
    private function llmTranscribing(string $text): LlmConnectorInterface
    {
        $llm = $this->createStub(LlmConnectorInterface::class);
        $llm->method('isTierAvailable')->willReturn(true);
        $llm->method('complete')->willReturnCallback(
            function (LlmRequest $request) use ($text): LlmResponse {
                $this->asked[] = $request;

                return new LlmResponse($text, null, 100, 10);
            }
        );

        return $llm;
    }

    private function readerWith(
        LlmConnectorInterface $llm,
        ?\Core\File\PdfRasterizer $rasterizer = null
    ): AttachmentTextReader
    {
        $encryption = new EncryptionService(str_repeat('a', 32), str_repeat('b', 32));

        return new AttachmentTextReader(
            new StoredFileReader(
                $this->files,
                new EncryptedFileStorageService($this->files, $encryption, $this->storagePath),
                $this->storagePath
            ),
            null,
            $llm,
            // A rasterizer that always answers, so these tests are about
            // the decision to transcribe rather than about Ghostscript
            // being installed.
            $rasterizer ?? new class extends \Core\File\PdfRasterizer {
                public function firstPageToJpeg(string $pdfContent, array $context = []): ?string
                {
                    return 'jpeg-bytes';
                }
            }
        );
    }

    private function store(string $name, string $mimeType, string $bytes): InboundAttachment
    {
        file_put_contents($this->storagePath . '/inbound/' . $name, $bytes);
        $fileId = $this->files->create(
            'inbound/' . $name,
            $name,
            $mimeType,
            strlen($bytes),
            'chief',
            'inbound_mail',
            null,
            false
        );

        return new InboundAttachment(
            $fileId,
            1,
            $fileId,
            $name,
            $mimeType,
            strlen($bytes),
            hash('sha256', $bytes)
        );
    }
}

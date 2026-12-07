<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Tests\Core\Support\Ticket;

use Core\Support\Ticket\ReceiverFailure;
use Core\Support\Ticket\SupportArchiveSender;
use Core\Support\Ticket\SupportFailureMessage;
use Core\Support\Ticket\SupportTicketResult;
use Core\Support\Ticket\SupportTicketSender;
use Modules\SupportDashboard\Service\TicketArchiveIntakeService;
use Modules\SupportDashboard\Service\TicketIntakeResult;
use PHPUnit\Framework\TestCase;

/**
 * Issue #1493: one message per reason — « vérifiez la catégorie » for every
 * refusal and « injoignable » for every non-2xx told the administrator to
 * change the one field that was fine, or to retry what could not work.
 */
final class SupportFailureMessageTest extends TestCase
{
    /**
     * The receiver's refusals are constants of the support_dashboard module,
     * which core cannot depend on: the closed list core holds is copied. This
     * keeps the two in step, so a reason added there is not silently read as
     * « motif inconnu » here.
     */
    public function testTheClosedListCoversEveryReasonTheReceiverCanName(): void
    {
        $named = [];
        foreach ([TicketIntakeResult::class, TicketArchiveIntakeService::class] as $class) {
            foreach ((new \ReflectionClass($class))->getConstants() as $name => $value) {
                if (str_starts_with($name, 'REJECT_') && is_string($value)) {
                    $named[] = $value;
                }
            }
        }

        $this->assertNotEmpty($named);
        foreach (array_unique($named) as $reason) {
            $this->assertContains($reason, ReceiverFailure::RECEIVER_REASONS, "{$reason} is missing from the closed list");
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function everyTicketReasonProvider(): array
    {
        $cases = [];
        foreach (ReceiverFailure::RECEIVER_REASONS as $reason) {
            $cases[$reason] = [$reason];
        }

        return $cases;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('everyTicketReasonProvider')]
    public function testEveryReasonTheReceiverNamesHasItsOwnTicketSentence(string $reason): void
    {
        $refused = SupportFailureMessage::forTicket(
            SupportTicketResult::failed(SupportTicketSender::FAILURE_REFUSED, $reason, 200)
        );
        $unknown = SupportFailureMessage::forTicket(
            SupportTicketResult::failed(SupportTicketSender::FAILURE_REFUSED, ReceiverFailure::REASON_OTHER, 200)
        );

        // The archive-only reasons (the ticket route never answers them)
        // legitimately fall back to the generic refusal.
        if (!str_starts_with($reason, 'archive_') && $reason !== 'unknown_ticket') {
            $this->assertNotSame($unknown, $refused, "« {$reason} » reads like an unknown reason");
        }
        $this->assertStringNotContainsString('catégorie, puis', $unknown);
    }

    public function testOnlyAMissingCategoryIsAboutTheCategory(): void
    {
        $category = SupportFailureMessage::forTicket(
            SupportTicketResult::failed(SupportTicketSender::FAILURE_REFUSED, 'unknown_category', 200)
        );
        $malformed = SupportFailureMessage::forTicket(
            SupportTicketResult::failed(SupportTicketSender::FAILURE_REFUSED, 'malformed_payload', 200)
        );

        $this->assertStringContainsString('catégorie', $category);
        $this->assertStringNotContainsString('catégorie', $malformed);
        $this->assertStringContainsString('adresse de contact', $malformed);
    }

    public function testAnAccessRefusalAndAMissingReceiverAreNotTheSameAsUnreachable(): void
    {
        $denied = SupportFailureMessage::forTicket(SupportTicketResult::failed(ReceiverFailure::ACCESS_DENIED, null, 403));
        $missing = SupportFailureMessage::forTicket(SupportTicketResult::failed(ReceiverFailure::NOT_FOUND, null, 404));
        $silent = SupportFailureMessage::forTicket(SupportTicketResult::failed(ReceiverFailure::UNREACHABLE));

        $this->assertStringContainsString('HTTP 403', $denied);
        $this->assertStringContainsString('réessayer ne changera rien', $denied);
        $this->assertStringContainsString('HTTP 404', $missing);
        $this->assertStringContainsString('module', $missing);
        $this->assertStringContainsString('injoignable', $silent);
        $this->assertStringNotContainsString('injoignable', $denied);
        $this->assertStringNotContainsString('injoignable', $missing);
    }

    public function testABadContactAddressSaysSo(): void
    {
        $message = SupportFailureMessage::forTicket(
            SupportTicketResult::failed(SupportTicketSender::FAILURE_INVALID_CONTACT)
        );

        $this->assertStringContainsString('adresse e-mail de contact', $message);
    }

    public function testAnArchiveRefusalNamesItsReasonAndKeepsTheTicketIntact(): void
    {
        foreach (['archive_too_large', 'archive_empty', 'archive_already_received', 'archive_storage_full', 'unknown_ticket'] as $reason) {
            $message = SupportFailureMessage::forArchive(
                SupportTicketResult::failed(SupportArchiveSender::FAILURE_REFUSED, $reason, 200)
            );

            $this->assertStringContainsString('Le ticket est intact.', $message);
            $this->assertNotSame(
                SupportFailureMessage::forArchive(
                    SupportTicketResult::failed(SupportArchiveSender::FAILURE_REFUSED, ReceiverFailure::REASON_OTHER, 200)
                ),
                $message,
                $reason
            );
        }
    }

    public function testAnArchiveSentToAMissingReceiverIsNotCalledUnreachable(): void
    {
        $message = SupportFailureMessage::forArchive(SupportTicketResult::failed(ReceiverFailure::NOT_FOUND, null, 404));

        $this->assertStringContainsString('HTTP 404', $message);
        $this->assertStringNotContainsString('injoignable', $message);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Modules\Rental\Booking;

use Core\Security\SessionStore;
use Modules\Rental\Booking\RentalBooking;
use Modules\Rental\Booking\RequestReceipt;
use PHPUnit\Framework\TestCase;

/** What the browser keeps of a request it sent (issue #2024). */
final class RequestReceiptTest extends TestCase
{
    protected function setUp(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    private function booking(): RentalBooking
    {
        $booking = (new \ReflectionClass(RentalBooking::class))->newInstanceWithoutConstructor();
        foreach (['id' => 77, 'assetId' => 5, 'reference' => 'LOC-ABC234', 'renterEmail' => 'a@example.org'] as $k => $v) {
            (new \ReflectionProperty(RentalBooking::class, $k))->setValue($booking, $v);
        }

        return $booking;
    }

    public function testItIsReadAgainForItsOwnAssetOnly(): void
    {
        RequestReceipt::remember($this->booking(), true, 1000);

        $expected = ['reference' => 'LOC-ABC234', 'email' => 'a@example.org', 'acknowledged' => true];
        $this->assertSame($expected, RequestReceipt::read(5, 1001));
        $this->assertSame($expected, RequestReceipt::read(5, 1002));
        $this->assertNull(RequestReceipt::read(6, 1002));
    }

    public function testItExpiresAndIsThenForgotten(): void
    {
        RequestReceipt::remember($this->booking(), false, 1000);

        $this->assertFalse(RequestReceipt::read(5, 2800)['acknowledged'] ?? null);
        $this->assertNull(RequestReceipt::read(5, 2801));
        $this->assertNull(RequestReceipt::read(5, 1001));
    }

    public function testNothingRememberedReadsAsNull(): void
    {
        $this->assertNull(RequestReceipt::read(5));
        SessionStore::set('_rental_request_receipt', 'garbage');
        $this->assertNull(RequestReceipt::read(5));
    }
}

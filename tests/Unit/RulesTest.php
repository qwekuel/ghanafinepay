<?php
declare(strict_types=1);
namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class RulesTest extends TestCase
{
    public function testPlatesAreNormalisedAndClassified(): void
    {
        self::assertSame('GT-1234-22', normalize_plate('gt 1234 22'));
        self::assertSame('standard', plate_kind('GT-1234-22'));
        self::assertSame('dealer', plate_kind(normalize_plate('dv1045')));
        self::assertNull(plate_kind('TG-4521-AB'));
        self::assertSame('foreign', plate_kind('TG-4521-AB', true));
    }

    public function testCameraLadder(): void
    {
        self::assertSame([120, 120, 120, 180, 240], array_map('camera_fine', [1, 2, 3, 4, 5]));
        self::assertSame('COURT', camera_fine(6)['action']);
    }

    public function testOverdueStartsAsSoonAsTheDeadlinePasses(): void
    {
        $fine = ['fine_status' => 'UNPAID', 'due_date' => '2026-01-15 12:00:00'];
        self::assertFalse(is_overdue($fine, '2026-01-15 11:59:00'));
        self::assertTrue(is_overdue($fine, '2026-01-15 12:01:00'));
    }

    /** TC-02 (Paystack) */
    public function testPaystackAmountAndCurrencyMustMatch(): void
    {
        self::assertTrue(paystack_amount_ok(['currency' => 'GHS', 'amount' => 20000], '200.00'));
        self::assertFalse(paystack_amount_ok(['currency' => 'GHS', 'amount' => 5000], '200.00'));
        self::assertFalse(paystack_amount_ok(['currency' => 'NGN', 'amount' => 20000], '200.00'));
    }

    public function testLivePaystackKeysAreRefused(): void
    {
        $old = getenv('PAYSTACK_SECRET_KEY');
        putenv('PAYSTACK_SECRET_KEY=sk_live_example');
        try {
            $this->expectException(\RuntimeException::class);
            paystack_secret();
        } finally {
            putenv("PAYSTACK_SECRET_KEY=$old");
        }
    }
}

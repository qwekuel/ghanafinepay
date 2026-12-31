<?php
declare(strict_types=1);
namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class SecurityTest extends TestCase
{
    public function testGhanaNumbersHaveOneForm(): void
    {
        self::assertSame('0242222222', normalize_phone('+233 24 222 2222'));
        self::assertSame('+22890123456', normalize_phone('+228 90-12-34-56'));
    }

    public function testAuthenticatorCodesMatchTheStandard(): void
    {
        // RFC 6238 test secret "12345678901234567890" at time 59
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
        self::assertSame('287082', totp_code($secret, 1));
        self::assertSame(1, totp_match($secret, '287082', 59));
        self::assertNull(totp_match($secret, '000000', 59));
    }

    public function testWeakPasswordsAreRefused(): void
    {
        self::assertNotNull(password_problem('123456'));
        self::assertNotNull(password_problem('abcdefgh'));
        self::assertNull(password_problem('river2026boat'));
    }
}

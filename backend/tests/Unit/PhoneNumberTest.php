<?php

namespace Tests\Unit;

use App\Support\PhoneNumber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PhoneNumberTest extends TestCase
{
    #[DataProvider('validPhones')]
    public function test_valid_iranian_mobile_numbers_are_accepted(string $input, string $expected): void
    {
        $this->assertTrue(PhoneNumber::isValid($input));
        $this->assertSame($expected, PhoneNumber::normalize($input));
    }

    public static function validPhones(): array
    {
        return [
            'local' => ['09123456789', '09123456789'],
            'international plus' => ['+989123456789', '09123456789'],
            'international zero zero' => ['00989123456789', '09123456789'],
            'spaces and dashes' => ['+98 912-345-6789', '09123456789'],
            'persian digits' => ['۰۹۱۲۳۴۵۶۷۸۹', '09123456789'],
            'arabic digits' => ['٠٩١٢٣٤٥٦٧٨٩', '09123456789'],
        ];
    }

    #[DataProvider('invalidPhones')]
    public function test_invalid_phone_numbers_are_rejected(?string $input): void
    {
        $this->assertFalse(PhoneNumber::isValid($input));
    }

    public static function invalidPhones(): array
    {
        return [
            'landline' => ['08123456789'],
            'too short' => ['0912345678'],
            'too long' => ['091234567890'],
            'does not start with 09' => ['19123456789'],
            'letters' => ['09abcdefghi'],
            'empty' => [''],
            'null' => [null],
        ];
    }
}

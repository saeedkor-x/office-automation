<?php

namespace App\Support;

final class PhoneNumber
{
    /**
     * Persian and Arabic-Indic digits mapped to ASCII digits.
     *
     * @var array<string, string>
     */
    private const DIGIT_MAP = [
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
    ];

    public static function normalize(?string $value): string
    {
        $value = trim((string) $value);
        $value = strtr($value, self::DIGIT_MAP);
        $value = preg_replace('/[\s\-()]+/u', '', $value) ?? '';

        if (str_starts_with($value, '+98')) {
            $value = '0'.substr($value, 3);
        } elseif (str_starts_with($value, '0098')) {
            $value = '0'.substr($value, 4);
        }

        return $value;
    }

    public static function isValid(?string $value): bool
    {
        return preg_match('/^09\d{9}$/', self::normalize($value)) === 1;
    }
}

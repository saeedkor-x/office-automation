<?php

declare(strict_types=1);

namespace App\Services\Tickets;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

final class RequestFingerprint
{
    public static function fileGroups(array $uploads): array
    {
        return array_map(fn ($files) => is_array($files) ? $files : [$files], $uploads);
    }

    public static function make(array $input): string
    {
        return hash('sha256', json_encode(self::normalize($input), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    private static function normalize(mixed $value): mixed
    {
        if ($value instanceof UploadedFile) {
            if (! $value->isValid() || ! is_readable($value->getPathname())) {
                throw ValidationException::withMessages(['files' => 'بارگذاری فایل کامل نشد.']);
            }

            return [$value->getClientOriginalName(), $value->getMimeType(), $value->getSize(), hash_file('sha256', $value->getPathname())];
        }
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::normalize(...), $value);
    }
}

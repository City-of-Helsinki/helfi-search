<?php

declare(strict_types=1);

namespace App\SearchQuery;

final class PersonalDataFilter
{
    private const array PATTERNS = [
        'email' => '/@/u',
        'personal_identity_code' => '/\b\d{6}[-+ABCDEFUVWXY]\d{3}[0-9A-Y]\b/iu',
        'number' => '/\d(?:[\s\-().\/]*\d){5,}/u',
    ];

    public static function match(string $query): ?string
    {
        foreach (self::PATTERNS as $name => $pattern) {
            if (preg_match($pattern, $query)) {
                return $name;
            }
        }

        return null;
    }
}

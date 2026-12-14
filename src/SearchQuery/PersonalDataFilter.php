<?php

declare(strict_types=1);

namespace App\SearchQuery;

final class PersonalDataFilter
{
    private const array PATTERNS = [
        'email' => '/@/u',
        'personal_identity_code' => '/\b\d{6}[-+ABCDEFUVWXY\s]\d{3}[0-9A-Y]\b/iu',
        'number' => '/\d(?:[\s\-()]*\d){5,}/u',
    ];

    private const string DATES = '/\b(?:19|20)\d{2}(?:-\d{1,2}-\d{1,2}|(?:\s*[-–]\s*|\s+)(?:19|20)\d{2})\b/u';

    public static function match(string $query): ?string
    {
        foreach ([$query, QueryNormalizer::normalize($query)] as $text) {
            $text = (string) preg_replace(self::DATES, ' ', $text);
            foreach (self::PATTERNS as $name => $pattern) {
                if (preg_match($pattern, $text)) {
                    return $name;
                }
            }
        }

        return null;
    }
}

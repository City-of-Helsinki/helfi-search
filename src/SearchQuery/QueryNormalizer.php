<?php

declare(strict_types=1);

namespace App\SearchQuery;

final class QueryNormalizer
{
    public static function normalize(string $query): string
    {
        $normalized = \Normalizer::normalize($query, \Normalizer::FORM_KC);
        $query = mb_strtolower(is_string($normalized) ? $normalized : $query);
        $query = (string) preg_replace(
            '/(?<![\p{L}\p{N}])[\p{P}\p{S}]+|[\p{P}\p{S}]+(?![\p{L}\p{N}])/u',
            ' ',
            $query,
        );

        return trim((string) preg_replace('/[\s\p{Z}\p{C}]+/u', ' ', $query));
    }
}

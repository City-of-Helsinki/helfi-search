<?php

declare(strict_types=1);

namespace App\Tests\Unit\SearchQuery;

use App\SearchQuery\PersonalDataFilter;
use App\SearchQuery\QueryNormalizer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(QueryNormalizer::class)]
#[CoversClass(PersonalDataFilter::class)]
final class QueryFilteringTest extends TestCase
{
    #[DataProvider('normalizeData')]
    public function testNormalize(string $query, string $expected): void
    {
        $this->assertSame($expected, QueryNormalizer::normalize($query));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function normalizeData(): array
    {
        return [
            'case and whitespace' => ["  Miten   haen\tESIOPETUSPAIKKAA  ", 'miten haen esiopetuspaikkaa'],
            'punctuation at word edges' => ['"Esiopetus?!" (haku)', 'esiopetus haku'],
            'punctuation inside words' => ['covid-19 rokotus, e-kirjasto', 'covid-19 rokotus e-kirjasto'],
            'scandinavian letters' => ['Ääni Öljy Åbo', 'ääni öljy åbo'],
            'decomposed letters' => ["A\u{0308}a\u{0308}nestys", 'äänestys'],
            'full-width' => ['ＯｍａＳｔａｄｉ', 'omastadi'],
            'non-breaking space' => ["kirjasto\u{00A0}kortti", 'kirjasto kortti'],
            'only punctuation' => ['?!...', ''],
        ];
    }

    #[DataProvider('personalData')]
    public function testFindsPersonalData(string $query, ?string $expected): void
    {
        $this->assertSame($expected, PersonalDataFilter::match($query));
    }

    /**
     * @return array<string, array{string, string|null}>
     */
    public static function personalData(): array
    {
        return [
            'topic' => ['Miten haen esiopetuspaikkaa?', null],
            'postal code' => ['kirjasto 00100', null],
            'year' => ['kesätyöt 2026', null],
            'date' => ['aukioloajat 24.12.2026', null],
            'date with slashes' => ['jätehuolto 24/12/2026', null],
            'ISO date' => ['tapahtumat 2026-12-24', null],
            'year range' => ['joulu 2025-2026', null],
            'year range with en dash' => ['lukuvuosi 2025 – 2026', null],
            'email' => ['matti.meikalainen@hel.fi', 'email'],
            'email, @ after a space' => ['matti @hel.fi', 'email'],
            'email, @ before a space' => ['matti@ hel.fi', 'email'],
            'full-width @' => ['matti＠hel.fi', 'email'],
            'personal identity code' => ['010190-123A', 'personal_identity_code'],
            'personal identity code with a space' => ['010190 123A', 'personal_identity_code'],
            'personal identity code, new century sign' => ['010105Y123B', 'personal_identity_code'],
            'phone number' => ['09 310 12345', 'number'],
            'mobile number' => ['+358 40 123 4567', 'number'],
            'phone number in parentheses' => ['(09) 31012345', 'number'],
            'phone number with dashes' => ['040-123-4567', 'number'],
            'phone number next to a date' => ['24.12.2026 040 123 4567', 'number'],
            'account number' => ['FI21 1234 5600 0007 85', 'number'],
        ];
    }
}

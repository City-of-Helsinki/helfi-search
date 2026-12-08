<?php

declare(strict_types=1);

namespace App\Tests\Unit\SearchQuery;

use App\Embedding\EmbeddingModel;
use App\Queue\RedisClientFactory;
use App\SearchQuery\SearchQuery;
use App\SearchQuery\SearchQueryBuffer;
use App\Tests\RedisTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SearchQueryBuffer::class)]
#[CoversClass(SearchQuery::class)]
#[UsesClass(RedisClientFactory::class)]
final class SearchQueryBufferTest extends TestCase
{
    use RedisTrait;

    public static function query(string $query, string $language = 'fi'): SearchQuery
    {
        return new SearchQuery($query, $language, EmbeddingModel::Large, base64_encode($query));
    }

    private function buffer(int $max = SearchQueryBuffer::MAX_QUERIES): SearchQueryBuffer
    {
        return new SearchQueryBuffer($this->redis(), $this->redisPrefix(), $max);
    }

    public function testCountsDuplicates(): void
    {
        $buffer = $this->buffer();
        $first = self::query('esiopetus');
        $this->assertTrue($buffer->add($first));
        $this->assertTrue($buffer->add(new SearchQuery('esiopetus', 'fi', EmbeddingModel::Large, 'other')));
        $this->assertTrue($buffer->add(self::query('esiopetus', 'sv')));
        $this->assertSame(2, $buffer->size());

        $taken = $buffer->take(10);

        $this->assertCount(2, $taken);
        $this->assertEquals(['query' => $first, 'count' => 2], $taken[$first->key()]);
        $this->assertSame(1, $taken[self::query('esiopetus', 'sv')->key()]['count']);
        $this->assertSame(0, $buffer->size());
        $this->assertSame([], $buffer->take(10));
    }

    public function testTakesAtMostTheGivenNumber(): void
    {
        $buffer = $this->buffer();
        foreach (['a', 'b', 'c'] as $query) {
            $buffer->add(self::query($query));
        }

        $this->assertCount(2, $buffer->take(2));
        $this->assertCount(1, $buffer->take(2));
    }

    public function testSkipsNewQueriesWhenFull(): void
    {
        $buffer = $this->buffer(max: 2);
        $buffer->add(self::query('a'));
        $buffer->add(self::query('b'));

        $this->assertFalse($buffer->add(self::query('c')));
        $this->assertTrue($buffer->add(self::query('a')));

        $taken = $buffer->take(10);
        $this->assertSame([2, 1], [$taken[self::query('a')->key()]['count'], $taken[self::query('b')->key()]['count']]);
    }

    public function testRestoreMergesWithNewQueries(): void
    {
        $buffer = $this->buffer();
        $buffer->add(self::query('a'));
        $buffer->add(self::query('a'));
        $taken = $buffer->take(10);
        $buffer->add(self::query('a'));

        $buffer->restore($taken);
        $buffer->restore([]);

        $this->assertSame(3, $buffer->take(10)[self::query('a')->key()]['count']);
    }
}

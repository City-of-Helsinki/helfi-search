<?php

declare(strict_types=1);

namespace App\SearchQuery;

use App\Worker\Elasticsearch;

final readonly class SearchQueryStore
{
    private const string INCREMENT = <<<'PAINLESS'
        ctx._source.count += params.count;
        if (params.day.compareTo(ctx._source.last_seen) > 0) {
          ctx._source.last_seen = params.day;
        }
        PAINLESS;

    public function __construct(
        private Elasticsearch $elasticsearch,
        private string $index,
    ) {
    }

    /**
     * @param array<string, array{query: SearchQuery, count: int}> $queries
     */
    public function write(array $queries, \DateTimeInterface $day): void
    {
        $date = $day->format('Y-m-d');

        $lines = [];
        foreach ($queries as $key => $entry) {
            $lines[] = ['update' => ['_index' => $this->index, '_id' => $key, 'retry_on_conflict' => 3]];
            $lines[] = [
                'script' => [
                    'source' => self::INCREMENT,
                    'lang' => 'painless',
                    'params' => ['count' => $entry['count'], 'day' => $date],
                ],
                'upsert' => $entry['query']->toArray() + [
                    'count' => $entry['count'],
                    'first_seen' => $date,
                    'last_seen' => $date,
                ],
            ];
        }
        $this->elasticsearch->bulk($lines);
    }
}

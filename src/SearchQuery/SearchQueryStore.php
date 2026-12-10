<?php

declare(strict_types=1);

namespace App\SearchQuery;

use App\Worker\Elasticsearch;

final readonly class SearchQueryStore
{
    private const string INCREMENT = <<<'PAINLESS'
        ctx._source.count += 1;
        if (params.day.compareTo(ctx._source.last_seen) > 0) {
          ctx._source.last_seen = params.day;
        }
        PAINLESS;

    public function __construct(
        private Elasticsearch $elasticsearch,
        private string $index,
    ) {
    }

    public function add(SearchQuery $query, \DateTimeInterface $day): void
    {
        $date = $day->format('Y-m-d');

        $this->elasticsearch->request(
            'POST',
            sprintf('/%s/_update/%s', $this->index, $query->key()),
            [
                'script' => [
                    'source' => self::INCREMENT,
                    'lang' => 'painless',
                    'params' => ['day' => $date],
                ],
                'upsert' => $query->toArray() + [
                    'count' => 1,
                    'first_seen' => $date,
                    'last_seen' => $date,
                ],
            ],
            ['retry_on_conflict' => 3],
        );
    }

    public function deleteLastSeenBefore(\DateTimeInterface $day): int
    {
        return $this->elasticsearch->deleteByQuery($this->index, [
            'range' => ['last_seen' => ['lt' => $day->format('Y-m-d')]],
        ]);
    }
}

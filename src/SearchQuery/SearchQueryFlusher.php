<?php

declare(strict_types=1);

namespace App\SearchQuery;

use App\CrawlerConfigLoader;
use App\Indexer\Indexes;
use App\Worker\Elasticsearch;
use Psr\Log\LoggerInterface;

final readonly class SearchQueryFlusher
{
    public const int BATCH_SIZE = 500;

    public function __construct(
        private SearchQueryBuffer $buffer,
        private CrawlerConfigLoader $config,
        private Indexes $indexes,
        private LoggerInterface $logger,
    ) {
    }

    public function run(): int
    {
        $batch = $this->buffer->take(self::BATCH_SIZE);
        if ($batch === []) {
            return 0;
        }

        try {
            $store = new SearchQueryStore(
                Elasticsearch::fromConfig($this->config->load()),
                $this->indexes->searchQueries,
            );
        } catch (\Throwable $e) {
            $this->buffer->restore($batch);
            throw $e;
        }

        return $this->flush($store, new \DateTimeImmutable('now', new \DateTimeZone('UTC')), $batch);
    }

    /**
     * @param array<string, array{query: SearchQuery, count: int}> $batch
     */
    public function flush(SearchQueryStore $store, \DateTimeInterface $day, array $batch = []): int
    {
        $written = 0;
        while (true) {
            $batch = $batch ?: $this->buffer->take(self::BATCH_SIZE);
            if ($batch === []) {
                break;
            }

            try {
                $store->write($batch, $day);
            } catch (\Throwable $e) {
                $this->buffer->restore($batch);
                throw $e;
            }
            $written += count($batch);
            $batch = [];
        }

        if ($written > 0) {
            $this->logger->info('Stored {count} search query(s).', ['count' => $written]);
        }

        return $written;
    }
}

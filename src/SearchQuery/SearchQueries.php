<?php

declare(strict_types=1);

namespace App\SearchQuery;

use App\CrawlerConfigLoader;
use App\Indexer\Indexes;
use App\Worker\Elasticsearch;
use Psr\Log\LoggerInterface;

final readonly class SearchQueries
{
    public const int RETENTION_DAYS = 90;

    public const int TIMEOUT = 5;

    public function __construct(
        private CrawlerConfigLoader $config,
        private Indexes $indexes,
        private LoggerInterface $logger,
    ) {
    }

    public function add(SearchQuery $query): void
    {
        $this->store()->add($query, self::today());
    }

    public function expire(): int
    {
        return $this->deleteExpired($this->store(), self::today());
    }

    public function deleteExpired(SearchQueryStore $store, \DateTimeImmutable $today): int
    {
        $deleted = $store->deleteLastSeenBefore($today->modify(sprintf('-%d days', self::RETENTION_DAYS)));
        if ($deleted > 0) {
            $this->logger->info('Deleted {count} expired search query(s).', ['count' => $deleted]);
        }

        return $deleted;
    }

    private function store(): SearchQueryStore
    {
        return new SearchQueryStore(
            Elasticsearch::fromConfig($this->config->load(), self::TIMEOUT),
            $this->indexes->searchQueries,
        );
    }

    private static function today(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
}

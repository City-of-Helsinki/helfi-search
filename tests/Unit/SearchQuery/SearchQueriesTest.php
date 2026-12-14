<?php

declare(strict_types=1);

namespace App\Tests\Unit\SearchQuery;

use App\CrawlerConfig;
use App\CrawlerConfigLoader;
use App\Embedding\EmbeddingModel;
use App\Indexer\Indexes;
use App\SearchQuery\SearchQueries;
use App\SearchQuery\SearchQuery;
use App\SearchQuery\SearchQueryStore;
use App\Tests\Unit\CollectingLogger;
use App\Tests\Unit\TemporaryDirectoryTrait;
use App\Worker\Elasticsearch;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

#[CoversClass(SearchQueries::class)]
#[CoversClass(SearchQueryStore::class)]
#[UsesClass(SearchQuery::class)]
#[UsesClass(Elasticsearch::class)]
#[UsesClass(Indexes::class)]
#[UsesClass(CrawlerConfig::class)]
#[UsesClass(CrawlerConfigLoader::class)]
final class SearchQueriesTest extends TestCase
{
    use TemporaryDirectoryTrait;

    /** @var list<RequestInterface> */
    private array $requests = [];

    private CollectingLogger $logger;
    private SearchQueries $searchQueries;

    protected function setUp(): void
    {
        $configFile = $this->temporaryDirectory() . '/crawler.yml';
        file_put_contents($configFile, <<<'YAML'
            domains:
              - url: https://nuorten.hel.fi
            elasticsearch:
              host: http://127.0.0.1
              port: 1
            YAML);

        $this->logger = new CollectingLogger();
        $this->searchQueries = new SearchQueries(
            new CrawlerConfigLoader($configFile),
            new Indexes('hel-fi', 'hel-fi-embedding-cache', 'hel-fi-pages', 'hel-fi-search-queries'),
            $this->logger,
        );
    }

    /**
     * @param list<Response> $responses
     */
    private function store(array $responses): SearchQueryStore
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::mapRequest(function (RequestInterface $request): RequestInterface {
            $this->requests[] = $request;
            return $request;
        }));

        return new SearchQueryStore(
            new Elasticsearch(new Client(['handler' => $stack, 'base_uri' => 'http://elastic:9200'])),
            'hel-fi-search-queries',
        );
    }

    /**
     * @return array<mixed>
     */
    private function body(int $request): array
    {
        $body = json_decode((string) $this->requests[$request]->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($body);

        return $body;
    }

    public function testUpsertsTheQuery(): void
    {
        $query = new SearchQuery('esiopetus', 'fi', EmbeddingModel::Large, 'AAAA');

        $this->store([new Response(200, [], '{"result":"created"}')])
            ->add($query, new \DateTimeImmutable('2026-12-07'));

        $this->assertSame('/hel-fi-search-queries/_update/' . $query->key(), $this->requests[0]->getUri()->getPath());
        $this->assertSame('retry_on_conflict=3', $this->requests[0]->getUri()->getQuery());
        $body = $this->body(0);
        $this->assertIsArray($body['script']);
        $this->assertSame(['day' => '2026-12-07'], $body['script']['params']);
        $this->assertSame([
            'query' => 'esiopetus',
            'language' => 'fi',
            'model' => 'text-embedding-3-large',
            'vector' => 'AAAA',
            'count' => 1,
            'first_seen' => '2026-12-07',
            'last_seen' => '2026-12-07',
        ], $body['upsert']);
    }

    public function testFailsWhenElasticsearchFails(): void
    {
        $this->expectException(\RuntimeException::class);

        $this->store([new Response(500, [], 'down')])
            ->add(new SearchQuery('esiopetus', 'fi', EmbeddingModel::Large, 'AAAA'), new \DateTimeImmutable());
    }

    public function testAddFailsWhenElasticsearchIsUnreachable(): void
    {
        $this->expectException(\RuntimeException::class);

        $this->searchQueries->add(new SearchQuery('esiopetus', 'fi', EmbeddingModel::Large, 'AAAA'));
    }

    public function testDeletesQueriesNotSearchedForInNinetyDays(): void
    {
        $deleted = $this->searchQueries->deleteExpired(
            $this->store([new Response(200, [], '{"deleted":2}')]),
            new \DateTimeImmutable('2026-12-07'),
        );

        $this->assertSame(2, $deleted);
        $this->assertSame('/hel-fi-search-queries/_delete_by_query', $this->requests[0]->getUri()->getPath());
        $this->assertSame(['query' => ['range' => ['last_seen' => ['lt' => '2026-09-08']]]], $this->body(0));
        $this->assertSame(['Deleted 2 expired search query(s).'], $this->logger->messages('info'));
    }

    public function testLogsNothingWhenNothingExpired(): void
    {
        $this->searchQueries->deleteExpired(
            $this->store([new Response(200, [], '{"deleted":0}')]),
            new \DateTimeImmutable('2026-12-07'),
        );

        $this->assertSame([], $this->logger->messages('info'));
    }

    public function testExpireFailsWhenElasticsearchIsUnreachable(): void
    {
        $this->expectException(\RuntimeException::class);

        $this->searchQueries->expire();
    }
}

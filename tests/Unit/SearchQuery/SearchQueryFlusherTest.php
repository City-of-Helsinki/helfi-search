<?php

declare(strict_types=1);

namespace App\Tests\Unit\SearchQuery;

use App\CrawlerConfig;
use App\CrawlerConfigLoader;
use App\Embedding\EmbeddingModel;
use App\Indexer\Indexes;
use App\Queue\RedisClientFactory;
use App\SearchQuery\SearchQuery;
use App\SearchQuery\SearchQueryBuffer;
use App\SearchQuery\SearchQueryFlusher;
use App\SearchQuery\SearchQueryStore;
use App\Tests\RedisTrait;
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

#[CoversClass(SearchQueryFlusher::class)]
#[CoversClass(SearchQueryStore::class)]
#[UsesClass(SearchQuery::class)]
#[UsesClass(SearchQueryBuffer::class)]
#[UsesClass(Elasticsearch::class)]
#[UsesClass(Indexes::class)]
#[UsesClass(CrawlerConfig::class)]
#[UsesClass(CrawlerConfigLoader::class)]
#[UsesClass(RedisClientFactory::class)]
final class SearchQueryFlusherTest extends TestCase
{
    use RedisTrait;
    use TemporaryDirectoryTrait;

    /** @var list<RequestInterface> */
    private array $requests = [];

    private SearchQueryBuffer $buffer;
    private CollectingLogger $logger;
    private SearchQueryFlusher $flusher;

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

        $this->buffer = new SearchQueryBuffer($this->redis(), $this->redisPrefix());
        $this->logger = new CollectingLogger();
        $this->flusher = new SearchQueryFlusher(
            $this->buffer,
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
     * @return list<array<mixed>>
     */
    private function bulkLines(int $request): array
    {
        $lines = [];
        foreach (array_filter(explode("\n", (string) $this->requests[$request]->getBody())) as $line) {
            $decoded = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            $this->assertIsArray($decoded);
            $lines[] = $decoded;
        }

        return $lines;
    }

    public function testUpsertsCounts(): void
    {
        $query = new SearchQuery('esiopetus', 'fi', EmbeddingModel::Large, 'AAAA');
        $this->buffer->add($query);
        $this->buffer->add($query);

        $written = $this->flusher->flush(
            $this->store([new Response(200, [], '{"errors":false,"items":[]}')]),
            new \DateTimeImmutable('2026-12-07'),
        );

        $this->assertSame(1, $written);
        $this->assertSame('/_bulk', $this->requests[0]->getUri()->getPath());
        [$action, $update] = $this->bulkLines(0);
        $this->assertSame(
            ['update' => ['_index' => 'hel-fi-search-queries', '_id' => $query->key(), 'retry_on_conflict' => 3]],
            $action,
        );
        $this->assertIsArray($update['script']);
        $this->assertSame(['count' => 2, 'day' => '2026-12-07'], $update['script']['params']);
        $this->assertSame([
            'query' => 'esiopetus',
            'language' => 'fi',
            'model' => 'text-embedding-3-large',
            'vector' => 'AAAA',
            'count' => 2,
            'first_seen' => '2026-12-07',
            'last_seen' => '2026-12-07',
        ], $update['upsert']);
        $this->assertSame(['Stored 1 search query(s).'], $this->logger->messages('info'));
        $this->assertSame(0, $this->buffer->size());
    }

    public function testRestoresTheBatchWhenElasticsearchFails(): void
    {
        $query = new SearchQuery('esiopetus', 'fi', EmbeddingModel::Large, 'AAAA');
        $this->buffer->add($query);

        try {
            $this->flusher->flush($this->store([new Response(500, [], 'down')]), new \DateTimeImmutable());
            $this->fail('Expected an exception.');
        } catch (\RuntimeException) {
        }

        $this->assertSame(1, $this->buffer->take(10)[$query->key()]['count']);
    }

    public function testRunDoesNothingWithAnEmptyBuffer(): void
    {
        $this->assertSame(0, $this->flusher->run());
    }

    public function testRunRestoresTheBatchWhenElasticsearchIsUnreachable(): void
    {
        $query = new SearchQuery('esiopetus', 'fi', EmbeddingModel::Large, 'AAAA');
        $this->buffer->add($query);

        try {
            $this->flusher->run();
            $this->fail('Expected an exception.');
        } catch (\RuntimeException) {
        }

        $this->assertSame(1, $this->buffer->size());
    }
}

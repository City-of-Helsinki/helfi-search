<?php

declare(strict_types=1);

namespace App\Tests\Unit\Webhook;

use App\CrawlerConfig;
use App\CrawlerConfigLoader;
use App\Indexer\Indexes;
use App\Kernel;
use App\SearchQuery\PersonalDataFilter;
use App\SearchQuery\QueryNormalizer;
use App\SearchQuery\SearchQueries;
use App\SearchQuery\SearchQuery;
use App\SearchQuery\SearchQueryStore;
use App\Tests\KernelEnvironmentTrait;
use App\Tests\RedisTrait;
use App\Tests\Unit\TemporaryDirectoryTrait;
use App\Webhook\Json;
use App\Webhook\JsonErrorListener;
use App\Webhook\SearchQueryController;
use App\Webhook\TokenListener;
use App\Worker\Elasticsearch;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[CoversClass(SearchQueryController::class)]
#[UsesClass(Json::class)]
#[UsesClass(JsonErrorListener::class)]
#[UsesClass(TokenListener::class)]
#[UsesClass(Kernel::class)]
#[UsesClass(PersonalDataFilter::class)]
#[UsesClass(QueryNormalizer::class)]
#[UsesClass(CrawlerConfig::class)]
#[UsesClass(CrawlerConfigLoader::class)]
#[UsesClass(Indexes::class)]
#[UsesClass(Elasticsearch::class)]
#[UsesClass(SearchQueryStore::class)]
#[UsesClass(SearchQuery::class)]
#[UsesClass(SearchQueries::class)]
final class SearchQueryTest extends WebTestCase
{
    use TemporaryDirectoryTrait;
    use KernelEnvironmentTrait;
    use RedisTrait;

    private const string TOKEN = 'test-token';

    private static function vector(int $floats = 3072): string
    {
        return base64_encode(pack('g*', ...array_fill(0, $floats, 0.5)));
    }

    /**
     * @param array<string, mixed>|string $body
     * @return array{int, array<string, mixed>}
     */
    private function send(array|string $body, ?string $token = self::TOKEN): array
    {
        $configFile = $this->temporaryDirectory() . '/crawler.yml';
        file_put_contents($configFile, <<<'YAML'
            domains:
              - url: https://nuorten.hel.fi
            elasticsearch:
              host: http://127.0.0.1
              port: 1
            YAML);
        self::configureKernel($configFile, $this->redisPrefix(), self::TOKEN);
        $client = self::createClient();
        $server = $token === null ? [] : ['HTTP_AUTHORIZATION' => "Bearer $token"];
        $content = is_string($body) ? $body : json_encode($body, JSON_THROW_ON_ERROR);
        $client->request('POST', '/search-queries', server: $server, content: $content);
        $response = $client->getResponse();

        $json = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($json);
        /** @var array<string, mixed> $json */
        return [$response->getStatusCode(), $json];
    }

    public function testFailsWhenElasticsearchIsUnavailable(): void
    {
        [$status, $body] = $this->send(['query' => 'esiopetus', 'language' => 'fi', 'vector' => self::vector()]);

        $this->assertSame(503, $status);
        $this->assertArrayHasKey('error', $body);
        $this->assertCount(1, self::loggedMessages('error'));
    }

    #[DataProvider('skippedData')]
    public function testSkips(string $query, string $reason): void
    {
        [$status, $body] = $this->send(['query' => $query, 'language' => 'fi', 'vector' => self::vector()]);

        $this->assertSame([202, ['stored' => false, 'reason' => $reason]], [$status, $body]);
        $this->assertSame([], self::loggedMessages('error'));
        $this->assertSame(["Skipped a search query: $reason."], self::loggedMessages('info'));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function skippedData(): array
    {
        return [
            'email' => ['matti.meikalainen@hel.fi', 'email'],
            'email with a space before @' => ['matti @hel.fi', 'email'],
            'phone number' => ['040 123 4567', 'number'],
            'personal identity code' => ['010190-123A', 'personal_identity_code'],
            'nothing left' => ['???', 'empty'],
        ];
    }

    #[DataProvider('invalidData')]
    public function testRejectsInvalidRequests(string $body): void
    {
        [$status, $response] = $this->send($body);

        $this->assertSame(400, $status);
        $this->assertArrayHasKey('error', $response);
        $this->assertSame([], self::loggedMessages('error'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidData(): array
    {
        $valid = ['query' => 'esiopetus', 'language' => 'fi', 'vector' => self::vector()];
        $json = static fn (array $changes): string => json_encode(
            array_filter($changes + $valid, static fn (mixed $value): bool => $value !== null),
            JSON_THROW_ON_ERROR,
        );

        return [
            'not json' => ['nope'],
            'no query' => [$json(['query' => null])],
            'no language' => [$json(['language' => null])],
            'no vector' => [$json(['vector' => null])],
            'query not a string' => [$json(['query' => 5])],
            'unknown model' => [$json(['model' => 'text-embedding-3-small'])],
            'invalid language' => [$json(['language' => 'Finnish'])],
            'too long' => [$json(['query' => str_repeat('a', SearchQueryController::MAX_QUERY_LENGTH + 1)])],
            'not base64' => [$json(['vector' => '***'])],
            'wrong dimensions' => [$json(['vector' => self::vector(1536)])],
        ];
    }

    public function testRequiresTheToken(): void
    {
        $body = ['query' => 'esiopetus', 'language' => 'fi', 'vector' => self::vector()];

        $this->assertSame(401, $this->send($body, token: null)[0]);
        $this->assertSame(401, $this->send($body, token: 'wrong')[0]);
        $this->assertSame([], self::loggedMessages('error'));
    }
}

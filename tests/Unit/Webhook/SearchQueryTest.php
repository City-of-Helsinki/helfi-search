<?php

declare(strict_types=1);

namespace App\Tests\Unit\Webhook;

use App\Embedding\EmbeddingModel;
use App\Kernel;
use App\Queue\RedisClientFactory;
use App\SearchQuery\PersonalDataFilter;
use App\SearchQuery\QueryNormalizer;
use App\SearchQuery\SearchQuery;
use App\SearchQuery\SearchQueryBuffer;
use App\Tests\KernelEnvironmentTrait;
use App\Tests\RedisTrait;
use App\Tests\Unit\TemporaryDirectoryTrait;
use App\Webhook\Json;
use App\Webhook\JsonErrorListener;
use App\Webhook\SearchQueryController;
use App\Webhook\TokenListener;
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
#[UsesClass(RedisClientFactory::class)]
#[UsesClass(SearchQuery::class)]
#[UsesClass(SearchQueryBuffer::class)]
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
        file_put_contents($configFile, "domains:\n  - url: https://nuorten.hel.fi\n");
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

    /**
     * @return array<string, array{query: SearchQuery, count: int}>
     */
    private function buffered(): array
    {
        return (new SearchQueryBuffer($this->redis(), $this->redisPrefix()))->take(100);
    }

    public function testStoresANormalizedQuery(): void
    {
        $vector = self::vector();

        $this->assertSame(
            [202, ['stored' => true]],
            $this->send(['query' => ' Miten haen ESIOPETUSPAIKKAA? ', 'language' => 'fi', 'vector' => $vector]),
        );
        $this->send([
            'query' => 'miten haen esiopetuspaikkaa',
            'language' => 'fi',
            'model' => 'text-embedding-3-large',
            'vector' => self::vector(),
        ]);

        $expected = new SearchQuery('miten haen esiopetuspaikkaa', 'fi', EmbeddingModel::Large, $vector);
        $this->assertEquals([$expected->key() => ['query' => $expected, 'count' => 2]], $this->buffered());
        $this->assertSame([], self::loggedMessages('info'));
    }

    #[DataProvider('skippedData')]
    public function testSkips(string $query, string $reason): void
    {
        [$status, $body] = $this->send(['query' => $query, 'language' => 'fi', 'vector' => self::vector()]);

        $this->assertSame([202, ['stored' => false, 'reason' => $reason]], [$status, $body]);
        $this->assertSame([], $this->buffered());
        $this->assertSame(["Skipped a search query: $reason."], self::loggedMessages('info'));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function skippedData(): array
    {
        return [
            'email' => ['matti.meikalainen@hel.fi', 'email'],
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
        $this->assertSame([], $this->buffered());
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
        $this->assertSame([], $this->buffered());
    }
}

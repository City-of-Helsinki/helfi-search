<?php

declare(strict_types=1);

namespace App\SearchQuery;

use Predis\ClientInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class SearchQueryBuffer
{
    public const int MAX_QUERIES = 5000;

    private const string ADD = <<<'LUA'
        if redis.call('HEXISTS', KEYS[1], ARGV[1]) == 0 then
          if redis.call('HLEN', KEYS[1]) >= tonumber(ARGV[3]) then
            return 0
          end
          redis.call('HSET', KEYS[1], ARGV[1], ARGV[2])
        end
        redis.call('HINCRBY', KEYS[2], ARGV[1], 1)
        return 1
        LUA;

    private const string TAKE = <<<'LUA'
        local keys = redis.call('HKEYS', KEYS[1])
        local taken = {}
        for i = 1, math.min(#keys, tonumber(ARGV[1])) do
          local key = keys[i]
          table.insert(taken, key)
          table.insert(taken, redis.call('HGET', KEYS[1], key))
          table.insert(taken, redis.call('HGET', KEYS[2], key) or '0')
          redis.call('HDEL', KEYS[1], key)
          redis.call('HDEL', KEYS[2], key)
        end
        return taken
        LUA;

    private const string RESTORE = <<<'LUA'
        for i = 1, #ARGV, 3 do
          redis.call('HSETNX', KEYS[1], ARGV[i], ARGV[i + 1])
          redis.call('HINCRBY', KEYS[2], ARGV[i], tonumber(ARGV[i + 2]))
        end
        LUA;

    public function __construct(
        private readonly ClientInterface $redis,
        #[Autowire(env: 'REDIS_PREFIX')]
        private readonly string $prefix,
        private readonly int $maxQueries = self::MAX_QUERIES,
    ) {
    }

    public function add(SearchQuery $query): bool
    {
        return $this->run(self::ADD, [$query->key(), $this->encode($query), $this->maxQueries]) === 1;
    }

    /**
     * @return array<string, array{query: SearchQuery, count: int}>
     */
    public function take(int $max): array
    {
        $result = $this->run(self::TAKE, [$max]);
        $flat = is_array($result) ? array_values($result) : [];

        $taken = [];
        for ($i = 0; $i + 2 < count($flat); $i += 3) {
            $data = is_string($flat[$i + 1]) ? json_decode($flat[$i + 1], true) : null;
            $query = is_array($data) ? SearchQuery::fromArray($data) : null;
            $count = is_numeric($flat[$i + 2]) ? (int) $flat[$i + 2] : 0;
            if (is_string($flat[$i]) && $query !== null && $count > 0) {
                $taken[$flat[$i]] = ['query' => $query, 'count' => $count];
            }
        }

        return $taken;
    }

    /**
     * @param array<string, array{query: SearchQuery, count: int}> $queries
     */
    public function restore(array $queries): void
    {
        if ($queries === []) {
            return;
        }

        $arguments = [];
        foreach ($queries as $key => $entry) {
            array_push($arguments, $key, $this->encode($entry['query']), $entry['count']);
        }
        $this->run(self::RESTORE, $arguments);
    }

    public function size(): int
    {
        return $this->redis->hlen($this->prefix . 'search-queries');
    }

    private function encode(SearchQuery $query): string
    {
        return json_encode($query->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param list<string|int> $arguments
     */
    private function run(string $script, array $arguments): mixed
    {
        return $this->redis->eval(
            $script,
            2,
            $this->prefix . 'search-queries',
            $this->prefix . 'search-query-counts',
            ...array_map('strval', $arguments),
        );
    }
}

<?php

declare(strict_types=1);

namespace App\Webhook;

use App\Embedding\EmbeddingModel;
use App\SearchQuery\PersonalDataFilter;
use App\SearchQuery\QueryNormalizer;
use App\SearchQuery\SearchQuery;
use App\SearchQuery\SearchQueryBuffer;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final class SearchQueryController
{
    public const int MAX_QUERY_LENGTH = 500;

    public function __construct(
        private readonly SearchQueryBuffer $buffer,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('/search-queries', name: 'search_queries', methods: ['POST'])]
    public function store(Request $request): JsonResponse
    {
        try {
            $data = $request->toArray();
        } catch (\Throwable) {
            $data = [];
        }

        $query = $data['query'] ?? null;
        $language = $data['language'] ?? null;
        $vector = $data['vector'] ?? null;
        $model = is_string($data['model'] ?? null)
            ? EmbeddingModel::tryFrom($data['model'])
            : EmbeddingModel::DEFAULT;

        if (!is_string($query) || !is_string($language) || !is_string($vector)) {
            return Json::error(
                Response::HTTP_BAD_REQUEST,
                'Expected a JSON body like {"query": "...", "language": "fi", "vector": "<base64>"}.',
            );
        }
        if ($model === null) {
            return Json::error(Response::HTTP_BAD_REQUEST, 'Unknown model.');
        }
        if (!preg_match('/^[a-z]{2,3}(-[a-z0-9]+)*$/', $language)) {
            return Json::error(Response::HTTP_BAD_REQUEST, 'language must be a language code, e.g. "fi".');
        }
        if (mb_strlen($query) > self::MAX_QUERY_LENGTH) {
            return Json::error(
                Response::HTTP_BAD_REQUEST,
                sprintf('query must be at most %d characters.', self::MAX_QUERY_LENGTH),
            );
        }
        $packed = base64_decode($vector, true);
        if ($packed === false || strlen($packed) !== $model->dimensions() * 4) {
            return Json::error(
                Response::HTTP_BAD_REQUEST,
                sprintf('vector must be %d base64-encoded 32-bit floats.', $model->dimensions()),
            );
        }

        $normalized = QueryNormalizer::normalize($query);
        if ($normalized === '') {
            return $this->skipped('empty');
        }
        $personalData = PersonalDataFilter::match($normalized);
        if ($personalData !== null) {
            return $this->skipped($personalData);
        }

        try {
            $stored = $this->buffer->add(new SearchQuery($normalized, $language, $model, $vector));
        } catch (\Throwable $e) {
            $this->logger->error('Cannot buffer a search query: {error}', [
                'error' => $e->getMessage(),
                'exception' => $e,
            ]);
            return Json::error(Response::HTTP_SERVICE_UNAVAILABLE, 'The queue is not available; try again later.');
        }
        if (!$stored) {
            $this->logger->warning('Search query buffer is full; skipped a query.');
            return $this->skipped('buffer_full');
        }

        return Json::response(['stored' => true], Response::HTTP_ACCEPTED);
    }

    private function skipped(string $reason): JsonResponse
    {
        $this->logger->info('Skipped a search query: {reason}.', ['reason' => $reason]);

        return Json::response(['stored' => false, 'reason' => $reason], Response::HTTP_ACCEPTED);
    }
}

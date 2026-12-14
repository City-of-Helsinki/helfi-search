<?php

declare(strict_types=1);

namespace App\SearchQuery;

use App\Embedding\EmbeddingModel;

final readonly class SearchQuery
{
    public function __construct(
        public string $query,
        public string $language,
        public EmbeddingModel $model,
        public string $vector,
    ) {
    }

    public function key(): string
    {
        return hash('sha256', $this->model->value . "\0" . $this->language . "\0" . $this->query);
    }

    /**
     * @return array{query: string, language: string, model: string, vector: string}
     */
    public function toArray(): array
    {
        return [
            'query' => $this->query,
            'language' => $this->language,
            'model' => $this->model->value,
            'vector' => $this->vector,
        ];
    }

    /**
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): ?self
    {
        $model = is_string($data['model'] ?? null) ? EmbeddingModel::tryFrom($data['model']) : null;
        if (
            $model === null
            || !is_string($data['query'] ?? null)
            || !is_string($data['language'] ?? null)
            || !is_string($data['vector'] ?? null)
        ) {
            return null;
        }

        return new self($data['query'], $data['language'], $model, $data['vector']);
    }
}

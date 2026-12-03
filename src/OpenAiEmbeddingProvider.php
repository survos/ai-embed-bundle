<?php

declare(strict_types=1);

namespace Survos\AiEmbedBundle;

use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Synchronous OpenAI embeddings (POST /v1/embeddings): query vectors, and documents for profiles
 * marked foreground. Larger document sets can still go through OpenAiEmbeddingBatchService at the
 * Batch API's half price.
 */
final readonly class OpenAiEmbeddingProvider implements EmbeddingProviderInterface
{
    public const MODELS = ['text-embedding-3-small' => 1536, 'text-embedding-3-large' => 3072, 'text-embedding-ada-002' => 1536];
    /** The endpoint accepts up to 2,048 inputs; keep requests well inside it and its token limit. */
    public const MAX_INPUTS = 256;

    public function __construct(private HttpClientInterface $http, #[\SensitiveParameter] private string $apiKey,
        private string $url = 'https://api.openai.com/v1/embeddings')
    {
    }

    public static function guard(EmbeddingProfile $profile): void
    {
        $native = self::MODELS[$profile->model] ?? null;
        if ('openai' !== $profile->provider || null === $native || $profile->dimensions > $native
            || ('text-embedding-ada-002' === $profile->model && $profile->dimensions !== $native)
            || !in_array($profile->normalization, ['l2', 'none'], true)) {
            throw new \InvalidArgumentException('OpenAI requires a known embedding model, dimensions within its native size (ada-002 cannot shorten) and l2/none normalization.');
        }
    }

    public function embed(array $inputs, EmbeddingProfile $profile): array
    {
        self::guard($profile);
        if ('' === $this->apiKey) {
            throw new \LogicException('An OpenAI API key is required for foreground embeddings.');
        }
        if ([] === $inputs || count($inputs) > self::MAX_INPUTS || !array_is_list($inputs)
            || !array_all($inputs, static fn ($input): bool => is_string($input) && '' !== trim($input))) {
            throw new \InvalidArgumentException(sprintf('Expected 1–%d non-empty string inputs.', self::MAX_INPUTS));
        }
        $body = ['model' => $profile->model, 'input' => $inputs, 'encoding_format' => 'float'];
        if ('text-embedding-ada-002' !== $profile->model) {
            $body['dimensions'] = $profile->dimensions;
        }
        $data = $this->http->request('POST', $this->url, [
            'auth_bearer' => $this->apiKey, 'json' => $body, 'timeout' => 120,
        ])->toArray()['data'] ?? null;
        if (!is_array($data) || count($data) !== count($inputs)) {
            throw new \UnexpectedValueException('OpenAI returned a different number of embeddings than inputs.');
        }
        // Results carry their input index; never rely on response order.
        $vectors = [];
        foreach ($data as $item) {
            $index = $item['index'] ?? null;
            if (!is_int($index) || $index < 0 || $index >= count($inputs) || isset($vectors[$index])) {
                throw new \UnexpectedValueException('OpenAI returned an invalid or duplicate embedding index.');
            }
            $vectors[$index] = self::vector($item['embedding'] ?? null, $profile);
        }
        ksort($vectors);

        return array_values($vectors);
    }

    public static function vector(mixed $values, EmbeddingProfile $profile): array
    {
        if (!is_array($values) || !array_is_list($values) || count($values) !== $profile->dimensions
            || !array_all($values, static fn ($v): bool => (is_float($v) || is_int($v)) && is_finite((float) $v))) {
            throw new \UnexpectedValueException('Invalid OpenAI vector dimensions or values.');
        }
        $norm = sqrt(array_sum(array_map(static fn ($v): float => $v * $v, $values)));
        if ($norm <= 0 || !is_finite($norm)) {
            throw new \UnexpectedValueException('Invalid OpenAI vector norm.');
        }

        return array_map(static fn ($v): float => 'l2' === $profile->normalization ? $v / $norm : (float) $v, $values);
    }
}

<?php

declare(strict_types=1);

namespace Survos\AiEmbedBundle;

use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Text-only Gemini Embedding 2. Task formatting is part of the hashed profile. */
final readonly class GeminiEmbeddingProvider implements EmbeddingProviderInterface
{
    public const MODEL = 'gemini-embedding-2';
    public const DOCUMENT_PREFIX = 'title: none | text: ';
    /** Opt-in: Gemini's documented `title: {title} | text: {content}`, the real title in every chunk. */
    public const TITLED_DOCUMENT_PREFIX = 'title: '.EmbeddingProfile::TITLE_PLACEHOLDER.' | text: ';
    public const QUERY_PREFIX = 'task: search result | query: ';
    private const BASE = 'https://generativelanguage.googleapis.com/v1beta/';

    public function __construct(private HttpClientInterface $http, #[\SensitiveParameter] private string $apiKey)
    {
    }

    public static function guard(EmbeddingProfile $profile): void
    {
        if ('gemini' !== $profile->provider || self::MODEL !== $profile->model
            || !in_array($profile->documentPrefix, [self::DOCUMENT_PREFIX, self::TITLED_DOCUMENT_PREFIX], true) || self::QUERY_PREFIX !== $profile->queryPrefix
            || !in_array($profile->normalization, ['l2', 'none'], true) || $profile->dimensions > 3072) {
            throw new \InvalidArgumentException('Gemini requires embedding-2, explicit retrieval prefixes, dimensions <= 3072 and l2/none normalization.');
        }
    }

    public static function request(string $input, EmbeddingProfile $profile): array
    {
        self::guard($profile);
        // Byte budget is deliberately conservative; never silently truncate oversized text.
        if (strlen($input) + 16 > 8192) {
            throw new \LengthException('Gemini input exceeds the conservative UTF-8 byte budget; chunk it first.');
        }

        return ['model' => 'models/'.$profile->model, 'content' => ['parts' => [['text' => $input]]], 'outputDimensionality' => $profile->dimensions];
    }

    public static function vector(array $values, EmbeddingProfile $profile): array
    {
        if (!array_is_list($values) || count($values) !== $profile->dimensions
            || !array_all($values, fn ($v) => (is_float($v) || is_int($v)) && is_finite((float) $v))) {
            throw new \UnexpectedValueException('Invalid Gemini vector dimensions or values.');
        }
        $norm = sqrt(array_sum(array_map(fn ($v) => $v * $v, $values)));
        if ($norm <= 0 || !is_finite($norm)) {
            throw new \UnexpectedValueException('Invalid Gemini vector norm.');
        }

        return array_map(fn ($v) => 'l2' === $profile->normalization ? $v / $norm : (float) $v, $values);
    }

    public function call(string $method, string $resource, ?array $body = null): array
    {
        if ('' === $this->apiKey) {
            throw new \LogicException('Gemini API key is required.');
        }
        if (!preg_match('~^(models/[a-z0-9.-]+:(?:embedContent|asyncBatchEmbedContent)|batches/[A-Za-z0-9_-]+)$~D', $resource)) {
            throw new \InvalidArgumentException('Invalid Gemini resource.');
        }
        $options = ['headers' => ['x-goog-api-key' => $this->apiKey], 'timeout' => 60, 'max_redirects' => 0];
        if (null !== $body) {
            $options['json'] = $body;
        }
        $response = $this->http->request($method, self::BASE.$resource, $options);
        if ($response->getStatusCode() >= 300) {
            // Do not expose headers or arbitrary provider error bodies containing request text.
            throw new \RuntimeException('Gemini HTTP '.$response->getStatusCode());
        }

        return $response->toArray();
    }

    public function embed(array $inputs, EmbeddingProfile $profile): array
    {
        $requests = array_map(fn ($input) => self::request($input, $profile), $inputs);
        $vectors = [];
        foreach ($requests as $request) {
            $result = $this->call('POST', 'models/'.$profile->model.':embedContent', $request);
            $vectors[] = self::vector($result['embedding']['values'], $profile);
        }

        return $vectors;
    }
}

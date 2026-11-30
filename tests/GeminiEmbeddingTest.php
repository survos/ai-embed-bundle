<?php

declare(strict_types=1);

namespace Survos\AiEmbedBundle\Tests;

use PHPUnit\Framework\TestCase;
use Survos\AiEmbedBundle\DuckDbEmbeddingCache;
use Survos\AiEmbedBundle\EmbeddingProfile;
use Survos\AiEmbedBundle\EmbeddingService;
use Survos\AiEmbedBundle\GeminiEmbeddingBatchService;
use Survos\AiEmbedBundle\GeminiEmbeddingProvider;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

final class GeminiEmbeddingTest extends TestCase
{
    private string $dir;
    private DuckDbEmbeddingCache $cache;
    private EmbeddingProfile $profile;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/gemini-embed-test-'.bin2hex(random_bytes(8));
        $this->cache = new DuckDbEmbeddingCache($this->dir.'/cache.duckdb');
        $this->profile = new EmbeddingProfile(GeminiEmbeddingProvider::MODEL, 'test', 3, GeminiEmbeddingProvider::DOCUMENT_PREFIX, GeminiEmbeddingProvider::QUERY_PREFIX, 'gemini');
    }

    protected function tearDown(): void
    {
        unset($this->cache);
        gc_collect_cycles();
        (new Filesystem())->remove($this->dir);
    }

    public function testBatchRoundTripAndForegroundQueryUseDifferentInputs(): void
    {
        $requests = [];
        $http = new MockHttpClient(function ($method, $url, $options) use (&$requests) {
            if (str_ends_with($url, ':embedContent')) {
                $body = json_decode($options['body'], true);
                self::assertSame(GeminiEmbeddingProvider::QUERY_PREFIX.'new businesses?', $body['content']['parts'][0]['text']);

                return new JsonMockResponse(['embedding' => ['values' => [3, 4, 0]]]);
            }
            if ('POST' === $method) {
                $body = json_decode($options['body'], true);
                $requests = $body['batch']['inputConfig']['requests']['requests'];
                self::assertCount(2, $requests);
                foreach ($requests as $r) {
                    self::assertStringStartsWith(GeminiEmbeddingProvider::DOCUMENT_PREFIX, $r['request']['content']['parts'][0]['text']);
                    self::assertSame(3, $r['request']['outputDimensionality']);
                }

                return new JsonMockResponse(['name' => 'batches/test']);
            }

            return new JsonMockResponse(['name' => 'batches/test', 'done' => true, 'response' => ['inlinedResponses' => ['inlinedResponses' => array_map(fn ($r) => ['metadata' => $r['metadata'], 'response' => ['embedding' => ['values' => [0, 3, 4]]]], array_reverse($requests))]]]);
        });
        $provider = new GeminiEmbeddingProvider($http, 'test-key');
        $service = new EmbeddingService($this->cache, $this->profile, $provider);
        $doc = $service->ensureDocumentEmbedding('article:1', 'Opening', 'A new shop opened.');
        $service->ensureDocumentEmbedding('article:2', 'Council', 'Council met Tuesday.');
        $service->ensureEmbedding('unsubmitted question', 'query');
        $batch = new GeminiEmbeddingBatchService($this->cache, $this->profile, $provider);
        $job = $batch->submit();
        self::assertSame(2, $job['submitted']);
        self::assertSame(['submitted' => 0, 'apiCalls' => 0], $batch->submit());
        self::assertSame(['completed' => 2, 'failed' => 0, 'waiting' => 0, 'apiCalls' => 1], $batch->collect());
        self::assertSame('ready', $service->documentChunks($doc['documentId'])[0]['status']);
        self::assertSame(['completed' => 0, 'failed' => 0], $batch->replay($job['localId']));
        $query = $service->query('new businesses?');
        self::assertFalse($query['cacheHit']);
        self::assertEqualsWithDelta([0.6, 0.8, 0], $this->cache->vector($query['id'], $this->profile), 0.000001);
        self::assertTrue($service->query('new businesses?')['cacheHit']);
        self::assertSame(3, $http->getRequestsCount());
    }

    public function testUncertainSubmissionCannotBeRepeated(): void
    {
        $provider = new GeminiEmbeddingProvider(new MockHttpClient(new JsonMockResponse([], ['http_code' => 500])), 'test-key');
        (new EmbeddingService($this->cache, $this->profile, $provider))->ensureDocumentEmbedding('article:1', '', 'Text');
        $batch = new GeminiEmbeddingBatchService($this->cache, $this->profile, $provider);
        try {
            $batch->submit();
            self::fail('Expected failure');
        } catch (\RuntimeException) {
        }
        $job = $this->cache->execute('SELECT * FROM embedding_batches')->fetch(\PDO::FETCH_ASSOC);
        self::assertSame('submitting', $job['state']);
        self::assertSame(['submitted' => 0, 'apiCalls' => 0], $batch->submit());
        $this->expectException(\LogicException::class);
        $batch->resume($job['id']);
    }

    public function testMalformedResultDoesNotPartiallyApply(): void
    {
        $requests = [];
        $http = new MockHttpClient(function ($method, $url, $options) use (&$requests) {
            if ('POST' === $method) {
                $requests = json_decode($options['body'], true)['batch']['inputConfig']['requests']['requests'];

                return new JsonMockResponse(['name' => 'batches/test']);
            }

            return new JsonMockResponse(['name' => 'batches/test', 'done' => true, 'response' => ['inlinedResponses' => ['inlinedResponses' => [
                ['metadata' => $requests[0]['metadata'], 'response' => ['embedding' => ['values' => [1, 2, 3]]]],
                ['metadata' => $requests[1]['metadata'], 'response' => ['embedding' => ['values' => [1]]]],
            ]]]]);
        });
        $provider = new GeminiEmbeddingProvider($http, 'test-key');
        $service = new EmbeddingService($this->cache, $this->profile, $provider);
        $service->ensureDocumentEmbedding('a', '', 'First');
        $service->ensureDocumentEmbedding('b', '', 'Second');
        $batch = new GeminiEmbeddingBatchService($this->cache, $this->profile, $provider);
        $batch->submit();
        try {
            $batch->collect();
            self::fail('Malformed vector accepted');
        } catch (\UnexpectedValueException) {
        }
        self::assertSame(0, $this->cache->store($this->profile)->count());
    }

    public function testOversizeInputIsRejectedBeforeNetwork(): void
    {
        $provider = new GeminiEmbeddingProvider(new MockHttpClient(fn () => throw new \LogicException('No network expected')), 'test-key');
        $this->expectException(\LengthException::class);
        $provider->embed([str_repeat('a', 8193)], $this->profile);
    }
}

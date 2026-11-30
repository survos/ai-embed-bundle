<?php

declare(strict_types=1);

namespace Survos\AiEmbedBundle\Tests;

use PHPUnit\Framework\TestCase;
use Survos\AiEmbedBundle\DocumentSnapshotSearch;
use Survos\AiEmbedBundle\DuckDbEmbeddingCache;
use Survos\AiEmbedBundle\EmbeddingProfile;
use Survos\AiEmbedBundle\EmbeddingService;
use Survos\AiEmbedBundle\EmbeddingSnapshot;
use Survos\AiEmbedBundle\GeminiEmbeddingProvider;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

final class DocumentSnapshotSearchTest extends TestCase
{
    public function testReadOnlySearchScopesDocumentsAndCachesQuery(): void
    {
        if (!in_array('duckdb', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('PDO DuckDB required.');
        }
        $dir = sys_get_temp_dir().'/snapshot-search-'.bin2hex(random_bytes(6));
        $source = new DuckDbEmbeddingCache($dir.'/source.duckdb');
        $cache = new DuckDbEmbeddingCache($dir.'/query.duckdb');
        $profile = new EmbeddingProfile(GeminiEmbeddingProvider::MODEL, 'test', 3, GeminiEmbeddingProvider::DOCUMENT_PREFIX, GeminiEmbeddingProvider::QUERY_PREFIX, 'gemini');
        $http = new MockHttpClient(new JsonMockResponse(['embedding' => ['values' => [1, 0, 0]]]));
        $provider = new GeminiEmbeddingProvider($http, 'test');
        $service = new EmbeddingService($source, $profile, $provider);
        try {
            $docs = [];
            foreach (['a' => 'New shop opens', 'b' => 'School concert'] as $id => $text) {
                $doc = $service->ensureDocumentEmbedding($id, $text, $text);
                foreach ($service->documentChunks($doc['documentId']) as $chunk) {
                    $source->complete([['id' => $chunk['request_id']]], [[1, 0, 0]], $profile);
                }
                $docs[] = ['documentId' => $doc['documentId']];
            }
            $path = $dir.'/published.duckdb';
            (new EmbeddingSnapshot())->create($source, $path);
            $manifest = ['profileId' => $profile->id(), 'documents' => $docs, 'snapshotSha256' => hash_file('sha256', $path)];
            $queries = new EmbeddingService($cache, $profile, $provider);
            $search = new DocumentSnapshotSearch();
            for ($i = 0; $i < 2; ++$i) {
                $results = $search->search($path, $manifest, $queries, 'new businesses?', [$docs[0]['documentId']]);
                self::assertSame([$docs[0]['documentId']], array_column($results, 'id'));
            }
            self::assertSame(1, $http->getRequestsCount());
            self::assertSame($manifest['snapshotSha256'], hash_file('sha256', $path));
            foreach (['profileId', 'snapshotSha256'] as $field) {
                $bad = $manifest;
                $bad[$field] = 'mismatch';
                try {
                    $search->search($path, $bad, $queries, 'question', [$docs[0]['documentId']]);
                    self::fail('Mismatch accepted');
                } catch (\InvalidArgumentException) {
                    self::assertSame(1, $http->getRequestsCount());
                }
            }
            $this->expectException(\InvalidArgumentException::class);
            $search->search($path, $manifest, $queries, 'question', ['outside']);
        } finally {
            $source->close();
            $cache->close();
            (new Filesystem())->remove($dir);
        }
    }
}

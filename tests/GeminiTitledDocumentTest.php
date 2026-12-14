<?php

declare(strict_types=1);

namespace Survos\AiEmbedBundle\Tests;

use PHPUnit\Framework\TestCase;
use Survos\AiEmbedBundle\Chunking\TokenChunker;
use Survos\AiEmbedBundle\DuckDbEmbeddingCache;
use Survos\AiEmbedBundle\EmbeddingProfile;
use Survos\AiEmbedBundle\EmbeddingService;
use Survos\AiEmbedBundle\EmbeddingSnapshot;
use Survos\AiEmbedBundle\GeminiEmbeddingProvider;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

/** Gemini's `title: {title} | text: {content}` slot is opt-in per profile; untitled profiles keep their ids. */
final class GeminiTitledDocumentTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/gemini-titled-'.bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        gc_collect_cycles();
        (new Filesystem())->remove($this->dir);
    }

    private static function profile(string $documentPrefix): EmbeddingProfile
    {
        return new EmbeddingProfile(GeminiEmbeddingProvider::MODEL, 'test', 3, $documentPrefix, GeminiEmbeddingProvider::QUERY_PREFIX, 'gemini');
    }

    private function service(EmbeddingProfile $profile, array &$sent): EmbeddingService
    {
        $http = new MockHttpClient(function ($method, $url, $options) use (&$sent) {
            $sent[] = json_decode($options['body'], true)['content']['parts'][0]['text'];

            return new JsonMockResponse(['embedding' => ['values' => [3, 4, 0]]]);
        });

        return new EmbeddingService(new DuckDbEmbeddingCache($this->dir.'/cache.duckdb'), $profile, new GeminiEmbeddingProvider($http, 'key'), foreground: true);
    }

    public function testUntitledProfileKeepsItsIdentityAndInputs(): void
    {
        $profile = self::profile(GeminiEmbeddingProvider::DOCUMENT_PREFIX);
        // Pinned from the release before title slots: existing caches must find their documents.
        self::assertSame('19602fc28c11967c1d8835a41390f55419cac73d72d62f4622b2d38f75558a19', $profile->id());
        self::assertFalse($profile->titledDocuments());
        $sent = [];
        $service = $this->service($profile, $sent);
        self::assertSame('3c5e71dc8a2be2bc2c5c8a1c7cea7e303d1c5e8475d689b5fa4a2c681385b2e6',
            $service->documentId('bill:HB1294', 'HB 1294: Title', "Abstract one.\n\nAbstract two."));
        $service->ensureDocumentEmbedding('bill:HB1294', 'HB 1294: Title', "Abstract one.\n\nAbstract two.");
        $service->consume();
        self::assertSame(["title: none | text: HB 1294: Title\n\nAbstract one.\n\nAbstract two."], $sent);
    }

    public function testTitledProfileCarriesTheTitleInEveryChunk(): void
    {
        $profile = self::profile(GeminiEmbeddingProvider::TITLED_DOCUMENT_PREFIX);
        self::assertTrue($profile->titledDocuments());
        self::assertNotSame(self::profile(GeminiEmbeddingProvider::DOCUMENT_PREFIX)->id(), $profile->id());
        self::assertSame('title: none | text: ', $profile->documentPrefixFor("  \n"));
        self::assertSame('title: HB 1294: Roads and bridges | text: ', $profile->documentPrefixFor(" HB 1294:\n Roads  and bridges "));

        $title = 'HB 1294: Roads and bridges';
        $text = implode("\n\n", array_map(fn ($i) => "Paragraph $i ".str_repeat('é', 120), range(1, 12)));
        $maxTokens = 600;
        $sent = [];
        $service = $this->service($profile, $sent);
        $doc = $service->ensureDocumentEmbedding('bill:HB1294', $title, $text, $maxTokens);
        self::assertGreaterThan(1, $doc['chunks'], 'The budget should force several chunks.');
        self::assertSame($doc['chunks'], $service->consume()['completed']);

        $end = 0;
        self::assertCount($doc['chunks'], $sent);
        foreach ($service->documentChunks($doc['documentId']) as $chunk) {
            $slice = mb_substr($text, $chunk['char_start'], $chunk['char_end'] - $chunk['char_start'], 'UTF-8');
            $input = 'title: '.$title.' | text: '.$slice;
            self::assertContains($input, $sent, 'The title fills the slot and the chunk holds only source text.');
            self::assertSame(strlen($input) + 16, (int) $chunk['tokens'], 'Counts cover the exact titled input.');
            self::assertLessThanOrEqual($maxTokens, (int) $chunk['tokens']);
            self::assertSame($end, (int) $chunk['char_start']);
            $end = (int) $chunk['char_end'];
        }
        self::assertSame(mb_strlen($text, 'UTF-8'), $end);

        // Re-ensuring is a cache hit, and a published snapshot validates the titled chunk mapping.
        self::assertSame('ready', $service->ensureDocumentEmbedding('bill:HB1294', $title, $text, $maxTokens)['status']);
        $snapshot = (new EmbeddingSnapshot())->create($service->cache, $this->dir.'/snapshot.duckdb');
        self::assertSame(1, $snapshot['documents']);
        self::assertSame(1, (new EmbeddingSnapshot())->describe($this->dir.'/snapshot.duckdb')['documents']);
    }

    public function testTitledChunkingIsItsOwnPolicyAndBudgetsTheTitle(): void
    {
        $chunker = new TokenChunker();
        self::assertSame('title-newline-newline-v1', $chunker->profile(GeminiEmbeddingProvider::MODEL, 1800)['titlePolicy']);
        self::assertSame('title-in-document-prefix-v1', $chunker->profile(GeminiEmbeddingProvider::MODEL, 1800, true)['titlePolicy']);

        $prefix = self::profile(GeminiEmbeddingProvider::TITLED_DOCUMENT_PREFIX)->documentPrefixFor(str_repeat('t', 100));
        $this->expectException(\InvalidArgumentException::class);
        $chunker->chunks(str_repeat('t', 100), 'body', GeminiEmbeddingProvider::MODEL, strlen($prefix) + 16, $prefix);
    }
}

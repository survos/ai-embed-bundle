<?php

declare(strict_types=1);

namespace Survos\AiEmbedBundle\Tests;

use PHPUnit\Framework\TestCase;
use Survos\AiEmbedBundle\DuckDbEmbeddingCache;
use Survos\AiEmbedBundle\EmbeddingProfile;
use Survos\AiEmbedBundle\EmbeddingProviderInterface;
use Survos\AiEmbedBundle\EmbeddingService;
use Survos\AiEmbedBundle\OpenAiEmbeddingProvider;
use Survos\AiEmbedBundle\SurvosAiEmbedBundle;
use Survos\Kit\SurvosKitBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpKernel\Kernel;

final class ForegroundAndReaderTest extends TestCase
{
    private array $paths = [];

    protected function tearDown(): void
    {
        gc_collect_cycles();
        foreach ($this->paths as $path) {
            foreach (glob($path.'*') ?: [] as $file) {
                is_dir($file) ? (new Filesystem())->remove($file) : unlink($file);
            }
        }
    }

    private function path(): string
    {
        return $this->paths[] = sys_get_temp_dir().'/embedding-fg-'.bin2hex(random_bytes(8)).'.duckdb';
    }

    private static function openAiProfile(int $dimensions = 3): EmbeddingProfile
    {
        return new EmbeddingProfile('text-embedding-3-large', 'test-generation', $dimensions, '', '', 'openai');
    }

    /** Deterministic vectors: each input maps to an axis chosen by its first letter. */
    private static function fakeProvider(): EmbeddingProviderInterface
    {
        return new class implements EmbeddingProviderInterface {
            public int $calls = 0;

            public function embed(array $inputs, EmbeddingProfile $profile): array
            {
                ++$this->calls;

                // Chunk inputs start with the (here empty) title and a blank line.
                return array_map(static fn (string $input): array => match (ltrim($input)[0]) {
                    'a' => [1.0, 0.0, 0.0], 'b' => [0.0, 1.0, 0.0], default => [0.0, 0.0, 1.0],
                }, $inputs);
            }
        };
    }

    public function testHostedProfilesNeedForegroundToConsume(): void
    {
        $service = new EmbeddingService(new DuckDbEmbeddingCache($this->path()), self::openAiProfile(), self::fakeProvider());
        $service->ensureDocumentEmbedding('k/1', '', 'alpha');
        $this->expectException(\LogicException::class);
        $service->consume();
    }

    public function testForegroundDocumentsCurrentVersionsBulkVectorsAndReferenceSearch(): void
    {
        $path = $this->path();
        $provider = self::fakeProvider();
        $service = new EmbeddingService(new DuckDbEmbeddingCache($path, vectorType: 'FLOAT'), self::openAiProfile(), $provider, foreground: true);
        $service->ensureDocumentEmbedding('k/1', '', 'alpha archive');
        $service->ensureDocumentEmbedding('k/2', '', 'beta archive');
        $old = $service->documentId('k/3', '', 'alpha old text');
        $service->ensureDocumentEmbedding('k/3', '', 'alpha old text');
        // The latest ensured version replaces the old one as k/3's current document.
        $service->ensureDocumentEmbedding('k/3', '', 'cobalt new text');
        self::assertSame(['modelCalls' => 1, 'completed' => 4], $service->consume(64));

        $current = $service->documentId('k/3', '', 'cobalt new text');
        $vectors = $service->documentVectors([$service->documentId('k/1', '', 'alpha archive'), $current, 'missing']);
        self::assertCount(2, $vectors);
        self::assertEqualsWithDelta([[0.0, 0.0, 1.0]], $vectors[$current], 1e-6);
        self::assertArrayHasKey($old, $service->documentVectors([$old]), 'Earlier versions stay addressable by their exact id.');

        self::assertSame(['k/1'], array_keys($service->nearestReferences([1.0, 0.0, 0.0], 0.9)),
            'k/3 no longer matches: its current document moved to the third axis.');
        self::assertSame(['k/3', 'k/1', 'k/2'], array_keys($service->nearestReferences([0.1, 0.0, 1.0])));
        self::assertSame('FLOAT[3]', $service->cache->execute("SELECT data_type FROM information_schema.columns WHERE table_name = ? AND column_name = 'embedding'", ['vectors_'.self::openAiProfile()->id()])->fetchColumn());
        $service->cache->close();

        // Readers share the file and never write; a writer cannot open it while they hold it.
        $reader = $service->reader();
        $second = $service->reader();
        self::assertCount(2, $reader->documentVectors([$service->documentId('k/1', '', 'alpha archive'), $current]));
        self::assertSame(['k/1'], array_keys($second->nearestReferences([1.0, 0.0, 0.0], 0.9)));
        try {
            (new DuckDbEmbeddingCache($path))->connection();
            self::fail('A writer must not open the cache while readers hold it.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('in use', $e->getMessage());
        }
        $this->expectException(\LogicException::class);
        $reader->ensureDocumentEmbedding('k/4', '', 'alpha');
    }

    public function testReaderRefusesAMissingCache(): void
    {
        $this->expectException(\RuntimeException::class);
        (new DuckDbEmbeddingCache($this->path(), readOnly: true))->connection();
    }

    public function testOpenAiProviderRequestOrderingAndValidation(): void
    {
        $sent = null;
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$sent): MockResponse {
            $sent = [$method, $url, json_decode($options['body'], true), $options['normalized_headers']['authorization'][0] ?? null];

            // Deliberately out of order: the provider must sort by index.
            return new MockResponse(json_encode(['data' => [
                ['index' => 1, 'embedding' => [0.0, 3.0, 4.0]],
                ['index' => 0, 'embedding' => [2.0, 0.0, 0.0]],
            ]]));
        });
        $vectors = (new OpenAiEmbeddingProvider($http, 'test-key'))->embed(['first', 'second'], self::openAiProfile());
        self::assertSame('POST', $sent[0]);
        self::assertSame(['model' => 'text-embedding-3-large', 'input' => ['first', 'second'], 'encoding_format' => 'float', 'dimensions' => 3], $sent[2]);
        self::assertSame('Authorization: Bearer test-key', $sent[3]);
        self::assertEqualsWithDelta([[1.0, 0.0, 0.0], [0.0, 0.6, 0.8]], $vectors, 1e-9, 'Vectors are L2-normalized.');

        $short = new MockHttpClient(new MockResponse(json_encode(['data' => [['index' => 0, 'embedding' => [1.0, 0.0]]]])));
        $this->expectException(\UnexpectedValueException::class);
        (new OpenAiEmbeddingProvider($short, 'test-key'))->embed(['only'], self::openAiProfile());
    }

    public function testOpenAiProfileGuard(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        OpenAiEmbeddingProvider::guard(new EmbeddingProfile('text-embedding-3-small', 'g', 3072, '', '', 'openai'));
    }

    public function testNamedProfilesAreAutowirable(): void
    {
        $directory = sys_get_temp_dir().'/ai-embed-profiles-'.bin2hex(random_bytes(8));
        $this->paths[] = $directory;
        $kernel = new class($directory) extends Kernel {
            public function __construct(private readonly string $directory)
            {
                parent::__construct('test', true);
            }

            public function registerBundles(): iterable
            {
                yield new FrameworkBundle();
                yield new SurvosKitBundle();
                yield new SurvosAiEmbedBundle();
            }

            public function registerContainerConfiguration(LoaderInterface $loader): void
            {
                $loader->load(function (ContainerBuilder $container): void {
                    $container->loadFromExtension('survos_ai_embed', ['enabled' => true, 'cache_path' => $this->directory.'/shared.duckdb', 'profiles' => [
                        'catalog' => ['provider' => 'openai', 'model' => 'text-embedding-3-large', 'revision' => 'g1', 'dimensions' => 3072,
                            'cache_path' => $this->directory.'/catalog.duckdb', 'foreground' => true, 'memory_limit' => '256MB'],
                        'local' => ['provider' => 'ollama', 'model' => 'nomic-embed-text:v1.5', 'revision' => 'digest', 'dimensions' => 768],
                    ]]);
                    $container->loadFromExtension('framework', ['secret' => 'ai-embed-test', 'http_method_override' => false]);
                    $container->register('probe', \ArrayObject::class)->setPublic(true)->setArguments([[
                        new \Symfony\Component\DependencyInjection\Reference('ai_embed.service.catalog'),
                        new \Symfony\Component\DependencyInjection\Reference('ai_embed.service.local'),
                        new \Symfony\Component\DependencyInjection\Reference(EmbeddingService::class.' $catalogEmbeddings'),
                    ]]);
                });
            }

            public function getProjectDir(): string
            {
                return $this->directory;
            }
        };
        $kernel->boot();
        [$catalog, $local, $aliased] = $kernel->getContainer()->get('probe')->getArrayCopy();
        self::assertSame($catalog, $aliased);
        self::assertTrue($catalog->foreground);
        self::assertSame('text-embedding-3-large', $catalog->profile->model);
        self::assertSame('FLOAT', $catalog->cache->vectorType);
        self::assertSame($directory.'/catalog.duckdb', $catalog->cache->path);
        self::assertSame($directory.'/shared.duckdb', $local->cache->path, 'Without a cache_path a profile shares the root cache.');
        self::assertFalse($local->foreground);
        $kernel->shutdown();
    }
}

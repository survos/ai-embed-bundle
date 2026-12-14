<?php

declare(strict_types=1);

namespace Survos\AiEmbedBundle\Tests;

use PHPUnit\Framework\TestCase;
use Survos\AiEmbedBundle\DuckDbEmbeddingCache;
use Survos\AiEmbedBundle\EmbeddingProfile;
use Survos\AiEmbedBundle\SurvosAiEmbedBundle;
use Survos\Kit\SurvosKitBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Contracts\Service\ResetInterface;

/** A long-running worker must not keep the cache's writer lock while it waits for messages. */
final class ResettableCacheTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/ai-embed-reset-'.bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        gc_collect_cycles();
        (new Filesystem())->remove($this->dir);
    }

    public function testResetReleasesTheLockAndTheNextCallReopens(): void
    {
        $profile = new EmbeddingProfile('text-embedding-3-large', 'test', 3, '', '', 'openai');
        $worker = new DuckDbEmbeddingCache($this->dir.'/cache.duckdb');
        $worker->ensure('kept across a reset', $profile);
        self::assertInstanceOf(ResetInterface::class, $worker);

        $console = new DuckDbEmbeddingCache($this->dir.'/cache.duckdb');
        try {
            $console->connection();
            self::fail('An open writer must exclude a second writer.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('in use', $e->getMessage());
        }

        $worker->reset();
        self::assertFalse($worker->isOpen());
        $worker->reset(); // idempotent on a closed cache
        self::assertSame(1, (int) $console->execute('SELECT count(*) FROM requests')->fetchColumn());
        $console->close();

        // The worker reopens on its next call, with its data intact.
        self::assertSame('pending', $worker->ensure('kept across a reset', $profile)['status']);
        self::assertTrue($worker->isOpen());
        $worker->close();
    }

    public function testResetLeavesAnOpenTransactionAlone(): void
    {
        $cache = new DuckDbEmbeddingCache($this->dir.'/cache.duckdb');
        $db = $cache->connection();
        $db->beginTransaction();
        $cache->reset();
        self::assertTrue($cache->isOpen());
        $db->commit();
        unset($db);
        $cache->reset();
        self::assertFalse($cache->isOpen());
    }

    public function testServicesResetterClosesEveryCacheService(): void
    {
        $kernel = new class($this->dir) extends Kernel {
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
                    $container->loadFromExtension('survos_ai_embed', ['enabled' => true, 'cache_path' => $this->directory.'/root.duckdb', 'profiles' => [
                        'other' => ['provider' => 'openai', 'model' => 'text-embedding-3-large', 'revision' => 'g1', 'dimensions' => 3,
                            'cache_path' => $this->directory.'/other.duckdb'],
                    ]]);
                    $container->loadFromExtension('framework', ['secret' => 'ai-embed-test', 'http_method_override' => false, 'test' => true]);
                });
            }

            public function getProjectDir(): string
            {
                return $this->directory;
            }
        };
        $kernel->boot();
        try {
            $container = $kernel->getContainer()->get('test.service_container');
            $caches = [$container->get(DuckDbEmbeddingCache::class), $container->get('ai_embed.cache.other')];
            foreach ($caches as $cache) {
                $cache->connection();
                self::assertTrue($cache->isOpen());
            }
            // Messenger's ResetServicesListener calls this after every handled message.
            $container->get('services_resetter')->reset();
            foreach ($caches as $cache) {
                self::assertFalse($cache->isOpen(), $cache->path.' should be closed by kernel.reset');
            }
        } finally {
            $kernel->shutdown();
        }
    }
}

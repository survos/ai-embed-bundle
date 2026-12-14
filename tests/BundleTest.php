<?php

declare(strict_types=1);

namespace Survos\AiEmbedBundle\Tests;

use PHPUnit\Framework\TestCase;
use Survos\AiEmbedBundle\GeminiEmbeddingProvider;
use Survos\AiEmbedBundle\SurvosAiEmbedBundle;
use Survos\Kit\SurvosKitBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\Kernel;

final class BundleTest extends TestCase
{
    public static function configurations(): iterable
    {
        yield 'disabled' => [[]];
        yield 'gemini' => [[
            'enabled' => true, 'provider' => 'gemini', 'model' => GeminiEmbeddingProvider::MODEL,
            'revision' => 'test', 'dimensions' => 1024,
            'document_prefix' => GeminiEmbeddingProvider::DOCUMENT_PREFIX,
            'query_prefix' => GeminiEmbeddingProvider::QUERY_PREFIX,
        ]];
        yield 'gemini with title slot' => [[
            'enabled' => true, 'provider' => 'gemini', 'model' => GeminiEmbeddingProvider::MODEL,
            'revision' => 'test', 'dimensions' => 1024,
            'document_prefix' => GeminiEmbeddingProvider::TITLED_DOCUMENT_PREFIX,
            'query_prefix' => GeminiEmbeddingProvider::QUERY_PREFIX,
        ]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('configurations')]
    public function testBundleBootsWithoutDatabaseOrProviderCredentials(array $config): void
    {
        $directory = sys_get_temp_dir().'/ai-embed-kernel-'.bin2hex(random_bytes(8));
        $kernel = new class($directory, $config) extends Kernel {
            public function __construct(private readonly string $directory, private readonly array $config)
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
                $loader->load(function ($container): void {
                    $container->loadFromExtension('survos_ai_embed', $this->config);
                    $container->loadFromExtension('framework', ['secret' => 'ai-embed-test', 'http_method_override' => false]);
                });
            }

            public function getCacheDir(): string
            {
                return $this->directory.'/cache';
            }

            public function getLogDir(): string
            {
                return $this->directory.'/log';
            }
        };
        try {
            $kernel->boot();
            self::assertInstanceOf(SurvosAiEmbedBundle::class, $kernel->getBundle('SurvosAiEmbedBundle'));
            self::assertFalse($kernel->getContainer()->has('doctrine'));
        } finally {
            $kernel->shutdown();
            (new Filesystem())->remove($directory);
        }
    }
}

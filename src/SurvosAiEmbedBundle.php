<?php

declare(strict_types=1);

namespace Survos\AiEmbedBundle;

use Survos\Kit\AbstractSurvosBundle;
use Survos\Kit\SurvosKitBundle;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Kernel\RequiredBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

#[RequiredBundle(SurvosKitBundle::class)]
// Symfony\Component\HttpKernel\Bundle\Bundle <-- Flex auto-registration marker (see Survos\Kit\AbstractSurvosBundle)
final class SurvosAiEmbedBundle extends AbstractSurvosBundle
{
    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()->children()
            ->booleanNode('enabled')->defaultFalse()->end()
            ->scalarNode('remote_storage')->defaultNull()->end()
            ->arrayNode('s3')->addDefaultsIfNotSet()->children()
                ->scalarNode('bucket')->defaultValue('')->end()
                ->scalarNode('region')->defaultValue('us-east-1')->end()
                ->scalarNode('endpoint')->defaultValue('')->end()
                ->scalarNode('prefix')->defaultValue('')->end()
                ->scalarNode('access_key')->defaultValue('')->end()
                ->scalarNode('secret_key')->defaultValue('')->end()
                ->scalarNode('session_token')->defaultValue('')->end()
                ->booleanNode('path_style')->defaultTrue()->end()
            ->end()->end()
            ->scalarNode('cache_path')->defaultValue('%kernel.project_dir%/var/embeddings/cache.duckdb')->end()
            ->scalarNode('provider')->defaultValue('ollama')->end()
            ->scalarNode('document_prefix')->defaultValue('search_document: ')->end()
            ->scalarNode('query_prefix')->defaultValue('search_query: ')->end()
            ->scalarNode('gemini_api_key')->defaultValue('%env(string:default::GEMINI_API_KEY)%')->end()
            ->scalarNode('api_key')->defaultValue('%env(string:default::OPENAI_API_KEY)%')->end()
            ->scalarNode('model')->defaultValue('nomic-embed-text:v1.5')->end()
            ->scalarNode('revision')->defaultValue('0a109f422b47e3a30ba2b10eca18548e944e8a23073ee3f3e947efcf3c45e59f')->end()
            ->integerNode('dimensions')->min(1)->defaultValue(768)->end()
            ->scalarNode('url')->defaultValue('http://localhost:11434')->end()
            ->booleanNode('foreground')->defaultFalse()->info('Let ai:embed:consume call a hosted provider directly instead of batch jobs.')->end()
            ->enumNode('vector_type')->values(['DOUBLE', 'FLOAT'])->defaultValue('DOUBLE')->info('Element type for new vector tables; FLOAT halves storage at float32 precision.')->end()
            ->scalarNode('memory_limit')->defaultNull()->info('DuckDB memory_limit for the cache, e.g. 512MB.')->end()
            ->arrayNode('profiles')
                ->info('Further named profiles, autowired as EmbeddingService $<name>Embeddings. Without cache_path they share the root cache file and its writer lock.')
                ->useAttributeAsKey('name')
                ->arrayPrototype()->children()
                    ->enumNode('provider')->values(['ollama', 'openai', 'gemini'])->isRequired()->end()
                    ->scalarNode('model')->isRequired()->cannotBeEmpty()->end()
                    ->scalarNode('revision')->isRequired()->cannotBeEmpty()->end()
                    ->integerNode('dimensions')->min(1)->isRequired()->end()
                    ->scalarNode('document_prefix')->defaultValue('')->end()
                    ->scalarNode('query_prefix')->defaultValue('')->end()
                    ->scalarNode('url')->defaultValue('http://localhost:11434')->end()
                    ->scalarNode('cache_path')->defaultNull()->end()
                    ->booleanNode('foreground')->defaultFalse()->end()
                    ->enumNode('vector_type')->values(['DOUBLE', 'FLOAT'])->defaultValue('FLOAT')->end()
                    ->scalarNode('memory_limit')->defaultNull()->end()
                ->end()->end()
            ->end()
        ->end();
    }

    /** One provider service per profile, so each can carry its own endpoint or credentials. */
    private function provider(string $id, string $provider, string $url, array $config, $services): string
    {
        match ($provider) {
            'gemini' => $services->set($id, GeminiEmbeddingProvider::class)->args([service('ai_embed.http'), $config['gemini_api_key']]),
            'openai' => $services->set($id, OpenAiEmbeddingProvider::class)->args([service('ai_embed.http'), $config['api_key']]),
            default => $services->set($id, OllamaEmbeddingProvider::class)->args([service('ai_embed.http'), $url]),
        };

        return $id;
    }

    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        parent::loadExtension($config, $container, $builder);
        $services = $container->services()->defaults()->autowire()->autoconfigure();
        $services->set(DuckDbEmbeddingCache::class)->args([$config['cache_path'], false, $config['memory_limit'], $config['vector_type']]);
        $services->set(EmbeddingSnapshot::class);
        $storage = $services->set(EmbeddingStorageService::class)->arg('$s3', $config['s3'])->arg('$remote', null);
        if ($config['remote_storage']) {
            $storage->arg('$remote', service($config['remote_storage']));
        }
        if (!$config['enabled']) {
            return;
        }
        $services = $container->services()->defaults()->autowire()->autoconfigure();
        $services->set('ai_embed.http', HttpClientInterface::class)->factory([HttpClient::class, 'create']);
        $services->set(EmbeddingProfile::class)->args([$config['model'], $config['revision'], $config['dimensions'], $config['document_prefix'], $config['query_prefix'], $config['provider']]);
        $services->set(OllamaEmbeddingProvider::class)->args([service('ai_embed.http'), $config['url']]);
        if ('gemini' === $config['provider']) {
            $services->set(GeminiEmbeddingProvider::class)->args([service('ai_embed.http'), $config['gemini_api_key']]);
            $services->alias(EmbeddingProviderInterface::class, GeminiEmbeddingProvider::class);
            $services->set(GeminiEmbeddingBatchService::class);
        } elseif ('openai' === $config['provider']) {
            $services->set(OpenAiEmbeddingProvider::class)->args([service('ai_embed.http'), $config['api_key']]);
            $services->alias(EmbeddingProviderInterface::class, OpenAiEmbeddingProvider::class);
        } else {
            $services->alias(EmbeddingProviderInterface::class, OllamaEmbeddingProvider::class);
        }
        $services->set(EmbeddingService::class)->arg('$foreground', $config['foreground']);
        foreach ($config['profiles'] as $name => $profile) {
            $cache = DuckDbEmbeddingCache::class;
            // A second instance on the same file would contend with the first for its lock.
            if (null !== $profile['cache_path'] && $profile['cache_path'] !== $config['cache_path']) {
                $cache = 'ai_embed.cache.'.$name;
                $services->set($cache, DuckDbEmbeddingCache::class)->args([$profile['cache_path'], false, $profile['memory_limit'], $profile['vector_type']]);
            }
            $services->set('ai_embed.profile.'.$name, EmbeddingProfile::class)->args([$profile['model'], $profile['revision'], $profile['dimensions'], $profile['document_prefix'], $profile['query_prefix'], $profile['provider']]);
            $provider = $this->provider('ai_embed.provider.'.$name, $profile['provider'], $profile['url'], $config, $services);
            $services->set('ai_embed.service.'.$name, EmbeddingService::class)
                ->arg('$cache', service($cache))->arg('$profile', service('ai_embed.profile.'.$name))
                ->arg('$provider', service($provider))->arg('$foreground', $profile['foreground']);
            $builder->registerAliasForArgument('ai_embed.service.'.$name, EmbeddingService::class, $name.'Embeddings');
        }
        $services->set(BatchHttpClient::class)->args([service('ai_embed.http'), service(DuckDbEmbeddingCache::class), service(EmbeddingProfile::class)]);
        $services->set('ai_embed.batch_client', \Tacman\AiBatch\Service\OpenAiBatchClient::class)->args([service(BatchHttpClient::class), $config['api_key']]);
        $services->set(OpenAiEmbeddingBatchService::class)->arg('$client', service('ai_embed.batch_client'));
    }
}

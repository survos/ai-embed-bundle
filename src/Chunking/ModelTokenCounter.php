<?php

declare(strict_types=1);

namespace Survos\AiEmbedBundle\Chunking;

use Codewithkyrian\Tokenizers\Tokenizer;
use Yethee\Tiktoken\EncoderProvider;

/** Counts the complete provider input, including task prefixes and model special tokens. */
final class ModelTokenCounter
{
    public const NOMIC = 'nomic-embed-text:v1.5';
    /** Qwen3-Embedding through Ollama (0.6b, 4b, 8b and their quantizations). No tokenizer is bundled for it. */
    public const QWEN3_PREFIX = 'qwen3-embedding:';
    private ?Tokenizer $nomic = null;
    private ?EncoderProvider $openai = null;

    public function profile(string $model): array
    {
        if ('gemini-embedding-2' === $model) {
            return ['model' => $model, 'tokenizer' => 'utf8-byte-upper-bound-v1', 'contextTokens' => 8192,
                'documentPrefix' => \Survos\AiEmbedBundle\GeminiEmbeddingProvider::DOCUMENT_PREFIX,
                'queryPrefix' => \Survos\AiEmbedBundle\GeminiEmbeddingProvider::QUERY_PREFIX, 'specialTokens' => false, 'countBasis' => 'conservative bytes plus 16; not billed tokens'];
        }
        if (str_starts_with($model, self::QWEN3_PREFIX)) {
            // Prefixes come from the profile: Qwen3 takes an instruction on queries and none on documents.
            return ['model' => $model, 'tokenizer' => 'utf8-byte-upper-bound-v1', 'contextTokens' => 8192,
                'documentPrefix' => '', 'queryPrefix' => '', 'specialTokens' => false, 'countBasis' => 'conservative bytes plus 16'];
        }
        if (self::NOMIC === $model) {
            $root = dirname(__DIR__, 2).'/resources/tokenizers/nomic-embed-text-v1.5';
            $provenance = json_decode(file_get_contents($root.'/provenance.json'), true, flags: JSON_THROW_ON_ERROR);

            return ['model' => $model, 'tokenizer' => 'bert-wordpiece', 'revision' => $provenance['revision'],
                'sha256' => $provenance['sha256'], 'contextTokens' => 2048, 'documentPrefix' => 'search_document: ', 'queryPrefix' => 'search_query: ', 'specialTokens' => true];
        }
        if (!in_array($model, ['text-embedding-3-small', 'text-embedding-3-large', 'text-embedding-ada-002'], true)) {
            throw new \InvalidArgumentException('Unsupported embedding tokenizer: '.$model);
        }

        return ['model' => $model, 'tokenizer' => 'cl100k_base', 'contextTokens' => 8191,
            'documentPrefix' => '', 'queryPrefix' => '', 'specialTokens' => false];
    }

    public function input(string $text, string $model, string $purpose = 'document'): string
    {
        if (!in_array($purpose, ['document', 'query'], true)) {
            throw new \InvalidArgumentException('Purpose must be document or query.');
        }

        return $this->profile($model)[$purpose.'Prefix'].$text;
    }

    public function count(string $text, string $model, string $purpose = 'document'): int
    {
        return $this->countInput($this->input($text, $model, $purpose), $model);
    }

    /** Counts an input that already carries its task prefix, such as one with a document title in it. */
    public function countInput(string $input, string $model): int
    {
        $this->profile($model);
        if ('gemini-embedding-2' === $model || str_starts_with($model, self::QWEN3_PREFIX)) {
            return strlen($input) + 16;
        }
        if (self::NOMIC === $model) {
            if (null === $this->nomic) {
                $root = dirname(__DIR__, 2).'/resources/tokenizers/nomic-embed-text-v1.5';
                foreach ($this->profile($model)['sha256'] as $file => $hash) {
                    if (hash_file('sha256', $root.'/'.$file) !== $hash) {
                        throw new \RuntimeException('Tokenizer checksum mismatch: '.$file);
                    }
                }
                $this->nomic = Tokenizer::fromFile($root.'/tokenizer.json', $root.'/tokenizer_config.json');
            }

            return count($this->nomic->encode($input, addSpecialTokens: true)->ids);
        }
        $this->openai ??= new EncoderProvider();

        return count($this->openai->getForModel($model)->encode($input));
    }
}

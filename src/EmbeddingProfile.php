<?php

declare(strict_types=1);

namespace Survos\AiEmbedBundle;

final readonly class EmbeddingProfile
{
    /** A document prefix holding this placeholder carries each document's title in that slot. */
    public const TITLE_PLACEHOLDER = '{title}';

    public function __construct(
        public string $model,
        public string $revision,
        public int $dimensions = 768,
        public string $documentPrefix = 'search_document: ',
        public string $queryPrefix = 'search_query: ',
        public string $provider = 'ollama',
        public string $normalization = 'l2',
    ) {
        if ('' === $model || '' === $revision || $dimensions < 1) {
            throw new \InvalidArgumentException('A model, immutable revision and positive dimensions are required.');
        }
    }

    public function id(): string
    {
        return hash('sha256', json_encode($this, JSON_THROW_ON_ERROR));
    }

    /** Whether document titles go into the prefix's title slot rather than the chunk text. */
    public function titledDocuments(): bool
    {
        return str_contains($this->documentPrefix, self::TITLE_PLACEHOLDER);
    }

    /**
     * The document prefix for one title. Without a title slot it is the fixed prefix. A blank title
     * reads "none", as in Gemini's untitled format; whitespace runs collapse to one space.
     */
    public function documentPrefixFor(string $title): string
    {
        $title = trim((string) preg_replace('/\s+/u', ' ', $title));

        return str_replace(self::TITLE_PLACEHOLDER, '' === $title ? 'none' : $title, $this->documentPrefix);
    }

    /** The exact provider input for one chunk of a titled document. */
    public function documentInput(string $title, string $chunk): string
    {
        return $this->titledDocuments()
            ? $this->documentPrefixFor($title).$chunk
            : $this->documentPrefix.$title."\n\n".$chunk;
    }

    public function input(string $text, string $purpose): string
    {
        return match ($purpose) {
            'document' => $this->documentPrefixFor('').$text,
            'query' => $this->queryPrefix.$text,
            default => throw new \InvalidArgumentException('Unknown embedding purpose.'),
        };
    }
}

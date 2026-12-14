<?php

declare(strict_types=1);

namespace Survos\AiEmbedBundle;

use Survos\AiEmbedBundle\Chunking\TokenChunker;
use Survos\JsonlBundle\IO\JsonlWriter;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Style\SymfonyStyle;

final readonly class EmbeddingService
{
    /**
     * @param bool $foreground let consume() call a hosted provider directly (OpenAI /v1/embeddings,
     *                         Gemini embedContent) instead of requiring provider batch jobs; suits
     *                         small or interactive sets, at the synchronous price
     */
    public function __construct(public DuckDbEmbeddingCache $cache, public EmbeddingProfile $profile,
        private EmbeddingProviderInterface $provider, private TokenChunker $chunker = new TokenChunker(),
        public bool $foreground = false)
    {
    }

    public function forProfile(EmbeddingProfile $profile): self
    {
        return new self($this->cache, $profile, $this->provider, $this->chunker, $this->foreground);
    }

    /** The same profile over a read-only view of the cache: lookups and searches, never writes. */
    public function reader(): self
    {
        return new self($this->cache->reader(), $this->profile, $this->provider, $this->chunker, $this->foreground);
    }

    /** Identity of one exact document version; pure, so readers can locate it without writing. */
    public function documentId(string $reference, string $title, string $text, int $maxTokens = 1800): string
    {
        return hash('sha256', json_encode([$reference, $title, $text, $this->profile->id(), $this->chunking($maxTokens)], JSON_THROW_ON_ERROR));
    }

    private function chunking(int $maxTokens): array
    {
        return $this->chunker->profile($this->profile->model, $maxTokens, $this->profile->titledDocuments());
    }

    public function ensureEmbedding(string $text, string $purpose = 'document'): array
    {
        return $this->cache->ensure($this->profile->input($text, $purpose), $this->profile);
    }

    public function ensureDocumentEmbedding(string $reference, string $title, string $text, int $maxTokens = 1800): array
    {
        if ('' === trim($reference) || '' === trim($text)) {
            throw new \InvalidArgumentException('Document reference and text must not be empty.');
        }
        $chunking = $this->chunking($maxTokens);
        // A title slot matches the tokenizer's untitled prefix once filled with "none".
        if ($chunking['tokenizer']['documentPrefix'] !== $this->profile->documentPrefixFor('')) {
            throw new \InvalidArgumentException('Document prefix must match the model-aware tokenizer profile.');
        }
        $id = $this->documentId($reference, $title, $text, $maxTokens);
        $this->cache->register($this->profile);
        // Reimport takes the fast path: no tokenization and no provider access.
        if (!$this->cache->execute('SELECT id FROM documents WHERE id = ?', [$id])->fetchColumn()) {
            $titled = $this->profile->titledDocuments();
            $chunks = $this->chunker->chunks($title, $text, $this->profile->model, $maxTokens, $titled ? $this->profile->documentPrefixFor($title) : null);
            $db = $this->cache->connection();
            $db->beginTransaction();
            try {
                $this->cache->execute('INSERT INTO documents VALUES (?, ?, ?, ?, ?, CAST(? AS JSON))', [$id, $reference, $this->profile->id(), $title, $text, json_encode($chunking, JSON_THROW_ON_ERROR)]);
                foreach ($chunks as $i => $chunk) {
                    $request = $titled
                        ? $this->cache->ensure($this->profile->documentInput($title, $chunk['text']), $this->profile)
                        : $this->ensureEmbedding($chunk['text']);
                    $this->cache->execute('INSERT INTO chunks VALUES (?, ?, ?, ?, ?, ?)', [$id, $i, $chunk['charStart'], $chunk['charEnd'], $chunk['tokenCount'], $request['id']]);
                }
                $db->commit();
            } catch (\Throwable $e) {
                $db->rollBack();
                throw $e;
            }
        }
        // The latest ensured version is the reference's current document, for reference-level search.
        $this->cache->execute('INSERT INTO current_documents VALUES (?, ?, ?) ON CONFLICT (profile_id, reference) DO UPDATE SET document_id = EXCLUDED.document_id',
            [$this->profile->id(), $reference, $id]);
        $chunks = $this->documentChunks($id);
        $ready = count(array_filter($chunks, fn ($c) => 'ready' === $c['status']));

        return ['documentId' => $id, 'status' => $ready === count($chunks) ? 'ready' : 'pending', 'chunks' => count($chunks), 'cacheHits' => $ready, 'pending' => count($chunks) - $ready];
    }

    public function documentChunks(string $id): array
    {
        return $this->cache->execute('SELECT c.*, r.status FROM chunks c JOIN requests r ON c.request_id = r.id WHERE c.document_id = ? ORDER BY c.ordinal', [$id])->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** Foreground, cache-first query. Never steals a request owned by a batch. */
    public function query(string $text): array
    {
        if ('' === trim($text)) {
            throw new \InvalidArgumentException('Query must not be empty.');
        }
        $request = $this->ensureEmbedding($text, 'query');
        if ($request['cacheHit']) {
            return $request;
        }
        if ('submitted' === $request['status']) {
            throw new \LogicException('Query input belongs to a pending batch.');
        }
        $id = bin2hex(random_bytes(16));
        $this->cache->execute("INSERT INTO provider_calls (id, profile_id, inputs, status, operation) VALUES (?, ?, 1, 'started', 'query')", [$id, $this->profile->id()]);
        $this->cache->execute('UPDATE requests SET attempts = attempts + 1 WHERE id = ?', [$request['id']]);
        try {
            $vectors = $this->provider->embed([$this->profile->input($text, 'query')], $this->profile);
            $this->cache->complete([$request], $vectors, $this->profile);
            $this->cache->execute("UPDATE provider_calls SET status = 'ready' WHERE id = ?", [$id]);
        } catch (\Throwable $e) {
            $this->cache->execute("UPDATE requests SET status = 'failed', error = ? WHERE id = ?", [get_class($e), $request['id']]);
            $this->cache->execute("UPDATE provider_calls SET status = 'failed' WHERE id = ?", [$id]);
            throw $e;
        }
        $result = $this->ensureEmbedding($text, 'query');
        $result['cacheHit'] = false;

        return $result;
    }

    /**
     * Chunk vectors for exact document versions, in ordinal order, from one indexed lookup.
     *
     * @param list<string> $documentIds
     *
     * @return array<string, list<list<float>>> only documents whose every chunk is ready
     */
    public function documentVectors(array $documentIds): array
    {
        if ([] === $documentIds) {
            return [];
        }
        $chunks = [];
        foreach (array_chunk(array_values(array_unique($documentIds)), 500) as $ids) {
            $rows = $this->cache->execute('SELECT document_id, ordinal, request_id FROM chunks WHERE document_id IN ('
                .implode(',', array_fill(0, count($ids), '?')).') ORDER BY document_id, ordinal', $ids)->fetchAll(\PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $chunks[$row['document_id']][] = $row['request_id'];
            }
        }
        $vectors = $this->cache->vectors(array_merge(...array_values($chunks ?: [[]])), $this->profile);
        $documents = [];
        foreach ($chunks as $documentId => $requestIds) {
            if (array_all($requestIds, static fn (string $id): bool => isset($vectors[$id]))) {
                $documents[$documentId] = array_map(static fn (string $id): array => $vectors[$id], $requestIds);
            }
        }

        return $documents;
    }

    /**
     * References whose current document has a chunk at or above the cosine similarity cutoff, best
     * first, scored by their best chunk. The query vector must come from this same profile.
     *
     * @param list<float> $queryVector
     *
     * @return array<string, float> reference => score
     */
    public function nearestReferences(array $queryVector, float $minimumSimilarity = 0.0, ?int $limit = null): array
    {
        if (count($queryVector) !== $this->profile->dimensions) {
            throw new \InvalidArgumentException('Query vector dimensions do not match the profile.');
        }
        $type = $this->cache->vectorType.'['.$this->profile->dimensions.']';
        $rows = $this->cache->execute('SELECT cd.reference, max(array_cosine_similarity(v.embedding, CAST(? AS '.$type.'))) AS score
            FROM current_documents cd JOIN chunks c ON c.document_id = cd.document_id JOIN "vectors_'.$this->profile->id().'" v ON v.id = c.request_id
            WHERE cd.profile_id = ? GROUP BY cd.reference HAVING score >= ? ORDER BY score DESC, cd.reference'.(null === $limit ? '' : ' LIMIT '.max(1, $limit)),
            [json_encode($queryVector, JSON_THROW_ON_ERROR), $this->profile->id(), $minimumSimilarity])->fetchAll(\PDO::FETCH_KEY_PAIR);

        return array_map('floatval', $rows);
    }

    /** One bounded drain. Failed requests are retried on the next invocation, never in a tight loop. */
    public function consume(int $batchSize = 8, int $limit = 1000): array
    {
        if ($batchSize < 1 || $batchSize > 64 || $limit < 1) {
            throw new \InvalidArgumentException('Expected batch size 1–64 and positive limit.');
        }
        $this->cache->register($this->profile);
        $requests = $this->cache->execute("SELECT id, input FROM requests WHERE profile_id = ? AND status IN ('pending', 'failed') ORDER BY id LIMIT ".$limit, [$this->profile->id()])->fetchAll(\PDO::FETCH_ASSOC);
        if ($requests && !$this->foreground && in_array($this->profile->provider, ['openai', 'gemini'], true)) {
            throw new \LogicException('Use the provider batch submit/collect commands for hosted document embeddings, or configure the profile as foreground.');
        }
        $calls = 0;
        $completed = 0;
        foreach (array_chunk($requests, $batchSize) as $batch) {
            $callId = bin2hex(random_bytes(16));
            // Persist attempted calls before network access, including failures/crashes.
            $this->cache->execute("INSERT INTO provider_calls (id, profile_id, inputs, status) VALUES (?, ?, ?, 'started')", [$callId, $this->profile->id(), count($batch)]);
            foreach ($batch as $request) {
                $this->cache->execute('UPDATE requests SET attempts = attempts + 1 WHERE id = ?', [$request['id']]);
            }
            ++$calls;
            try {
                $vectors = $this->provider->embed(array_column($batch, 'input'), $this->profile);
                $this->cache->complete($batch, $vectors, $this->profile);
                $this->cache->execute("UPDATE provider_calls SET status = 'ready' WHERE id = ?", [$callId]);
                $completed += count($batch);
            } catch (\Throwable $e) {
                foreach ($batch as $request) {
                    $this->cache->execute("UPDATE requests SET status = 'failed', error = ? WHERE id = ?", [get_class($e), $request['id']]);
                }
                $this->cache->execute("UPDATE provider_calls SET status = 'failed' WHERE id = ?", [$callId]);
                throw $e;
            }
        }

        return ['modelCalls' => $calls, 'completed' => $completed];
    }

    #[AsCommand('ai:embed:consume', 'Generate pending embeddings in the configured app-local cache.')]
    public function consumeCommand(SymfonyStyle $io, #[Option] int $batchSize = 8, #[Option] int $limit = 1000): int
    {
        $io->writeln(json_encode($this->consume($batchSize, $limit), JSON_THROW_ON_ERROR));

        return 0;
    }

    #[AsCommand('ai:embed:export', 'Export ready embeddings with model provenance to a portable .jsonl.gz archive.')]
    public function export(SymfonyStyle $io, #[Argument] string $path): int
    {
        if (!str_ends_with($path, '.jsonl.gz') || file_exists($path)) {
            throw new \InvalidArgumentException('Choose a new .jsonl.gz path; existing archives are preserved.');
        }
        $this->cache->register($this->profile);
        $writer = JsonlWriter::open($path, 'w');
        try {
            $rows = $this->cache->execute("SELECT id, input FROM requests WHERE profile_id = ? AND status = 'ready' ORDER BY id", [$this->profile->id()])->fetchAll(\PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $writer->write(['schemaVersion' => 1, 'profile' => (array) $this->profile, 'profileId' => $this->profile->id(), 'id' => $row['id'], 'input' => $row['input'], 'vector' => $this->cache->vector($row['id'], $this->profile)]);
            }
            $writer->finish();
        } finally {
            $writer->close();
        }
        $io->success(sprintf('Exported %d embeddings.', count($rows)));

        return 0;
    }
}

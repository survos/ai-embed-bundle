<?php

declare(strict_types=1);

namespace Survos\AiEmbedBundle;

use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Bounded inline asynchronous batches; persistent membership and crash-safe reconciliation. */
final readonly class GeminiEmbeddingBatchService
{
    public function __construct(private DuckDbEmbeddingCache $cache, private EmbeddingProfile $profile, private GeminiEmbeddingProvider $provider)
    {
    }

    private function guard(): void
    {
        GeminiEmbeddingProvider::guard($this->profile);
        $this->cache->register($this->profile);
    }

    private function job(string $id): array
    {
        $job = $this->cache->execute('SELECT * FROM embedding_batches WHERE id=? AND profile_id=?', [$id, $this->profile->id()])->fetch(\PDO::FETCH_ASSOC);

        return $job ?: throw new \InvalidArgumentException('Unknown Gemini batch for this profile.');
    }

    public function submit(int $limit = 256, bool $retryFailed = false): array
    {
        $this->guard();
        if ($limit < 1 || $limit > 1000) {
            throw new \InvalidArgumentException('Inline Gemini batch limit must be 1–1000.');
        }
        $states = $retryFailed ? "('pending','failed')" : "('pending')";
        // Only document chunks: query failures must never enter an asynchronous document job.
        $rows = $this->cache->execute("SELECT r.id,r.input FROM requests r WHERE r.profile_id=? AND r.status IN $states AND EXISTS (SELECT 1 FROM chunks c WHERE c.request_id=r.id) ORDER BY r.id LIMIT $limit", [$this->profile->id()])->fetchAll(\PDO::FETCH_ASSOC);
        if (!$rows) {
            return ['submitted' => 0, 'apiCalls' => 0];
        }
        $id = bin2hex(random_bytes(16));
        $requests = array_map(fn ($r) => ['request' => GeminiEmbeddingProvider::request($r['input'], $this->profile), 'metadata' => ['requestId' => $r['id']]], $rows);
        $body = ['batch' => ['displayName' => $this->displayName($id), 'model' => 'models/'.$this->profile->model, 'inputConfig' => ['requests' => ['requests' => $requests]]]];
        $json = json_encode($body, JSON_THROW_ON_ERROR);
        if (strlen($json) > 18_000_000) {
            throw new \LengthException('Inline batch exceeds 18 MB; reduce the limit.');
        }
        $dir = $this->cache->path.'.batches/'.$id;
        if (!mkdir($dir, 0770, true)) {
            throw new \RuntimeException('Cannot create batch directory.');
        }
        $path = $dir.'/input.json';
        if (file_put_contents($path, $json) !== strlen($json)) {
            throw new \RuntimeException('Cannot save batch input.');
        }
        $db = $this->cache->connection();
        $db->beginTransaction();
        try {
            $this->cache->execute("INSERT INTO embedding_batches (id,profile_id,state,input_path) VALUES (?,?,'prepared',?)", [$id, $this->profile->id(), $path]);
            foreach ($rows as $row) {
                $this->cache->execute('INSERT INTO embedding_batch_requests VALUES (?,?)', [$id, $row['id']]);
                $this->cache->execute("UPDATE requests SET status='submitted', attempts=attempts+1 WHERE id=?", [$row['id']]);
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }

        return $this->resume($id);
    }

    private function displayName(string $id): string
    {
        return 'embed-'.$id.'-'.$this->profile->id();
    }

    private function call(string $method, string $path, ?array $body = null): array
    {
        $id = bin2hex(random_bytes(16));
        $this->cache->execute("INSERT INTO provider_calls (id,profile_id,inputs,status,operation) VALUES (?,?,0,'started',?)", [$id, $this->profile->id(), $method.' '.$path]);
        try {
            $result = $this->provider->call($method, $path, $body);
            $this->cache->execute("UPDATE provider_calls SET status='ready' WHERE id=?", [$id]);

            return $result;
        } catch (\Throwable $e) {
            $this->cache->execute("UPDATE provider_calls SET status='failed' WHERE id=?", [$id]);
            throw $e;
        }
    }

    public function resume(string $id): array
    {
        $this->guard();
        $job = $this->job($id);
        if ($job['remote_id']) {
            return ['submitted' => 0, 'apiCalls' => 0, 'localId' => $id, 'remoteId' => $job['remote_id']];
        }
        if ('prepared' !== $job['state']) {
            throw new \LogicException('Submission outcome uncertain; attach the known remote batch instead of resubmitting.');
        }
        $body = json_decode(file_get_contents($job['input_path']), true, flags: JSON_THROW_ON_ERROR);
        if ($body['batch']['displayName'] !== $this->displayName($id)) {
            throw new \UnexpectedValueException('Persisted batch identity mismatch.');
        }
        $expected = $this->cache->execute('SELECT r.id,r.input FROM requests r JOIN embedding_batch_requests m ON m.request_id=r.id WHERE m.batch_id=? AND r.profile_id=? ORDER BY r.id', [$id, $this->profile->id()])->fetchAll(\PDO::FETCH_ASSOC);
        $requests = array_map(fn ($r) => ['request' => GeminiEmbeddingProvider::request($r['input'], $this->profile), 'metadata' => ['requestId' => $r['id']]], $expected);
        if (!$expected || ($body['batch']['model'] ?? null) !== 'models/'.$this->profile->model
            || ($body['batch']['inputConfig']['requests']['requests'] ?? null) !== $requests) {
            throw new \UnexpectedValueException('Persisted batch input differs from its profile or request membership.');
        }
        $this->cache->execute("UPDATE embedding_batches SET state='submitting' WHERE id=?", [$id]);
        $remote = $this->call('POST', 'models/'.$this->profile->model.':asyncBatchEmbedContent', $body);
        $this->save($id, $remote);

        return ['submitted' => count($body['batch']['inputConfig']['requests']['requests']), 'apiCalls' => 1, 'localId' => $id, 'remoteId' => $remote['name']];
    }

    private function save(string $id, array $remote): void
    {
        if (!preg_match('~^batches/[A-Za-z0-9_-]+$~D', $remote['name'] ?? '')) {
            throw new \UnexpectedValueException('Invalid remote batch identity.');
        }
        $this->cache->execute("UPDATE embedding_batches SET remote_id=?,state='submitted',remote=CAST(? AS JSON) WHERE id=?", [$remote['name'], json_encode($remote, JSON_THROW_ON_ERROR), $id]);
    }

    public function attach(string $id, string $remoteId): void
    {
        $this->guard();
        $job = $this->job($id);
        if ('submitting' !== $job['state'] || $job['remote_id']) {
            throw new \LogicException('Only an uncertain submission can be attached.');
        }
        $remote = $this->call('GET', $remoteId);
        if (($remote['metadata']['displayName'] ?? null) !== $this->displayName($id) || ($remote['metadata']['model'] ?? null) !== 'models/'.$this->profile->model) {
            throw new \UnexpectedValueException('Remote batch profile or submission identity mismatch.');
        }
        if (($remote['name'] ?? null) !== $remoteId) {
            throw new \UnexpectedValueException('Attached batch identity differs from the requested batch.');
        }
        $this->save($id, $remote);
    }

    public function collect(): array
    {
        $this->guard();
        $counts = ['completed' => 0, 'failed' => 0, 'waiting' => 0, 'apiCalls' => 0];
        $jobs = $this->cache->execute("SELECT * FROM embedding_batches WHERE profile_id=? AND state<>'reconciled' ORDER BY id", [$this->profile->id()])->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($jobs as $job) {
            if (!$job['remote_id']) {
                ++$counts['waiting'];
                continue;
            }
            if (!$job['result_path']) {
                $remote = $this->call('GET', $job['remote_id']);
                ++$counts['apiCalls'];
                if (($remote['name'] ?? null) !== $job['remote_id']) {
                    throw new \UnexpectedValueException('Remote batch identity changed.');
                }
                if (!($remote['done'] ?? false)) {
                    ++$counts['waiting'];
                    continue;
                }
                $path = dirname($job['input_path']).'/result.json.gz';
                $bytes = gzencode(json_encode($remote, JSON_THROW_ON_ERROR));
                if (file_put_contents($path.'.tmp', $bytes) !== strlen($bytes) || !rename($path.'.tmp', $path)) {
                    throw new \RuntimeException('Cannot archive batch result.');
                }
                $this->cache->execute('UPDATE embedding_batches SET result_path=?,remote=CAST(? AS JSON) WHERE id=?', [$path, json_encode($remote, JSON_THROW_ON_ERROR), $job['id']]);
            }
            $r = $this->replay($job['id']);
            $counts['completed'] += $r['completed'];
            $counts['failed'] += $r['failed'];
        }

        return $counts;
    }

    public function replay(string $id): array
    {
        $this->guard();
        $job = $this->job($id);
        if ('reconciled' === $job['state']) {
            return ['completed' => 0, 'failed' => 0];
        }
        if (!$job['result_path']) {
            throw new \LogicException('Collect terminal results first.');
        }
        $remote = json_decode(gzdecode(file_get_contents($job['result_path'])), true, flags: JSON_THROW_ON_ERROR);
        $expected = array_fill_keys($this->cache->execute('SELECT request_id FROM embedding_batch_requests WHERE batch_id=?', [$id])->fetchAll(\PDO::FETCH_COLUMN), true);
        $responses = $remote['response']['inlinedResponses']['inlinedResponses'] ?? null;
        if (null === $responses && !isset($remote['error'])) {
            throw new \UnexpectedValueException('Missing inline embedding results.');
        }
        $seen = [];
        $ready = [];
        $vectors = [];
        $errors = [];
        foreach ($responses ?? [] as $result) {
            $key = $result['metadata']['requestId'] ?? null;
            if (!is_string($key) || !isset($expected[$key]) || isset($seen[$key])) {
                throw new \UnexpectedValueException('Unknown or duplicate result request ID.');
            }
            $seen[$key] = true;
            if (isset($result['error'])) {
                $errors[$key] = 'provider_error';
                continue;
            }
            $vectors[] = GeminiEmbeddingProvider::vector($result['response']['embedding']['values'], $this->profile);
            $ready[] = ['id' => $key];
        }
        foreach (array_diff_key($expected, $seen) as $key => $_) {
            $errors[$key] = 'missing_result';
        }
        $db = $this->cache->connection();
        $db->beginTransaction();
        try {
            $this->cache->complete($ready, $vectors, $this->profile);
            foreach ($errors as $key => $error) {
                $this->cache->execute("UPDATE requests SET status='failed',error=? WHERE id=? AND status<>'ready'", [$error, $key]);
            }
            $this->cache->execute("UPDATE embedding_batches SET state='reconciled' WHERE id=?", [$id]);
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }

        return ['completed' => count($ready), 'failed' => count($errors)];
    }

    #[AsCommand('ai:embed:gemini:submit', 'Submit bounded asynchronous Gemini document embeddings.')]
    public function submitCommand(SymfonyStyle $io, #[Option] int $limit = 256, #[Option] bool $retryFailed = false): int
    {
        $io->writeln(json_encode($this->submit($limit, $retryFailed), JSON_THROW_ON_ERROR));

        return 0;
    }

    #[AsCommand('ai:embed:gemini:collect', 'Collect and validate Gemini embedding batches.')]
    public function collectCommand(SymfonyStyle $io): int
    {
        $io->writeln(json_encode($this->collect(), JSON_THROW_ON_ERROR));

        return 0;
    }

    #[AsCommand('ai:embed:gemini:resume', 'Resume a prepared Gemini batch; refuses uncertain submissions.')]
    public function resumeCommand(SymfonyStyle $io, #[Argument] string $id): int
    {
        $io->writeln(json_encode($this->resume($id), JSON_THROW_ON_ERROR));

        return 0;
    }

    #[AsCommand('ai:embed:gemini:attach', 'Recover an uncertain Gemini submission by verified remote identity.')]
    public function attachCommand(SymfonyStyle $io, #[Argument] string $id, #[Argument] string $remoteId): int
    {
        $this->attach($id, $remoteId);
        $io->success('Attached verified batch.');

        return 0;
    }
}

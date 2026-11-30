<?php

declare(strict_types=1);

namespace Survos\AiEmbedBundle;

/** Read-only published vectors; query embeddings live in a separate writable cache. */
final class DocumentSnapshotSearch
{
    public function search(string $snapshot, array $manifest, EmbeddingService $queries, string $question, array $documentIds, int $limit = 10): array
    {
        if ($limit < 1 || $limit > 30 || '' === trim($question) || mb_strlen($question) > 500) {
            throw new \InvalidArgumentException('Provide a query of 1–500 characters and a limit of 1–30.');
        }
        if ($queries->profile->id() !== $manifest['profileId']) {
            throw new \InvalidArgumentException('Query profile does not match the published vectors.');
        }
        if (!is_file($snapshot) || hash_file('sha256', $snapshot) !== $manifest['snapshotSha256']) {
            throw new \InvalidArgumentException('Embedding snapshot is missing or has changed.');
        }
        $allowed = array_column($manifest['documents'], 'documentId');
        if (array_diff($documentIds, $allowed)) {
            throw new \InvalidArgumentException('Requested documents are outside the published manifest.');
        }
        if (!$documentIds) {
            return [];
        }
        $db = new \PDO('duckdb:'.$snapshot, options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::DUCKDB_ATTR_CONFIG => ['access_mode' => 'read_only', 'enable_external_access' => 'false']]);
        $profile = $queries->profile;
        $stmt = $db->prepare('SELECT profile::VARCHAR FROM profiles WHERE id=?');
        $stmt->execute([$profile->id()]);
        $stored = $stmt->fetchColumn();
        if (!$stored || (new EmbeddingProfile(...json_decode($stored, true, flags: JSON_THROW_ON_ERROR)))->id() !== $profile->id()) {
            throw new \InvalidArgumentException('Published profile metadata does not match.');
        }
        // Refuse partial batches before making a paid query request.
        $marks = implode(',', array_fill(0, count($documentIds), '?'));
        $stmt = $db->prepare("SELECT count(DISTINCT d.id) FROM documents d WHERE d.profile_id=? AND d.id IN ($marks)
            AND EXISTS (SELECT 1 FROM chunks c WHERE c.document_id=d.id)
            AND NOT EXISTS (SELECT 1 FROM chunks c LEFT JOIN requests r ON r.id=c.request_id WHERE c.document_id=d.id AND (r.status IS NULL OR r.status<>'ready'))");
        $stmt->execute([$profile->id(), ...$documentIds]);
        if ((int) $stmt->fetchColumn() !== count(array_unique($documentIds))) {
            throw new \InvalidArgumentException('The selected documents are not completely embedded.');
        }
        $query = $queries->query($question);
        $vector = json_encode($query['vector'], JSON_THROW_ON_ERROR);
        $stmt = $db->prepare('SELECT d.id, max(array_cosine_similarity(v.embedding, CAST(? AS FLOAT['.$profile->dimensions.']))) AS score
            FROM documents d JOIN chunks c ON c.document_id=d.id JOIN vectors_'.$profile->id()." v ON v.id=c.request_id
            WHERE d.profile_id=? AND d.id IN ($marks) GROUP BY d.id ORDER BY score DESC,d.id LIMIT $limit");
        $stmt->execute([$vector, $profile->id(), ...$documentIds]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }
}

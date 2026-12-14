<?php

declare(strict_types=1);

namespace Cmk\Migrator\State;

/**
 * SQLite state: source -> target id map with a content hash, failures (dead letters) and run log.
 * Makes runs resumable (stop at any point, run again) and incremental (unchanged rows skipped).
 */
final class StateStore
{
    private \PDO $db;

    public function __construct(string $path)
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }
        $this->db = new \PDO('sqlite:' . $path, options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('PRAGMA journal_mode=WAL; PRAGMA busy_timeout=5000;');
        $this->db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS id_map (
                target TEXT NOT NULL, entity TEXT NOT NULL, source_id TEXT NOT NULL,
                target_id TEXT NOT NULL, hash TEXT NOT NULL, migrated_at TEXT NOT NULL,
                PRIMARY KEY (target, entity, source_id));
            CREATE TABLE IF NOT EXISTS failures (
                target TEXT NOT NULL, entity TEXT NOT NULL, source_id TEXT NOT NULL,
                error TEXT NOT NULL, attempts INTEGER NOT NULL DEFAULT 1, last_at TEXT NOT NULL,
                PRIMARY KEY (target, entity, source_id));
            CREATE TABLE IF NOT EXISTS sku_map (
                target TEXT NOT NULL, sku TEXT NOT NULL, target_id TEXT NOT NULL, PRIMARY KEY (target, sku));
            CREATE TABLE IF NOT EXISTS runs (
                id INTEGER PRIMARY KEY AUTOINCREMENT, target TEXT NOT NULL, started_at TEXT NOT NULL,
                finished_at TEXT, stats TEXT);
            SQL);
    }

    public function targetId(string $target, string $entity, string $sourceId): ?string
    {
        $st = $this->db->prepare('SELECT target_id FROM id_map WHERE target=? AND entity=? AND source_id=?');
        $st->execute([$target, $entity, $sourceId]);
        $v = $st->fetchColumn();
        return $v === false ? null : (string) $v;
    }

    /**
     * Product target id by SKU (the source id map stores product source ids, so keep a SKU index).
     */
    public function targetIdBySku(string $target, string $sku): ?string
    {
        $st = $this->db->prepare('SELECT target_id FROM sku_map WHERE target=? AND sku=?');
        $st->execute([$target, $sku]);
        $v = $st->fetchColumn();
        return $v === false ? null : (string) $v;
    }

    public function recordSku(string $target, string $sku, string $productTargetId): void
    {
        $this->db->prepare('INSERT INTO sku_map VALUES (?,?,?) ON CONFLICT(target, sku) DO UPDATE SET target_id=excluded.target_id')
            ->execute([$target, $sku, $productTargetId]);
    }

    /** True when this source row was migrated before with exactly this content. */
    public function unchanged(string $target, string $entity, string $sourceId, string $hash): bool
    {
        $st = $this->db->prepare('SELECT 1 FROM id_map WHERE target=? AND entity=? AND source_id=? AND hash=?');
        $st->execute([$target, $entity, $sourceId, $hash]);
        return $st->fetchColumn() !== false;
    }

    public function record(string $target, string $entity, string $sourceId, string $targetId, string $hash): void
    {
        $this->db->prepare('INSERT INTO id_map VALUES (?,?,?,?,?,?) ON CONFLICT(target, entity, source_id)
            DO UPDATE SET target_id=excluded.target_id, hash=excluded.hash, migrated_at=excluded.migrated_at')
            ->execute([$target, $entity, $sourceId, $targetId, $hash, gmdate(DATE_ATOM)]);
        $this->db->prepare('DELETE FROM failures WHERE target=? AND entity=? AND source_id=?')->execute([$target, $entity, $sourceId]);
    }

    public function fail(string $target, string $entity, string $sourceId, string $error): void
    {
        $this->db->prepare('INSERT INTO failures VALUES (?,?,?,?,1,?) ON CONFLICT(target, entity, source_id)
            DO UPDATE SET error=excluded.error, attempts=attempts+1, last_at=excluded.last_at')
            ->execute([$target, $entity, $sourceId, mb_substr($error, 0, 2000), gmdate(DATE_ATOM)]);
    }

    /** @return list<array{entity: string, source_id: string, error: string, attempts: int}> */
    public function failures(string $target, ?string $entity = null): array
    {
        $sql = 'SELECT entity, source_id, error, attempts FROM failures WHERE target=?' . ($entity ? ' AND entity=?' : '') . ' ORDER BY entity, source_id';
        $st = $this->db->prepare($sql);
        $st->execute($entity ? [$target, $entity] : [$target]);
        return array_map(static fn (array $r): array => ['entity' => (string) $r['entity'], 'source_id' => (string) $r['source_id'],
            'error' => (string) $r['error'], 'attempts' => (int) $r['attempts']], $st->fetchAll(\PDO::FETCH_ASSOC));
    }

    /** @return array<string, int> entity => migrated count */
    public function counts(string $target): array
    {
        $st = $this->db->prepare('SELECT entity, COUNT(*) c FROM id_map WHERE target=? GROUP BY entity');
        $st->execute([$target]);
        return array_map('intval', $st->fetchAll(\PDO::FETCH_KEY_PAIR));
    }

    public function startRun(string $target): int
    {
        $this->db->prepare('INSERT INTO runs (target, started_at) VALUES (?, ?)')->execute([$target, gmdate(DATE_ATOM)]);
        return (int) $this->db->lastInsertId();
    }

    /** @param array<string, mixed> $stats */
    public function finishRun(int $id, array $stats): void
    {
        $this->db->prepare('UPDATE runs SET finished_at=?, stats=? WHERE id=?')->execute([gmdate(DATE_ATOM), json_encode($stats), $id]);
    }

    public static function hash(object $o): string
    {
        return hash('sha256', serialize($o));
    }
}

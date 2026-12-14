<?php

declare(strict_types=1);

namespace Cmk\Mocks;

/** One SQLite file per mock; tables are JSON documents with a unique natural key. */
final class Db
{
    public static function open(string $path, array $tables): \PDO
    {
        $db = new \PDO('sqlite:' . $path, options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]);
        $db->exec('PRAGMA journal_mode=WAL; PRAGMA busy_timeout=5000;');
        foreach ($tables as $name => $key) {
            $db->exec("CREATE TABLE IF NOT EXISTS {$name} (id INTEGER PRIMARY KEY AUTOINCREMENT, nkey TEXT UNIQUE, doc TEXT NOT NULL)");
        }
        $db->exec('CREATE TABLE IF NOT EXISTS meta (k TEXT PRIMARY KEY, v TEXT NOT NULL)');
        return $db;
    }

    /** @return array{0: int, 1: array<string, mixed>}|null */
    public static function byKey(\PDO $db, string $table, string $key): ?array
    {
        $st = $db->prepare("SELECT id, doc FROM {$table} WHERE nkey = ?");
        $st->execute([$key]);
        $r = $st->fetch();
        return $r ? [(int) $r['id'], json_decode($r['doc'], true)] : null;
    }

    /** @return array<string, mixed>|null */
    public static function byId(\PDO $db, string $table, int $id): ?array
    {
        $st = $db->prepare("SELECT doc FROM {$table} WHERE id = ?");
        $st->execute([$id]);
        $r = $st->fetchColumn();
        return $r === false ? null : json_decode((string) $r, true);
    }

    /** Insert or replace by natural key; returns the row id. @param array<string, mixed> $doc */
    public static function upsert(\PDO $db, string $table, ?string $key, array $doc): int
    {
        if ($key !== null && ($found = self::byKey($db, $table, $key)) !== null) {
            $db->prepare("UPDATE {$table} SET doc = ? WHERE id = ?")->execute([json_encode($doc), $found[0]]);
            return $found[0];
        }
        $db->prepare("INSERT INTO {$table} (nkey, doc) VALUES (?, ?)")->execute([$key, json_encode($doc)]);
        return (int) $db->lastInsertId();
    }

    public static function update(\PDO $db, string $table, int $id, array $doc): void
    {
        $db->prepare("UPDATE {$table} SET doc = ? WHERE id = ?")->execute([json_encode($doc), $id]);
    }

    public static function count(\PDO $db, string $table): int
    {
        return (int) $db->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
    }
}

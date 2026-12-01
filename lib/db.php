<?php
// Database bootstrap: PDO SQLite, schema creation, first-run seed.
// No external dependencies. The database file lives in data/ (gitignored).

declare(strict_types=1);

function db_path(): string
{
    return __DIR__ . '/../data/draftboard.sqlite';
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $dir = dirname(db_path());
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    $pdo = new PDO('sqlite:' . db_path(), null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA foreign_keys = ON');
    db_migrate($pdo);
    return $pdo;
}

function db_migrate(PDO $pdo): void
{
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS boards (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            name       TEXT NOT NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL,
            deleted_at TEXT DEFAULT NULL
        )
        SQL);
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS cards (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            board_id   INTEGER NOT NULL REFERENCES boards(id),
            parent_id  INTEGER DEFAULT NULL REFERENCES cards(id),
            sort_order INTEGER NOT NULL DEFAULT 0,
            title      TEXT NOT NULL,
            body       TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )
        SQL);
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS snapshots (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            board_id   INTEGER NOT NULL REFERENCES boards(id),
            label      TEXT NOT NULL,
            data       TEXT NOT NULL,
            created_at TEXT NOT NULL
        )
        SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_cards_board_parent ON cards(board_id, parent_id, sort_order)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_snapshots_board ON snapshots(board_id, id)');

    // First run: seed one generic sample board so new users see how it works.
    $count = (int) $pdo->query('SELECT COUNT(*) FROM boards')->fetchColumn();
    if ($count === 0) {
        require_once __DIR__ . '/board.php';
        seed_sample_board($pdo);
    }
}

function now_iso(): string
{
    return gmdate('Y-m-d\TH:i:s\Z');
}

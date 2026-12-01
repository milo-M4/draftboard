<?php
// Core domain logic: boards, cards, snapshots, export/import.
// Every card and every snapshot belongs to exactly one board (board_id).
// Backups, restore, export and import all operate per-board.

declare(strict_types=1);

const SNAPSHOT_KEEP = 200;

/* ---------------------------------------------------------------- boards */

function list_boards(PDO $pdo): array
{
    $sql = <<<'SQL'
        SELECT b.id, b.name, b.created_at, b.updated_at,
               (SELECT COUNT(*) FROM cards c WHERE c.board_id = b.id) AS card_count
        FROM boards b
        WHERE b.deleted_at IS NULL
        ORDER BY b.updated_at DESC, b.id DESC
        SQL;
    return $pdo->query($sql)->fetchAll();
}

function get_board(PDO $pdo, int $id, bool $includeDeleted = false): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM boards WHERE id = ?' . ($includeDeleted ? '' : ' AND deleted_at IS NULL'));
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function create_board(PDO $pdo, string $name): int
{
    $name = trim($name);
    if ($name === '') {
        $name = 'Untitled board';
    }
    $now = now_iso();
    $pdo->prepare('INSERT INTO boards (name, created_at, updated_at) VALUES (?, ?, ?)')
        ->execute([$name, $now, $now]);
    $boardId = (int) $pdo->lastInsertId();
    // One root card so the board opens onto something editable.
    insert_card($pdo, $boardId, null, $name, 'Edit this card to start your outline. Add child cards to build the tree.');
    snapshot_board($pdo, $boardId, 'Board created');
    return $boardId;
}

function rename_board(PDO $pdo, int $boardId, string $name): void
{
    $name = trim($name);
    if ($name === '') {
        throw new InvalidArgumentException('Board name cannot be empty.');
    }
    $pdo->prepare('UPDATE boards SET name = ?, updated_at = ? WHERE id = ? AND deleted_at IS NULL')
        ->execute([$name, now_iso(), $boardId]);
}

/**
 * Soft delete: the board disappears from the list, but its cards and
 * snapshots stay in the database and remain recoverable. A final full
 * snapshot is written first.
 */
function delete_board(PDO $pdo, int $boardId): void
{
    snapshot_board($pdo, $boardId, 'Final snapshot before board deletion');
    $pdo->prepare('UPDATE boards SET deleted_at = ?, updated_at = ? WHERE id = ?')
        ->execute([now_iso(), now_iso(), $boardId]);
}

function touch_board(PDO $pdo, int $boardId): void
{
    $pdo->prepare('UPDATE boards SET updated_at = ? WHERE id = ?')->execute([now_iso(), $boardId]);
}

/* ----------------------------------------------------------------- cards */

function board_cards(PDO $pdo, int $boardId): array
{
    $stmt = $pdo->prepare(
        'SELECT id, board_id, parent_id, sort_order, title, body FROM cards
         WHERE board_id = ? ORDER BY parent_id, sort_order, id'
    );
    $stmt->execute([$boardId]);
    return array_map(static function (array $r): array {
        return [
            'id'         => (int) $r['id'],
            'board_id'   => (int) $r['board_id'],
            'parent_id'  => $r['parent_id'] === null ? null : (int) $r['parent_id'],
            'sort_order' => (int) $r['sort_order'],
            'title'      => (string) $r['title'],
            'body'       => (string) $r['body'],
        ];
    }, $stmt->fetchAll());
}

function get_card(PDO $pdo, int $cardId): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM cards WHERE id = ?');
    $stmt->execute([$cardId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function insert_card(PDO $pdo, int $boardId, ?int $parentId, string $title, string $body): int
{
    $stmt = $pdo->prepare('SELECT COALESCE(MAX(sort_order), -1) + 1 FROM cards WHERE board_id = ? AND parent_id IS ?');
    $stmt->execute([$boardId, $parentId]);
    $order = (int) $stmt->fetchColumn();
    $now = now_iso();
    $pdo->prepare(
        'INSERT INTO cards (board_id, parent_id, sort_order, title, body, created_at, updated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    )->execute([$boardId, $parentId, $order, $title, $body, $now, $now]);
    return (int) $pdo->lastInsertId();
}

function create_card(PDO $pdo, int $boardId, ?int $parentId, string $title, string $body): int
{
    $title = trim($title) === '' ? 'Untitled card' : trim($title);
    snapshot_board($pdo, $boardId, 'Before add: ' . $title);
    $id = insert_card($pdo, $boardId, $parentId, $title, $body);
    touch_board($pdo, $boardId);
    return $id;
}

function update_card(PDO $pdo, int $cardId, string $title, string $body): void
{
    $card = get_card($pdo, $cardId);
    if (!$card) {
        throw new InvalidArgumentException('Card not found.');
    }
    snapshot_board($pdo, (int) $card['board_id'], 'Before edit: ' . $card['title']);
    $pdo->prepare('UPDATE cards SET title = ?, body = ?, updated_at = ? WHERE id = ?')
        ->execute([trim($title) === '' ? 'Untitled card' : trim($title), $body, now_iso(), $cardId]);
    touch_board($pdo, (int) $card['board_id']);
}

function move_card(PDO $pdo, int $cardId, string $dir): void
{
    $card = get_card($pdo, $cardId);
    if (!$card) {
        throw new InvalidArgumentException('Card not found.');
    }
    $boardId = (int) $card['board_id'];
    $stmt = $pdo->prepare(
        'SELECT id, sort_order FROM cards WHERE board_id = ? AND parent_id IS ? ORDER BY sort_order, id'
    );
    $stmt->execute([$boardId, $card['parent_id']]);
    $siblings = $stmt->fetchAll();
    $idx = null;
    foreach ($siblings as $i => $s) {
        if ((int) $s['id'] === $cardId) {
            $idx = $i;
            break;
        }
    }
    if ($idx === null) {
        return;
    }
    $swap = $dir === 'up' ? $idx - 1 : $idx + 1;
    if ($swap < 0 || $swap >= count($siblings)) {
        return; // already at the edge; nothing to do
    }
    snapshot_board($pdo, $boardId, 'Before move: ' . $card['title']);
    $a = $siblings[$idx];
    $b = $siblings[$swap];
    $upd = $pdo->prepare('UPDATE cards SET sort_order = ?, updated_at = ? WHERE id = ?');
    $upd->execute([(int) $b['sort_order'], now_iso(), (int) $a['id']]);
    $upd->execute([(int) $a['sort_order'], now_iso(), (int) $b['id']]);
    touch_board($pdo, $boardId);
}

/** Deletes a card and its whole subtree. A snapshot is taken first. */
function delete_card(PDO $pdo, int $cardId): void
{
    $card = get_card($pdo, $cardId);
    if (!$card) {
        throw new InvalidArgumentException('Card not found.');
    }
    $boardId = (int) $card['board_id'];
    snapshot_board($pdo, $boardId, 'Before delete: ' . $card['title']);
    $ids = subtree_ids($pdo, $boardId, $cardId);
    $in = implode(',', array_fill(0, count($ids), '?'));
    $pdo->prepare("DELETE FROM cards WHERE id IN ($in)")->execute($ids);
    touch_board($pdo, $boardId);
}

function subtree_ids(PDO $pdo, int $boardId, int $rootId): array
{
    $all = board_cards($pdo, $boardId);
    $children = [];
    foreach ($all as $c) {
        if ($c['parent_id'] !== null) {
            $children[$c['parent_id']][] = $c['id'];
        }
    }
    $out = [];
    $stack = [$rootId];
    while ($stack) {
        $id = array_pop($stack);
        $out[] = $id;
        foreach ($children[$id] ?? [] as $kid) {
            $stack[] = $kid;
        }
    }
    return $out;
}

/* ------------------------------------------------------------- snapshots */

function snapshot_board(PDO $pdo, int $boardId, string $label): int
{
    $board = get_board($pdo, $boardId, true);
    $payload = [
        'version'   => 1,
        'board'     => $board ? (string) $board['name'] : '',
        'exported'  => now_iso(),
        'cards'     => board_cards($pdo, $boardId),
    ];
    $pdo->prepare('INSERT INTO snapshots (board_id, label, data, created_at) VALUES (?, ?, ?, ?)')
        ->execute([$boardId, $label, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), now_iso()]);
    $id = (int) $pdo->lastInsertId();
    // Keep only the most recent SNAPSHOT_KEEP snapshots per board.
    $pdo->prepare(
        'DELETE FROM snapshots WHERE board_id = ? AND id NOT IN
         (SELECT id FROM snapshots WHERE board_id = ? ORDER BY id DESC LIMIT ' . SNAPSHOT_KEEP . ')'
    )->execute([$boardId, $boardId]);
    return $id;
}

function list_snapshots(PDO $pdo, int $boardId): array
{
    $stmt = $pdo->prepare(
        'SELECT id, label, created_at, LENGTH(data) AS bytes FROM snapshots
         WHERE board_id = ? ORDER BY id DESC'
    );
    $stmt->execute([$boardId]);
    return $stmt->fetchAll();
}

function restore_snapshot(PDO $pdo, int $snapshotId): int
{
    $stmt = $pdo->prepare('SELECT * FROM snapshots WHERE id = ?');
    $stmt->execute([$snapshotId]);
    $snap = $stmt->fetch();
    if (!$snap) {
        throw new InvalidArgumentException('Snapshot not found.');
    }
    $boardId = (int) $snap['board_id'];
    $payload = json_decode((string) $snap['data'], true);
    if (!is_array($payload) || !isset($payload['cards']) || !is_array($payload['cards'])) {
        throw new InvalidArgumentException('Snapshot data is corrupt.');
    }
    // Restoring first snapshots the current state, so a restore is reversible.
    snapshot_board($pdo, $boardId, 'Before restore');
    $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM cards WHERE board_id = ?')->execute([$boardId]);
        $ins = $pdo->prepare(
            'INSERT INTO cards (id, board_id, parent_id, sort_order, title, body, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $now = now_iso();
        foreach ($payload['cards'] as $c) {
            $ins->execute([
                (int) $c['id'], $boardId,
                isset($c['parent_id']) && $c['parent_id'] !== null ? (int) $c['parent_id'] : null,
                (int) ($c['sort_order'] ?? 0),
                (string) ($c['title'] ?? 'Untitled card'),
                (string) ($c['body'] ?? ''),
                $now, $now,
            ]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    touch_board($pdo, $boardId);
    return $boardId;
}

/* ---------------------------------------------------------- export/import */

/** Canonical JSON shape (also the import format) — documented in README. */
function board_export_payload(PDO $pdo, int $boardId): array
{
    $board = get_board($pdo, $boardId, true);
    return [
        'version'  => 1,
        'board'    => $board ? (string) $board['name'] : '',
        'exported' => now_iso(),
        'cards'    => board_cards($pdo, $boardId),
    ];
}

function export_json(PDO $pdo, int $boardId): string
{
    return json_encode(board_export_payload($pdo, $boardId), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function export_markdown(PDO $pdo, int $boardId): string
{
    $board = get_board($pdo, $boardId, true);
    $cards = board_cards($pdo, $boardId);
    $children = [];
    $roots = [];
    foreach ($cards as $c) {
        if ($c['parent_id'] === null) {
            $roots[] = $c;
        } else {
            $children[$c['parent_id']][] = $c;
        }
    }
    $lines = ['# ' . ($board['name'] ?? 'Board'), '', '_Exported ' . now_iso() . '_', ''];
    $walk = function (array $card, int $depth) use (&$walk, $children, &$lines): void {
        $lines[] = str_repeat('#', min(2 + $depth, 6)) . ' ' . $card['title'];
        $lines[] = '';
        if (trim($card['body']) !== '') {
            $lines[] = $card['body'];
            $lines[] = '';
        }
        foreach ($children[$card['id']] ?? [] as $kid) {
            $walk($kid, $depth + 1);
        }
    };
    foreach ($roots as $r) {
        $walk($r, 0);
    }
    return implode("\n", $lines) . "\n";
}

/**
 * Import always creates a NEW board from the file (never overwrites).
 * Returns the new board id.
 */
function import_board(PDO $pdo, string $json, ?string $nameOverride = null): int
{
    $payload = json_decode($json, true);
    if (!is_array($payload) || !isset($payload['cards']) || !is_array($payload['cards'])) {
        throw new InvalidArgumentException('Not a valid DraftBoard JSON export.');
    }
    $name = $nameOverride !== null && trim($nameOverride) !== ''
        ? trim($nameOverride)
        : (isset($payload['board']) && trim((string) $payload['board']) !== '' ? trim((string) $payload['board']) : 'Imported board');
    $now = now_iso();
    $pdo->prepare('INSERT INTO boards (name, created_at, updated_at) VALUES (?, ?, ?)')
        ->execute([$name, $now, $now]);
    $boardId = (int) $pdo->lastInsertId();

    // Two passes: insert cards with fresh ids, then fix up parent links.
    $map = []; // old id => new id
    $rows = $payload['cards'];
    usort($rows, static fn($a, $b) => ((int) ($a['sort_order'] ?? 0)) <=> ((int) ($b['sort_order'] ?? 0)));
    $ins = $pdo->prepare(
        'INSERT INTO cards (board_id, parent_id, sort_order, title, body, created_at, updated_at)
         VALUES (?, NULL, ?, ?, ?, ?, ?)'
    );
    foreach ($rows as $c) {
        if (!isset($c['id'])) {
            continue;
        }
        $ins->execute([
            $boardId,
            (int) ($c['sort_order'] ?? 0),
            (string) ($c['title'] ?? 'Untitled card'),
            (string) ($c['body'] ?? ''),
            $now, $now,
        ]);
        $map[(int) $c['id']] = (int) $pdo->lastInsertId();
    }
    $upd = $pdo->prepare('UPDATE cards SET parent_id = ? WHERE id = ?');
    foreach ($rows as $c) {
        if (!isset($c['id']) || !isset($map[(int) $c['id']])) {
            continue;
        }
        $oldParent = $c['parent_id'] ?? null;
        $newParent = ($oldParent !== null && isset($map[(int) $oldParent])) ? $map[(int) $oldParent] : null;
        $upd->execute([$newParent, $map[(int) $c['id']]]);
    }
    snapshot_board($pdo, $boardId, 'Imported board');
    return $boardId;
}

/* ------------------------------------------------------------------ seed */

/** Generic sample content — invented, for demonstration only. */
function seed_sample_board(PDO $pdo): int
{
    $now = now_iso();
    $pdo->prepare('INSERT INTO boards (name, created_at, updated_at) VALUES (?, ?, ?)')
        ->execute(["Sample: The Lighthouse Keeper's Daughter", $now, $now]);
    $b = (int) $pdo->lastInsertId();

    $root = insert_card($pdo, $b, null, "The Lighthouse Keeper's Daughter",
        "A sample novel outline. Mara Wren, keeper of the Gull Rock light, finds a stranger washed ashore after the equinox storm — carrying a letter addressed to her mother, dead twenty years.\n\nUse this sample board to learn the app: click a card to see its children, edit any card in place, add your own.");
    insert_card($pdo, $b, $root, 'Notes',
        "How this board is organised: the root card holds the premise. Each act is a card under it; chapters sit under their act; every chapter has a Notes card for working thoughts. Your own boards can use any shape you like.");
    $act1 = insert_card($pdo, $b, $root, 'Act I — The Light',
        'Mara keeps the light, keeps the routine, keeps the island at arm\'s length.');
    $ch1 = insert_card($pdo, $b, $act1, 'Ch. 1 — The Storm',
        'The equinox storm. Mara hauls a half-drowned stranger out of the surf at dawn.');
    insert_card($pdo, $b, $ch1, 'Notes', 'Open on the lamp ritual — it pays off in the last chapter. The stranger\'s name is withheld until Ch. 3.');
    insert_card($pdo, $b, $act1, 'Ch. 2 — The Letter',
        'In the stranger\'s oilskin: a letter to Mara\'s mother, postmarked twenty years ago, never delivered.');
    $act2 = insert_card($pdo, $b, $root, 'Act II — The Secret',
        'Why the letter never arrived, and who on the island made sure of it.');
    insert_card($pdo, $b, $act2, 'Ch. 3 — Low Tide',
        'The stranger wakes. His name is Elias Vale, and he knew her mother.');
    insert_card($pdo, $b, $act2, 'Ch. 4 — The Keeper Before',
        'Mara confronts old Tommas, keeper before her, in the village. He does not deny it.');
    $act3 = insert_card($pdo, $b, $root, 'Act III — The Dawn',
        'Mara must choose between the light she keeps and the life she deferred.');
    insert_card($pdo, $b, $act3, 'Ch. 5 — The Choice',
        'A second storm. Mara leaves the lamp to Elias for one night — the ritual from Ch. 1, now his — and rows for the mainland at dawn.');
    snapshot_board($pdo, $b, 'Board created');
    return $b;
}

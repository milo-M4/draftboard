<?php
// DraftBoard — a card-tree outline & drafting board.
// Single entry point. Works from a subdomain root or a subdirectory:
// all links are relative and every route goes through this file.

declare(strict_types=1);

require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/board.php';
require_once __DIR__ . '/lib/google.php';

session_boot();
$pdo = db();
$page = $_GET['page'] ?? 'boards';
$action = $_POST['action'] ?? ($_GET['action'] ?? null);

function e(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}

function redirect(string $url): void
{
    header('Location: ' . $url);
    exit;
}

function json_out(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/* ------------------------------------------------------------- setup flow */

if (!app_configured()) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'setup') {
        $pw = (string) ($_POST['password'] ?? '');
        $pw2 = (string) ($_POST['password2'] ?? '');
        if (strlen($pw) < 8) {
            $error = 'Password must be at least 8 characters.';
        } elseif ($pw !== $pw2) {
            $error = 'Passwords do not match.';
        } else {
            save_password_hash(password_hash($pw, PASSWORD_DEFAULT));
            log_in();
            redirect('index.php?page=boards');
        }
    }
    ?>
<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Set up DraftBoard</title><link rel="stylesheet" href="assets/style.css?v=20261130b"></head>
<body><main class="auth-card">
<h1>Welcome to DraftBoard</h1>
<p>First visit: create the password for this board collection. It is the only
account — keep it somewhere safe.</p>
<?php if (!empty($error)): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
<form method="post">
<input type="hidden" name="action" value="setup">
<label>Password <input type="password" name="password" required minlength="8" autocomplete="new-password"></label>
<label>Repeat password <input type="password" name="password2" required minlength="8" autocomplete="new-password"></label>
<button type="submit">Create password &amp; enter</button>
</form></main></body></html>
    <?php
    exit;
}

/* ------------------------------------------------------------- login flow */

if ($page === 'logout') {
    log_out();
    redirect('index.php?page=login');
}

/* ------------------------------------------- optional Google sign-in flow */

function google_message_page(string $title, string $message): void
{
    ?>
<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?> — DraftBoard</title><link rel="stylesheet" href="assets/style.css?v=20261130b"></head>
<body><main class="auth-card">
<h1><?= e($title) ?></h1>
<p><?= e($message) ?></p>
<p><a href="index.php?page=login">Back to log in</a></p>
</main></body></html>
    <?php
    exit;
}

if ($page === 'google_login' || $page === 'google_callback') {
    if (is_logged_in()) {
        redirect('index.php?page=boards');
    }
    $g = google_config();
    if ($g === null) {
        http_response_code(404);
        google_message_page('Not available', 'Google sign-in is not configured on this instance. Use the password log in.');
    }
    if ($page === 'google_login') {
        $state = bin2hex(random_bytes(16));
        $_SESSION['google_state'] = $state;
        redirect(google_authorize_url($g, $state));
    }
    // google_callback
    if (!empty($_GET['error'])) {
        google_message_page('Google sign-in cancelled', 'Google reported: ' . (string) $_GET['error']);
    }
    $state = (string) ($_GET['state'] ?? '');
    $expected = (string) ($_SESSION['google_state'] ?? '');
    unset($_SESSION['google_state']);
    if ($expected === '' || !hash_equals($expected, $state)) {
        google_message_page('Google sign-in failed', 'The sign-in state did not match. Please try again.');
    }
    $code = (string) ($_GET['code'] ?? '');
    if ($code === '') {
        google_message_page('Google sign-in failed', 'No authorization code was returned. Please try again.');
    }
    try {
        $tokens = google_exchange_code($g, $code);
        $claims = google_verify_id_token((string) $tokens['id_token'], $g['client_id']);
    } catch (Throwable $ex) {
        google_message_page('Google sign-in failed', $ex->getMessage());
    }
    $decision = google_signin_decision($claims ?? null, $g['allowlist']);
    if ($decision === 'ok') {
        log_in();
        redirect('index.php?page=boards');
    }
    if ($decision === 'not_authorized') {
        google_message_page(
            'Not authorized',
            'The Google account ' . (string) ($claims['email'] ?? '') . ' is not on this instance\'s allowlist.'
        );
    }
    google_message_page('Google sign-in failed', 'The Google credential could not be verified. Please try again.');
}

if (!is_logged_in()) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'login') {
        $hash = load_password_hash();
        if ($hash !== null && password_verify((string) ($_POST['password'] ?? ''), $hash)) {
            log_in();
            redirect('index.php?page=boards');
        }
        $error = 'Wrong password.';
    }
    ?>
<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Log in — DraftBoard</title><link rel="stylesheet" href="assets/style.css?v=20261130b"></head>
<body><main class="auth-card">
<h1>DraftBoard</h1>
<?php if (!empty($error)): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
<form method="post">
<input type="hidden" name="action" value="login">
<label>Password <input type="password" name="password" required autocomplete="current-password"></label>
<button type="submit">Log in</button>
</form>
<?php if (google_enabled()): ?>
<p class="divider">or</p>
<a class="button google-btn" href="index.php?page=google_login">Sign in with Google</a>
<?php endif; ?>
</main></body></html>
    <?php
    exit;
}

/* --------------------------------------------------------- JSON API (POST) */

if ($action !== null && $_SERVER['REQUEST_METHOD'] === 'POST' && str_starts_with((string) $action, 'api_')) {
    csrf_check();
    try {
        switch ($action) {
            case 'api_create_board':
                $id = create_board($pdo, (string) ($_POST['name'] ?? ''));
                json_out(['ok' => true, 'board_id' => $id]);
            case 'api_rename_board':
                rename_board($pdo, (int) $_POST['board_id'], (string) ($_POST['name'] ?? ''));
                json_out(['ok' => true]);
            case 'api_delete_board':
                delete_board($pdo, (int) $_POST['board_id']);
                json_out(['ok' => true]);
            case 'api_create_card':
                $parent = isset($_POST['parent_id']) && $_POST['parent_id'] !== '' ? (int) $_POST['parent_id'] : null;
                $id = create_card($pdo, (int) $_POST['board_id'], $parent,
                    (string) ($_POST['title'] ?? ''), (string) ($_POST['body'] ?? ''));
                json_out(['ok' => true, 'card_id' => $id, 'cards' => board_cards($pdo, (int) $_POST['board_id'])]);
            case 'api_update_card':
                update_card($pdo, (int) $_POST['card_id'],
                    (string) ($_POST['title'] ?? ''), (string) ($_POST['body'] ?? ''));
                $card = get_card($pdo, (int) $_POST['card_id']);
                json_out(['ok' => true, 'cards' => board_cards($pdo, (int) $card['board_id'])]);
            case 'api_move_card':
                $card = get_card($pdo, (int) $_POST['card_id']);
                move_card($pdo, (int) $_POST['card_id'], (string) ($_POST['dir'] ?? 'down'));
                json_out(['ok' => true, 'cards' => board_cards($pdo, (int) $card['board_id'])]);
            case 'api_delete_card':
                $card = get_card($pdo, (int) $_POST['card_id']);
                $boardId = (int) $card['board_id'];
                delete_card($pdo, (int) $_POST['card_id']);
                json_out(['ok' => true, 'cards' => board_cards($pdo, $boardId)]);
            case 'api_snapshot_now':
                snapshot_board($pdo, (int) $_POST['board_id'], 'Manual backup');
                json_out(['ok' => true]);
            case 'api_restore':
                $boardId = restore_snapshot($pdo, (int) $_POST['snapshot_id']);
                json_out(['ok' => true, 'board_id' => $boardId]);
            default:
                json_out(['ok' => false, 'error' => 'Unknown action.'], 400);
        }
    } catch (Throwable $ex) {
        json_out(['ok' => false, 'error' => $ex->getMessage()], 400);
    }
}

/* ------------------------------------------------------- downloads (export) */

if ($action === 'export_json' || $action === 'export_md') {
    $boardId = (int) ($_GET['board_id'] ?? 0);
    $board = get_board($pdo, $boardId);
    if (!$board) {
        http_response_code(404);
        exit('Board not found.');
    }
    $slug = preg_replace('/[^a-z0-9]+/i', '-', (string) $board['name']);
    if ($action === 'export_json') {
        header('Content-Type: application/json');
        header('Content-Disposition: attachment; filename="draftboard-' . $slug . '.json"');
        echo export_json($pdo, $boardId);
    } else {
        header('Content-Type: text/markdown');
        header('Content-Disposition: attachment; filename="draftboard-' . $slug . '.md"');
        echo export_markdown($pdo, $boardId);
    }
    exit;
}

/* ------------------------------------------------------------- form posts */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    try {
        if ($action === 'restore') {
            $boardId = restore_snapshot($pdo, (int) $_POST['snapshot_id']);
            redirect('index.php?page=backups&board_id=' . $boardId . '&msg=restored');
        }
        if ($action === 'backup_now') {
            snapshot_board($pdo, (int) $_POST['board_id'], 'Manual backup');
            redirect('index.php?page=backups&board_id=' . (int) $_POST['board_id'] . '&msg=backed-up');
        }
        if ($action === 'import') {
            $json = '';
            if (!empty($_FILES['file']['tmp_name']) && is_uploaded_file($_FILES['file']['tmp_name'])) {
                $json = (string) file_get_contents($_FILES['file']['tmp_name']);
            } elseif (trim((string) ($_POST['json'] ?? '')) !== '') {
                $json = (string) $_POST['json'];
            }
            if ($json === '') {
                throw new InvalidArgumentException('Choose a JSON file or paste JSON to import.');
            }
            $newId = import_board($pdo, $json, isset($_POST['name']) ? (string) $_POST['name'] : null);
            redirect('index.php?page=board&board_id=' . $newId);
        }
    } catch (Throwable $ex) {
        $importError = $ex->getMessage();
        $page = 'boards';
    }
}

/* ------------------------------------------------------------------ pages */

function page_head(string $title): void
{
    ?>
<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?> — DraftBoard</title>
<link rel="stylesheet" href="assets/style.css?v=20261130b"></head>
<body>
<header class="topbar">
  <a class="brand" href="index.php?page=boards">DraftBoard</a>
  <nav>
    <a href="index.php?page=boards">Boards</a>
    <a href="index.php?page=logout">Log out</a>
  </nav>
</header>
    <?php
}

function page_foot(): void
{
    echo "</body></html>\n";
}

if ($page === 'board') {
    $boardId = (int) ($_GET['board_id'] ?? 0);
    $board = get_board($pdo, $boardId);
    if (!$board) {
        http_response_code(404);
        page_head('Not found');
        echo '<main class="page"><p>Board not found.</p></main>';
        page_foot();
        exit;
    }
    // Opening a board takes a safety snapshot first.
    snapshot_board($pdo, $boardId, 'Opened app');
    $snaps = list_snapshots($pdo, $boardId);
    $lastBackup = $snaps[0]['created_at'] ?? null;
    $cards = board_cards($pdo, $boardId);
    page_head((string) $board['name']);
    ?>
<main class="page board-page" id="boardApp"
      data-board-id="<?= $boardId ?>"
      data-csrf="<?= e(csrf_token()) ?>">
  <div class="board-head">
    <h1><?= e((string) $board['name']) ?></h1>
    <div class="board-actions">
      <label class="switcher">Board:
        <select id="boardSwitcher">
          <?php foreach (list_boards($pdo) as $b): ?>
          <option value="<?= (int) $b['id'] ?>" <?= (int) $b['id'] === $boardId ? 'selected' : '' ?>><?= e((string) $b['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <a class="button" href="index.php?page=backups&amp;board_id=<?= $boardId ?>">Backups<?= $lastBackup ? ' · last ' . e(substr((string) $lastBackup, 0, 16)) . ' UTC' : '' ?></a>
    </div>
  </div>
  <div class="columns" id="columns"></div>
  <p class="hint">Tip: click a card to see its children in the next column. Every change is
  backed up automatically first — see Backups to restore.</p>
</main>
<script>
window.DRAFTBOARD = {
  boardId: <?= $boardId ?>,
  csrf: <?= json_encode(csrf_token()) ?>,
  cards: <?= json_encode($cards, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>
};
</script>
<script src="assets/app.js?v=20261130b"></script>
    <?php
    page_foot();
    exit;
}

if ($page === 'backups') {
    $boardId = (int) ($_GET['board_id'] ?? 0);
    $board = get_board($pdo, $boardId);
    if (!$board) {
        http_response_code(404);
        page_head('Not found');
        echo '<main class="page"><p>Board not found.</p></main>';
        page_foot();
        exit;
    }
    $snaps = list_snapshots($pdo, $boardId);
    page_head('Backups — ' . (string) $board['name']);
    ?>
<main class="page">
  <h1>Backups — <?= e((string) $board['name']) ?></h1>
  <p><a href="index.php?page=board&amp;board_id=<?= $boardId ?>">&larr; Back to the board</a></p>
  <?php if (($_GET['msg'] ?? '') === 'restored'): ?><p class="notice">Backup restored. (The state before the restore was itself backed up as “Before restore”.)</p><?php endif; ?>
  <?php if (($_GET['msg'] ?? '') === 'backed-up'): ?><p class="notice">Backup saved.</p><?php endif; ?>
  <div class="row-actions">
    <form method="post">
      <input type="hidden" name="action" value="backup_now">
      <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="board_id" value="<?= $boardId ?>">
      <button type="submit">Back up now</button>
    </form>
    <a class="button" href="index.php?action=export_md&amp;board_id=<?= $boardId ?>">Download a copy (Markdown)</a>
    <a class="button" href="index.php?action=export_json&amp;board_id=<?= $boardId ?>">Download a copy (JSON)</a>
  </div>
  <p class="hint">Snapshots are taken automatically when the board is opened and before every
  change. The most recent <?= SNAPSHOT_KEEP ?> are kept per board.</p>
  <?php if (!$snaps): ?><p>No backups yet.</p><?php endif; ?>
  <ul class="snapshots">
    <?php foreach ($snaps as $s): ?>
    <li>
      <div>
        <strong><?= e((string) $s['label']) ?></strong><br>
        <span class="muted"><?= e((string) $s['created_at']) ?> UTC · <?= number_format((int) $s['bytes']) ?> bytes</span>
      </div>
      <form method="post" onsubmit="return confirm('Restore the backup from <?= e((string) $s['created_at']) ?> UTC? The current board is backed up first.');">
        <input type="hidden" name="action" value="restore">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="snapshot_id" value="<?= (int) $s['id'] ?>">
        <button type="submit">Restore</button>
      </form>
    </li>
    <?php endforeach; ?>
  </ul>
</main>
    <?php
    page_foot();
    exit;
}

/* ------------------------------------------------------- boards home page */

$boards = list_boards($pdo);
page_head('Boards');
?>
<main class="page">
  <h1>Your boards</h1>
  <?php if (!empty($importError)): ?><p class="error"><?= e($importError) ?></p><?php endif; ?>
  <?php if (!$boards): ?><p>No boards yet. Create your first one below.</p><?php endif; ?>
  <ul class="board-list">
    <?php foreach ($boards as $b): ?>
    <li>
      <a class="board-name" href="index.php?page=board&amp;board_id=<?= (int) $b['id'] ?>"><?= e((string) $b['name']) ?></a>
      <span class="muted"><?= (int) $b['card_count'] ?> cards · last modified <?= e(substr((string) $b['updated_at'], 0, 16)) ?> UTC</span>
      <span class="board-tools">
        <button type="button" class="rename-btn" data-id="<?= (int) $b['id'] ?>" data-name="<?= e((string) $b['name']) ?>">Rename</button>
        <button type="button" class="delboard-btn" data-id="<?= (int) $b['id'] ?>" data-name="<?= e((string) $b['name']) ?>">Delete</button>
      </span>
    </li>
    <?php endforeach; ?>
  </ul>

  <section class="panel">
    <h2>New board</h2>
    <form id="newBoardForm">
      <label>Board name <input type="text" name="name" required placeholder="e.g. My Novel"></label>
      <button type="submit">Create board</button>
    </form>
  </section>

  <section class="panel">
    <h2>Import a board</h2>
    <p class="hint">Importing a DraftBoard JSON export creates a <strong>new</strong> board —
    it never overwrites an existing one. This is also how you migrate a board from another install.</p>
    <form method="post" enctype="multipart/form-data">
      <input type="hidden" name="action" value="import">
      <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
      <label>JSON file <input type="file" name="file" accept=".json,application/json"></label>
      <label>…or paste JSON <textarea name="json" rows="4" placeholder='{"version":1,"board":"…","cards":[…]}'></textarea></label>
      <label>Board name (optional — defaults to the name in the file) <input type="text" name="name"></label>
      <button type="submit">Import as new board</button>
    </form>
  </section>
</main>
<script>
const CSRF = <?= json_encode(csrf_token()) ?>;
async function api(action, fields) {
  const body = new URLSearchParams({action, csrf: CSRF, ...fields});
  const res = await fetch('index.php', {method: 'POST', body});
  const data = await res.json();
  if (!data.ok) throw new Error(data.error || 'Request failed');
  return data;
}
document.getElementById('newBoardForm').addEventListener('submit', async (ev) => {
  ev.preventDefault();
  const name = ev.target.name.value.trim();
  if (!name) return;
  const data = await api('api_create_board', {name});
  location.href = 'index.php?page=board&board_id=' + data.board_id;
});
document.querySelectorAll('.rename-btn').forEach(btn => btn.addEventListener('click', async () => {
  const name = prompt('Rename board', btn.dataset.name);
  if (name === null || !name.trim()) return;
  await api('api_rename_board', {board_id: btn.dataset.id, name});
  location.reload();
}));
document.querySelectorAll('.delboard-btn').forEach(btn => btn.addEventListener('click', async () => {
  if (!confirm('Delete the board "' + btn.dataset.name + '"? A final full backup is saved first, and the board\'s data is kept in the database (soft delete) — it just leaves this list.')) return;
  await api('api_delete_board', {board_id: btn.dataset.id});
  location.reload();
}));
</script>
<?php
page_foot();

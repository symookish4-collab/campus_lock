<?php
declare(strict_types=1);

session_start();

const DB_HOST = 'YOUR_DB_HOST';
const DB_NAME = 'xxxxx';
const DB_USER = 'xxxxx';
const DB_PASS = 'YOUR_DB_PASSWORD';
const DB_CHARSET = 'utf8mb4';

// Add your administrator username(s) here (lowercase, without @).
// You can also set `is_admin = 1` directly on any user row in MySQL.
const ADMIN_USERNAMES = ['admin'];

// Set to false in production once SMS/email delivery is connected.
const DEBUG_OTP = true;

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

function jsonOut(array $payload, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

set_exception_handler(function (Throwable $e): void {
    error_log('CampusLock API Exception: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    jsonOut(['error' => 'Server error: ' . $e->getMessage()], 500);
});

set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

function clipText(string $text, int $maxLen): string
{
    $trimmed = trim($text);
    if ($maxLen <= 0) {
        return '';
    }
    if (function_exists('mb_substr')) {
        return mb_substr($trimmed, 0, $maxLen);
    }
    return substr($trimmed, 0, $maxLen);
}

function getDb(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 3,
    ];

    $dsn = sprintf('mysql:host=%s;dbname=%s;charset=%s', DB_HOST, DB_NAME, DB_CHARSET);
    try {
        $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
    } catch (PDOException $e) {
        if ((int) $e->getCode() === 1049 || str_contains($e->getMessage(), '1049')) {
            $serverDsn = sprintf('mysql:host=%s;charset=%s', DB_HOST, DB_CHARSET);
            $serverPdo = new PDO($serverDsn, DB_USER, DB_PASS, $options);
            $dbIdent = str_replace('`', '``', DB_NAME);
            $serverPdo->exec("CREATE DATABASE IF NOT EXISTS `{$dbIdent}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
        } else {
            throw $e;
        }
    }

    ensureSchema($pdo);
    return $pdo;
}

function ensureColumn(PDO $pdo, string $table, string $column, string $definition): void
{
    try {
        $stmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = ?
              AND COLUMN_NAME = ?
        ");
        $stmt->execute([$table, $column]);
        if ((int) $stmt->fetchColumn() === 0) {
            $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
        }
    } catch (Throwable $e) {
        error_log("CampusLock ensureColumn ({$table}.{$column}): " . $e->getMessage());
    }
}

function ensureSchema(PDO $pdo): void
{
    if (!empty($_SESSION['schema_v2_ready'])) {
        return;
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS users (
            id VARCHAR(64) PRIMARY KEY,
            name VARCHAR(120) NOT NULL DEFAULT '',
            username VARCHAR(32) NOT NULL UNIQUE,
            phone VARCHAR(32) NOT NULL UNIQUE,
            password_hash VARCHAR(255) NOT NULL,
            gender VARCHAR(16) NOT NULL DEFAULT 'boy',
            campus VARCHAR(120) NOT NULL DEFAULT 'JKUAT (Juja)',
            course VARCHAR(120) NOT NULL DEFAULT '',
            hostel VARCHAR(120) NOT NULL DEFAULT '',
            year VARCHAR(32) NOT NULL DEFAULT '',
            age INT NOT NULL DEFAULT 0,
            vibe VARCHAR(160) NOT NULL DEFAULT '',
            bio TEXT,
            pic LONGTEXT,
            mode VARCHAR(16) NOT NULL DEFAULT 'dark',
            is_admin TINYINT(1) NOT NULL DEFAULT 0,
            locks_json LONGTEXT,
            last_seen BIGINT NOT NULL DEFAULT 0,
            created_at BIGINT NOT NULL DEFAULT 0
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS auth_challenges (
            id VARCHAR(64) PRIMARY KEY,
            purpose VARCHAR(24) NOT NULL,
            phone VARCHAR(32) NOT NULL,
            user_id VARCHAR(64) NULL,
            code_hash VARCHAR(255) NOT NULL,
            payload_json LONGTEXT NULL,
            attempts INT NOT NULL DEFAULT 0,
            expires_at BIGINT NOT NULL,
            created_at BIGINT NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS posts (
            id VARCHAR(64) PRIMARY KEY,
            user_id VARCHAR(64) NOT NULL,
            img LONGTEXT NOT NULL,
            caption TEXT,
            song VARCHAR(160) NOT NULL DEFAULT '',
            filter_css VARCHAR(160) NOT NULL DEFAULT '',
            likes_json LONGTEXT,
            comments_json LONGTEXT,
            created_at BIGINT NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS stories (
            id VARCHAR(64) PRIMARY KEY,
            user_id VARCHAR(64) NOT NULL,
            img LONGTEXT NOT NULL,
            caption VARCHAR(240) NOT NULL DEFAULT '',
            viewers_json LONGTEXT,
            reactions_json LONGTEXT,
            created_at BIGINT NOT NULL,
            expires_at BIGINT NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS matches_threads (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_a VARCHAR(64) NOT NULL,
            user_b VARCHAR(64) NOT NULL,
            messages_json LONGTEXT,
            updated_at BIGINT NOT NULL,
            UNIQUE KEY uq_pair (user_a, user_b)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS notifications (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id VARCHAR(64) NOT NULL,
            text VARCHAR(255) NOT NULL,
            is_read TINYINT(1) NOT NULL DEFAULT 0,
            created_at BIGINT NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    ensureColumn($pdo, 'stories', 'caption', "VARCHAR(240) NOT NULL DEFAULT ''");
    ensureColumn($pdo, 'stories', 'viewers_json', 'LONGTEXT NULL');
    ensureColumn($pdo, 'stories', 'reactions_json', 'LONGTEXT NULL');
    ensureColumn($pdo, 'stories', 'created_at', 'BIGINT NOT NULL DEFAULT 0');
    ensureColumn($pdo, 'stories', 'expires_at', 'BIGINT NOT NULL DEFAULT 0');

    try {
        $nowS = time();
        $pdo->prepare('UPDATE stories SET created_at = ? WHERE created_at = 0')->execute([$nowS]);
        $pdo->prepare('UPDATE stories SET expires_at = created_at + 86400 WHERE expires_at = 0')->execute();
    } catch (Throwable $e) {
        error_log('CampusLock story backfill: ' . $e->getMessage());
    }

    ensureColumn($pdo, 'posts', 'song', "VARCHAR(160) NOT NULL DEFAULT ''");
    ensureColumn($pdo, 'posts', 'filter_css', "VARCHAR(160) NOT NULL DEFAULT ''");
    ensureColumn($pdo, 'posts', 'likes_json', 'LONGTEXT NULL');
    ensureColumn($pdo, 'posts', 'comments_json', 'LONGTEXT NULL');

    ensureColumn($pdo, 'users', 'is_admin', 'TINYINT(1) NOT NULL DEFAULT 0');
    ensureColumn($pdo, 'users', 'locks_json', 'LONGTEXT NULL');
    ensureColumn($pdo, 'users', 'last_seen', 'BIGINT NOT NULL DEFAULT 0');
    ensureColumn($pdo, 'users', 'created_at', 'BIGINT NOT NULL DEFAULT 0');
    ensureColumn($pdo, 'users', 'mode', "VARCHAR(16) NOT NULL DEFAULT 'dark'");

    $_SESSION['schema_v2_ready'] = true;
}

function nowMs(): int
{
    return (int) round(microtime(true) * 1000);
}

function nowSec(): int
{
    return time();
}

function ensureCsrfToken(): string
{
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(24));
    }
    return $_SESSION['csrf_token'];
}

function verifyCsrfIfNeeded(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return;
    }
    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    $expected = $_SESSION['csrf_token'] ?? '';
    if (!is_string($sent) || !is_string($expected) || $expected === '' || !hash_equals($expected, $sent)) {
        jsonOut(['error' => 'Invalid or expired security token. Refresh the page and try again.', 'csrfToken' => ensureCsrfToken()], 403);
    }
}

function readJsonBody(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        jsonOut(['error' => 'Invalid JSON request body.'], 400);
    }
    return $decoded;
}

function normPhone(string $raw): string
{
    return preg_replace('/[\s\-()]+/', '', trim($raw)) ?? '';
}

function normUsername(string $raw): string
{
    return strtolower(ltrim(trim($raw), '@'));
}

function decodeJsonArray(?string $json): array
{
    if (!$json) {
        return [];
    }
    $data = json_decode($json, true);
    return is_array($data) ? $data : [];
}

function isUserAdmin(array $row): bool
{
    if (((int) ($row['is_admin'] ?? 0)) === 1) {
        return true;
    }
    $uname = strtolower((string) ($row['username'] ?? ''));
    return $uname !== '' && in_array($uname, array_map('strtolower', ADMIN_USERNAMES), true);
}

function formatUser(array $row, int $nowS): array
{
    $lastSeen = (int) ($row['last_seen'] ?? 0);
    return [
        'id' => (string) $row['id'],
        'name' => (string) ($row['name'] ?? ''),
        'username' => (string) ($row['username'] ?? ''),
        'gender' => (string) ($row['gender'] ?? 'boy'),
        'campus' => (string) ($row['campus'] ?? 'JKUAT (Juja)'),
        'course' => (string) ($row['course'] ?? ''),
        'hostel' => (string) ($row['hostel'] ?? ''),
        'year' => (string) ($row['year'] ?? ''),
        'age' => (int) ($row['age'] ?? 0),
        'vibe' => (string) ($row['vibe'] ?? ''),
        'bio' => (string) ($row['bio'] ?? ''),
        'pic' => (string) ($row['pic'] ?? ''),
        'mode' => (string) ($row['mode'] ?? 'dark'),
        'isAdmin' => isUserAdmin($row),
        'locks' => array_values(array_map('strval', decodeJsonArray($row['locks_json'] ?? null))),
        'isOnline' => ($lastSeen > 0 && ($nowS - $lastSeen) <= 120),
    ];
}

function requireAuthUser(PDO $pdo): array
{
    $userId = $_SESSION['user_id'] ?? '';
    if (!is_string($userId) || $userId === '') {
        jsonOut(['error' => 'Please sign in first.', 'csrfToken' => ensureCsrfToken()], 401);
    }

    $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$userId]);
    $user = $stmt->fetch();
    if (!$user) {
        unset($_SESSION['user_id']);
        jsonOut(['error' => 'Session user not found. Please sign in again.', 'csrfToken' => ensureCsrfToken()], 401);
    }

    $nowS = nowSec();
    $upd = $pdo->prepare('UPDATE users SET last_seen = ? WHERE id = ?');
    $upd->execute([$nowS, $user['id']]);
    $user['last_seen'] = $nowS;

    return $user;
}

function requireAdminUser(PDO $pdo): array
{
    $user = requireAuthUser($pdo);
    if (!isUserAdmin($user)) {
        jsonOut(['error' => 'Administrator privileges required.', 'csrfToken' => ensureCsrfToken()], 403);
    }
    return $user;
}

function createChallenge(PDO $pdo, string $purpose, string $phone, ?string $userId, ?array $payload): array
{
    $pdo->prepare('DELETE FROM auth_challenges WHERE expires_at < ?')->execute([nowSec() - 300]);

    $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $challengeId = 'ch_' . bin2hex(random_bytes(12));
    $codeHash = password_hash($code, PASSWORD_DEFAULT);
    $nowS = nowSec();
    $expiresAt = $nowS + 600;

    $stmt = $pdo->prepare('
        INSERT INTO auth_challenges (id, purpose, phone, user_id, code_hash, payload_json, attempts, expires_at, created_at)
        VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?)
    ');
    $stmt->execute([
        $challengeId,
        $purpose,
        $phone,
        $userId,
        $codeHash,
        $payload !== null ? json_encode($payload, JSON_UNESCAPED_UNICODE) : null,
        $expiresAt,
        $nowS,
    ]);

    error_log("CampusLock [{$purpose}] OTP for {$phone}: {$code}");

    return ['challengeId' => $challengeId, 'code' => $code];
}

function verifyChallenge(PDO $pdo, string $challengeId, string $purpose, string $code): array
{
    $stmt = $pdo->prepare('SELECT * FROM auth_challenges WHERE id = ? AND purpose = ? LIMIT 1');
    $stmt->execute([$challengeId, $purpose]);
    $ch = $stmt->fetch();

    if (!$ch) {
        throw new RuntimeException('Verification session not found. Request a new code.');
    }
    if ((int) $ch['expires_at'] < nowSec()) {
        $pdo->prepare('DELETE FROM auth_challenges WHERE id = ?')->execute([$challengeId]);
        throw new RuntimeException('Verification code expired. Request a new code.');
    }
    if ((int) $ch['attempts'] >= 5) {
        $pdo->prepare('DELETE FROM auth_challenges WHERE id = ?')->execute([$challengeId]);
        throw new RuntimeException('Too many invalid attempts. Request a new code.');
    }
    if (!password_verify($code, (string) $ch['code_hash'])) {
        $pdo->prepare('UPDATE auth_challenges SET attempts = attempts + 1 WHERE id = ?')->execute([$challengeId]);
        throw new RuntimeException('Incorrect 6-digit verification code.');
    }

    return $ch;
}

function addNotification(PDO $pdo, string $userId, string $text): void
{
    if ($userId === '' || trim($text) === '') {
        return;
    }
    $stmt = $pdo->prepare('INSERT INTO notifications (user_id, text, is_read, created_at) VALUES (?, ?, 0, ?)');
    $stmt->execute([$userId, clipText($text, 250), nowMs()]);
}

function ensureThread(PDO $pdo, string $id1, string $id2): array
{
    $pair = [$id1, $id2];
    sort($pair, SORT_STRING);
    [$a, $b] = $pair;

    $stmt = $pdo->prepare('SELECT * FROM matches_threads WHERE user_a = ? AND user_b = ? LIMIT 1');
    $stmt->execute([$a, $b]);
    $row = $stmt->fetch();
    if ($row) {
        return $row;
    }

    $now = nowMs();
    $ins = $pdo->prepare('INSERT INTO matches_threads (user_a, user_b, messages_json, updated_at) VALUES (?, ?, ?, ?)');
    $ins->execute([$a, $b, '[]', $now]);

    $stmt->execute([$a, $b]);
    return $stmt->fetch();
}

function buildBootstrapPayload(PDO $pdo, array $authUser): array
{
    $nowS = nowSec();
    $meFormatted = formatUser($authUser, $nowS);

    $usersRows = $pdo->query('SELECT * FROM users ORDER BY created_at DESC')->fetchAll();
    $users = array_map(fn(array $u) => formatUser($u, $nowS), $usersRows);

    $postsRows = $pdo->query('SELECT * FROM posts ORDER BY created_at DESC LIMIT 100')->fetchAll();
    $posts = array_map(function (array $p): array {
        return [
            'id' => (string) $p['id'],
            'user' => (string) $p['user_id'],
            'img' => (string) $p['img'],
            'caption' => (string) ($p['caption'] ?? ''),
            'song' => (string) ($p['song'] ?? ''),
            'filter' => (string) ($p['filter_css'] ?? ''),
            'likes' => array_values(array_map('strval', decodeJsonArray($p['likes_json'] ?? null))),
            'comments' => decodeJsonArray($p['comments_json'] ?? null),
            'time' => (int) ($p['created_at'] ?? 0),
        ];
    }, $postsRows);

    $pdo->prepare('DELETE FROM stories WHERE expires_at > 0 AND expires_at <= ?')->execute([$nowS]);
    $storiesStmt = $pdo->prepare('SELECT * FROM stories WHERE expires_at > ? ORDER BY created_at DESC LIMIT 60');
    $storiesStmt->execute([$nowS]);
    $stories = array_map(function (array $s): array {
        return [
            'id' => (string) $s['id'],
            'user' => (string) $s['user_id'],
            'img' => (string) $s['img'],
            'caption' => (string) ($s['caption'] ?? ''),
            'viewers' => array_values(array_map('strval', decodeJsonArray($s['viewers_json'] ?? null))),
            'reactions' => decodeJsonArray($s['reactions_json'] ?? null),
            'time' => (int) ($s['created_at'] ?? 0),
        ];
    }, $storiesStmt->fetchAll());

    $meId = (string) $authUser['id'];
    $threadsStmt = $pdo->prepare('SELECT * FROM matches_threads WHERE user_a = ? OR user_b = ? ORDER BY updated_at DESC');
    $threadsStmt->execute([$meId, $meId]);
    $matches = array_map(function (array $m): array {
        return [
            'id' => (int) $m['id'],
            'a' => (string) $m['user_a'],
            'b' => (string) $m['user_b'],
            'messages' => decodeJsonArray($m['messages_json'] ?? null),
            'updatedAt' => (int) ($m['updated_at'] ?? 0),
        ];
    }, $threadsStmt->fetchAll());

    $notifsStmt = $pdo->prepare('SELECT * FROM notifications WHERE user_id = ? ORDER BY id DESC LIMIT 60');
    $notifsStmt->execute([$meId]);
    $notifs = array_map(function (array $n): array {
        return [
            'id' => (int) $n['id'],
            'text' => (string) $n['text'],
            'read' => ((int) $n['is_read']) === 1,
            'time' => (int) ($n['created_at'] ?? 0),
        ];
    }, $notifsStmt->fetchAll());

    return [
        'csrfToken' => ensureCsrfToken(),
        'meId' => $meId,
        'me' => $meFormatted,
        'users' => $users,
        'posts' => $posts,
        'stories' => $stories,
        'matches' => $matches,
        'notifs' => $notifs,
    ];
}

$action = (string) ($_GET['action'] ?? '');
$csrfToken = ensureCsrfToken();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfIfNeeded();
}

$pdo = getDb();
$body = $_SERVER['REQUEST_METHOD'] === 'POST' ? readJsonBody() : [];

switch ($action) {
    case 'bootstrap': {
        $userId = $_SESSION['user_id'] ?? '';
        if (!is_string($userId) || $userId === '') {
            jsonOut([
                'csrfToken' => $csrfToken,
                'meId' => '',
                'me' => null,
                'users' => [],
                'posts' => [],
                'stories' => [],
                'matches' => [],
                'notifs' => [],
            ]);
        }

        $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $user = $stmt->fetch();
        if (!$user) {
            unset($_SESSION['user_id']);
            jsonOut([
                'csrfToken' => $csrfToken,
                'meId' => '',
                'me' => null,
                'users' => [],
                'posts' => [],
                'stories' => [],
                'matches' => [],
                'notifs' => [],
            ]);
        }

        $nowS = nowSec();
        $pdo->prepare('UPDATE users SET last_seen = ? WHERE id = ?')->execute([$nowS, $user['id']]);
        $user['last_seen'] = $nowS;

        jsonOut(buildBootstrapPayload($pdo, $user));
    }

    case 'request_login_code': {
        $phone = normPhone((string) ($body['phone'] ?? ''));
        $password = (string) ($body['password'] ?? '');
        if ($phone === '' || $password === '') {
            jsonOut(['error' => 'Phone number and password are required.'], 400);
        }

        $stmt = $pdo->prepare('SELECT * FROM users WHERE phone = ? LIMIT 1');
        $stmt->execute([$phone]);
        $user = $stmt->fetch();
        if (!$user || !password_verify($password, (string) $user['password_hash'])) {
            jsonOut(['error' => 'Invalid phone number or password.'], 401);
        }

        $ch = createChallenge($pdo, 'login', $phone, (string) $user['id'], null);
        $out = [
            'challengeId' => $ch['challengeId'],
            'message' => "6-digit login code sent to {$phone}.",
            'csrfToken' => $csrfToken,
        ];
        if (DEBUG_OTP) {
            $out['debugCode'] = $ch['code'];
        }
        jsonOut($out);
    }

    case 'request_signup_code': {
        $name = trim((string) ($body['name'] ?? ''));
        $username = normUsername((string) ($body['username'] ?? ''));
        $phone = normPhone((string) ($body['phone'] ?? ''));
        $password = (string) ($body['password'] ?? '');

        if ($name === '' || $username === '' || $phone === '' || $password === '') {
            jsonOut(['error' => 'Name, username, phone number, and password are required.'], 400);
        }
        if (!preg_match('/^[a-z0-9_]{3,24}$/', $username)) {
            jsonOut(['error' => 'Username must be 3–24 lowercase letters, numbers, or underscores.'], 400);
        }
        if (strlen($password) < 8) {
            jsonOut(['error' => 'Password must be at least 8 characters long.'], 400);
        }

        $dup = $pdo->prepare('SELECT id FROM users WHERE username = ? OR phone = ? LIMIT 1');
        $dup->execute([$username, $phone]);
        if ($dup->fetch()) {
            jsonOut(['error' => 'An account with that @username or phone number already exists.'], 409);
        }

        $isAdmin = in_array($username, array_map('strtolower', ADMIN_USERNAMES), true) ? 1 : 0;

        $payload = [
            'name' => clipText($name, 120),
            'username' => $username,
            'phone' => $phone,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'gender' => in_array(($body['gender'] ?? 'boy'), ['boy', 'girl'], true) ? $body['gender'] : 'boy',
            'campus' => clipText((string) ($body['campus'] ?? 'JKUAT (Juja)'), 120),
            'course' => clipText((string) ($body['course'] ?? ''), 120),
            'hostel' => clipText((string) ($body['hostel'] ?? ''), 120),
            'year' => clipText((string) ($body['year'] ?? ''), 32),
            'age' => max(0, min(99, (int) ($body['age'] ?? 0))),
            'vibe' => clipText((string) ($body['vibe'] ?? ''), 160),
            'bio' => clipText((string) ($body['bio'] ?? ''), 1000),
            'is_admin' => $isAdmin,
        ];

        $ch = createChallenge($pdo, 'signup', $phone, null, $payload);
        $out = [
            'challengeId' => $ch['challengeId'],
            'message' => "6-digit verification code sent to {$phone}.",
            'csrfToken' => $csrfToken,
        ];
        if (DEBUG_OTP) {
            $out['debugCode'] = $ch['code'];
        }
        jsonOut($out);
    }

    case 'verify_code': {
        $challengeId = trim((string) ($body['challengeId'] ?? ''));
        $purpose = trim((string) ($body['purpose'] ?? ''));
        $code = trim((string) ($body['code'] ?? ''));

        if ($challengeId === '' || !in_array($purpose, ['login', 'signup'], true) || !preg_match('/^[0-9]{6}$/', $code)) {
            jsonOut(['error' => 'Valid challenge ID, purpose, and 6-digit code are required.'], 400);
        }

        try {
            $ch = verifyChallenge($pdo, $challengeId, $purpose, $code);
        } catch (RuntimeException $e) {
            jsonOut(['error' => $e->getMessage()], 400);
        }

        $nowS = nowSec();
        if ($purpose === 'login') {
            $userId = (string) ($ch['user_id'] ?? '');
            $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
            $stmt->execute([$userId]);
            $user = $stmt->fetch();
            if (!$user) {
                jsonOut(['error' => 'Account not found.'], 404);
            }
            $pdo->prepare('UPDATE users SET last_seen = ? WHERE id = ?')->execute([$nowS, $user['id']]);
            $user['last_seen'] = $nowS;
        } else {
            $p = decodeJsonArray($ch['payload_json'] ?? null);
            $dup = $pdo->prepare('SELECT id FROM users WHERE username = ? OR phone = ? LIMIT 1');
            $dup->execute([$p['username'] ?? '', $p['phone'] ?? '']);
            if ($dup->fetch()) {
                jsonOut(['error' => 'That @username or phone number was just registered.'], 409);
            }

            $newId = 'usr_' . bin2hex(random_bytes(10));
            $ins = $pdo->prepare('
                INSERT INTO users (
                    id, name, username, phone, password_hash, gender, campus, course, hostel, year, age, vibe, bio, pic, mode, is_admin, locks_json, last_seen, created_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ');
            $ins->execute([
                $newId,
                $p['name'] ?? '',
                $p['username'] ?? '',
                $p['phone'] ?? '',
                $p['password_hash'] ?? '',
                $p['gender'] ?? 'boy',
                $p['campus'] ?? 'JKUAT (Juja)',
                $p['course'] ?? '',
                $p['hostel'] ?? '',
                $p['year'] ?? '',
                (int) ($p['age'] ?? 0),
                $p['vibe'] ?? '',
                $p['bio'] ?? '',
                '',
                'dark',
                (int) ($p['is_admin'] ?? 0),
                '[]',
                $nowS,
                $nowS,
            ]);

            $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
            $stmt->execute([$newId]);
            $user = $stmt->fetch();
        }

        $pdo->prepare('DELETE FROM auth_challenges WHERE id = ?')->execute([$challengeId]);
        session_regenerate_id(true);
        $_SESSION['user_id'] = (string) $user['id'];
        $_SESSION['csrf_token'] = bin2hex(random_bytes(24));

        jsonOut([
            'user' => formatUser($user, $nowS),
            'csrfToken' => $_SESSION['csrf_token'],
        ]);
    }

    case 'resend_code': {
        $challengeId = trim((string) ($body['challengeId'] ?? ''));
        $purpose = trim((string) ($body['purpose'] ?? ''));
        if ($challengeId === '' || !in_array($purpose, ['login', 'signup', 'reset'], true)) {
            jsonOut(['error' => 'Invalid resend request.'], 400);
        }

        $stmt = $pdo->prepare('SELECT * FROM auth_challenges WHERE id = ? AND purpose = ? LIMIT 1');
        $stmt->execute([$challengeId, $purpose]);
        $prev = $stmt->fetch();
        if (!$prev) {
            jsonOut(['error' => 'Previous verification session expired. Start again.'], 400);
        }

        $payload = $prev['payload_json'] !== null ? decodeJsonArray($prev['payload_json']) : null;
        $pdo->prepare('DELETE FROM auth_challenges WHERE id = ?')->execute([$challengeId]);

        $ch = createChallenge($pdo, $purpose, (string) $prev['phone'], $prev['user_id'] ?: null, $payload);
        $out = [
            'challengeId' => $ch['challengeId'],
            'message' => 'New 6-digit code sent.',
            'csrfToken' => $csrfToken,
        ];
        if (DEBUG_OTP) {
            $out['debugCode'] = $ch['code'];
        }
        jsonOut($out);
    }

    case 'request_reset_code': {
        $phone = normPhone((string) ($body['phone'] ?? ''));
        if ($phone === '') {
            jsonOut(['error' => 'Registered phone number is required.'], 400);
        }

        $stmt = $pdo->prepare('SELECT id FROM users WHERE phone = ? LIMIT 1');
        $stmt->execute([$phone]);
        $user = $stmt->fetch();
        if (!$user) {
            jsonOut(['error' => 'No account found with that phone number.'], 404);
        }

        $ch = createChallenge($pdo, 'reset', $phone, (string) $user['id'], null);
        $out = [
            'challengeId' => $ch['challengeId'],
            'message' => "6-digit password reset code sent to {$phone}.",
            'csrfToken' => $csrfToken,
        ];
        if (DEBUG_OTP) {
            $out['debugCode'] = $ch['code'];
        }
        jsonOut($out);
    }

    case 'reset_password': {
        $challengeId = trim((string) ($body['challengeId'] ?? ''));
        $code = trim((string) ($body['code'] ?? ''));
        $newPassword = (string) ($body['newPassword'] ?? '');

        if ($challengeId === '' || !preg_match('/^[0-9]{6}$/', $code)) {
            jsonOut(['error' => 'Valid challenge ID and 6-digit reset code are required.'], 400);
        }
        if (strlen($newPassword) < 8) {
            jsonOut(['error' => 'New password must be at least 8 characters long.'], 400);
        }

        try {
            $ch = verifyChallenge($pdo, $challengeId, 'reset', $code);
        } catch (RuntimeException $e) {
            jsonOut(['error' => $e->getMessage()], 400);
        }

        $userId = (string) ($ch['user_id'] ?? '');
        $hash = password_hash($newPassword, PASSWORD_DEFAULT);
        $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([$hash, $userId]);
        $pdo->prepare('DELETE FROM auth_challenges WHERE id = ?')->execute([$challengeId]);

        jsonOut(['message' => 'Password updated successfully. You can now log in.', 'csrfToken' => $csrfToken]);
    }

    case 'logout': {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
        }
        session_destroy();
        jsonOut(['ok' => true]);
    }

    case 'update_user': {
        $me = requireAuthUser($pdo);
        $meId = (string) $me['id'];

        $fields = [];
        $params = [];

        if (array_key_exists('name', $body)) {
            $name = clipText((string) $body['name'], 120);
            if ($name === '') jsonOut(['error' => 'Name cannot be empty.'], 400);
            $fields[] = 'name = ?';
            $params[] = $name;
        }
        if (array_key_exists('username', $body)) {
            $uname = normUsername((string) $body['username']);
            if (!preg_match('/^[a-z0-9_]{3,24}$/', $uname)) {
                jsonOut(['error' => 'Username must be 3–24 lowercase letters, numbers, or underscores.'], 400);
            }
            $chk = $pdo->prepare('SELECT id FROM users WHERE username = ? AND id <> ? LIMIT 1');
            $chk->execute([$uname, $meId]);
            if ($chk->fetch()) {
                jsonOut(['error' => 'That @username is already taken.'], 409);
            }
            $fields[] = 'username = ?';
            $params[] = $uname;
        }
        foreach (['campus' => 120, 'course' => 120, 'hostel' => 120, 'year' => 32, 'vibe' => 160] as $col => $maxLen) {
            if (array_key_exists($col, $body)) {
                $fields[] = "{$col} = ?";
                $params[] = clipText((string) $body[$col], $maxLen);
            }
        }
        if (array_key_exists('bio', $body)) {
            $fields[] = 'bio = ?';
            $params[] = clipText((string) $body['bio'], 1000);
        }
        if (array_key_exists('pic', $body)) {
            $fields[] = 'pic = ?';
            $params[] = (string) $body['pic'];
        }
        if (array_key_exists('mode', $body)) {
            $mode = in_array($body['mode'], ['dark', 'light'], true) ? $body['mode'] : 'dark';
            $fields[] = 'mode = ?';
            $params[] = $mode;
        }

        if ($fields) {
            $params[] = $meId;
            $pdo->prepare('UPDATE users SET ' . implode(', ', $fields) . ' WHERE id = ?')->execute($params);
        }

        $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$meId]);
        $updated = $stmt->fetch();
        jsonOut(['user' => formatUser($updated, nowSec()), 'csrfToken' => $csrfToken]);
    }

    case 'admin_delete_user': {
        $admin = requireAdminUser($pdo);
        $adminId = (string) $admin['id'];
        $targetId = trim((string) ($body['targetId'] ?? ''));

        if ($targetId === '') {
            jsonOut(['error' => 'Target user ID is required.'], 400);
        }
        if ($targetId === $adminId) {
            jsonOut(['error' => 'You cannot delete your own administrator account.'], 400);
        }

        $stmt = $pdo->prepare('SELECT id, username FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$targetId]);
        $target = $stmt->fetch();
        if (!$target) {
            jsonOut(['error' => 'Account not found or already deleted.'], 404);
        }

        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM posts WHERE user_id = ?')->execute([$targetId]);
            $pdo->prepare('DELETE FROM stories WHERE user_id = ?')->execute([$targetId]);
            $pdo->prepare('DELETE FROM matches_threads WHERE user_a = ? OR user_b = ?')->execute([$targetId, $targetId]);
            $pdo->prepare('DELETE FROM notifications WHERE user_id = ?')->execute([$targetId]);

            // Remove deleted user ID from every remaining user's locks_json array.
            $allUsers = $pdo->query('SELECT id, locks_json FROM users')->fetchAll();
            $updLocks = $pdo->prepare('UPDATE users SET locks_json = ? WHERE id = ?');
            foreach ($allUsers as $uRow) {
                $locks = array_values(array_map('strval', decodeJsonArray($uRow['locks_json'] ?? null)));
                if (in_array($targetId, $locks, true)) {
                    $filtered = array_values(array_filter($locks, fn($id) => $id !== $targetId));
                    $updLocks->execute([json_encode($filtered), $uRow['id']]);
                }
            }

            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$targetId]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        jsonOut([
            'deleted' => true,
            'deletedUsername' => (string) $target['username'],
            'csrfToken' => $csrfToken,
        ]);
    }

    case 'lock_user': {
        $me = requireAuthUser($pdo);
        $meId = (string) $me['id'];
        $targetId = trim((string) ($body['targetId'] ?? ''));

        if ($targetId === '' || $targetId === $meId) {
            jsonOut(['error' => 'Invalid target user.'], 400);
        }

        $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$targetId]);
        $target = $stmt->fetch();
        if (!$target) {
            jsonOut(['error' => 'Target user not found.'], 404);
        }

        $myLocks = array_values(array_map('strval', decodeJsonArray($me['locks_json'] ?? null)));
        $targetLocks = array_values(array_map('strval', decodeJsonArray($target['locks_json'] ?? null)));

        $nowLocked = !in_array($targetId, $myLocks, true);
        if ($nowLocked) {
            $myLocks[] = $targetId;
            ensureThread($pdo, $meId, $targetId);
            $mutual = in_array($meId, $targetLocks, true);
            $notifText = $mutual
                ? "💘 Mutual Lock with @{$me['username']}! Chat is open."
                : "🔒 @{$me['username']} locked your profile.";
            addNotification($pdo, $targetId, $notifText);
        } else {
            $myLocks = array_values(array_filter($myLocks, fn($id) => (string) $id !== $targetId));
            $mutual = false;
        }

        $pdo->prepare('UPDATE users SET locks_json = ? WHERE id = ?')->execute([json_encode($myLocks), $meId]);

        jsonOut([
            'locked' => $nowLocked,
            'matched' => $mutual,
            'targetUsername' => (string) $target['username'],
            'csrfToken' => $csrfToken,
        ]);
    }

    case 'create_post': {
        $me = requireAuthUser($pdo);
        $img = trim((string) ($body['img'] ?? ''));
        if ($img === '') {
            jsonOut(['error' => 'Image is required to create a post.'], 400);
        }

        $postId = 'pst_' . bin2hex(random_bytes(8));
        $now = nowMs();
        $stmt = $pdo->prepare('
            INSERT INTO posts (id, user_id, img, caption, song, filter_css, likes_json, comments_json, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ');
        $stmt->execute([
            $postId,
            (string) $me['id'],
            $img,
            clipText((string) ($body['caption'] ?? ''), 1000),
            clipText((string) ($body['song'] ?? ''), 160),
            clipText((string) ($body['filter'] ?? ''), 160),
            '[]',
            '[]',
            $now,
        ]);

        jsonOut(['id' => $postId, 'csrfToken' => $csrfToken]);
    }

    case 'delete_post': {
        $me = requireAuthUser($pdo);
        $postId = trim((string) ($body['postId'] ?? ''));
        if ($postId === '') {
            jsonOut(['error' => 'Post ID is required.'], 400);
        }

        $stmt = $pdo->prepare('SELECT user_id FROM posts WHERE id = ? LIMIT 1');
        $stmt->execute([$postId]);
        $post = $stmt->fetch();
        if (!$post) {
            jsonOut(['error' => 'Post not found.'], 404);
        }
        if ((string) $post['user_id'] !== (string) $me['id'] && !isUserAdmin($me)) {
            jsonOut(['error' => 'You can only delete your own posts.'], 403);
        }

        $pdo->prepare('DELETE FROM posts WHERE id = ?')->execute([$postId]);
        jsonOut(['deleted' => true, 'csrfToken' => $csrfToken]);
    }

    case 'toggle_like': {
        $me = requireAuthUser($pdo);
        $meId = (string) $me['id'];
        $postId = trim((string) ($body['postId'] ?? ''));
        if ($postId === '') {
            jsonOut(['error' => 'Post ID is required.'], 400);
        }

        $stmt = $pdo->prepare('SELECT * FROM posts WHERE id = ? LIMIT 1');
        $stmt->execute([$postId]);
        $post = $stmt->fetch();
        if (!$post) {
            jsonOut(['error' => 'Post not found.'], 404);
        }

        $likes = array_values(array_map('strval', decodeJsonArray($post['likes_json'] ?? null)));
        if (in_array($meId, $likes, true)) {
            $likes = array_values(array_filter($likes, fn($id) => (string) $id !== $meId));
        } else {
            $likes[] = $meId;
            if ((string) $post['user_id'] !== $meId) {
                addNotification($pdo, (string) $post['user_id'], "@{$me['username']} liked your post.");
            }
        }

        $pdo->prepare('UPDATE posts SET likes_json = ? WHERE id = ?')->execute([json_encode($likes), $postId]);
        jsonOut(['likes' => $likes, 'csrfToken' => $csrfToken]);
    }

    case 'add_comment': {
        $me = requireAuthUser($pdo);
        $postId = trim((string) ($body['postId'] ?? ''));
        $text = clipText((string) ($body['text'] ?? ''), 500);
        if ($postId === '' || $text === '') {
            jsonOut(['error' => 'Post ID and comment text are required.'], 400);
        }

        $stmt = $pdo->prepare('SELECT * FROM posts WHERE id = ? LIMIT 1');
        $stmt->execute([$postId]);
        $post = $stmt->fetch();
        if (!$post) {
            jsonOut(['error' => 'Post not found.'], 404);
        }

        $comments = decodeJsonArray($post['comments_json'] ?? null);
        $comments[] = [
            'user' => (string) $me['username'],
            'text' => $text,
            'time' => nowMs(),
        ];

        $pdo->prepare('UPDATE posts SET comments_json = ? WHERE id = ?')->execute([json_encode($comments, JSON_UNESCAPED_UNICODE), $postId]);
        if ((string) $post['user_id'] !== (string) $me['id']) {
            addNotification($pdo, (string) $post['user_id'], "@{$me['username']} commented: \"{$text}\"");
        }

        jsonOut(['comments' => $comments, 'csrfToken' => $csrfToken]);
    }

    case 'add_story': {
        $me = requireAuthUser($pdo);
        $img = trim((string) ($body['img'] ?? ''));
        if ($img === '') {
            jsonOut(['error' => 'Story image is required.'], 400);
        }

        $storyId = 'str_' . bin2hex(random_bytes(8));
        $nowS = nowSec();
        $stmt = $pdo->prepare('
            INSERT INTO stories (id, user_id, img, caption, viewers_json, reactions_json, created_at, expires_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ');
        $stmt->execute([
            $storyId,
            (string) $me['id'],
            $img,
            clipText((string) ($body['caption'] ?? ''), 240),
            '[]',
            '[]',
            nowMs(),
            $nowS + 86400,
        ]);

        jsonOut(['id' => $storyId, 'csrfToken' => $csrfToken]);
    }

    case 'view_story': {
        $me = requireAuthUser($pdo);
        $meId = (string) $me['id'];
        $storyId = trim((string) ($body['storyId'] ?? ''));

        $stmt = $pdo->prepare('SELECT * FROM stories WHERE id = ? LIMIT 1');
        $stmt->execute([$storyId]);
        $story = $stmt->fetch();
        if (!$story) {
            jsonOut(['error' => 'Story not found.'], 404);
        }

        $viewers = array_values(array_map('strval', decodeJsonArray($story['viewers_json'] ?? null)));
        if (!in_array($meId, $viewers, true)) {
            $viewers[] = $meId;
            $pdo->prepare('UPDATE stories SET viewers_json = ? WHERE id = ?')->execute([json_encode($viewers), $storyId]);
        }

        jsonOut(['viewers' => $viewers, 'csrfToken' => $csrfToken]);
    }

    case 'react_story': {
        $me = requireAuthUser($pdo);
        $storyId = trim((string) ($body['storyId'] ?? ''));
        $emoji = clipText((string) ($body['emoji'] ?? '🔥'), 16);

        $stmt = $pdo->prepare('SELECT * FROM stories WHERE id = ? LIMIT 1');
        $stmt->execute([$storyId]);
        $story = $stmt->fetch();
        if (!$story) {
            jsonOut(['error' => 'Story not found.'], 404);
        }

        $reactions = decodeJsonArray($story['reactions_json'] ?? null);
        $reactions[] = [
            'user' => (string) $me['username'],
            'emoji' => $emoji,
            'time' => nowMs(),
        ];

        $pdo->prepare('UPDATE stories SET reactions_json = ? WHERE id = ?')->execute([json_encode($reactions, JSON_UNESCAPED_UNICODE), $storyId]);
        if ((string) $story['user_id'] !== (string) $me['id']) {
            addNotification($pdo, (string) $story['user_id'], "@{$me['username']} reacted {$emoji} to your story.");
        }

        jsonOut(['ok' => true, 'csrfToken' => $csrfToken]);
    }

    case 'delete_story': {
        $me = requireAuthUser($pdo);
        $storyId = trim((string) ($body['storyId'] ?? ''));

        $stmt = $pdo->prepare('SELECT user_id FROM stories WHERE id = ? LIMIT 1');
        $stmt->execute([$storyId]);
        $story = $stmt->fetch();
        if (!$story) {
            jsonOut(['error' => 'Story not found.'], 404);
        }
        if ((string) $story['user_id'] !== (string) $me['id'] && !isUserAdmin($me)) {
            jsonOut(['error' => 'You can only delete your own story.'], 403);
        }

        $pdo->prepare('DELETE FROM stories WHERE id = ?')->execute([$storyId]);
        jsonOut(['deleted' => true, 'csrfToken' => $csrfToken]);
    }

    case 'send_message': {
        $me = requireAuthUser($pdo);
        $meId = (string) $me['id'];
        $matchId = (int) ($body['matchId'] ?? 0);
        $text = clipText((string) ($body['text'] ?? ''), 2000);

        if ($matchId <= 0 || $text === '') {
            jsonOut(['error' => 'Conversation and message text are required.'], 400);
        }

        $stmt = $pdo->prepare('SELECT * FROM matches_threads WHERE id = ? AND (user_a = ? OR user_b = ?) LIMIT 1');
        $stmt->execute([$matchId, $meId, $meId]);
        $thread = $stmt->fetch();
        if (!$thread) {
            jsonOut(['error' => 'Conversation not found.'], 404);
        }

        $otherId = (string) $thread['user_a'] === $meId ? (string) $thread['user_b'] : (string) $thread['user_a'];
        $messages = decodeJsonArray($thread['messages_json'] ?? null);
        $now = nowMs();
        $messages[] = [
            'from' => $meId,
            'text' => $text,
            'time' => $now,
        ];

        $pdo->prepare('UPDATE matches_threads SET messages_json = ?, updated_at = ? WHERE id = ?')
            ->execute([json_encode($messages, JSON_UNESCAPED_UNICODE), $now, $matchId]);

        addNotification($pdo, $otherId, "@{$me['username']}: {$text}");
        jsonOut(['ok' => true, 'csrfToken' => $csrfToken]);
    }

    case 'mark_notif_read': {
        $me = requireAuthUser($pdo);
        $notifId = (int) ($body['notifId'] ?? 0);
        if ($notifId > 0) {
            $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?')
                ->execute([$notifId, (string) $me['id']]);
        }
        jsonOut(['ok' => true, 'csrfToken' => $csrfToken]);
    }

    case 'mark_notifs_read': {
        $me = requireAuthUser($pdo);
        $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = ?')
            ->execute([(string) $me['id']]);
        jsonOut(['ok' => true, 'csrfToken' => $csrfToken]);
    }

    default:
        jsonOut(['error' => 'Unknown action: ' . $action, 'csrfToken' => $csrfToken], 400);
}
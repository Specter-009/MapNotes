<?php
// ============================================================
//  config.php — Database & App Configuration
// ============================================================

define('DB_HOST',    'localhost');
define('DB_NAME',    'mapnotes');
define('DB_USER',    'root');        // ← Change to your MySQL username
define('DB_PASS',    '');            // ← Change to your MySQL password
define('DB_CHARSET', 'utf8mb4');

define('UPLOAD_DIR',     __DIR__ . '/uploads/');
define('UPLOAD_URL',     'uploads/');
define('MAX_FILE_SIZE',  2 * 1024 * 1024); // 2MB
define('ALLOWED_TYPES',  ['image/jpeg', 'image/png', 'image/gif', 'image/webp']);
define('DEFAULT_AVATAR', 'assets/default-avatar.svg');

// YouTube Data API key (optional — for in-app song search)
// Get one free at: https://console.developers.google.com
define('YOUTUBE_API_KEY', 'YOUR_YOUTUBE_API_KEY_HERE');

// Session config
ini_set('session.cookie_httponly', 1);
ini_set('session.use_strict_mode', 1);
session_start();

// ── PDO singleton ──────────────────────────────────────────
function db(): PDO {
    static $pdo = null;
    if ($pdo !== null) return $pdo;

    $dsn = sprintf('mysql:host=%s;dbname=%s;charset=%s', DB_HOST, DB_NAME, DB_CHARSET);
    try {
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    } catch (PDOException $e) {
        http_response_code(500);
        die(json_encode(['success' => false, 'error' => 'Database connection failed.']));
    }
    return $pdo;
}

// ── Helpers ────────────────────────────────────────────────
function jsonOut(array $data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data);
    exit;
}

function jsonError(string $msg, int $code = 400): void {
    jsonOut(['success' => false, 'error' => $msg], $code);
}

function sanitize(string $input, int $max = 1000): string {
    return mb_substr(trim(strip_tags($input)), 0, $max, 'UTF-8');
}

function wordCount(string $text): int {
    $text = trim($text);
    return $text === '' ? 0 : count(preg_split('/\s+/u', $text));
}

function isLoggedIn(): bool {
    return isset($_SESSION['user_id']);
}

function requireLogin(): void {
    if (!isLoggedIn()) jsonError('Authentication required.', 401);
}

function currentUserId(): ?int {
    return $_SESSION['user_id'] ?? null;
}

function avatarUrl(?string $path): string {
    if (!$path) return DEFAULT_AVATAR;
    return UPLOAD_URL . basename($path);
}

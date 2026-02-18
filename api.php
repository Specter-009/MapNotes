<?php
// ============================================================
//  api.php — REST API for MapNotes
//  Actions: auth/register, auth/login, auth/logout, auth/me
//           notes/list, notes/add, notes/delete
//           upload/avatar
//           songs/search
//           likes/toggle, likes/count
// ============================================================

require_once __DIR__ . '/config.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$uri    = trim($_SERVER['PATH_INFO'] ?? $_GET['action'] ?? '', '/');

// Parse JSON body for POST/PUT
$body = [];
if (in_array($method, ['POST', 'PUT', 'PATCH'])) {
    $raw = file_get_contents('php://input');
    if ($raw) {
        $decoded = json_decode($raw, true);
        if (json_last_error() === JSON_ERROR_NONE) $body = $decoded;
    }
    // Also merge $_POST for multipart forms
    $body = array_merge($body, $_POST);
}

// ── Router ─────────────────────────────────────────────────
switch ($uri) {
    case 'auth/register':  handleRegister($body);  break;
    case 'auth/login':     handleLogin($body);      break;
    case 'auth/logout':    handleLogout();           break;
    case 'auth/me':        handleMe();               break;
    case 'notes/list':     handleNotesList();        break;
    case 'notes/add':      handleNotesAdd($body);   break;
    case 'notes/delete':   handleNotesDelete($body); break;
    case 'upload/avatar':  handleAvatarUpload();     break;
    case 'songs/search':   handleSongSearch();       break;
    case 'likes/toggle':   handleLikeToggle($body); break;
    default:               jsonError('Unknown action: ' . $uri, 404);
}

// ============================================================
//  AUTH
// ============================================================

function handleRegister(array $b): void {
    $email    = sanitize($b['email'] ?? '', 255);
    $username = sanitize($b['username'] ?? '', 50);
    $password = $b['password'] ?? '';

    if (!filter_var($email, FILTER_VALIDATE_EMAIL))
        jsonError('Invalid email address.');
    if (strlen($username) < 3 || strlen($username) > 50)
        jsonError('Username must be 3–50 characters.');
    if (strlen($password) < 6)
        jsonError('Password must be at least 6 characters.');

    $db = db();
    // Check uniqueness
    $st = $db->prepare('SELECT id FROM users WHERE email=? OR username=? LIMIT 1');
    $st->execute([$email, $username]);
    if ($st->fetch()) jsonError('Email or username already taken.');

    $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
    $st = $db->prepare('INSERT INTO users (email,username,password) VALUES (?,?,?)');
    $st->execute([$email, $username, $hash]);

    $userId = (int)$db->lastInsertId();
    $_SESSION['user_id']  = $userId;
    $_SESSION['username'] = $username;

    $user = fetchUser($userId);
    jsonOut(['success' => true, 'user' => $user]);
}

function handleLogin(array $b): void {
    $email    = sanitize($b['email'] ?? '', 255);
    $password = $b['password'] ?? '';

    $db = db();
    $st = $db->prepare('SELECT id,username,password,profile_image FROM users WHERE email=? LIMIT 1');
    $st->execute([$email]);
    $row = $st->fetch();

    if (!$row || !password_verify($password, $row['password']))
        jsonError('Invalid email or password.', 401);

    $_SESSION['user_id']  = (int)$row['id'];
    $_SESSION['username'] = $row['username'];

    $user = fetchUser((int)$row['id']);
    jsonOut(['success' => true, 'user' => $user]);
}

function handleLogout(): void {
    session_destroy();
    jsonOut(['success' => true]);
}

function handleMe(): void {
    if (!isLoggedIn()) jsonOut(['success' => true, 'user' => null]);
    $user = fetchUser(currentUserId());
    jsonOut(['success' => true, 'user' => $user]);
}

function fetchUser(int $id): ?array {
    $st = db()->prepare('SELECT id,email,username,profile_image,date_created FROM users WHERE id=? LIMIT 1');
    $st->execute([$id]);
    $row = $st->fetch();
    if (!$row) return null;
    $row['avatar_url'] = avatarUrl($row['profile_image']);
    return $row;
}

// ============================================================
//  NOTES
// ============================================================

function handleNotesList(): void {
    $db = db();
    $uid = currentUserId();

    $sql = "SELECT n.id, n.note_text, n.latitude, n.longitude, n.address,
                   n.song_url, n.song_title, n.song_thumb, n.created_at,
                   u.username, u.profile_image,
                   (SELECT COUNT(*) FROM note_likes l WHERE l.note_id=n.id) AS likes,
                   " . ($uid ? "(SELECT COUNT(*) FROM note_likes l2 WHERE l2.note_id=n.id AND l2.user_id=$uid)" : "0") . " AS liked_by_me
            FROM notes n
            JOIN users u ON u.id = n.user_id
            ORDER BY n.created_at DESC
            LIMIT 500";

    $rows = $db->query($sql)->fetchAll();
    foreach ($rows as &$r) {
        $r['avatar_url'] = avatarUrl($r['profile_image']);
        $r['latitude']   = (float)$r['latitude'];
        $r['longitude']  = (float)$r['longitude'];
        $r['likes']      = (int)$r['likes'];
        $r['liked_by_me']= (bool)$r['liked_by_me'];
    }
    jsonOut(['success' => true, 'notes' => $rows]);
}

function handleNotesAdd(array $b): void {
    requireLogin();

    $noteText = sanitize($b['note_text'] ?? '', 1000);
    $lat      = isset($b['latitude'])  ? (float)$b['latitude']  : null;
    $lng      = isset($b['longitude']) ? (float)$b['longitude'] : null;
    $address  = sanitize($b['address']    ?? '', 500);
    $songUrl  = sanitize($b['song_url']   ?? '', 2048);
    $songTitle= sanitize($b['song_title'] ?? '', 255);
    $songThumb= sanitize($b['song_thumb'] ?? '', 500);

    if ($noteText === '')
        jsonError('Note cannot be empty.');
    if (wordCount($noteText) > 60)
        jsonError('Note exceeds 60 words.');
    if ($lat === null || $lng === null || $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180)
        jsonError('Invalid coordinates.');
    if ($songUrl && !filter_var($songUrl, FILTER_VALIDATE_URL))
        jsonError('Invalid song URL.');

    $db = db();
    $st = $db->prepare(
        'INSERT INTO notes (user_id,note_text,latitude,longitude,address,song_url,song_title,song_thumb)
         VALUES (?,?,?,?,?,?,?,?)'
    );
    $st->execute([
        currentUserId(), $noteText, $lat, $lng,
        $address ?: null,
        $songUrl  ?: null,
        $songTitle ?: null,
        $songThumb ?: null,
    ]);

    $noteId = (int)$db->lastInsertId();
    // Return full note
    $row = $db->prepare(
        'SELECT n.*,u.username,u.profile_image FROM notes n JOIN users u ON u.id=n.user_id WHERE n.id=?'
    );
    $row->execute([$noteId]);
    $note = $row->fetch();
    $note['avatar_url']  = avatarUrl($note['profile_image']);
    $note['latitude']    = (float)$note['latitude'];
    $note['longitude']   = (float)$note['longitude'];
    $note['likes']       = 0;
    $note['liked_by_me'] = false;

    jsonOut(['success' => true, 'note' => $note]);
}

function handleNotesDelete(array $b): void {
    requireLogin();
    $noteId = (int)($b['note_id'] ?? 0);
    if (!$noteId) jsonError('note_id required.');

    $db = db();
    $st = $db->prepare('SELECT user_id FROM notes WHERE id=?');
    $st->execute([$noteId]);
    $note = $st->fetch();

    if (!$note) jsonError('Note not found.', 404);
    if ((int)$note['user_id'] !== currentUserId()) jsonError('Forbidden.', 403);

    $db->prepare('DELETE FROM notes WHERE id=?')->execute([$noteId]);
    jsonOut(['success' => true]);
}

// ============================================================
//  AVATAR UPLOAD
// ============================================================

function handleAvatarUpload(): void {
    requireLogin();

    if (empty($_FILES['avatar'])) jsonError('No file uploaded.');
    $file = $_FILES['avatar'];

    if ($file['error'] !== UPLOAD_ERR_OK)     jsonError('Upload error code: ' . $file['error']);
    if ($file['size'] > MAX_FILE_SIZE)         jsonError('File too large. Max 2MB.');

    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime  = finfo_file($finfo, $file['tmp_name']);
    finfo_close($finfo);

    if (!in_array($mime, ALLOWED_TYPES)) jsonError('Invalid file type. Use JPG, PNG, GIF, or WebP.');

    $ext      = pathinfo($file['name'], PATHINFO_EXTENSION);
    $filename = 'avatar_' . currentUserId() . '_' . time() . '.' . strtolower($ext);
    $dest     = UPLOAD_DIR . $filename;

    if (!is_dir(UPLOAD_DIR)) mkdir(UPLOAD_DIR, 0755, true);

    if (!move_uploaded_file($file['tmp_name'], $dest)) jsonError('Failed to save file.');

    // Resize if GD available
    resizeImage($dest, $mime, 200);

    $db = db();
    // Delete old avatar file
    $st = $db->prepare('SELECT profile_image FROM users WHERE id=?');
    $st->execute([currentUserId()]);
    $old = $st->fetchColumn();
    if ($old && file_exists(UPLOAD_DIR . basename($old))) {
        @unlink(UPLOAD_DIR . basename($old));
    }

    $db->prepare('UPDATE users SET profile_image=? WHERE id=?')
       ->execute([$filename, currentUserId()]);

    jsonOut(['success' => true, 'avatar_url' => UPLOAD_URL . $filename]);
}

function resizeImage(string $path, string $mime, int $maxDim): void {
    if (!function_exists('imagecreatefromjpeg')) return;
    try {
        $src = match($mime) {
            'image/jpeg' => imagecreatefromjpeg($path),
            'image/png'  => imagecreatefrompng($path),
            'image/gif'  => imagecreatefromgif($path),
            'image/webp' => imagecreatefromwebp($path),
            default      => null
        };
        if (!$src) return;
        [$w, $h] = getimagesize($path);
        if ($w <= $maxDim && $h <= $maxDim) { imagedestroy($src); return; }
        $ratio = min($maxDim/$w, $maxDim/$h);
        $nw = (int)($w * $ratio);
        $nh = (int)($h * $ratio);
        $dst = imagecreatetruecolor($nw, $nh);
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        match($mime) {
            'image/jpeg' => imagejpeg($dst, $path, 88),
            'image/png'  => imagepng($dst, $path, 8),
            'image/gif'  => imagegif($dst, $path),
            'image/webp' => imagewebp($dst, $path, 88),
        };
        imagedestroy($src);
        imagedestroy($dst);
    } catch (Throwable) {}
}

// ============================================================
//  SONG SEARCH (YouTube Data API v3)
// ============================================================

function handleSongSearch(): void {
    $q = sanitize($_GET['q'] ?? '', 200);
    if (strlen($q) < 2) jsonError('Query too short.');

    if (YOUTUBE_API_KEY === 'YOUR_YOUTUBE_API_KEY_HERE') {
        // Return demo results so UI still works without an API key
        jsonOut(['success' => true, 'results' => getDemoSongs($q)]);
    }

    $url = 'https://www.googleapis.com/youtube/v3/search?' . http_build_query([
        'part'       => 'snippet',
        'q'          => $q . ' music',
        'type'       => 'video',
        'videoCategoryId' => '10',
        'maxResults' => 8,
        'key'        => YOUTUBE_API_KEY,
    ]);

    $ctx = stream_context_create(['http' => ['timeout' => 8]]);
    $raw = @file_get_contents($url, false, $ctx);
    if (!$raw) jsonError('YouTube API request failed.');

    $data = json_decode($raw, true);
    if (!isset($data['items'])) jsonError('Unexpected YouTube response.');

    $results = array_map(fn($item) => [
        'id'        => $item['id']['videoId'],
        'title'     => $item['snippet']['title'],
        'channel'   => $item['snippet']['channelTitle'],
        'thumb'     => $item['snippet']['thumbnails']['default']['url'] ?? '',
        'url'       => 'https://www.youtube.com/watch?v=' . $item['id']['videoId'],
        'embed_url' => 'https://www.youtube.com/embed/' . $item['id']['videoId'] . '?autoplay=1',
    ], $data['items']);

    jsonOut(['success' => true, 'results' => $results]);
}

function getDemoSongs(string $q): array {
    // Demo songs that work without an API key
    return [
        ['id'=>'dQw4w9WgXcQ','title'=>'Rick Astley - Never Gonna Give You Up','channel'=>'Rick Astley','thumb'=>'https://img.youtube.com/vi/dQw4w9WgXcQ/default.jpg','url'=>'https://www.youtube.com/watch?v=dQw4w9WgXcQ','embed_url'=>'https://www.youtube.com/embed/dQw4w9WgXcQ?autoplay=1'],
        ['id'=>'9bZkp7q19f0','title'=>'PSY - GANGNAM STYLE','channel'=>'officialpsy','thumb'=>'https://img.youtube.com/vi/9bZkp7q19f0/default.jpg','url'=>'https://www.youtube.com/watch?v=9bZkp7q19f0','embed_url'=>'https://www.youtube.com/embed/9bZkp7q19f0?autoplay=1'],
        ['id'=>'JGwWNGJdvx8','title'=>'Ed Sheeran - Shape of You','channel'=>'Ed Sheeran','thumb'=>'https://img.youtube.com/vi/JGwWNGJdvx8/default.jpg','url'=>'https://www.youtube.com/watch?v=JGwWNGJdvx8','embed_url'=>'https://www.youtube.com/embed/JGwWNGJdvx8?autoplay=1'],
        ['id'=>'kXYiU_JCYtU','title'=>'Linkin Park - Numb','channel'=>'Linkin Park','thumb'=>'https://img.youtube.com/vi/kXYiU_JCYtU/default.jpg','url'=>'https://www.youtube.com/watch?v=kXYiU_JCYtU','embed_url'=>'https://www.youtube.com/embed/kXYiU_JCYtU?autoplay=1'],
    ];
}

// ============================================================
//  LIKES
// ============================================================

function handleLikeToggle(array $b): void {
    requireLogin();
    $noteId = (int)($b['note_id'] ?? 0);
    if (!$noteId) jsonError('note_id required.');

    $db  = db();
    $uid = currentUserId();

    $check = $db->prepare('SELECT id FROM note_likes WHERE note_id=? AND user_id=?');
    $check->execute([$noteId, $uid]);

    if ($check->fetch()) {
        $db->prepare('DELETE FROM note_likes WHERE note_id=? AND user_id=?')->execute([$noteId, $uid]);
        $liked = false;
    } else {
        $db->prepare('INSERT INTO note_likes (note_id,user_id) VALUES (?,?)')->execute([$noteId, $uid]);
        $liked = true;
    }

    $cnt = (int)$db->prepare('SELECT COUNT(*) FROM note_likes WHERE note_id=?')
                   ->execute([$noteId]) ? $db->query("SELECT COUNT(*) FROM note_likes WHERE note_id=$noteId")->fetchColumn() : 0;

    jsonOut(['success' => true, 'liked' => $liked, 'count' => (int)$cnt]);
}

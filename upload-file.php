<?php
/**
 * Standalone file-upload endpoint for the Messenger FAB.
 * Kept separate from staff-dashboard.php to avoid interference
 * from PHP notices, session warnings, or routing overhead.
 */

// Suppress display_errors before any includes so notices never corrupt JSON.
// Errors still go to the server log via error_reporting.
ini_set('display_errors', '0');
ob_start(); // catch any stray output from session / config

session_start();
require_once __DIR__ . '/config.php';

ob_clean(); // discard any noise printed during startup
header('Content-Type: application/json');

// Auth
if (empty($_SESSION['user_id'])) {
    echo json_encode(['status' => 'error', 'message' => 'Not authenticated']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_FILES['file'])) {
    echo json_encode(['status' => 'error', 'message' => 'Invalid request']);
    exit;
}

$file = $_FILES['file'];

// Check PHP-level upload error first (before touching tmp_name)
$phpErrors = [
    UPLOAD_ERR_INI_SIZE   => 'File too large (server limit is ' . ini_get('upload_max_filesize') . ')',
    UPLOAD_ERR_FORM_SIZE  => 'File too large (form limit)',
    UPLOAD_ERR_PARTIAL    => 'Upload was only partially received',
    UPLOAD_ERR_NO_FILE    => 'No file was selected',
    UPLOAD_ERR_NO_TMP_DIR => 'Missing temporary folder on server',
    UPLOAD_ERR_CANT_WRITE => 'Failed to write file to disk',
    UPLOAD_ERR_EXTENSION  => 'Upload stopped by PHP extension',
];
if ($file['error'] !== UPLOAD_ERR_OK) {
    echo json_encode(['status' => 'error', 'message' => $phpErrors[$file['error']] ?? 'PHP upload error ' . $file['error']]);
    exit;
}

// Size cap: 64 MB for video/audio, 10 MB for everything else
$maxBytes = (strpos($file['type'] ?? '', 'video/') === 0 || strpos($file['type'] ?? '', 'audio/') === 0)
    ? 64 * 1024 * 1024
    : 10 * 1024 * 1024;
if ($file['size'] > $maxBytes) {
    $limitLabel = ($maxBytes === 64 * 1024 * 1024) ? '64 MB' : '10 MB';
    echo json_encode(['status' => 'error', 'message' => 'File exceeds ' . $limitLabel . ' limit']);
    exit;
}

$allowed = [
    'image/jpeg', 'image/png', 'image/gif', 'image/webp',
    'video/mp4', 'video/mpeg', 'video/quicktime', 'video/3gpp', 'video/3gpp2',
    'video/webm', 'video/x-msvideo', 'video/x-matroska',
    'audio/mpeg', 'audio/ogg', 'audio/wav', 'audio/x-m4a',
    'application/pdf',
    'application/msword',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'application/vnd.ms-excel',
    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    'text/plain',
    'application/zip', 'application/x-zip-compressed',
];

// MIME detection
$mime = '';
if (class_exists('finfo')) {
    $fi  = new finfo(FILEINFO_MIME_TYPE);
    $raw = $fi->file($file['tmp_name']);
    if ($raw !== false) {
        $mime = trim(strtok($raw, ';'));
    }
}
// Extension-based fallback
if (empty($mime) || $mime === 'application/octet-stream') {
    $extMap = [
        'jpg'  => 'image/jpeg',  'jpeg' => 'image/jpeg',
        'png'  => 'image/png',   'gif'  => 'image/gif',
        'webp' => 'image/webp',  'pdf'  => 'application/pdf',
        'doc'  => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls'  => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'txt'  => 'text/plain',  'zip'  => 'application/zip',
        'mp4'  => 'video/mp4',   'mpeg' => 'video/mpeg',
        'mov'  => 'video/quicktime', '3gp' => 'video/3gpp',
        'webm' => 'video/webm',  'avi'  => 'video/x-msvideo',
        'mkv'  => 'video/x-matroska',
        'mp3'  => 'audio/mpeg',  'ogg'  => 'audio/ogg',
        'wav'  => 'audio/wav',   'm4a'  => 'audio/x-m4a',
    ];
    $ext  = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    $mime = $extMap[$ext] ?? 'application/octet-stream';
}

if (!in_array($mime, $allowed, true)) {
    echo json_encode(['status' => 'error', 'message' => 'File type not allowed (' . $mime . ')']);
    exit;
}

// Save to uploads/messenger/YYYYMM/
$subDir  = date('Ym');
$destDir = __DIR__ . '/uploads/messenger/' . $subDir . '/';

if (!is_dir($destDir) && !mkdir($destDir, 0755, true)) {
    echo json_encode(['status' => 'error', 'message' => 'Cannot create upload directory']);
    exit;
}

$ext     = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
$token   = bin2hex(random_bytes(12)) . ($ext ? '.' . preg_replace('/[^a-z0-9]/i', '', $ext) : '');
$relPath = 'uploads/messenger/' . $subDir . '/' . $token;
$dest    = $destDir . $token;

if (!move_uploaded_file($file['tmp_name'], $dest)) {
    echo json_encode(['status' => 'error', 'message' => 'Could not save file — check uploads/messenger/ permissions']);
    exit;
}

echo json_encode([
    'status' => 'success',
    'token'  => $relPath,
    'name'   => htmlspecialchars($file['name'], ENT_QUOTES),
    'size'   => $file['size'],
    'mime'   => $mime,
    'url'    => rtrim(SITE_URL, '/') . '/' . $relPath,
]);

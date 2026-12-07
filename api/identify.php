<?php
// POST endpoint. Accepts either:
//   - multipart/form-data with field "photo" (file upload), or
//   - form field "image_data" containing a data: URL (camera capture).
// Returns JSON with the AI identification and matching catalog information.

declare(strict_types=1);

require_once __DIR__ . '/../lib/identifier.php';
require_once __DIR__ . '/../lib/kindwise.php';

use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\RateLimitException;

header('Content-Type: application/json; charset=utf-8');
set_time_limit(180);

function respond(int $status, array $body): never
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(405, ['error' => 'Use POST.']);
}

$config = require __DIR__ . '/../config.php';
$allowedTypes = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

// ---- 1. Read the image bytes -------------------------------------------------
$source = 'upload';
if (!empty($_FILES['photo']) && $_FILES['photo']['error'] !== UPLOAD_ERR_NO_FILE) {
    $file = $_FILES['photo'];
    if ($file['error'] !== UPLOAD_ERR_OK) {
        respond(400, ['error' => 'Upload failed (code ' . $file['error'] . '). The file may be too large.']);
    }
    if ($file['size'] > $config['max_upload_bytes']) {
        respond(413, ['error' => 'Image is too large. Max ' . ($config['max_upload_bytes'] / 1048576) . ' MB.']);
    }
    $bytes = (string) file_get_contents($file['tmp_name']);
} elseif (!empty($_POST['image_data'])) {
    $source = 'camera';
    if (!preg_match('#^data:(image/[a-z]+);base64,(.+)$#s', $_POST['image_data'], $m)) {
        respond(400, ['error' => 'Invalid camera image data.']);
    }
    $bytes = (string) base64_decode($m[2], true);
    if ($bytes === '' || strlen($bytes) > $config['max_upload_bytes']) {
        respond(400, ['error' => 'Camera image is empty or too large.']);
    }
} else {
    respond(400, ['error' => 'No image received. Upload a photo or capture one with the camera.']);
}

// ---- 2. Validate the real file type (never trust the client-provided type) ---
$mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
if (!in_array($mime, $allowedTypes, true)) {
    respond(415, ['error' => 'Unsupported file type. Use JPG, PNG, WebP or GIF.']);
}

try {
    $jpeg = normalize_image($bytes, $config['max_image_side']);
} catch (InvalidArgumentException $e) {
    respond(400, ['error' => $e->getMessage()]);
}

// ---- 3. Identify -------------------------------------------------------------
try {
    $result = $config['provider'] === 'kindwise'
        ? identify_with_kindwise($jpeg, $config)
        : identify_mosquito($jpeg);
} catch (AuthenticationException $e) {
    respond(500, ['error' => 'Invalid Anthropic API key. Check config.local.php.']);
} catch (RateLimitException $e) {
    respond(429, ['error' => 'Too many requests right now. Please wait a moment and try again.']);
} catch (APIStatusException $e) {
    respond(502, ['error' => 'Identification service error: ' . $e->getMessage()]);
} catch (APIConnectionException $e) {
    respond(503, ['error' => 'Could not reach the identification service. Check your internet connection.']);
} catch (RuntimeException $e) {
    respond(500, ['error' => $e->getMessage()]);
}

$result['confidence'] = max(0, min(100, (int) $result['confidence']));

// Auto-detect mode (camera watching continuously): only keep frames that show a mosquito.
$auto = ($_POST['auto'] ?? '') === '1';
if ($auto) {
    $source = 'auto';
    if (!$result['is_mosquito']) {
        respond(200, ['saved' => false, 'result' => $result]);
    }
}

// ---- 4. Save the normalized image ---------------------------------------------
if (!is_dir($config['upload_dir'])) {
    mkdir($config['upload_dir'], 0775, true);
}
$filename = date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . '.jpg';
file_put_contents($config['upload_dir'] . '/' . $filename, $jpeg);
$relativePath = 'uploads/' . $filename;

// ---- 5. Match against local catalog -------------------------------------------
$catalog = null;
$matchType = 'none';
if ($result['is_mosquito']) {
    if ($result['scientific_name'] !== '' && ($catalog = find_species_by_name($result['scientific_name']))) {
        $matchType = 'species';
    } elseif ($result['genus'] !== '' && ($catalog = find_species_by_genus($result['genus']))) {
        $matchType = 'genus';
    }
}

$id = save_identification($relativePath, $source, $result, $matchType === 'species' ? (int) $catalog['id'] : null);

respond(200, [
    'saved'      => true,
    'id'         => $id,
    'image'      => $relativePath,
    'result'     => $result,
    'catalog'    => $catalog,
    'match_type' => $matchType,
]);

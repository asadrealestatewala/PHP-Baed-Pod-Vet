<?php

require __DIR__.'/inc/Db.php';
require __DIR__.'/inc/Rpc.php';

$path = trim((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if (str_starts_with($path, '_rpc/')) {
    $channel = rawurldecode(substr($path, 5));
    $body = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($body)) {
        $body = [];
    }
    list($status, $payload) = Rpc::handle($channel, (array) ($body['args'] ?? []), $body);
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($path === 'web-upload' && $method === 'POST') {
    $raw = (string) file_get_contents('php://input');
    $name = preg_replace('/[^\w.\- ]+/', '', (string) ($_SERVER['HTTP_X_FILENAME'] ?? 'upload'));
    $dir = __DIR__.'/uploads';
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    $file = $dir.'/'.time().'-'.$name;
    file_put_contents($file, $raw);
    header('Content-Type: application/json');
    echo json_encode(['ok' => true, 'path' => $file, 'fileName' => basename($file)]);
    exit;
}

if ($path === 'serve-file') {
    $file = realpath((string) ($_GET['path'] ?? ''));
    $root = realpath(__DIR__.'/uploads');
    if ($file === false || $root === false || !str_starts_with($file, $root.DIRECTORY_SEPARATOR)) {
        http_response_code(403);
        exit;
    }
    header('Content-Type: '.mime_content_type($file));
    readfile($file);
    exit;
}

if ($path === 'events') {
    header('Content-Type: text/event-stream; charset=utf-8');
    header('Cache-Control: no-cache');
    header('X-Accel-Buffering: no');
    echo "retry: 60000\n\n";
    exit;
}

if (str_starts_with($path, 'api/')) {
    header('Content-Type: application/json; charset=utf-8');
    if ($path === 'api/plans') {
        echo '[]';
    } elseif ($path === 'api/public/branding' || $path === 'api/clinics/me/branding') {
        $s = Db::one('SELECT * FROM clinic_settings ORDER BY id LIMIT 1') ?? [];
        echo json_encode(['data' => $s, 'settings' => $s]);
    } elseif ($path === 'api/auth/me') {
        $token = trim(str_replace('Bearer ', '', (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '')));
        $row = Db::one('SELECT u.* FROM auth_tokens t JOIN users u ON u.id=t.user_id WHERE t.token=? AND t.expires_at>?', [$token, date('Y-m-d H:i:s')]);
        if ($row === null) {
            http_response_code(401);
            echo json_encode(['message' => 'Unauthorized']);
        } else {
            echo json_encode(['user' => $row, 'accessToken' => $token]);
        }
    } else {
        echo json_encode(['success' => true, 'data' => []]);
    }
    exit;
}

/** Serve a real file with a sane Content-Type. */
function send_file($file)
{
    if (!is_file($file)) {
        http_response_code(404);
        exit;
    }
    $mime = mime_content_type($file) ?: 'application/octet-stream';
    header('Content-Type: '.$mime);
    header('Cache-Control: no-store');
    readfile($file);
    exit;
}

$rootFiles = [
    'web-preload.js' => 'web-preload.js',
    'clinic-branding.js' => 'clinic-branding.js',
    'color-picker.js' => 'color-picker.js',
    'theme-picker.js' => 'theme-picker.js',
    'mobile-ux.js' => 'mobile-ux.js',
    'alerts-client.js' => 'alerts-client.js',
    'customers-client.js' => 'customers-client.js',
    'referral-scan.js' => 'referral-scan.js',
    'color-picker.html' => 'color-picker.html',
    'landing.html' => 'landing.html',
];
if (isset($rootFiles[$path])) {
    send_file(__DIR__.'/'.$rootFiles[$path]);
}

if ($path === '' || $path === '/') {
    send_file(__DIR__.'/landing.html');
}

if ($path === 'login') {
    header('Location: /app', true, 302);
    exit;
}

foreach (['super-admin', 'portal'] as $spa) {
    if ($path === $spa || str_starts_with($path, $spa.'/')) {
        $rel = substr($path, strlen($spa) + 1);
        if ($rel !== '') {
            $candidate = realpath(__DIR__.'/public/'.$spa.'/'.$rel);
            $base = realpath(__DIR__.'/public/'.$spa);
            if ($candidate !== false && $base !== false && str_starts_with($candidate, $base.DIRECTORY_SEPARATOR) && is_file($candidate)) {
                send_file($candidate);
            }
        }
        send_file(__DIR__.'/public/'.$spa.'/index.html');
    }
}

$candidate = realpath(__DIR__.'/public/'.$path);
$publicRoot = realpath(__DIR__.'/public');
if ($candidate !== false && $publicRoot !== false && str_starts_with($candidate, $publicRoot.DIRECTORY_SEPARATOR) && is_file($candidate)) {
    send_file($candidate);
}

/** Clinic app HTML with the same injected helpers the Node server used. */
function app_html(): string
{
    $raw = (string) file_get_contents(__DIR__.'/public/index.html');
    $inject = "\n    <script>window.__pvVersion=\"5.0.12\";</script>\n"
        .'    <script src="/web-preload.js"></script>'."\n";
    foreach (['clinic-branding.js', 'color-picker.js', 'theme-picker.js', 'mobile-ux.js',
        'referral-scan.js', 'alerts-client.js', 'customers-client.js'] as $script) {
        $inject .= '    <script src="/'.$script.'" defer></script>'."\n";
    }
    return str_replace('<head>', '<head>'."\n    ".$inject, $raw);
}

if ($method === 'GET') {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo app_html();
    exit;
}

http_response_code(404);
echo 'Not found';

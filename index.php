<?php

require __DIR__.'/inc/Db.php';
require __DIR__.'/inc/Rpc.php';
require __DIR__.'/inc/Pdf.php';
require __DIR__.'/inc/Clinic.php';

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

/** Access token from the Authorization header (many shared hosts move or strip it) or X-Session-Token. */
function request_token()
{
    $candidates = array(
        isset($_SERVER['HTTP_AUTHORIZATION']) ? $_SERVER['HTTP_AUTHORIZATION'] : '',
        isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION']) ? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] : '',
        isset($_SERVER['HTTP_X_SESSION_TOKEN']) ? $_SERVER['HTTP_X_SESSION_TOKEN'] : '',
    );
    if (function_exists('getallheaders')) {
        foreach ((array) getallheaders() as $k => $v) {
            if (strcasecmp($k, 'Authorization') === 0) {
                $candidates[] = $v;
            }
        }
    }
    foreach ($candidates as $c) {
        $c = trim(preg_replace('/^Bearer\s+/i', '', (string) $c));
        if ($c !== '') {
            return $c;
        }
    }
    return '';
}

/** Uploads live next to the database, outside the web root, so nothing uploaded can ever run as PHP. */
function upload_dir()
{
    $c = require __DIR__.'/config.php';
    return dirname($c['db_path']).'/uploads';
}

const UPLOAD_TYPES = array(
    'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp',
    'gif' => 'image/gif', 'pdf' => 'application/pdf', 'csv' => 'text/csv', 'json' => 'application/json',
    'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    'xls' => 'application/vnd.ms-excel',
);

function json_out($status, $payload)
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload);
    exit;
}

if ($path === 'web-upload' && $method === 'POST') {
    Db::migrate();
    if (Rpc::userForToken(request_token()) === null) {
        json_out(401, array('ok' => false, 'error' => 'Please sign in to upload files.'));
    }
    $original = basename(rawurldecode((string) (isset($_SERVER['HTTP_X_FILENAME']) ? $_SERVER['HTTP_X_FILENAME'] : 'upload')));
    $ext = strtolower(pathinfo($original, PATHINFO_EXTENSION));
    if (!array_key_exists($ext, UPLOAD_TYPES)) {
        json_out(415, array('ok' => false, 'error' => 'That file type is not allowed.'));
    }
    $raw = (string) file_get_contents('php://input');
    if ($raw === '' || strlen($raw) > 10 * 1024 * 1024) {
        json_out(413, array('ok' => false, 'error' => 'Files must be under 10 MB.'));
    }
    $dir = upload_dir();
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    $name = bin2hex(random_bytes(16)).'.'.$ext;
    file_put_contents($dir.'/'.$name, $raw);
    // "path" is only the stored name; /serve-file resolves it inside the upload folder.
    json_out(200, array('ok' => true, 'path' => $name, 'fileName' => $name, 'originalName' => $original));
}

if ($path === 'serve-file') {
    $name = basename(str_replace('\\', '/', (string) (isset($_GET['path']) ? $_GET['path'] : '')));
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $file = null;
    foreach (array(upload_dir(), __DIR__.'/uploads') as $dir) {
        if ($name !== '' && array_key_exists($ext, UPLOAD_TYPES) && is_file($dir.'/'.$name)) {
            $file = $dir.'/'.$name;
            break;
        }
    }
    if ($file === null) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: '.UPLOAD_TYPES[$ext]);
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: inline; filename="'.$name.'"');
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
    } elseif ($path === 'api/public/branding') {
        Db::migrate();
        $s = Rpc::publicBranding();
        echo json_encode(array('data' => $s, 'settings' => $s));
    } elseif ($path === 'api/auth/me' || $path === 'api/clinics/me/branding') {
        Db::migrate();
        $token = request_token();
        $user = Rpc::userForToken($token);
        if ($user === null) {
            http_response_code(401);
            echo json_encode(array('message' => 'Unauthorized'));
        } elseif ($path === 'api/auth/me') {
            echo json_encode(array('user' => $user, 'accessToken' => $token));
        } else {
            $s = Db::one('SELECT * FROM clinic_settings WHERE clinic_id = ? ORDER BY id LIMIT 1', array($user['clinic_id']));
            echo json_encode(array('data' => $s ?: array(), 'settings' => $s ?: array()));
        }
    } else {
        // Portal, notifications and customer endpoints are not built into the PHP
        // version yet; an empty list keeps those panels quiet instead of erroring.
        echo json_encode(array('success' => true, 'data' => array()));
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
    // mime_content_type() reports .js and .css as text/plain, and browsers refuse
    // to run module scripts served that way, so known types go by extension.
    $types = array(
        'js' => 'text/javascript; charset=utf-8', 'mjs' => 'text/javascript; charset=utf-8',
        'css' => 'text/css; charset=utf-8', 'html' => 'text/html; charset=utf-8',
        'json' => 'application/json', 'svg' => 'image/svg+xml', 'png' => 'image/png',
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp',
        'ico' => 'image/x-icon', 'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf',
        'webmanifest' => 'application/manifest+json', 'txt' => 'text/plain; charset=utf-8',
        'xml' => 'application/xml', 'pdf' => 'application/pdf', 'mp4' => 'video/mp4', 'webm' => 'video/webm',
    );
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    $mime = isset($types[$ext]) ? $types[$ext] : (mime_content_type($file) ?: 'application/octet-stream');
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

// The app uses hash routes, so sign-up lives at /app#/signup.
if ($path === 'signup' || $path === 'register') {
    header('Location: /app#/signup', true, 302);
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

// Clean URLs: /blog -> public/blog.html, /features/x -> public/features/x.html.
$publicRoot = realpath(__DIR__.'/public');
foreach (array('', '.html', '/index.html') as $suffix) {
    if ($path === '' && $suffix !== '/index.html') {
        continue;
    }
    $candidate = realpath(__DIR__.'/public/'.$path.$suffix);
    if ($candidate !== false && $publicRoot !== false && str_starts_with($candidate, $publicRoot.DIRECTORY_SEPARATOR) && is_file($candidate)) {
        send_file($candidate);
    }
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

// The clinic app shell. Every other unknown address gets a real 404.
if ($method === 'GET' && ($path === 'app' || str_starts_with($path, 'app/') || $path === 'index.html')) {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo app_html();
    exit;
}

http_response_code(404);
header('Content-Type: text/html; charset=utf-8');
echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
    .'<title>Page not found | PodVet</title><link rel="icon" href="/brand/favicon.ico"></head>'
    .'<body style="font-family:Inter,system-ui,sans-serif;display:flex;min-height:100vh;align-items:center;justify-content:center;margin:0;background:#f8fafc;color:#0f172a">'
    .'<div style="text-align:center;padding:24px"><h1 style="font-size:28px;margin:0 0 8px">Page not found</h1>'
    .'<p style="color:#475569;margin:0 0 20px">The page you are looking for does not exist.</p>'
    .'<a href="/" style="background:#2563eb;color:#fff;padding:10px 18px;border-radius:10px;text-decoration:none">Back to home</a></div></body></html>';
exit;


<?php
$uri = urldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));

if (strpos($uri, '/api') === 0) {
    require __DIR__ . '/server/public/index.php';
    return true;
}

$distFile = __DIR__ . '/dist' . $uri;
if ($uri !== '/' && file_exists($distFile) && !is_dir($distFile)) {
    $ext = pathinfo($distFile, PATHINFO_EXTENSION);
    $mimeTypes = [
        'css' => 'text/css', 'js' => 'application/javascript',
        'json' => 'application/json', 'svg' => 'image/svg+xml',
        'png' => 'image/png', 'jpg' => 'image/jpeg',
        'ico' => 'image/x-icon', 'woff2' => 'font/woff2',
    ];
    if (isset($mimeTypes[$ext])) {
        header('Content-Type: ' . $mimeTypes[$ext]);
    }
    readfile($distFile);
    return true;
}

readfile(__DIR__ . '/dist/index.html');

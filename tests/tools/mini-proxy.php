<?php
// Tiny local HTTP proxy for tests. Run: php -S 127.0.0.1:8080 tests/tools/mini-proxy.php
// A client using it as proxy sends the absolute URL in the request line; we forward it and add X-Via-Proxy: <our port>.
$port = $_SERVER['SERVER_PORT'];
$url = $_SERVER['REQUEST_URI'];
if (! preg_match('#^https?://#i', $url)) {
    http_response_code(400);
    echo 'not a proxy request';

    return;
}
file_put_contents(sys_get_temp_dir().'/mini-proxy.log', "proxy:$port ".$_SERVER['REQUEST_METHOD']." $url\n", FILE_APPEND);

$ch = curl_init($url);
curl_setopt_array($ch, [
    CURLOPT_CUSTOMREQUEST => $_SERVER['REQUEST_METHOD'],
    CURLOPT_POSTFIELDS => file_get_contents('php://input'),
    CURLOPT_HTTPHEADER => ['Content-Type: '.($_SERVER['CONTENT_TYPE'] ?? 'application/x-www-form-urlencoded'), 'X-Via-Proxy: '.$port],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HEADER => true,
    CURLOPT_TIMEOUT => 10,
]);
$raw = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
curl_close($ch);

http_response_code($status ?: 502);
foreach (explode("\r\n", substr((string) $raw, 0, $headerSize)) as $h) {
    if (preg_match('/^(Content-Type|Retry-After):/i', $h)) {
        header($h);
    }
}
echo substr((string) $raw, $headerSize);

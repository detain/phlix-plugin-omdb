<?php

/**
 * One-shot local HTTPS fixture for the real cURL transport tests.
 *
 * Usage: php OmdbTlsFixtureServer.php <pem> <mode>
 * Prints the listening port on its first stdout line, serves exactly one
 * request, then exits. Modes: ok | declared-oversize | chunked-oversize |
 * redirect-302 | throttle-429 | throttle-429-longhint.
 */

declare(strict_types=1);

/*
 * [CI cure 2026-12-05] PHPStan level 9 on the CI matrix's PHP 8.5 venue models the
 * magic global $argv as "might not be defined" (it exists only when register_argc_argv
 * is on in the running SAPI); the bare destructure was the only red in phpstan-tests.neon
 * on every run since the strict tests gate landed (00e8a8c). $_SERVER['argv'] is the
 * same data through an explicit, typed seam - narrowed with is_array and guarded, so
 * the gate stays zero-ignore.
 */
$cliArgv = $_SERVER['argv'] ?? [];
if (!is_array($cliArgv) || count($cliArgv) < 3) {
    fwrite(STDERR, "usage: php OmdbTlsFixtureServer.php <pem> <mode>\n");
    exit(1);
}
[, $pem, $mode] = $cliArgv;
$ctx = stream_context_create(['ssl' => [
    'local_cert' => $pem,
    'allow_self_signed' => true,
    'verify_peer' => false,
]]);
$server = stream_socket_server('ssl://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);
if ($server === false) {
    fwrite(STDERR, "listen failed: $errstr\n");
    exit(1);
}
$name = (string) stream_socket_get_name($server, false);
echo substr($name, (int) strrpos($name, ':') + 1), "\n";
fflush(STDOUT);

$conn = @stream_socket_accept($server, 15);
if ($conn === false) {
    exit(2);
}
while (($line = fgets($conn)) !== false && rtrim($line) !== '') {
    // drain request headers
}

$over = 5 * 1024 * 1024; // above the 4 MiB cap
if ($mode === 'ok') {
    $body = '{"Response":"True","Title":"Inception"}';
    @fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);
} elseif ($mode === 'redirect-302') {
    // 302 carrying a fully valid JSON body: the transport captures code and
    // bytes; the classifier (not the fetcher) is what refuses the redirect.
    $body = '{"Response":"True","Title":"Inception"}';
    @fwrite($conn, "HTTP/1.1 302 Found\r\nLocation: https://127.0.0.1:1/elsewhere\r\nContent-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);
} elseif ($mode === 'throttle-429') {
    // Lower-case header name pins the case-insensitive Retry-After capture.
    $body = '<html><body>Too Many Requests</body></html>';
    @fwrite($conn, "HTTP/1.1 429 Too Many Requests\r\nretry-after: 30\r\nContent-Type: text/html\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);
} elseif ($mode === 'throttle-429-longhint') {
    // [S-omdb-012] A 300-char hint: the capture must substr-cap the raw
    // value at header-parse time, so the transport result never carries an
    // unbounded attacker-controlled string downstream.
    $body = '<html><body>Too Many Requests</body></html>';
    $hint = str_repeat('7', 300);
    @fwrite($conn, "HTTP/1.1 429 Too Many Requests\r\nretry-after: $hint\r\n"
        . "Content-Type: text/html\r\nContent-Length: " . strlen($body) . "\r\n"
        . "Connection: close\r\n\r\n" . $body);
} elseif ($mode === 'declared-oversize') {
    @fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Length: $over\r\nConnection: close\r\n\r\n" . str_repeat('a', 1024));
    usleep(500000);
} else {
    @fwrite($conn, "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n");
    $chunk = str_repeat('a', 65536);
    for ($sent = 0; $sent < $over; $sent += 65536) {
        if (@fwrite($conn, dechex(65536) . "\r\n" . $chunk . "\r\n") === false) {
            break;
        }
    }
    @fwrite($conn, "0\r\n\r\n");
}
@fclose($conn);

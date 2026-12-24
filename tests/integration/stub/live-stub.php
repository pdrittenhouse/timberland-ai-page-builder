<?php
// Disposable stub for the live-check test: answers by path with chosen headers. Mine; stopped by PID.
$path = (string) preg_replace('/^probe-/', '', trim((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/'));
$title = 'Probe ' . $path;
header('Content-Type: text/html');
switch ($path) {
    case 'miss': header('X-Timberland-Cache: MISS'); break;
    case 'hit': header('X-Timberland-Cache: HIT'); break;
    case 'old': header('X-Timberland-Cache: HIT'); header('Age: 99999'); break;
    case 'edge': header('X-Timberland-Cache: MISS'); header('X-Cache: HIT from edge'); break;
    case 'redir': http_response_code(302); header('Location: http://evil.example/steal'); break;
    case 'err': http_response_code(503); break;
    case 'plain': break;
}
echo '<html><head><title>' . $title . '</title></head><body>' . str_repeat('x', 10) . '</body></html>';

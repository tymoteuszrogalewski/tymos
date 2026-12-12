<?php // POST
$src = $_GET['src'] ?? '';
if (!in_array($src, $go2rtc_valid, true)) { http_response_code(400); exit; }
$body = file_get_contents('php://input');
$ctx  = stream_context_create(['http' => [
    'method'  => 'POST',
    'header'  => 'Content-Type: application/json',
    'content' => $body,
    'timeout' => 10,   // a hung go2rtc must not hold a PHP worker for default_socket_timeout (60 s)
]]);
$answer = @file_get_contents($go2rtc_base . '/api/webrtc?src=' . $src, false, $ctx);
if ($answer === false) { http_response_code(502); exit; }
header('Content-Type: application/json');
echo $answer;

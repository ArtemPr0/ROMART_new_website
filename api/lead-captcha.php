<?php
/**
 * Serves a short-lived captcha image for a challenge nonce.
 */
require_once __DIR__ . '/lead-protect.php';

header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    exit;
}

$nonce = strtolower(trim((string) ($_GET['n'] ?? '')));
$sigHint = strtolower(trim((string) ($_GET['s'] ?? '')));
if ($nonce === '' || !ctype_xdigit($nonce) || strlen($nonce) < 8 || strlen($sigHint) < 8) {
    http_response_code(400);
    exit;
}

$stored = romart_lead_load_challenge($nonce);
if ($stored === null || !empty($stored['used'])) {
    http_response_code(404);
    exit;
}
$ts = (int) ($stored['ts'] ?? 0);
if ($ts < 1 || (time() - $ts) > 1800) {
    http_response_code(410);
    exit;
}

$payload = $ts . '.' . $nonce;
$sig = hash_hmac('sha256', $payload, romart_lead_secret());
if (!hash_equals(substr($sig, 0, strlen($sigHint)), $sigHint)) {
    http_response_code(403);
    exit;
}

$code = romart_lead_get_captcha_code($nonce);
if ($code === null) {
    http_response_code(404);
    exit;
}

$png = romart_lead_render_captcha_png($code);
header('Content-Type: image/png');
header('Content-Length: ' . strlen($png));
echo $png;

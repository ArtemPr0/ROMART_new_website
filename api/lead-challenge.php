<?php
/**
 * Issues a short-lived signed challenge for the lead form.
 * Includes captcha image URL + proof-of-work seed.
 */
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
header('Access-Control-Allow-Origin: https://romart.ru');
header('Vary: Origin');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    header('Access-Control-Allow-Methods: GET, OPTIONS');
    header('Access-Control-Allow-Headers: Accept');
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'method']);
    exit;
}

require_once __DIR__ . '/lead-protect.php';

$originErr = romart_lead_check_origin();
if ($originErr === 'origin' && !empty($_SERVER['HTTP_ORIGIN'])) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'origin']);
    exit;
}

$challenge = romart_lead_issue_challenge();
echo json_encode([
    'ok' => true,
    'token' => $challenge['token'],
    'ts' => $challenge['ts'],
    'min_wait' => $challenge['min_wait'],
    'pow_seed' => $challenge['pow_seed'],
    'pow_difficulty' => $challenge['pow_difficulty'],
    'captcha_url' => $challenge['captcha_url'],
], JSON_UNESCAPED_UNICODE);

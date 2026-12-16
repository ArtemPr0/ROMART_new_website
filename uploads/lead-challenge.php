<?php
/**
 * Issues a short-lived signed challenge for the lead form.
 * Browsers fetch this before submit; raw bots that skip it are rejected.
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
// Allow same-site GET without Origin (normal navigation / fetch).
// If Origin is present and wrong, reject.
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
], JSON_UNESCAPED_UNICODE);

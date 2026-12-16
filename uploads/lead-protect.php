<?php
/**
 * Shared anti-bot helpers for ROMART lead forms.
 * - Signed challenge tokens (bots that POST blindly fail)
 * - Per-IP rate limits
 */

function romart_lead_secret()
{
    static $secret = null;
    if ($secret !== null) {
        return $secret;
    }
    $path = __DIR__ . '/lead-secret.php';
    if (is_readable($path)) {
        $loaded = include $path;
        if (is_string($loaded) && strlen($loaded) >= 16) {
            $secret = $loaded;
            return $secret;
        }
        if (is_array($loaded) && !empty($loaded['secret']) && is_string($loaded['secret'])) {
            $secret = $loaded['secret'];
            return $secret;
        }
    }
    // Fallback so the site still works if secret file is missing (weaker).
    $secret = hash('sha256', __DIR__ . '|romart-lead-fallback|v1');
    return $secret;
}

function romart_lead_issue_challenge()
{
    $ts = time();
    $nonce = bin2hex(random_bytes(8));
    $payload = $ts . '.' . $nonce;
    $sig = hash_hmac('sha256', $payload, romart_lead_secret());
    return [
        'token' => $payload . '.' . $sig,
        'ts' => $ts,
        'min_wait' => 3,
    ];
}

function romart_lead_verify_challenge($token)
{
    $token = trim((string) $token);
    if ($token === '' || substr_count($token, '.') !== 2) {
        return 'challenge';
    }
    list($tsRaw, $nonce, $sig) = explode('.', $token, 3);
    if (!ctype_digit($tsRaw) || !ctype_xdigit($nonce) || strlen($nonce) < 8 || strlen($sig) < 32) {
        return 'challenge';
    }
    $ts = (int) $tsRaw;
    $payload = $tsRaw . '.' . $nonce;
    $expected = hash_hmac('sha256', $payload, romart_lead_secret());
    if (!hash_equals($expected, $sig)) {
        return 'challenge';
    }
    $now = time();
    $age = $now - $ts;
    if ($age < 3) {
        return 'too_fast';
    }
    if ($age > 1800) {
        return 'challenge_expired';
    }
    return null;
}

function romart_lead_client_ip()
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    return $ip !== '' ? $ip : '0.0.0.0';
}

function romart_lead_rate_dir()
{
    $candidates = [
        __DIR__ . '/lead-rate',
        sys_get_temp_dir() . '/romart-lead-rate',
    ];
    foreach ($candidates as $dir) {
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        if (is_dir($dir) && is_writable($dir)) {
            return $dir;
        }
    }
    return null;
}

/**
 * @return string|null error code or null if allowed
 */
function romart_lead_check_rate_limit($ip)
{
    $dir = romart_lead_rate_dir();
    if ($dir === null) {
        return null;
    }
    $key = hash('sha256', $ip);
    $file = $dir . '/' . $key . '.json';
    $now = time();
    $hourAgo = $now - 3600;
    $dayAgo = $now - 86400;
    $hits = [];
    $fp = @fopen($file, 'c+');
    if (!$fp) {
        return null;
    }
    if (!flock($fp, LOCK_EX)) {
        fclose($fp);
        return null;
    }
    $raw = stream_get_contents($fp);
    if ($raw !== false && $raw !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            foreach ($decoded as $t) {
                if (is_int($t) || ctype_digit((string) $t)) {
                    $hits[] = (int) $t;
                }
            }
        }
    }
    $hits = array_values(array_filter($hits, function ($t) use ($dayAgo) {
        return $t >= $dayAgo;
    }));
    $hourCount = 0;
    foreach ($hits as $t) {
        if ($t >= $hourAgo) {
            $hourCount++;
        }
    }
    if ($hourCount >= 3 || count($hits) >= 10) {
        flock($fp, LOCK_UN);
        fclose($fp);
        return 'rate_limit';
    }
    $hits[] = $now;
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($hits));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    return null;
}

function romart_lead_check_origin()
{
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? 'romart.ru'));
    $host = preg_replace('/:\d+$/', '', $host);
    $allowed = [$host, 'romart.ru', 'www.romart.ru'];
    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin !== '') {
        $parts = parse_url($origin);
        $oh = strtolower((string) ($parts['host'] ?? ''));
        if ($oh === '' || !in_array($oh, $allowed, true)) {
            return 'origin';
        }
    }
    $referer = (string) ($_SERVER['HTTP_REFERER'] ?? '');
    if ($referer !== '') {
        $parts = parse_url($referer);
        $rh = strtolower((string) ($parts['host'] ?? ''));
        if ($rh !== '' && !in_array($rh, $allowed, true)) {
            return 'origin';
        }
    }
    return null;
}

<?php
/**
 * Anti-bot helpers for ROMART lead forms.
 * - Signed single-use challenge tokens
 * - Image captcha (blocks headless form-fill scripts)
 * - Proof-of-work (makes mass automation expensive)
 * - Per-IP + global rate limits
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
    $secret = hash('sha256', __DIR__ . '|romart-lead-fallback|v1');
    return $secret;
}

function romart_lead_store_dir($subdir = 'lead-rate')
{
    $candidates = [
        __DIR__ . '/' . $subdir,
        sys_get_temp_dir() . '/romart-' . $subdir,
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

function romart_lead_rate_dir()
{
    return romart_lead_store_dir('lead-rate');
}

function romart_lead_challenge_dir()
{
    return romart_lead_store_dir('lead-chal');
}

function romart_lead_captcha_alphabet()
{
    // Avoid ambiguous 0/O/1/I/L
    return '23456789ABCDEFGHJKMNPQRSTUVWXYZ';
}

function romart_lead_random_captcha($length = 5)
{
    $alphabet = romart_lead_captcha_alphabet();
    $max = strlen($alphabet) - 1;
    $out = '';
    for ($i = 0; $i < $length; $i++) {
        $out .= $alphabet[random_int(0, $max)];
    }
    return $out;
}

function romart_lead_issue_challenge()
{
    $ts = time();
    $nonce = bin2hex(random_bytes(8));
    $payload = $ts . '.' . $nonce;
    $sig = hash_hmac('sha256', $payload, romart_lead_secret());
    $token = $payload . '.' . $sig;
    $code = romart_lead_random_captcha(5);
    $powSeed = bin2hex(random_bytes(8));
    $powDifficulty = 3; // sha256 hex prefix zeros (~4k hashes avg)
    $minWait = 4;

    $dir = romart_lead_challenge_dir();
    if ($dir !== null) {
        $file = $dir . '/' . $nonce . '.json';
        @file_put_contents($file, json_encode([
            'ts' => $ts,
            'code_hash' => hash_hmac('sha256', strtoupper($code), romart_lead_secret()),
            'pow_seed' => $powSeed,
            'pow_difficulty' => $powDifficulty,
            'used' => false,
        ], JSON_UNESCAPED_UNICODE), LOCK_EX);
        // Store plaintext code only for image rendering, short-lived, same dir
        @file_put_contents($dir . '/' . $nonce . '.code', $code, LOCK_EX);
    }

    return [
        'token' => $token,
        'ts' => $ts,
        'min_wait' => $minWait,
        'pow_seed' => $powSeed,
        'pow_difficulty' => $powDifficulty,
        'captcha_url' => '/uploads/lead-captcha.php?n=' . rawurlencode($nonce) . '&s=' . rawurlencode(substr($sig, 0, 16)),
    ];
}

function romart_lead_load_challenge($nonce)
{
    $dir = romart_lead_challenge_dir();
    if ($dir === null) {
        return null;
    }
    $file = $dir . '/' . $nonce . '.json';
    if (!is_readable($file)) {
        return null;
    }
    $raw = @file_get_contents($file);
    if ($raw === false || $raw === '') {
        return null;
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}

function romart_lead_save_challenge($nonce, array $data)
{
    $dir = romart_lead_challenge_dir();
    if ($dir === null) {
        return false;
    }
    $file = $dir . '/' . $nonce . '.json';
    return @file_put_contents($file, json_encode($data, JSON_UNESCAPED_UNICODE), LOCK_EX) !== false;
}

function romart_lead_get_captcha_code($nonce)
{
    $dir = romart_lead_challenge_dir();
    if ($dir === null) {
        return null;
    }
    $file = $dir . '/' . $nonce . '.code';
    if (!is_readable($file)) {
        return null;
    }
    $code = trim((string) @file_get_contents($file));
    return $code !== '' ? $code : null;
}

function romart_lead_delete_captcha_code($nonce)
{
    $dir = romart_lead_challenge_dir();
    if ($dir === null) {
        return;
    }
    $file = $dir . '/' . $nonce . '.code';
    if (is_file($file)) {
        @unlink($file);
    }
}

/**
 * Validate challenge/captcha/pow without consuming the token.
 * @return array{0:?string,1:?string} [error, nonce]
 */
function romart_lead_check_challenge($token, $captchaAnswer, $powSolution)
{
    $token = trim((string) $token);
    if ($token === '' || substr_count($token, '.') !== 2) {
        return ['challenge', null];
    }
    list($tsRaw, $nonce, $sig) = explode('.', $token, 3);
    if (!ctype_digit($tsRaw) || !ctype_xdigit($nonce) || strlen($nonce) < 8 || strlen($sig) < 32) {
        return ['challenge', null];
    }
    $ts = (int) $tsRaw;
    $payload = $tsRaw . '.' . $nonce;
    $expected = hash_hmac('sha256', $payload, romart_lead_secret());
    if (!hash_equals($expected, $sig)) {
        return ['challenge', null];
    }
    $now = time();
    $age = $now - $ts;
    // Allow small clock skew between app servers / NTP drift
    if ($age < 3) {
        return ['too_fast', null];
    }
    if ($age > 1800) {
        return ['challenge_expired', null];
    }

    $stored = romart_lead_load_challenge($nonce);
    if ($stored === null) {
        return ['challenge', null];
    }
    if (!empty($stored['used'])) {
        return ['challenge_used', null];
    }
    if ((int) ($stored['ts'] ?? 0) !== $ts) {
        return ['challenge', null];
    }

    $answer = strtoupper(preg_replace('/\s+/', '', (string) $captchaAnswer));
    if ($answer === '' || strlen($answer) < 4) {
        return ['captcha', null];
    }
    $answerHash = hash_hmac('sha256', $answer, romart_lead_secret());
    if (!hash_equals((string) ($stored['code_hash'] ?? ''), $answerHash)) {
        return ['captcha', null];
    }

    $powSeed = (string) ($stored['pow_seed'] ?? '');
    $difficulty = (int) ($stored['pow_difficulty'] ?? 3);
    $powSolution = trim((string) $powSolution);
    if ($powSeed === '' || $powSolution === '' || !ctype_digit($powSolution)) {
        return ['pow', null];
    }
    $digest = hash('sha256', $powSeed . '.' . $powSolution);
    $prefix = str_repeat('0', max(1, min(6, $difficulty)));
    if (strpos($digest, $prefix) !== 0) {
        return ['pow', null];
    }

    return [null, $nonce];
}

function romart_lead_consume_challenge($nonce)
{
    $nonce = (string) $nonce;
    if ($nonce === '') {
        return false;
    }
    $stored = romart_lead_load_challenge($nonce);
    if ($stored === null) {
        return false;
    }
    if (!empty($stored['used'])) {
        return false;
    }
    $stored['used'] = true;
    $stored['used_at'] = time();
    romart_lead_save_challenge($nonce, $stored);
    romart_lead_delete_captcha_code($nonce);
    return true;
}

function romart_lead_client_ip()
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    return $ip !== '' ? $ip : '0.0.0.0';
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
    // Tighter limits: automation from one IP burns out fast
    if ($hourCount >= 2 || count($hits) >= 5) {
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

/**
 * Site-wide cap so a botnet of many IPs cannot flood the inbox.
 * @return string|null
 */
function romart_lead_check_global_rate_limit()
{
    $dir = romart_lead_rate_dir();
    if ($dir === null) {
        return null;
    }
    $file = $dir . '/_global.json';
    $now = time();
    $hourAgo = $now - 3600;
    $fp = @fopen($file, 'c+');
    if (!$fp) {
        return null;
    }
    if (!flock($fp, LOCK_EX)) {
        fclose($fp);
        return null;
    }
    $hits = [];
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
    $hits = array_values(array_filter($hits, function ($t) use ($hourAgo) {
        return $t >= $hourAgo;
    }));
    // ~1 real lead every few minutes is plenty for this site
    if (count($hits) >= 20) {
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

/**
 * Reject obvious spam payloads (random latin dumps, empty-ish phones).
 * @return string|null
 */
function romart_lead_check_spam_content($name, $phone, $email)
{
    $name = trim((string) $name);
    $phone = trim((string) $phone);
    $digits = preg_replace('/\D+/', '', $phone);
    if (strlen($digits) < 10 || strlen($digits) > 15) {
        return 'phone';
    }
    // Same digit repeated (1111111111)
    if (preg_match('/^(\d)\1{9,}$/', $digits)) {
        return 'spam';
    }
    // Name: require at least one letter (latin or cyrillic)
    if (!preg_match('/[\p{L}]/u', $name)) {
        return 'spam';
    }
    // Long random-looking latin-only strings without spaces are typical bot names
    if (preg_match('/^[A-Za-z0-9]{18,}$/', $name)) {
        return 'spam';
    }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return 'email';
    }
    return null;
}

/**
 * 5x7 bitmap font for captcha (A-Z, 2-9). Keys are uppercase chars.
 */
function romart_lead_font_glyphs()
{
    static $g = null;
    if ($g !== null) {
        return $g;
    }
    $g = [
        '2' => ['01110','10001','00001','00010','00100','01000','11111'],
        '3' => ['11110','00001','00001','01110','00001','00001','11110'],
        '4' => ['00010','00110','01010','10010','11111','00010','00010'],
        '5' => ['11111','10000','11110','00001','00001','10001','01110'],
        '6' => ['01110','10000','10000','11110','10001','10001','01110'],
        '7' => ['11111','00001','00010','00100','01000','01000','01000'],
        '8' => ['01110','10001','10001','01110','10001','10001','01110'],
        '9' => ['01110','10001','10001','01111','00001','00001','01110'],
        'A' => ['01110','10001','10001','11111','10001','10001','10001'],
        'B' => ['11110','10001','10001','11110','10001','10001','11110'],
        'C' => ['01110','10001','10000','10000','10000','10001','01110'],
        'D' => ['11110','10001','10001','10001','10001','10001','11110'],
        'E' => ['11111','10000','10000','11110','10000','10000','11111'],
        'F' => ['11111','10000','10000','11110','10000','10000','10000'],
        'G' => ['01110','10001','10000','10111','10001','10001','01110'],
        'H' => ['10001','10001','10001','11111','10001','10001','10001'],
        'J' => ['00111','00001','00001','00001','00001','10001','01110'],
        'K' => ['10001','10010','10100','11000','10100','10010','10001'],
        'M' => ['10001','11011','10101','10001','10001','10001','10001'],
        'N' => ['10001','11001','10101','10011','10001','10001','10001'],
        'P' => ['11110','10001','10001','11110','10000','10000','10000'],
        'Q' => ['01110','10001','10001','10001','10101','10010','01101'],
        'R' => ['11110','10001','10001','11110','10100','10010','10001'],
        'S' => ['01111','10000','10000','01110','00001','00001','11110'],
        'T' => ['11111','00100','00100','00100','00100','00100','00100'],
        'U' => ['10001','10001','10001','10001','10001','10001','01110'],
        'V' => ['10001','10001','10001','10001','10001','01010','00100'],
        'W' => ['10001','10001','10001','10001','10101','10101','01010'],
        'X' => ['10001','10001','01010','00100','01010','10001','10001'],
        'Y' => ['10001','10001','01010','00100','00100','00100','00100'],
        'Z' => ['11111','00001','00010','00100','01000','10000','11111'],
    ];
    return $g;
}

function romart_lead_png_chunk($type, $data)
{
    return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data) & 0xffffffff);
}

/**
 * Pure-PHP captcha PNG (no GD required). Distorted enough to stop naive scrapers.
 */
function romart_lead_render_captcha_png($code)
{
    $code = strtoupper((string) $code);
    $glyphs = romart_lead_font_glyphs();
    $scale = 4;
    $padX = 10;
    $padY = 10;
    $gap = 4;
    $charW = 5 * $scale;
    $charH = 7 * $scale;
    $width = $padX * 2 + strlen($code) * $charW + (strlen($code) - 1) * $gap;
    $height = $padY * 2 + $charH + 8;
    $img = [];
    for ($y = 0; $y < $height; $y++) {
        for ($x = 0; $x < $width; $x++) {
            $img[$y][$x] = [245, 246, 248];
        }
    }

    // Noise dots
    for ($i = 0; $i < (int) ($width * $height * 0.08); $i++) {
        $x = random_int(0, $width - 1);
        $y = random_int(0, $height - 1);
        $v = random_int(160, 210);
        $img[$y][$x] = [$v, $v, $v + random_int(0, 20)];
    }

    // Noise lines
    for ($i = 0; $i < 5; $i++) {
        $x0 = random_int(0, $width - 1);
        $y0 = random_int(0, $height - 1);
        $x1 = random_int(0, $width - 1);
        $y1 = random_int(0, $height - 1);
        $steps = max(abs($x1 - $x0), abs($y1 - $y0), 1);
        for ($s = 0; $s <= $steps; $s++) {
            $x = (int) round($x0 + ($x1 - $x0) * $s / $steps);
            $y = (int) round($y0 + ($y1 - $y0) * $s / $steps);
            if ($x >= 0 && $x < $width && $y >= 0 && $y < $height) {
                $img[$y][$x] = [120, 130, 150];
            }
        }
    }

    $ink = [28, 42, 74];
    for ($ci = 0; $ci < strlen($code); $ci++) {
        $ch = $code[$ci];
        $glyph = $glyphs[$ch] ?? $glyphs['X'];
        $ox = $padX + $ci * ($charW + $gap) + random_int(-1, 1);
        $oy = $padY + random_int(0, 4);
        for ($gy = 0; $gy < 7; $gy++) {
            for ($gx = 0; $gx < 5; $gx++) {
                if ($glyph[$gy][$gx] !== '1') {
                    continue;
                }
                for ($sy = 0; $sy < $scale; $sy++) {
                    for ($sx = 0; $sx < $scale; $sx++) {
                        $x = $ox + $gx * $scale + $sx;
                        $y = $oy + $gy * $scale + $sy;
                        // Slight wave distortion
                        $x += (int) round(sin(($y + $ci) / 4.0) * 1.2);
                        if ($x >= 0 && $x < $width && $y >= 0 && $y < $height) {
                            $img[$y][$x] = $ink;
                        }
                    }
                }
            }
        }
    }

    $raw = '';
    for ($y = 0; $y < $height; $y++) {
        $raw .= "\x00";
        for ($x = 0; $x < $width; $x++) {
            $p = $img[$y][$x];
            $raw .= chr($p[0]) . chr($p[1]) . chr($p[2]);
        }
    }

    $ihdr = pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0);
    $png = "\x89PNG\r\n\x1a\n";
    $png .= romart_lead_png_chunk('IHDR', $ihdr);
    $png .= romart_lead_png_chunk('IDAT', gzcompress($raw, 9));
    $png .= romart_lead_png_chunk('IEND', '');
    return $png;
}

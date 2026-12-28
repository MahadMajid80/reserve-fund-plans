<?php
/*
  Reserve Fund Plans: the quote form handler for cPanel / shared hosting (PHP 7.4 or newer, no Node.js).

  The same behaviour as the Vercel version (app/api/quote/route.ts), so the page's form works unchanged:
    1. same-origin only                                   → 403 forbidden
    2. JSON only, at most 16 KB                           → 415 / 413
    3. rate limit: 5 per IP per 10 minutes                → 429 rate_limited
    4. reCAPTCHA v2 "I'm not a robot" (when a secret is set) → 403 captcha_failed
    5. honeypot field + "filled in under 3 seconds"       → told "ok", nothing sent (unless reCAPTCHA verified)
    6. link-spam check                                    → told "ok", nothing sent (unless reCAPTCHA verified)
    7. the same field rules as the browser                → 422 invalid, with a message per field
  Then the branded email (logo inline) goes out over SMTP from the website@ mailbox, logging in like a mail app.

  Settings: reservefundplans-config.php in the home folder (the folder ABOVE public_html), never in public_html.
  Logs (error_log): the outcome and a reference only, no personal details. The password is never logged.
*/

declare(strict_types=1);

const RFP_MAX_BODY = 16384;
const RFP_MIN_FILL_MS = 3000;
const RFP_RATE_MAX = 5;
const RFP_RATE_WINDOW = 600;
const RFP_PHONE_DISPLAY = '1300 55 18 30';

const RFP_REPORTS = [
    'Building Insurance Valuation',
    '10 Year Reserve Fund Plan (WA)',
    'WHS (Safety) Report (WA, SA)',
    'Life Cycle Maintenance Report (WA, SA)',
    'Asbestos Report (Register + Management Plan)',
    '10 Year Sinking Fund Plan (SA)',
];
const RFP_PREFS = ['Call back', 'Email back'];

/* ───────── settings ───────── */

/** The hosting account's home folder (cPanel: /home/USER). */
function rfp_home_dir(): string
{
    if (function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
        $pw = @posix_getpwuid(posix_geteuid());
        if (is_array($pw) && !empty($pw['dir'])) {
            return rtrim((string)$pw['dir'], '/');
        }
    }
    $home = (string)(getenv('HOME') ?: '');
    if ($home === '' && preg_match('#^(/home\d*/[^/]+)/#', __DIR__, $m)) {
        $home = $m[1];
    }
    return rtrim($home, '/');
}

function rfp_config(): array
{
    static $cfg = null;
    if ($cfg !== null) {
        return $cfg;
    }
    $name = 'reservefundplans-config.php';
    $docroot = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    $candidates = [
        (string)(getenv('RFP_CONFIG') ?: ''),
        dirname(__DIR__, 3) . '/' . $name,                         // /home/USER/reservefundplans-config.php
        $docroot !== '' ? dirname($docroot) . '/' . $name : '',
        rfp_home_dir() !== '' ? rfp_home_dir() . '/' . $name : '',  // the account's home folder, wherever the site lives
        dirname(__DIR__, 4) . '/' . $name,                         // site in a subfolder, e.g. public_html/reservefundplans.com.au
        __DIR__ . '/' . $name,                                     // next to this file (this folder is blocked from the web)
    ];
    foreach ($candidates as $file) {
        if ($file !== '' && is_file($file)) {
            $loaded = require $file;
            if (is_array($loaded)) {
                return $cfg = $loaded;
            }
        }
    }
    return $cfg = [];
}

function rfp_list($v): array
{
    $items = is_array($v) ? $v : explode(',', (string)$v);
    return array_values(array_unique(array_filter(array_map('trim', array_map('strval', $items)), 'strlen')));
}

function rfp_recipients(): array
{
    $c = rfp_config();
    $to = rfp_list($c['to'] ?? '');
    // Like the Vercel version: with no 'to', the website mailbox itself receives the enquiries.
    return $to ?: rfp_list($c['smtp_user'] ?? '');
}

function rfp_from(): string
{
    $c = rfp_config();
    return trim((string)($c['from'] ?? ($c['smtp_user'] ?? 'website@reservefundplans.com.au')));
}

function rfp_secret(): string
{
    return trim((string)(rfp_config()['recaptcha_secret'] ?? ''));
}

function rfp_smtp_enabled(): bool
{
    return trim((string)(rfp_config()['smtp_host'] ?? '')) !== '';
}

function rfp_data_dir(): string
{
    $dir = (string)(rfp_config()['data_dir'] ?? '');
    if ($dir === '') {
        $dir = dirname(__DIR__, 3) . '/reservefundplans-data';
    }
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    return is_dir($dir) && is_writable($dir) ? $dir : sys_get_temp_dir();
}

/* ───────── small helpers ───────── */

function rfp_h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function rfp_cut(string $s, int $n): string
{
    return function_exists('mb_substr') ? mb_substr($s, 0, $n, 'UTF-8') : substr($s, 0, $n);
}

function rfp_header_safe(string $s): string
{
    return trim((string)preg_replace('/[\x00-\x1f\x7f]+/', ' ', $s));
}

function rfp_enc_header(string $s): string
{
    return '=?UTF-8?B?' . base64_encode($s) . '?=';
}

function rfp_reference(): string
{
    return strtoupper(bin2hex(random_bytes(4)));
}

function rfp_client_ip(): string
{
    if (!empty(rfp_config()['trust_forwarded_for']) && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        return trim(explode(',', (string)$_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
    }
    return (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
}

function rfp_log(string $outcome, string $reference = ''): void
{
    error_log('[quote] ' . json_encode(['outcome' => $outcome, 'reference' => $reference ?: null]));
}

function rfp_json(int $status, array $body, array $headers = []): void
{
    foreach ($headers as $k => $v) {
        header("{$k}: {$v}");
    }
    http_response_code($status);
    header('Cache-Control: no-store');
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

/* ───────── 1. same-origin ───────── */

function rfp_same_origin(): bool
{
    $site = strtolower((string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? ''));
    if ($site !== '' && $site !== 'same-origin') {
        return false;
    }
    $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin === '') {
        return true; // older browsers on same-origin requests; the other checks still apply
    }
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    $o = parse_url($origin);
    if (!is_array($o) || empty($o['host'])) {
        return false;
    }
    $oh = strtolower($o['host']) . (isset($o['port']) ? ':' . $o['port'] : '');
    return $oh === $host;
}

/* ───────── 3. rate limit (a small locked file per IP) ───────── */

/** @return array{0:bool,1:int} [allowed, retryAfterSeconds] */
function rfp_rate_limit(string $bucket, string $ip): array
{
    $file = rfp_data_dir() . '/rl_' . $bucket . '_' . md5($ip);
    $now = time();
    $fh = @fopen($file, 'c+');
    if (!$fh || !flock($fh, LOCK_EX)) {
        return [true, 0];
    }
    $b = json_decode((string)stream_get_contents($fh), true);
    if (!is_array($b) || ($b['resetAt'] ?? 0) <= $now) {
        $b = ['count' => 0, 'resetAt' => $now + RFP_RATE_WINDOW];
    }
    $b['count']++;
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, (string)json_encode($b));
    flock($fh, LOCK_UN);
    fclose($fh);
    if (random_int(1, 50) === 1) {
        foreach (glob(rfp_data_dir() . '/rl_*') ?: [] as $old) {
            if ($now - (int)@filemtime($old) > RFP_RATE_WINDOW * 2) {
                @unlink($old);
            }
        }
    }
    return [$b['count'] <= RFP_RATE_MAX, max(1, $b['resetAt'] - $now)];
}

/* ───────── 4. reCAPTCHA v2 checkbox ───────── */

/** "verified" | "rejected" | "skipped" (no secret set, Google unreachable, or the secret itself is wrong) */
function rfp_recaptcha(string $token, string $ip): string
{
    $secret = rfp_secret();
    if ($secret === '') {
        return 'skipped';
    }
    if ($token === '' || strlen($token) > 4000) {
        return 'rejected';
    }
    $fields = ['secret' => $secret, 'response' => $token];
    if ($ip !== 'unknown') {
        $fields['remoteip'] = $ip;
    }
    $post = http_build_query($fields);
    $resp = false;
    if (function_exists('curl_init')) {
        $ch = curl_init('https://www.google.com/recaptcha/api/siteverify');
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $post, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8]);
        $resp = curl_exec($ch);
        curl_close($ch);
    } else {
        $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => "Content-Type: application/x-www-form-urlencoded\r\n", 'content' => $post, 'timeout' => 8]]);
        $resp = @file_get_contents('https://www.google.com/recaptcha/api/siteverify', false, $ctx);
    }
    $d = is_string($resp) ? json_decode($resp, true) : null;
    if (!is_array($d)) {
        error_log('[quote] could not reach Google to verify reCAPTCHA; accepted without it (the other checks still apply)');
        return 'skipped';
    }
    if (!empty($d['success'])) {
        return 'verified';
    }
    $codes = (array)($d['error-codes'] ?? []);
    if (in_array('invalid-input-secret', $codes, true) || in_array('missing-input-secret', $codes, true)) {
        error_log('[quote] the reCAPTCHA secret key in reservefundplans-config.php is wrong; not being checked');
        return 'skipped';
    }
    error_log('[quote] reCAPTCHA rejected: ' . implode(',', array_map('strval', $codes)));
    return 'rejected';
}

/* ───────── the request (same clean-up as clean() in route.ts) ───────── */

function rfp_str($v, int $max = 500): string
{
    return is_string($v) ? rfp_cut(trim($v), $max) : '';
}

function rfp_arr($v): array
{
    if (!is_array($v)) {
        return [];
    }
    return array_slice(array_values(array_filter($v, 'is_string')), 0, 20);
}

function rfp_clean(array $b): array
{
    return [
        'reports' => rfp_arr($b['reports'] ?? null),
        'address' => rfp_str($b['address'] ?? null),
        'lots' => rfp_str($b['lots'] ?? null, 10),
        'planNo' => rfp_str($b['planNo'] ?? null, 50),
        'managerName' => rfp_str($b['managerName'] ?? null, 120),
        'managerCompany' => rfp_str($b['managerCompany'] ?? null, 120),
        'instructions' => rfp_str($b['instructions'] ?? null, 3000),
        'name' => rfp_str($b['name'] ?? null, 120),
        'phone' => rfp_str($b['phone'] ?? null, 30),
        'email' => rfp_str($b['email'] ?? null, 200),
        'pref' => rfp_arr($b['pref'] ?? null),
        'website' => rfp_str($b['website'] ?? null, 200),
        'source' => rfp_str($b['source'] ?? null, 100),
    ];
}

function rfp_valid_email(string $s): bool
{
    return preg_match('/^[^\s@]+@[^\s@]+\.[^\s@]+$/u', $s) === 1;
}

/* ───────── 6. link-spam (same as looksLikeSpam() in lib/security.ts) ───────── */

function rfp_looks_like_spam(array $q): bool
{
    $one = '/(https?:\/\/|www\.)\S+/i';
    foreach (['name', 'managerName', 'address'] as $k) {
        if (preg_match($one, $q[$k])) {
            return true;
        }
    }
    if (preg_match_all($one, $q['instructions']) > 3) {
        return true;
    }
    return (bool)preg_match('/\[url=|<a\s+href/i', $q['instructions']);
}

/* ───────── 7. field rules (same as validateQuote() in lib/quote.ts) ───────── */

function rfp_validate(array $f): array
{
    $e = [];
    if (!$f['reports']) {
        $e['reports'] = 'Choose at least one report.';
    } else {
        foreach ($f['reports'] as $r) {
            if (!in_array($r, RFP_REPORTS, true)) {
                $e['reports'] = 'Choose reports from the list.';
                break;
            }
        }
    }
    if (trim($f['address']) === '') {
        $e['address'] = 'Enter the property address.';
    }
    if ($f['lots'] !== '' && !preg_match('/^\d{1,5}$/', trim($f['lots']))) {
        $e['lots'] = 'Enter the number of lots as a whole number, e.g. 12.';
    }
    if (trim($f['name']) === '') {
        $e['name'] = 'Enter your name.';
    }
    if (trim($f['phone']) === '') {
        $e['phone'] = 'Enter a phone number so we can call you back.';
    } elseif (!preg_match('/^[+()\d\s-]{8,20}$/', trim($f['phone']))) {
        $e['phone'] = 'Enter a phone number with at least 8 digits, e.g. 0400 123 456.';
    }
    if ($f['email'] !== '' && !rfp_valid_email(trim($f['email']))) {
        $e['email'] = 'Enter an email address in the format name@example.com.';
    }
    if (in_array('Email back', $f['pref'], true) && trim($f['email']) === '') {
        $e['email'] = 'Enter an email address so we can email you back.';
    }
    return $e;
}

/* ───────── the email (same design as lib/emailTemplate.ts) ───────── */

function rfp_site_url(): string
{
    return rtrim((string)(rfp_config()['site_url'] ?? 'https://www.reservefundplans.com.au'), '/') . '/';
}

function rfp_text(array $q): string
{
    $d = static function (string $s): string {
        return $s !== '' ? $s : '-';
    };
    return implode("\n", [
        'New quote request from the website (' . ($q['source'] !== '' ? $q['source'] : 'quote form') . ')',
        '',
        'Reports: ' . implode('; ', $q['reports']),
        'Property address: ' . $q['address'],
        'Number of lots: ' . $d($q['lots']),
        'Strata plan number: ' . $d($q['planNo']),
        'Strata manager: ' . $d($q['managerName']) . ' (' . $d($q['managerCompany']) . ')',
        'Special instructions: ' . $d($q['instructions']),
        '',
        'Name: ' . $q['name'],
        'Phone: ' . $q['phone'],
        'Email: ' . $d($q['email']),
        'Preference: ' . $d(implode(', ', $q['pref'])),
    ]);
}

function rfp_html(array $q): string
{
    $C = ['page' => '#e6e9ef', 'card' => '#f3f4f7', 'panel' => '#e8ebf0', 'band' => '#dde1e9', 'brand' => '#4058a0', 'ink' => '#141722', 'graphite' => '#4a4f5e', 'mute' => '#626879', 'line' => '#d5dae3'];
    $FONT = "'Plus Jakarta Sans',-apple-system,'Segoe UI',Roboto,Helvetica,Arial,sans-serif";
    $dash = static function (string $s) use ($C): string {
        return trim($s) !== '' ? rfp_h(trim($s)) : '<span style="color:' . $C['mute'] . '">—</span>';
    };
    $row = static function (string $label, string $value) use ($C, $FONT): string {
        return '<tr><td style="padding:1px 0;width:28%;vertical-align:top;font:600 10px/1.6 ' . $FONT . ';letter-spacing:.06em;text-transform:uppercase;color:' . $C['mute'] . '">' . $label . '</td>'
            . '<td style="padding:1px 0;vertical-align:top;font:500 13px/1.4 ' . $FONT . ';color:' . $C['ink'] . '">' . $value . '</td></tr>';
    };
    $panel = static function (string $title, string $rows) use ($C, $FONT): string {
        return '<tr><td style="padding:0 20px 6px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:' . $C['panel'] . ';border-radius:8px">'
            . '<tr><td style="padding:7px 12px 1px;font:700 10px/1 ' . $FONT . ';letter-spacing:.14em;text-transform:uppercase;color:' . $C['brand'] . '">' . $title . '</td></tr>'
            . '<tr><td style="padding:1px 12px 6px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0">' . $rows . '</table></td></tr></table></td></tr>';
    };
    $when = (new DateTime('now', new DateTimeZone('Australia/Perth')))->format('j M Y, g:i a');
    $tel = (string)preg_replace('/[^\d+]/', '', $q['phone']);
    $hasEmail = $q['email'] !== '';
    $reports = '';
    foreach ($q['reports'] as $r) {
        $reports .= '<span style="display:inline-block;margin:0 4px 4px 0;padding:3px 9px;border-radius:999px;background:' . $C['panel'] . ';color:' . $C['ink'] . ';font:600 11px/1.2 ' . $FONT . '">' . rfp_h($r) . '</span>';
    }
    $manager = implode(' · ', array_map('rfp_h', array_filter([trim($q['managerName']), trim($q['managerCompany'])], 'strlen')));
    $first = rfp_h(preg_split('/\s+/', trim($q['name']))[0] ?: 'customer');
    $link = static function (string $href, string $text) use ($C): string {
        return '<a href="' . rfp_h($href) . '" style="color:' . $C['brand'] . ';text-decoration:none;font-weight:700">' . rfp_h($text) . '</a>';
    };
    $buttons = '<table role="presentation" cellpadding="0" cellspacing="0"><tr>'
        . ($hasEmail ? '<td style="padding-right:8px"><a href="mailto:' . rfp_h($q['email']) . '" style="display:inline-block;padding:8px 16px;border-radius:999px;background:' . $C['brand'] . ';color:#ffffff;text-decoration:none;font:700 12px/1 ' . $FONT . '">Reply to ' . $first . '</a></td>' : '')
        . '<td><a href="tel:' . rfp_h($tel) . '" style="display:inline-block;padding:7px 14px;border-radius:999px;border:1.5px solid ' . $C['brand'] . ';color:' . $C['brand'] . ';text-decoration:none;font:700 12px/1 ' . $FONT . '">Call ' . rfp_h($q['phone']) . '</a></td>'
        . '</tr></table>';
    $site = rfp_site_url();
    $siteLabel = rtrim((string)preg_replace('#^https?://#', '', $site), '/');

    return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="light"><title>New quote request</title></head>'
        . '<body style="margin:0;padding:0;background:' . $C['page'] . '">'
        . '<div style="display:none;max-height:0;overflow:hidden;opacity:0;color:transparent">' . rfp_h($q['name']) . ' · ' . rfp_h($q['phone']) . ' · ' . rfp_h($q['address']) . '</div>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:' . $C['page'] . '"><tr><td align="center" style="padding:10px 8px">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background:' . $C['card'] . ';border-radius:14px;overflow:hidden;border:1px solid ' . $C['line'] . '">'
        . '<tr><td style="background:' . $C['band'] . ';padding:9px 20px;border-bottom:1px solid ' . $C['line'] . '"><table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>'
        . '<td><img src="cid:rfp-logo" width="80" height="31" alt="Reserve Fund Plans" style="display:block;border:0;height:auto"></td>'
        . '<td align="right" style="font:500 12px/1.4 ' . $FONT . ';color:' . $C['mute'] . '">' . rfp_h($when) . '</td></tr></table></td></tr>'
        . '<tr><td style="padding:10px 20px 6px"><h1 style="margin:0;font:800 19px/1.2 ' . $FONT . ';letter-spacing:-.01em;color:' . $C['ink'] . '">Quote request from ' . rfp_h($q['name']) . '</h1></td></tr>'
        . '<tr><td style="padding:0 20px 3px">' . $reports . '</td></tr>'
        . $panel('Contact',
            $row('Phone', $q['phone'] !== '' ? $link('tel:' . $tel, $q['phone']) : $dash(''))
            . $row('Email', $hasEmail ? $link('mailto:' . $q['email'], $q['email']) : $dash(''))
            . $row('Prefers', $dash(implode(', ', $q['pref']))))
        . $panel('Property',
            $row('Address', $dash($q['address'])) . $row('Lots', $dash($q['lots'])) . $row('Strata plan', $dash($q['planNo'])) . $row('Manager', $manager !== '' ? $manager : $dash('')))
        . (trim($q['instructions']) !== '' ? $panel('Special instructions', '<tr><td style="padding:1px 0;font:500 13px/1.4 ' . $FONT . ';color:' . $C['graphite'] . ';white-space:pre-wrap">' . rfp_h(trim($q['instructions'])) . '</td></tr>') : '')
        . '<tr><td style="padding:2px 20px 10px">' . $buttons . '</td></tr>'
        . '<tr><td style="background:' . $C['band'] . ';padding:7px 20px;border-top:1px solid ' . $C['line'] . ';font:500 10px/1.5 ' . $FONT . ';color:' . $C['mute'] . '">Sent from the quote form at <a href="' . rfp_h($site) . '" style="color:' . $C['graphite'] . ';text-decoration:none;font-weight:700">' . rfp_h($siteLabel) . '</a> · Reply to answer the customer directly.</td></tr>'
        . '</table></td></tr></table></body></html>';
}

/* ───────── sending ───────── */

/** @return bool true when the mail server accepted the message */
function rfp_send(string $reference, array $to, string $replyTo, string $subject, string $text, string $html): bool
{
    $cfg = rfp_config();
    $logo = @file_get_contents(__DIR__ . '/rfp-logo.png');

    // Test mode: write the message to a folder instead of sending it (local checks only).
    if (!empty($cfg['mail_mock_dir'])) {
        @mkdir((string)$cfg['mail_mock_dir'], 0700, true);
        return (bool)file_put_contents(rtrim((string)$cfg['mail_mock_dir'], '/') . '/' . $reference . '.json', json_encode(['to' => $to, 'replyTo' => $replyTo, 'subject' => $subject, 'text' => $text, 'html' => $html], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    $from = rfp_header_safe(rfp_from());
    $fromName = rfp_header_safe((string)($cfg['from_name'] ?? 'Reserve Fund Plans website'));
    $nl = "\r\n";
    $b1 = 'rfp_' . bin2hex(random_bytes(8));
    $b2 = 'rfp_' . bin2hex(random_bytes(8));
    $headers = [
        'From: ' . rfp_enc_header($fromName) . ' <' . $from . '>',
        'MIME-Version: 1.0',
        'X-Enquiry-Reference: ' . $reference,
        'Content-Type: multipart/alternative; boundary="' . $b1 . '"',
    ];
    if ($replyTo !== '') {
        $headers[] = 'Reply-To: ' . rfp_header_safe($replyTo);
    }
    $related = '--' . $b2 . $nl . 'Content-Type: text/html; charset=UTF-8' . $nl . 'Content-Transfer-Encoding: base64' . $nl . $nl . chunk_split(base64_encode($html));
    if ($logo !== false) {
        // The logo is part of the email body only (Content-ID, no file name, no Content-Disposition), so Gmail
        // and other mail apps show it in the message but not as an attachment chip.
        $related .= '--' . $b2 . $nl . 'Content-Type: image/png' . $nl . 'Content-Transfer-Encoding: base64' . $nl
            . 'Content-ID: <rfp-logo>' . $nl . $nl . chunk_split(base64_encode($logo));
    }
    $related .= '--' . $b2 . '--' . $nl;
    $message = '--' . $b1 . $nl . 'Content-Type: text/plain; charset=UTF-8' . $nl . 'Content-Transfer-Encoding: base64' . $nl . $nl . chunk_split(base64_encode($text))
        . '--' . $b1 . $nl . 'Content-Type: multipart/related; boundary="' . $b2 . '"' . $nl . $nl . $related
        . '--' . $b1 . '--' . $nl;

    $toClean = array_map('rfp_header_safe', $to);
    $toHeader = implode(', ', $toClean);
    $encSubject = rfp_enc_header(rfp_header_safe($subject));
    if (rfp_smtp_enabled()) {
        $domain = substr(strrchr($from, '@') ?: '@localhost', 1);
        $all = array_merge([
            'Date: ' . date(DATE_RFC2822),
            'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $domain . '>',
            'To: ' . $toHeader,
            'Subject: ' . $encSubject,
        ], $headers);
        $errors = [];
        foreach (rfp_smtp_routes() as $route) {
            $err = rfp_smtp_send($from, $toClean, implode($nl, $all) . $nl . $nl . $message, $route);
            if ($err === null) {
                if ($errors) {
                    error_log("[quote] {$reference}: sent via {$route['label']} after: " . implode('; ', $errors));
                }
                return true;
            }
            $errors[] = "{$route['label']}: {$err}";
        }
        error_log("[quote] {$reference}: SMTP send failed (" . implode('; ', $errors) . '); trying PHP mail()');
    }
    $ok = function_exists('mail') && @mail($toHeader, $encSubject, $message, implode($nl, $headers), '-f' . $from);
    if (!$ok) {
        error_log("[quote] {$reference}: PHP mail() failed too; check cPanel → Track Delivery");
    }
    return $ok;
}

/**
 * The ways to reach the mail server, tried in order: the settings as entered, then the same server on this
 * hosting account via localhost (shared hosts often block PHP from connecting to their own public mail
 * hostname, or its certificate does not match that name). Localhost routes skip the certificate check:
 * the connection never leaves the server.
 */
function rfp_smtp_routes(): array
{
    $c = rfp_config();
    $host = trim((string)$c['smtp_host']);
    $port = (int)($c['smtp_port'] ?? 465);
    $routes = [[
        'label' => $host . ':' . $port,
        'host' => $host,
        'port' => $port,
        'secure' => strtolower((string)($c['smtp_secure'] ?? ($port === 465 ? 'ssl' : 'tls'))), // ssl | tls | none
        'verify' => !isset($c['smtp_verify_cert']) || (bool)$c['smtp_verify_cert'],
    ]];
    if (($c['smtp_local_fallback'] ?? true) && !in_array(strtolower($host), ['localhost', '127.0.0.1'], true)) {
        $routes[] = ['label' => 'localhost:465', 'host' => '127.0.0.1', 'port' => 465, 'secure' => 'ssl', 'verify' => false];
        $routes[] = ['label' => 'localhost:587', 'host' => '127.0.0.1', 'port' => 587, 'secure' => 'tls', 'verify' => false];
    }
    return $routes;
}

/**
 * Sends one message over one route. Returns null on success, or a short error code (never the password or
 * the message). With $data null it only connects and logs in (used by ?check=mail).
 */
function rfp_smtp_send(string $from, array $to, ?string $data, array $route): ?string
{
    $c = rfp_config();
    $host = (string)$route['host'];
    $port = (int)$route['port'];
    $secure = (string)$route['secure'];
    $user = (string)($c['smtp_user'] ?? '');
    $pass = (string)($c['smtp_pass'] ?? '');
    $verify = (bool)$route['verify'];
    $ctx = stream_context_create(['ssl' => ['verify_peer' => $verify, 'verify_peer_name' => $verify, 'allow_self_signed' => !$verify, 'peer_name' => $host, 'SNI_enabled' => true]]);
    $errno = 0;
    $errstr = '';
    $fp = @stream_socket_client(($secure === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port, $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) {
        return 'connect ' . $errno . ' ' . preg_replace('/\s+/', ' ', (string)$errstr);
    }
    stream_set_timeout($fp, 20);
    $read = static function () use ($fp): array {
        $lines = '';
        while (($line = fgets($fp, 1024)) !== false) {
            $lines .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') {
                break;
            }
        }
        return [(int)substr($lines, 0, 3), $lines];
    };
    $cmd = static function (string $line, array $ok) use ($fp, $read): ?string {
        fwrite($fp, $line . "\r\n");
        [$code] = $read();
        return in_array($code, $ok, true) ? null : (string)$code;
    };
    $fail = static function (string $step, ?string $code) use ($fp): string {
        @fwrite($fp, "QUIT\r\n");
        fclose($fp);
        return $step . ' ' . $code;
    };
    [$code] = $read();
    if ($code !== 220) {
        return $fail('greeting', (string)$code);
    }
    $ehlo = 'EHLO ' . ((string)preg_replace('/[^A-Za-z0-9.-]/', '', (string)($_SERVER['SERVER_NAME'] ?? 'localhost')) ?: 'localhost');
    if (($e = $cmd($ehlo, [250])) !== null) {
        return $fail('ehlo', $e);
    }
    if ($secure === 'tls') {
        if (($e = $cmd('STARTTLS', [220])) !== null) {
            return $fail('starttls', $e);
        }
        if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            return $fail('tls', 'handshake');
        }
        if (($e = $cmd($ehlo, [250])) !== null) {
            return $fail('ehlo', $e);
        }
    }
    if ($user !== '') {
        if (($e = $cmd('AUTH LOGIN', [334])) !== null) {
            return $fail('auth', $e);
        }
        if (($e = $cmd(base64_encode($user), [334])) !== null) {
            return $fail('auth-user', $e);
        }
        if (($e = $cmd(base64_encode($pass), [235])) !== null) {
            return $fail('auth-password', $e); // 535 = wrong username or password
        }
    }
    if ($data === null) {
        @fwrite($fp, "QUIT\r\n");
        fclose($fp);
        return null;
    }
    if (($e = $cmd('MAIL FROM:<' . $from . '>', [250])) !== null) {
        return $fail('mail-from', $e);
    }
    foreach ($to as $rcpt) {
        if (($e = $cmd('RCPT TO:<' . $rcpt . '>', [250, 251])) !== null) {
            return $fail('rcpt', $e);
        }
    }
    if (($e = $cmd('DATA', [354])) !== null) {
        return $fail('data', $e);
    }
    // Dot-stuffing: a line starting with "." gets a second one.
    $body = (string)preg_replace('/^\./m', '..', str_replace(["\r\n", "\r"], "\n", $data));
    fwrite($fp, str_replace("\n", "\r\n", $body) . "\r\n.\r\n");
    [$code] = $read();
    if ($code !== 250) {
        return $fail('message', (string)$code);
    }
    @fwrite($fp, "QUIT\r\n");
    fclose($fp);
    return null;
}

/* ───────── status (GET /api/quote/): yes/no only, never a key or password ───────── */

function rfp_status(): array
{
    $c = rfp_config();
    $missing = [];
    if (!rfp_recipients()) {
        $missing[] = 'to';
    }
    if (rfp_smtp_enabled()) {
        foreach (['smtp_user', 'smtp_pass'] as $k) {
            if (trim((string)($c[$k] ?? '')) === '') {
                $missing[] = $k;
            }
        }
    }
    $mock = !empty($c['mail_mock_dir']);
    return [
        'ok' => true,
        'host' => 'cpanel-php',
        'recaptchaType' => rfp_secret() !== '' ? 'checkbox' : 'off',
        'recaptchaSecretKeySet' => rfp_secret() !== '',
        'emailDelivery' => $mock ? 'mock' : ($c === [] ? 'not configured' : ($missing ? 'not configured' : (rfp_smtp_enabled() ? 'smtp' : 'php-mail'))),
        'missing' => $missing,
        'configFound' => $c !== [],
    ];
}

/* ───────── main ───────── */

function rfp_handle(): void
{
    header('X-Content-Type-Options: nosniff');
    header('X-Robots-Tag: noindex');
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method === 'GET' || $method === 'HEAD') {
        $status = rfp_status();
        // ?check=mail: connects and logs in to the mail server on each route (sends nothing).
        if (($_GET['check'] ?? '') === 'mail' && rfp_smtp_enabled() && empty(rfp_config()['mail_mock_dir'])) {
            if (!rfp_rate_limit('check', 'all')[0]) {
                $status['mailCheck'] = 'wait a few minutes before checking again';
            } else {
                foreach (rfp_smtp_routes() as $route) {
                    $err = rfp_smtp_send(rfp_from(), [], null, $route);
                    $status['mailCheck'][$route['label']] = $err === null ? 'ok (logged in)' : $err;
                }
                $status['mailCheck']['php-mail'] = function_exists('mail') ? 'available' : 'disabled';
            }
        }
        rfp_json(200, $status);
    }
    if ($method !== 'POST') {
        rfp_json(405, ['ok' => false, 'error' => 'method_not_allowed'], ['Allow' => 'GET, POST']);
    }

    // 1-2. same origin, JSON, size
    if (!rfp_same_origin()) {
        rfp_log('forbidden');
        rfp_json(403, ['ok' => false, 'error' => 'forbidden']);
    }
    if (strpos(strtolower((string)($_SERVER['CONTENT_TYPE'] ?? '')), 'application/json') !== 0) {
        rfp_json(415, ['ok' => false, 'error' => 'unsupported_media_type']);
    }
    if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > RFP_MAX_BODY) {
        rfp_json(413, ['ok' => false, 'error' => 'too_large']);
    }

    // 3. rate limit
    $ip = rfp_client_ip();
    [$allowed, $retry] = rfp_rate_limit('quote', $ip);
    if (!$allowed) {
        rfp_log('rate_limited');
        rfp_json(429, ['ok' => false, 'error' => 'rate_limited'], ['Retry-After' => (string)$retry]);
    }

    $raw = file_get_contents('php://input', false, null, 0, RFP_MAX_BODY + 1);
    if (!is_string($raw) || strlen($raw) > RFP_MAX_BODY) {
        rfp_json(413, ['ok' => false, 'error' => 'too_large']);
    }
    $body = json_decode($raw, true);
    if (!is_array($body) || ($body !== [] && array_keys($body) === range(0, count($body) - 1))) {
        rfp_json(400, ['ok' => false, 'error' => 'invalid_json']);
    }
    $q = rfp_clean($body);

    // 5. bot traps (only dropped when Google has not verified the visitor; dropped bots are told "ok")
    $elapsed = isset($body['elapsed']) && is_numeric($body['elapsed']) ? (float)$body['elapsed'] : 0.0;
    $trapped = $q['website'] !== '' || $elapsed < RFP_MIN_FILL_MS;

    // 4. reCAPTCHA
    $captcha = rfp_recaptcha(rfp_str($body['token'] ?? null, 4000), $ip);
    if ($captcha === 'rejected') {
        rfp_log('captcha_failed');
        rfp_json(403, ['ok' => false, 'error' => 'captcha_failed']);
    }
    $verified = $captcha === 'verified';
    if ($trapped && !$verified) {
        rfp_log('bot_trap');
        rfp_json(200, ['ok' => true]);
    }

    // 6. link spam
    if (rfp_looks_like_spam($q) && !$verified) {
        rfp_log('link_spam');
        rfp_json(200, ['ok' => true]);
    }

    // 7. validation
    $errors = rfp_validate($q);
    if ($errors) {
        rfp_log('invalid');
        rfp_json(422, ['ok' => false, 'error' => 'invalid', 'errors' => (object)$errors]);
    }

    $to = rfp_recipients();
    if (rfp_config() === [] || !$to || (rfp_smtp_enabled() && trim((string)(rfp_config()['smtp_pass'] ?? '')) === '')) {
        rfp_log('not_configured');
        rfp_json(503, ['ok' => false, 'error' => 'not_configured']);
    }

    $reference = rfp_reference();
    $count = count($q['reports']);
    $subject = rfp_cut(rfp_header_safe('Quote request: ' . $count . ' report' . ($count === 1 ? '' : 's') . ', ' . $q['name']), 200);
    $replyTo = ($q['email'] !== '' && rfp_valid_email($q['email'])) ? rfp_header_safe($q['email']) : '';
    $ok = rfp_send($reference, $to, $replyTo, $subject, rfp_text($q), rfp_html($q));
    if (!$ok) {
        rfp_log('delivery_failed', $reference);
        rfp_json(502, ['ok' => false, 'error' => 'delivery_failed']);
    }
    rfp_log('sent', $reference);
    rfp_json(200, ['ok' => true]);
}

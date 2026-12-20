<?php
declare(strict_types=1);

/*
 * Web-ReceiptPrinter 1.1.2 - temporary device / IP / reverse DNS diagnostics.
 * Place this file in the existing public/ directory, alongside index.php.
 * Set PRINTER_DIAGNOSTIC_KEY to a unique temporary password (16+ characters).
 * Remove this file and the environment variable after testing.
 * Output is displayed in the web browser; no actual printer is contacted.
 */

header('Cache-Control: private, no-store, no-cache, must-revalidate');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
$nonce = base64_encode(random_bytes(18));
header("Content-Security-Policy: default-src 'none'; script-src 'nonce-$nonce'; style-src 'nonce-$nonce'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");

$key = getenv('PRINTER_DIAGNOSTIC_KEY');
if (!is_string($key) || strlen($key) < 16) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Diagnostics disabled. Configure PRINTER_DIAGNOSTIC_KEY (16+ characters).');
}

function diagnosticEscape(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function diagnosticValue(mixed $value): string
{
    if (!is_string($value) || $value === '') {
        return '(not supplied)';
    }
    // Display bounded values and prevent control characters from changing
    // the structure of the copyable plaintext report.
    return substr((string) preg_replace('/[\x00-\x1f\x7f]/', ' ', $value), 0, 1500);
}

function diagnosticIp(mixed $value): ?string
{
    if (!is_string($value)) {
        return null;
    }
    $value = trim($value);
    return filter_var($value, FILTER_VALIDATE_IP) ? $value : null;
}

function diagnosticReverseDns(?string $ip): string
{
    static $cache = [];
    if ($ip === null) {
        return '(no valid single IP)';
    }
    if (!array_key_exists($ip, $cache)) {
        try {
            $host = @gethostbyaddr($ip);
            $cache[$ip] = is_string($host) && $host !== $ip
                ? diagnosticValue($host) : '(no hostname; IP fallback)';
        } catch (Throwable $error) {
            $cache[$ip] = '(lookup failed; IP fallback)';
        }
    }
    return $cache[$ip];
}

// Fallback for running this file independently; the normal Stage 2 install
// will use the actual existing detectDevice() function instead.
function diagnosticServerDevice(array $server): string
{
    $ua = (string) ($server['HTTP_USER_AGENT'] ?? '');
    if (preg_match('/iPad/i', $ua)) {
        return 'iPad';
    }
    if (preg_match('/iPhone|iPod/i', $ua)) {
        return 'iPhone';
    }
    $platform = strtolower(trim((string) ($server['HTTP_SEC_CH_UA_PLATFORM'] ?? ''), '" '));
    $detected = match ($platform) {
        'ios' => 'iPhone',
        'android' => 'Android',
        'windows' => 'PC',
        'macos' => 'Mac',
        'linux', 'chrome os' => 'Linux',
        default => null,
    };
    if ($detected !== null) {
        return $detected;
    }
    return match (true) {
        (bool) preg_match('/Android/i', $ua) => 'Android',
        (bool) preg_match('/Windows/i', $ua) => 'PC',
        (bool) preg_match('/Macintosh|Mac OS X/i', $ua) => 'Mac',
        (bool) preg_match('/Linux|X11|CrOS/i', $ua) => 'Linux',
        default => 'Unknown',
    };
}

$attempted = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$entered = $_POST['diagnostic_key'] ?? '';
$authorized = $attempted && is_string($entered) && hash_equals($key, $entered);
if ($attempted && !$authorized) {
    http_response_code(403);
}
unset($key, $entered);

$report = '';
if ($authorized) {
    // Use real installed helpers if available. Do not call any print function.
    $root = dirname(__DIR__);
    $config = [];
    $loaded = false;
    try {
        if (is_file($root . '/config.php') && is_file($root . '/lib/receipt.php')) {
            $config = require $root . '/config.php';
            require_once $root . '/lib/receipt.php';
            $loaded = is_array($config) && function_exists('detectDevice');
        }
    } catch (Throwable $error) {
        $config = [];
        $loaded = false;
    }

    $serverDevice = $loaded ? detectDevice($_SERVER) : diagnosticServerDevice($_SERVER);
    $browser = ['browser_max_touch_points' => $_POST['browser_max_touch_points'] ?? null];
    $device = $loaded ? detectDevice($_SERVER, $browser) : $serverDevice;
    $peer = diagnosticIp($_SERVER['REMOTE_ADDR'] ?? null);
    $cf = diagnosticIp($_SERVER['HTTP_CF_CONNECTING_IP'] ?? null);
    $cf6 = diagnosticIp($_SERVER['HTTP_CF_CONNECTING_IPV6'] ?? null);

    // Show exactly which selection helper the installed build uses.
    $hasSelector = $loaded && function_exists('receiptClientIp');
    $selected = $hasSelector
        ? diagnosticIp(receiptClientIp($config, $_SERVER))
        : $peer;
    $trusted = $config['trusted_proxy_ips'] ?? [];
    $trusted = is_array($trusted) ? array_values(array_filter($trusted, 'is_string')) : [];
    $trusted = array_map('trim', $trusted);
    $trusted = array_values(array_filter($trusted, static fn(string $item): bool => $item !== ''));

    if ($loaded && function_exists('posterLabel')) {
        try {
            // posterLabel performs lookup/formatting only; it does not print.
            $currentFooter = posterLabel($config, $_SERVER, $browser);
        } catch (Throwable $error) {
            $currentFooter = '(unable to calculate installed footer)';
        }
    } else {
        $currentFooter = '(installed footer function unavailable)';
    }

    $lines = [
        'WEB-RECEIPTPRINTER DIAGNOSTIC',
        'App version: ' . diagnosticValue((string) ($config['version'] ?? 'unknown')),
        'Device detection implementation: ' . ($loaded ? 'Installed app' : 'Stage 2 fallback'),
        'Server-only detected device: ' . diagnosticValue($serverDevice),
        'Submitted touch points: ' . diagnosticValue($browser['browser_max_touch_points']),
        'Detected print device: ' . diagnosticValue($device),
        '',
        'CURRENT RECEIPT ATTRIBUTION',
        'Receipt attribution enabled: ' . (isset($config['print_poster']) ? ($config['print_poster'] ? 'yes' : 'no') : 'unknown'),
        'Reverse DNS enabled: ' . (isset($config['reverse_dns']) ? ($config['reverse_dns'] ? 'yes' : 'no') : 'unknown'),
        'Trusted proxy IPs: ' . ($trusted !== [] ? implode(', ', $trusted) : '(none configured)'),
        'Client IP selector: ' . ($hasSelector ? 'Installed proxy-aware function' : 'REMOTE_ADDR fallback'),
        'Selected IP: ' . ($selected ?? '(none)'),
        'Selected IP reverse lookup: ' . diagnosticReverseDns($selected),
        'Calculated receipt footer: From: ' . diagnosticValue($currentFooter),
        'Date/time footer enabled: ' . (isset($config['print_datetime']) ? ($config['print_datetime'] ? 'yes' : 'no') : 'unknown'),
        'Configured timezone: ' . diagnosticValue($config['timezone'] ?? null),
        'Calculated date/time: ' . ($loaded && function_exists('receiptDateTime') ? receiptDateTime($config) : '(unavailable)'),
        '',
        'RAW REQUEST VALUES',
    ];
    foreach ([
        'REMOTE_ADDR', 'HTTP_CF_CONNECTING_IP', 'HTTP_CF_CONNECTING_IPV6',
        'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'HTTP_FORWARDED',
        'HTTP_CF_RAY', 'HTTP_USER_AGENT', 'HTTP_SEC_CH_UA',
        'HTTP_SEC_CH_UA_PLATFORM', 'HTTP_SEC_CH_UA_MOBILE',
    ] as $field) {
        $lines[] = $field . ': ' . diagnosticValue($_SERVER[$field] ?? null);
    }
    $lines = array_merge($lines, [
        '',
        'REVERSE LOOKUP COMPARISON',
        'REMOTE_ADDR: ' . ($peer ?? '(none)') . ' -> ' . diagnosticReverseDns($peer),
        'CF-Connecting-IP (unverified candidate): ' . ($cf ?? '(none)') . ' -> ' . diagnosticReverseDns($cf),
        'CF-Connecting-IPv6 (unverified candidate): ' . ($cf6 ?? '(none)') . ' -> ' . diagnosticReverseDns($cf6),
        '',
        'Note: proxy headers are not proof of identity. Forwarding chains are',
        'shown for troubleshooting only; they are not automatically trusted.',
    ]);
    $report = implode("\n", $lines);
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Web-ReceiptPrinter diagnostics</title>
    <style nonce="<?= diagnosticEscape($nonce) ?>">
        * { box-sizing: border-box; }
        body { font: 16px/1.5 system-ui, sans-serif; background: #f3f5f7; color: #18212b; margin: 0; padding: 24px 14px; }
        main { background: white; max-width: 850px; padding: 24px; border: 1px solid #dbe1e7; border-radius: 10px; margin: auto; }
        h1 { font-size: 1.5rem; margin: 0 0 8px; }
        h2 { font-size: 1.1rem; margin: 20px 0 8px; }
        p { margin: 0 0 14px; color: #526274; }
        label { display: block; font-weight: 600; margin: 0 0 6px; }
        input, textarea { width: 100%; padding: 10px; font: inherit; border: 1px solid #adb9c5; border-radius: 6px; }
        textarea { font: 13px/1.55 ui-monospace, SFMono-Regular, Consolas, monospace; resize: vertical; min-height: 480px; }
        button { padding: 10px 16px; border: 0; border-radius: 6px; color: white; background: #135bc3; font: 600 1rem system-ui, sans-serif; cursor: pointer; margin-top: 12px; }
        a { color: #135bc3; }
        .error { color: #932424; }
        .result { font-weight: 650; color: #18572d; }
        .actions { display: flex; flex-wrap: wrap; gap: 12px; align-items: center; margin: 8px 0 12px; }
        .actions button { margin: 0; }
        #copy-status { margin: 0; font-size: .85rem; }
    </style>
</head>
<body>
<main>
    <h1>Device and IP diagnostics</h1>
    <p>Temporary diagnostic only. No print job is sent and no report is stored by this page.</p>
    <?php if (!$authorized): ?>
        <?php if ($attempted): ?><p role="alert" class="error">Incorrect diagnostic key.</p><?php endif; ?>
        <form method="post" id="diagnostic-form">
            <input type="hidden" name="browser_max_touch_points" id="browser-max-touch-points" value="">
            <label for="diagnostic-key">Temporary diagnostic key</label>
            <input id="diagnostic-key" type="password" name="diagnostic_key" required autocomplete="off">
            <button type="submit">Run diagnostic</button>
        </form>
        <script nonce="<?= diagnosticEscape($nonce) ?>">
        'use strict';
        function collectTouchPoints() {
            const raw = navigator.maxTouchPoints;
            const touches = Number.isInteger(raw) && raw >= 0 && raw <= 32 ? raw : 0;
            document.getElementById('browser-max-touch-points').value = String(touches);
        }
        collectTouchPoints();
        document.getElementById('diagnostic-form').addEventListener('submit', collectTouchPoints);
        </script>
    <?php else: ?>
        <h2>Detected print device</h2>
        <p class="result"><?= diagnosticEscape($device) ?></p>
        <label for="report">Diagnostic report</label>
        <textarea readonly id="report" rows="29" spellcheck="false"><?= diagnosticEscape($report) ?></textarea>
        <div class="actions">
            <button id="copy" type="button">Copy report</button>
            <a href="test.php">Run another test</a>
            <p id="copy-status" role="status"></p>
        </div>
        <p>Review and redact addresses or hostnames before sharing the report publicly. Remove this test page after debugging.</p>
        <script nonce="<?= diagnosticEscape($nonce) ?>">
        'use strict';
        const ua = navigator.userAgent || '';
        const platform = navigator.platform || '';
        const hint = navigator.userAgentData?.platform || '';
        const touches = Number(navigator.maxTouchPoints || 0);
        const report = document.getElementById('report');
        report.value += [
            '',
            '',
            'BROWSER-SIDE SIGNALS',
            'navigator.userAgent: ' + ua,
            'navigator.platform: ' + (platform || '(not supplied)'),
            'navigator.userAgentData.platform: ' + (hint || '(not supplied)'),
            'navigator.maxTouchPoints: ' + touches,
            'Coarse pointer: ' + matchMedia('(pointer: coarse)').matches,
            'Device classification is best-effort, not authentication.'
        ].join('\n');
        document.getElementById('copy').addEventListener('click', async () => {
            const status = document.getElementById('copy-status');
            try {
                if (navigator.clipboard?.writeText) {
                    await navigator.clipboard.writeText(report.value);
                    status.textContent = 'Copied.';
                    return;
                }
            } catch (error) {}
            report.focus();
            report.select();
            status.textContent = 'Report selected. Use your browser’s Copy command.';
        });
        </script>
    <?php endif; ?>
</main>
</body>
</html>

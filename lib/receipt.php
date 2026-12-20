<?php
declare(strict_types=1);

use Mike42\Escpos\EscposImage;
use Mike42\Escpos\Printer;
use Mike42\Escpos\PrintConnectors\FilePrintConnector;
use Mike42\Escpos\PrintConnectors\NetworkPrintConnector;

function detectDevice(?array $server = null, array $browser = []): string
{
    $server ??= $_SERVER;
    $ua = (string) ($server['HTTP_USER_AGENT'] ?? '');
    // Explicit Apple mobile markers take priority over generic iOS hints.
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
    $detected ??= match (true) {
        (bool) preg_match('/Android/i', $ua) => 'Android',
        (bool) preg_match('/Windows/i', $ua) => 'PC',
        (bool) preg_match('/Macintosh|Mac OS X/i', $ua) => 'Mac',
        (bool) preg_match('/Linux|X11|CrOS/i', $ua) => 'Linux',
        default => 'Unknown',
    };

    // Desktop-mode iPad Safari can advertise a Mac user agent. The browser
    // supplies its touch capability, not a free-form device label.
    // This is a best-effort classification, never authentication.
    $touches = $browser['browser_max_touch_points'] ?? null;
    $multiTouch = is_string($touches) && preg_match('/^[0-9]{1,2}$/D', $touches)
        && (int) $touches > 1 && (int) $touches <= 32;
    $macStyle = (bool) preg_match('/Macintosh|Mac OS X/i', $ua);
    if ($multiTouch && $macStyle && ($detected === 'Mac' || $detected === 'iPhone')
        && !preg_match('/Android|Windows/i', $ua)) {
        return 'iPad';
    }
    return $detected;
}

/**
 * Return the direct peer IP unless that peer is an explicitly trusted proxy
 * and Cloudflare supplied a valid, single CF-Connecting-IP address.
 * Never trust X-Forwarded-For or arbitrary direct-client headers.
 */
function receiptClientIp(array $config, ?array $server = null): string
{
    $server ??= $_SERVER;
    $peer = $server['REMOTE_ADDR'] ?? '';
    if (!is_string($peer) || !filter_var($peer, FILTER_VALIDATE_IP)) {
        return '';
    }

    $trusted = false;
    $peerBytes = inet_pton($peer);
    foreach ($config['trusted_proxy_ips'] ?? [] as $proxy) {
        if (is_string($proxy) && filter_var($proxy, FILTER_VALIDATE_IP)
            && inet_pton($proxy) === $peerBytes) {
            $trusted = true;
            break;
        }
    }

    if ($trusted) {
        $client = $server['HTTP_CF_CONNECTING_IP'] ?? '';
        if (is_string($client)) {
            $client = trim($client);
            if (filter_var($client, FILTER_VALIDATE_IP)) {
                return $client;
            }
        }
    }

    return $peer;
}

function posterLabel(array $config, ?array $server = null, array $browser = []): string
{
    $server ??= $_SERVER;
    $ip = receiptClientIp($config, $server);
    $host = 'Unknown';
    if (is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP)) {
        $host = $ip;
        if ($config['reverse_dns']) {
            $resolved = @gethostbyaddr($ip);
            // PTR records can be controlled externally; print ASCII DNS names
            // only. If absent or unusual, simply retain the selected IP address.
            if (is_string($resolved) && $resolved !== $ip
                && strlen($resolved) <= 253
                && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]*$/D', $resolved)) {
                $host = rtrim($resolved, '.');
            }
        }
    }
    return $host . ' - ' . detectDevice($server, $browser);
}

/**
 * Format the server's print time in the configured timezone (DST-aware).
 * Fall back to the default timezone if an administrator enters an invalid one.
 */
function receiptDateTime(array $config, ?DateTimeImmutable $now = null): string
{
    try {
        $timezone = new DateTimeZone($config['timezone'] ?? 'America/New_York');
    } catch (Exception $e) {
        error_log('Web-ReceiptPrinter: invalid PRINTER_TIMEZONE; using America/New_York.');
        $timezone = new DateTimeZone('America/New_York');
    }
    $now ??= new DateTimeImmutable('now', $timezone);
    $local = $now->setTimezone($timezone);
    $formatted = $local->format($config['datetime_format'] ?? 'm/d/y g:i A');
    // Keep the footer to one printable ASCII line, even with a custom format.
    $formatted = trim((string) preg_replace('/[^\x20-\x7E]/', ' ', $formatted));
    return $formatted !== '' && strlen($formatted) <= 80
        ? $formatted : $local->format('m/d/y g:i A');
}

function cleanReceiptMessage(mixed $raw, array $config): string
{
    if (!is_string($raw) || strlen($raw) > $config['max_chars'] * 4
        || !preg_match('//u', $raw)) {
        throw new ReceiptInputException('Enter valid text within the character limit.');
    }
    $message = str_replace(["\r\n", "\r"], "\n", $raw);
    $message = trim((string) preg_replace('/[\x00-\x09\x0B-\x1F\x7F-\x9F]/u', '', $message));
    $length = preg_match_all('/./us', $message);
    if ($length === false || $length > $config['max_chars']) {
        throw new ReceiptInputException('Use at most ' . $config['max_chars'] . ' characters.');
    }
    return $message;
}

function prepareReceiptBands(GdImage $image, string $dir): array
{
    // Smaller raster bands avoid very large ESC/POS commands on older printers.
    // Use PNG file names because some driver implementations select by extension.
    $bands = [];
    $width = imagesx($image);
    $height = imagesy($image);
    for ($y = 0; $y < $height; $y += 256) {
        $band = imagecrop($image, [
            'x' => 0, 'y' => $y, 'width' => $width,
            'height' => min(256, $height - $y),
        ]);
        if ($band === false) {
            throw new RuntimeException('Cannot prepare image raster band.');
        }
        $file = $dir . '/band-' . $y . '.png';
        if (!imagepng($band, $file)) {
            throw new RuntimeException('Cannot encode the prepared image.');
        }
        $bands[] = EscposImage::load($file, false);
    }
    return $bands;
}

function removeReceiptImageFiles(string $dir): void
{
    foreach (glob($dir . '/band-*.png') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($dir);
}

function writeReceipt(Printer $printer, string $message, array $bands,
    string $poster, array $config): void
{
    $timestamp = ($config['print_datetime'] ?? true) ? receiptDateTime($config) : '';
    if ($message !== '') {
        $printer->setJustification(Printer::JUSTIFY_LEFT);
        $printer->text($message . "\n");
    }
    if ($bands !== []) {
        $printer->setJustification(Printer::JUSTIFY_CENTER);
        foreach ($bands as $image) {
            // Select a command explicitly; no automatic retry after output.
            switch ($config['image_command']) {
                case 'bitImage':
                    $printer->bitImage($image);
                    break;
                case 'bitImageColumnFormat':
                    $printer->bitImageColumnFormat($image);
                    break;
                default:
                    $printer->graphics($image);
            }
        }
        $printer->feed(1);
    }
    if ($config['print_poster'] || $timestamp !== '') {
        $printer->setJustification(Printer::JUSTIFY_LEFT);
        $printer->feed(1);
        if ($config['print_poster']) {
            $printer->text('From: ' . $poster . "\n");
        }
        if ($timestamp !== '') {
            $printer->text($timestamp . "\n");
        }
    }
    if ($config['auto_cut']) {
        $printer->cut();
    } else {
        $printer->feed(3);
    }
}

function printReceipt(string $message, ?GdImage $image, array $config, array $browser = []): void
{
    $autoload = dirname(__DIR__) . '/vendor/autoload.php';
    if (!is_file($autoload)) {
        throw new RuntimeException('Printer library is missing. Run composer install.');
    }
    require_once $autoload;

    // Finish image preparation and optional DNS lookup before the printer lock.
    $dir = null;
    try {
        $bands = [];
        if ($image !== null) {
            $dir = sys_get_temp_dir() . '/receipt-image-' . bin2hex(random_bytes(16));
            if (!mkdir($dir, 0700)) {
                throw new RuntimeException('Cannot create temporary image directory.');
            }
            $bands = prepareReceiptBands($image, $dir);
        }
        $poster = $config['print_poster'] ? posterLabel($config, null, $browser) : '';
        sendReceiptToPrinter($message, $bands, $poster, $config);
    } finally {
        if ($dir !== null) {
            removeReceiptImageFiles($dir);
        }
    }
}

function sendReceiptToPrinter(string $message, array $bands, string $poster, array $config): void
{
    $lock = @fopen(sys_get_temp_dir() . '/web-receiptprinter.lock', 'c');
    if ($lock === false) {
        throw new RuntimeException('Could not open the print lock file.');
    }

    try {
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Printer is busy. Please try again shortly.');
        }
        switch ($config['connection']) {
            case 'usb':
                if (!file_exists($config['device'])) {
                    throw new RuntimeException('Printer device not found: ' . $config['device']);
                }
                if (!is_writable($config['device'])) {
                    throw new RuntimeException('PHP lacks write access to: ' . $config['device']);
                }
                $connector = new FilePrintConnector($config['device']);
                break;
            case 'network':
                $connector = new NetworkPrintConnector($config['host'], $config['port']);
                break;
            default:
                throw new RuntimeException('Invalid configured printer connection.');
        }

        $printer = new Printer($connector);
        try {
            writeReceipt($printer, $message, $bands, $poster, $config);
        } finally {
            $printer->close();
        }
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

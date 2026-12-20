<?php
declare(strict_types=1);

// No printer is needed. All ESC/POS output goes into a private temporary file.
use Mike42\Escpos\Printer;
use Mike42\Escpos\PrintConnectors\FilePrintConnector;

$root = dirname(__DIR__);
$config = require $root . '/config.php';
require_once $root . '/lib/image.php';
require_once $root . '/lib/receipt.php';
require_once $root . '/vendor/autoload.php';

function check(bool $condition, string $description): void
{
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $description);
    }
    echo "PASS: $description\n";
}

function rejects(callable $test, string $description): void
{
    try {
        $test();
    } catch (ReceiptInputException $e) {
        check(true, $description);
        return;
    }
    check(false, $description);
}

function tiffFixture(int $orientation): string
{
    return 'II' . pack('vV', 42, 8)
        . pack('v', 1) . pack('vvVv', 0x0112, 3, 1, $orientation)
        . "\0\0" . pack('V', 0);
}

$dir = sys_get_temp_dir() . '/receipt-stage2-test-' . bin2hex(random_bytes(8));
if (!mkdir($dir, 0700)) {
    throw new RuntimeException('Cannot create test folder.');
}
try {
    $config['image_width'] = 64;
    $config['image_max_height'] = 512;
    $config['reverse_dns'] = false;
    $config['trusted_proxy_ips'] = [];
    $config['print_poster'] = true;
    $config['auto_cut'] = true;
    $config['print_datetime'] = true;
    $config['timezone'] = 'America/New_York';
    $config['datetime_format'] = 'm/d/y g:i A';

    check(detectDevice(['HTTP_USER_AGENT' => 'Android Linux']) === 'Android', 'Android before Linux');
    check(detectDevice(['HTTP_SEC_CH_UA_PLATFORM' => '"Windows"']) === 'PC', 'Client hints: PC');
    check(detectDevice(['HTTP_USER_AGENT' => 'iPad', 'HTTP_SEC_CH_UA_PLATFORM' => '"iOS"']) === 'iPad', 'Explicit iPad');
    check(detectDevice(['HTTP_USER_AGENT' => 'Macintosh Mac OS X']) === 'Mac', 'Mac detection');
    check(detectDevice([]) === 'Unknown', 'Unknown device');
    $desktopApple = ['HTTP_USER_AGENT' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) Safari/605.1.15'];
    $touch = ['browser_max_touch_points' => '5'];
    check(detectDevice($desktopApple, $touch) === 'iPad', 'Desktop-mode iPad detection');
    check(detectDevice($desktopApple, ['browser_max_touch_points' => '0']) === 'Mac', 'Non-touch Mac is unchanged');
    check(detectDevice($desktopApple) === 'Mac', 'No-JavaScript fallback');
    check(detectDevice($desktopApple, ['browser_max_touch_points' => ['5']]) === 'Mac', 'Ignore malformed touch count');
    check(detectDevice($desktopApple, ['browser_max_touch_points' => '999']) === 'Mac', 'Ignore out-of-range touch count');
    check(detectDevice(['HTTP_USER_AGENT' => 'iPhone Mac OS X'], $touch) === 'iPhone', 'iPhone remains iPhone');
    check(detectDevice(['HTTP_USER_AGENT' => 'Windows'], $touch) === 'PC', 'Windows touch device remains PC');
    check(detectDevice(['HTTP_USER_AGENT' => 'Android Linux'], $touch) === 'Android', 'Android touch device remains Android');
    check(posterLabel($config, $desktopApple + ['REMOTE_ADDR' => '192.0.2.10'], $touch)
        === '192.0.2.10 - iPad', 'Browser signal reaches printed attribution');
    check(receiptDateTime($config, new DateTimeImmutable('2026-12-20T22:42:00Z')) === '12/20/26 5:42 PM',
        'Eastern standard time');
    check(receiptDateTime($config, new DateTimeImmutable('2026-07-20T22:42:00Z')) === '07/20/26 6:42 PM',
        'Eastern daylight time');
    check(posterLabel($config, ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_X_FORWARDED_FOR' => '1.1.1.1',
        'HTTP_USER_AGENT' => 'Windows']) === '192.0.2.10 - PC', 'Peer IP fallback; ignores spoofed forwarded header');
    $proxyRequest = ['REMOTE_ADDR' => '172.17.0.1',
        'HTTP_CF_CONNECTING_IP' => '198.51.100.23', 'HTTP_USER_AGENT' => 'Android Linux'];
    check(receiptClientIp($config, $proxyRequest) === '172.17.0.1', 'Ignore untrusted Cloudflare header');
    $trustedConfig = $config;
    $trustedConfig['trusted_proxy_ips'] = ['172.17.0.1', '2001:db8::1'];
    check(receiptClientIp($trustedConfig, $proxyRequest) === '198.51.100.23', 'Use Cloudflare visitor IP from trusted peer');
    check(posterLabel($trustedConfig, $proxyRequest) === '198.51.100.23 - Android', 'Use visitor IP for receipt attribution');
    check(receiptClientIp($trustedConfig, ['REMOTE_ADDR' => '172.17.0.1',
        'HTTP_CF_CONNECTING_IP' => '198.51.100.23, 192.0.2.9']) === '172.17.0.1', 'Reject multiple IP values');
    check(receiptClientIp($trustedConfig, ['REMOTE_ADDR' => '172.17.0.1',
        'HTTP_CF_CONNECTING_IP' => 'not an address']) === '172.17.0.1', 'Reject invalid header IP');
    check(receiptClientIp($trustedConfig, ['REMOTE_ADDR' => '172.17.0.1']) === '172.17.0.1', 'Missing header falls back to peer');
    check(receiptClientIp($trustedConfig, ['REMOTE_ADDR' => '2001:0db8:0:0:0:0:0:1',
        'HTTP_CF_CONNECTING_IP' => '2001:db8::2']) === '2001:db8::2', 'Trusted and visitor IPv6 support');
    $loopbackRequest = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_CF_CONNECTING_IP' => '198.51.100.23'];
    check(receiptClientIp($config, $loopbackRequest) === '127.0.0.1', 'Loopback is untrusted by default');
    $loopbackConfig = $config;
    $loopbackConfig['trusted_proxy_ips'] = ['127.0.0.1'];
    check(receiptClientIp($loopbackConfig, $loopbackRequest) === '198.51.100.23', 'Explicitly trusted loopback proxy');
    check(receiptClientIp($trustedConfig, ['REMOTE_ADDR' => '192.0.2.99',
        'HTTP_CF_CONNECTING_IP' => '198.51.100.23']) === '192.0.2.99', 'Unlisted peer cannot override its IP');
    check(cleanReceiptMessage("hello\r\n\x1bworld", $config) === "hello\nworld", 'Remove ESC/POS control bytes');
    check(cleanReceiptMessage('', $config) === '', 'Empty message permitted for image-only printing');
    rejects(fn() => cleanReceiptMessage(str_repeat('a', 501), $config), 'Text length limit');
    rejects(fn() => imageMode('invalid', $config), 'Reject invalid processing mode');

    $source = imagecreatetruecolor(128, 64);
    imagefill($source, 0, 0, 0xffffff);
    imagefilledrectangle($source, 0, 0, 63, 63, 0x000000);
    $pngPath = $dir . '/source.png';
    imagepng($source, $pngPath);
    $result = processReceiptImage($pngPath, 'threshold', $config);
    check(imagesx($result) === 64 && imagesy($result) === 32, 'PNG downscale preserves ratio');
    check((imagecolorat($result, 0, 0) & 0xffffff) === 0
        && (imagecolorat($result, 63, 0) & 0xffffff) === 0xffffff, 'Threshold outputs black and white');

    $gray = imagecreatetruecolor(32, 32);
    imagefill($gray, 0, 0, 0x808080);
    $dithered = monochromeReceiptImage($gray, 'dither');
    $black = 0;
    for ($y = 0; $y < 32; $y++) {
        for ($x = 0; $x < 32; $x++) {
            $rgb = imagecolorat($dithered, $x, $y) & 0xffffff;
            if ($rgb !== 0 && $rgb !== 0xffffff) {
                throw new RuntimeException('Dither output contains a non-binary pixel.');
            }
            $black += (int) ($rgb === 0);
        }
    }
    check($black > 100 && $black < 900, 'Dithering produces mixed binary pixels for gray');

    $transparent = imagecreatetruecolor(8, 8);
    imagealphablending($transparent, false);
    imagesavealpha($transparent, true);
    imagefill($transparent, 0, 0, imagecolorallocatealpha($transparent, 0, 0, 0, 127));
    $alphaPath = $dir . '/alpha.png';
    imagepng($transparent, $alphaPath);
    $flat = processReceiptImage($alphaPath, 'threshold', $config);
    check((imagecolorat($flat, 0, 0) & 0xffffff) === 0xffffff, 'PNG transparency becomes white');

    $jpegPath = $dir . '/source.jpg';
    imagejpeg($source, $jpegPath, 95);
    $jpeg = file_get_contents($jpegPath);
    $app1 = "Exif\0\0" . tiffFixture(6);
    $orientedJpeg = $dir . '/oriented.jpg';
    file_put_contents($orientedJpeg, substr($jpeg, 0, 2) . "\xff\xe1"
        . pack('n', strlen($app1) + 2) . $app1 . substr($jpeg, 2));
    $rotated = processReceiptImage($orientedJpeg, 'threshold', $config);
    check(imagesx($rotated) === 64 && imagesy($rotated) === 128, 'JPEG EXIF orientation before fitting');
    check((imagecolorat($rotated, 10, 10) & 0xffffff) === 0
        && (imagecolorat($rotated, 10, 110) & 0xffffff) === 0xffffff, 'Orientation 6 rotates clockwise');

    $png = file_get_contents($pngPath);
    $chunk = 'eXIf' . tiffFixture(8);
    $orientedPng = $dir . '/oriented.png';
    file_put_contents($orientedPng, substr($png, 0, 33) . pack('N', strlen($chunk) - 4)
        . $chunk . pack('N', crc32($chunk)) . substr($png, 33));
    $rotatedPng = processReceiptImage($orientedPng, 'threshold', $config);
    check(imagesx($rotatedPng) === 64 && imagesy($rotatedPng) === 128, 'PNG eXIf orientation');
    check((imagecolorat($rotatedPng, 10, 10) & 0xffffff) === 0xffffff
        && (imagecolorat($rotatedPng, 10, 110) & 0xffffff) === 0, 'Orientation 8 rotates anticlockwise');

    $bad = $dir . '/fake.png';
    file_put_contents($bad, 'not an image');
    rejects(fn() => processReceiptImage($bad, 'dither', $config), 'Reject non-image content');
    $smallLimit = $config;
    $smallLimit['source_max_pixels'] = 100;
    rejects(fn() => processReceiptImage($pngPath, 'dither', $smallLimit), 'Reject oversized image dimensions');

    $tall = imagecreatetruecolor(64, 300);
    imagefill($tall, 0, 0, 0x000000);
    $bandDir = $dir . '/bands';
    mkdir($bandDir, 0700);
    $bands = prepareReceiptBands($tall, $bandDir);
    check(count($bands) === 2, 'Split long image into printer-safe raster bands');
    foreach (['graphics', 'bitImage', 'bitImageColumnFormat'] as $command) {
        $config['image_command'] = $command;
        $rawPath = $dir . '/' . $command . '.bin';
        $printer = new Printer(new FilePrintConnector($rawPath));
        try {
            writeReceipt($printer, 'Hello Stage 2', $bands, 'test.lan - PC', $config);
        } finally {
            $printer->close();
        }
        $raw = file_get_contents($rawPath);
        check(is_string($raw) && strlen($raw) > 100
            && str_contains($raw, 'Hello Stage 2')
            && str_contains($raw, 'From: test.lan - PC'), 'ESC/POS output and sender footer: ' . $command);
    }

    // Test the other two content combinations without contacting hardware.
    $config['image_command'] = 'graphics';
    foreach ([['Text only', []], ['', $bands]] as $index => [$text, $items]) {
        $rawPath = $dir . '/combo-' . $index . '.bin';
        $printer = new Printer(new FilePrintConnector($rawPath));
        try {
            writeReceipt($printer, $text, $items, 'test.lan - Android', $config);
        } finally {
            $printer->close();
        }
        $raw = file_get_contents($rawPath);
        check(is_string($raw) && str_contains($raw, 'test.lan - Android'),
            $index === 0 ? 'Text-only receipt' : 'Image-only receipt');
        $hasTimestamp = preg_match('/[0-9]{2}\/[0-9]{2}\/[0-9]{2} [0-9]{1,2}:[0-9]{2} [AP]M/',
            $raw, $timestampMatch, PREG_OFFSET_CAPTURE);
        check($hasTimestamp === 1 && $timestampMatch[0][1] > strpos($raw, 'test.lan - Android'),
            'Short timestamp follows sender footer');
    }

    // Verify that date/time and sender attribution can be switched independently.
    foreach ([true, false] as $enabled) {
        $footerConfig = $config;
        $footerConfig['print_poster'] = false;
        $footerConfig['print_datetime'] = $enabled;
        $rawPath = $dir . '/footer-' . (int) $enabled . '.bin';
        $printer = new Printer(new FilePrintConnector($rawPath));
        try {
            writeReceipt($printer, 'Footer test', [], 'should-not-print', $footerConfig);
        } finally {
            $printer->close();
        }
        $raw = file_get_contents($rawPath);
        check(!str_contains($raw, 'should-not-print'), 'Sender footer disabled');
        check((preg_match('/[0-9]{2}\/[0-9]{2}\/[0-9]{2} [0-9]{1,2}:[0-9]{2} [AP]M/', $raw) === 1) === $enabled,
            $enabled ? 'Date/time independent of sender footer' : 'Date/time disabled');
    }

    removeReceiptImageFiles($bandDir);
    check(!is_dir($bandDir), 'Temporary processed PNG band files removed');
    echo "All Stage 2 smoke tests passed.\n";
} finally {
    // Test fixtures never persist in the Docker image.
    if (is_dir($dir . '/bands')) {
        removeReceiptImageFiles($dir . '/bands');
    }
    foreach (glob($dir . '/*') ?: [] as $path) {
        if (is_file($path)) {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

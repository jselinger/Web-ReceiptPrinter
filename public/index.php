<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$config = require $root . '/config.php';
require_once $root . '/lib/image.php';
require_once $root . '/lib/receipt.php';

session_start([
    'cookie_httponly' => true,
    'cookie_samesite' => 'Strict',
    'cookie_secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'use_strict_mode' => true,
]);

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' blob:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

function escape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($_POST === [] && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        http_response_code(413);
        header('Content-Type: text/plain; charset=UTF-8');
        exit('Upload is too large or invalid. Use a JPEG or PNG within the configured size limit.');
    }

    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['csrf_token'], $token)) {
        http_response_code(400);
        header('Content-Type: text/plain; charset=UTF-8');
        exit('Invalid or expired form. Reload the page and try again.');
    }

    $action = $_POST['action'] ?? 'print';
    $upload = $_FILES['image'] ?? null;

    if ($action === 'preview') {
        // Preview never opens the printer or consumes the print token.
        session_write_close();
        try {
            $path = uploadedImagePath($upload, $config);
            if ($path === null) {
                throw new ReceiptInputException('Choose a JPEG or PNG image first.');
            }
            $mode = imageMode($_POST['image_mode'] ?? null, $config);
            $processed = processReceiptImage($path, $mode, $config);
            header('Content-Type: image/png');
            imagepng($processed);
            unset($processed);
        } catch (ReceiptInputException $e) {
            http_response_code(422);
            header('Content-Type: text/plain; charset=UTF-8');
            echo $e->getMessage();
        } catch (Throwable $e) {
            error_log('Web-ReceiptPrinter preview error: ' . $e->getMessage());
            http_response_code(500);
            header('Content-Type: text/plain; charset=UTF-8');
            echo 'Preview failed: ' . $e->getMessage();
        } finally {
            cleanupUpload($upload);
        }
        exit;
    }

    if ($action !== 'print') {
        http_response_code(400);
        exit('Invalid action.');
    }

    // Consume the token before any print operation. Normal refresh is GET-only.
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    $success = false;
    $message = '';
    $mode = imageMode(null, $config);
    $hadImage = is_array($upload) && ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
    try {
        $message = cleanReceiptMessage($_POST['message'] ?? '', $config);
        $mode = imageMode($_POST['image_mode'] ?? null, $config);
        $path = uploadedImagePath($upload, $config);

        if ($message === '' && $path === null) {
            throw new ReceiptInputException('Enter a message, choose an image, or both.');
        }
        $processed = $path === null ? null : processReceiptImage($path, $mode, $config);

        printReceipt($message, $processed, $config, [
            'browser_max_touch_points' => $_POST['browser_max_touch_points'] ?? null,
        ]);
        unset($processed);
        $success = true;
        $status = 'Receipt sent to printer.';
    } catch (ReceiptInputException $e) {
        $status = $e->getMessage();
    } catch (Throwable $e) {
        error_log('Web-ReceiptPrinter print error: ' . $e->getMessage());
        $status = 'Print not confirmed: ' . $e->getMessage()
            . ' Check the printer before retrying.';
    } finally {
        cleanupUpload($upload);
    }

    $_SESSION['flash'] = [
        'success' => $success,
        'status' => $status,
        'message' => $success ? '' : $message,
        'mode' => $mode,
        'reselect' => !$success && $hadImage,
    ];
    header('Location: ./', true, 303);
    exit;
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$mode = $flash['mode'] ?? imageMode(null, $config);
$target = $config['connection'] === 'usb'
    ? $config['device'] : $config['host'] . ':' . $config['port'];
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Web-ReceiptPrinter</title>
    <link rel="stylesheet" href="style.css">
    <script src="app.js?v=<?= escape($config['version']) ?>" defer></script>
</head>
<body>
<main>
    <header class="header">
        <div>
            <h1>Web-ReceiptPrinter</h1>
            <p class="target"><?= escape(strtoupper($config['connection'])) ?> · <?= escape($target) ?></p>
        </div>
        <span class="version">v<?= escape($config['version']) ?></span>
    </header>

    <?php if ($flash !== null): ?>
        <div class="status <?= $flash['success'] ? 'ok' : 'error' ?>" role="status">
            <?= escape($flash['status']) ?>
            <?php if ($flash['reselect']): ?>
                <div>Select your image again if you want to retry.</div>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <form id="receipt-form" method="post" enctype="multipart/form-data"
          data-max-bytes="<?= (int) $config['image_max_mb'] * 1024 * 1024 ?>"
          data-print-width="<?= (int) $config['image_width'] ?>">
        <input type="hidden" name="csrf_token" value="<?= escape($_SESSION['csrf_token']) ?>">
        <input type="hidden" name="action" value="print">
        <input type="hidden" name="browser_max_touch_points" id="browser-max-touch-points" value="">
        <div class="layout">
            <section class="fields">
                <label for="message">Message <span class="optional">(optional)</span></label>
                <textarea id="message" name="message" maxlength="<?= (int) $config['max_chars'] ?>"
                          placeholder="Enter a message to print..."><?= escape($flash['message'] ?? '') ?></textarea>
                <div class="help count"><span id="char-count">0</span> / <?= (int) $config['max_chars'] ?></div>

                <label for="image">Image <span class="optional">(optional)</span></label>
                <div class="upload">
                    <input type="file" id="image" name="image" accept="image/jpeg,image/png,.jpg,.jpeg,.png">
                    <p class="help">JPEG or PNG · up to <?= (int) $config['image_max_mb'] ?> MB</p>
                    <button type="button" class="secondary" id="remove-image" hidden>Remove image</button>
                </div>

                <label for="image-mode">Image processing</label>
                <select name="image_mode" id="image-mode">
                    <option value="dither" <?= $mode === 'dither' ? 'selected' : '' ?>>Dithering (photos)</option>
                    <option value="threshold" <?= $mode === 'threshold' ? 'selected' : '' ?>>Black &amp; white (logos)</option>
                </select>
                <p class="help">Fit to <?= (int) $config['image_width'] ?> printer dots; preserve proportions.</p>
                <div class="status error" id="form-error" role="alert" hidden></div>
                <button type="submit" id="print-button" class="primary">Print Receipt</button>
                <noscript><p class="help">JavaScript is disabled. Printing works, but live preview is unavailable.</p></noscript>
            </section>

            <section aria-labelledby="preview-title" class="preview-panel">
                <div class="preview-head">
                    <h2 id="preview-title">Print preview</h2>
                    <span id="preview-dimensions" class="help"></span>
                </div>
                <div class="paper-wrap">
                    <div class="paper">
                        <div id="preview-text" class="preview-text" hidden></div>
                        <img id="preview-image" alt="Processed monochrome image" hidden>
                        <p id="empty-preview" class="preview-empty">Add a message or image.</p>
                        <?php if ($config['print_poster'] || $config['print_datetime']): ?>
                            <div class="preview-footer">
                                <?php if ($config['print_poster']): ?>
                                    <div>From: hostname or IP - <span id="preview-device"
                                        data-touch-device="<?= escape(detectDevice($_SERVER, ['browser_max_touch_points' => '5'])) ?>"><?= escape(detectDevice()) ?></span></div>
                                <?php endif; ?>
                                <?php if ($config['print_datetime']): ?>
                                    <div><?= escape(receiptDateTime($config)) ?></div>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
                <p id="preview-status" class="help" role="status" aria-live="polite">Image preview uses the same processing as printing.</p>
                <button type="button" id="refresh-preview" class="secondary" hidden>Refresh image preview</button>
            </section>
        </div>
    </form>
    <?php if ($config['print_poster']): ?>
        <p class="privacy">The receipt includes the sender’s <?= $config['reverse_dns'] ? 'reverse-DNS hostname (or IP address)' : 'IP address' ?> and browser-reported device type.</p>
    <?php endif; ?>
</main>
</body>
</html>

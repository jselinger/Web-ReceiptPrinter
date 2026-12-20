<?php
declare(strict_types=1);

use Mike42\Escpos\Printer;
use Mike42\Escpos\PrintConnectors\FilePrintConnector;
use Mike42\Escpos\PrintConnectors\NetworkPrintConnector;

$config = require dirname(__DIR__) . '/config.php';

session_start([
    'cookie_httponly' => true,
    'cookie_samesite' => 'Strict',
    'use_strict_mode' => true,
]);

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function escape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function printMessage(string $message, array $config): void
{
    $autoload = dirname(__DIR__) . '/vendor/autoload.php';

    if (!is_file($autoload)) {
        throw new RuntimeException(
            'Printer library is missing. Run composer install in the project folder.'
        );
    }

    require_once $autoload;

    // Prevent separate web requests from writing to the same printer together.
    $lock = fopen(sys_get_temp_dir() . '/receipt-stage1.lock', 'c');

    if ($lock === false) {
        throw new RuntimeException('Could not open the print lock file.');
    }

    try {
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('The printer is busy. Please try again shortly.');
        }

        switch ($config['connection']) {
            case 'usb':
                if (!file_exists($config['device'])) {
                    throw new RuntimeException(
                        'Printer device not found: ' . $config['device']
                    );
                }

                if (!is_writable($config['device'])) {
                    throw new RuntimeException(
                        'PHP does not have write access to: ' . $config['device']
                    );
                }

                $connector = new FilePrintConnector($config['device']);
                break;

            case 'network':
                if ($config['port'] < 1 || $config['port'] > 65535) {
                    throw new RuntimeException('Invalid printer TCP port.');
                }

                $connector = new NetworkPrintConnector(
                    $config['host'],
                    $config['port']
                );
                break;

            default:
                throw new RuntimeException('Invalid printer connection in config.php.');
        }

        $printer = new Printer($connector);

        try {
            $printer->text($message . "\n");

            if ($config['auto_cut']) {
                $printer->cut();
            } else {
                $printer->feed(3);
            }
        } finally {
            $printer->close();
        }
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';

    if (!is_string($token) || !hash_equals($_SESSION['csrf_token'], $token)) {
        http_response_code(400);
        exit('Invalid or expired form. Please return to the form and try again.');
    }

    // A submitted form token cannot be used a second time.
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

    $raw = $_POST['message'] ?? '';
    $message = '';
    $success = false;

    try {
        if (!is_string($raw) || strlen($raw) > 2000 || !preg_match('//u', $raw)) {
            throw new RuntimeException('Please enter a valid message of up to 500 characters.');
        }

        // Accept plain text only. Normalize newlines and strip ESC/POS control bytes.
        $message = str_replace(["\r\n", "\r"], "\n", $raw);
        $message = trim((string) preg_replace('/[\x00-\x09\x0B-\x1F\x7F-\x9F]/u', '', $message));
        $length = preg_match_all('/./us', $message);

        if ($message === '' || $length === false || $length > $config['max_chars']) {
            throw new RuntimeException('Enter a message of 1–500 characters.');
        }

        printMessage($message, $config);
        $success = true;
        $status = 'Message sent to the printer.';
    } catch (Throwable $e) {
        error_log('Receipt Stage 1: ' . $e->getMessage());
        $status = 'Print not confirmed: ' . $e->getMessage();
    }

    $_SESSION['flash'] = [
        'success' => $success,
        'status'  => $status,
        'message' => $success ? '' : $message,
    ];

    // Redirect to GET so refreshing the result cannot repeat the print.
    header('Location: ./', true, 303);
    exit;
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$target = $config['connection'] === 'usb'
    ? $config['device']
    : $config['host'] . ':' . $config['port'];
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Receipt Printer Test</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; padding: 32px 16px; background: #f3f5f7; color: #18212b; font: 16px/1.5 system-ui, sans-serif; }
        main { max-width: 540px; margin: 32px auto; background: white; border: 1px solid #dbe1e7; border-radius: 12px; padding: 28px; }
        h1 { margin: 0 0 5px; font-size: 1.55rem; }
        .target { margin: 0 0 22px; font-size: .9rem; color: #526274; overflow-wrap: anywhere; }
        label { display: block; font-weight: 600; margin-bottom: 8px; }
        textarea { width: 100%; min-height: 150px; resize: vertical; padding: 12px; border: 1px solid #a9b5c2; border-radius: 7px; font: inherit; }
        textarea:focus, button:focus-visible { outline: 3px solid #87baff; outline-offset: 2px; }
        .help { margin: 4px 0 18px; text-align: right; color: #526274; font-size: .85rem; }
        button { width: 100%; border: 0; border-radius: 7px; background: #135bc3; color: white; padding: 13px; font: 600 1rem system-ui, sans-serif; cursor: pointer; }
        button:hover { background: #0d469b; }
        button:disabled { opacity: .6; cursor: wait; }
        .status { padding: 12px; border-radius: 7px; margin: 0 0 20px; overflow-wrap: anywhere; }
        .ok { background: #e5f5ea; color: #18572d; }
        .error { background: #ffeded; color: #8f2020; }
    </style>
</head>
<body>
    <main>
        <h1>Receipt Printer Test</h1>
        <p class="target">Printer: <?= escape(strtoupper($config['connection'])) ?> · <?= escape($target) ?></p>

        <?php if ($flash !== null): ?>
            <div role="status" class="status <?= $flash['success'] ? 'ok' : 'error' ?>">
                <?= escape($flash['status']) ?>
            </div>
        <?php endif; ?>

        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= escape($_SESSION['csrf_token']) ?>">
            <label for="message">Message</label>
            <textarea id="message" name="message" maxlength="<?= (int) $config['max_chars'] ?>" required placeholder="Enter a message to print..."><?= escape($flash['message'] ?? '') ?></textarea>
            <p class="help">Maximum <?= (int) $config['max_chars'] ?> characters</p>
            <button type="submit">Print Receipt</button>
        </form>
    </main>
    <script>
        document.querySelector('form').addEventListener('submit', function () {
            const button = this.querySelector('button');
            button.disabled = true;
            button.textContent = 'Sending to printer…';
        });
    </script>
</body>
</html>

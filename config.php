<?php
declare(strict_types=1);

// Edit these defaults for a non-Docker install.
// Docker environment variables override them.
function receiptEnv(string $name, string $default): string
{
    $value = getenv($name);
    return $value === false || $value === '' ? $default : $value;
}

function receiptInt(string $name, int $default, int $min, int $max): int
{
    $value = filter_var(receiptEnv($name, (string) $default), FILTER_VALIDATE_INT);
    return $value === false ? $default : max($min, min($max, $value));
}

function receiptBool(string $name, bool $default): bool
{
    return filter_var(
        receiptEnv($name, $default ? 'true' : 'false'),
        FILTER_VALIDATE_BOOLEAN,
        FILTER_NULL_ON_FAILURE
    ) ?? $default;
}

return [
    'version'          => '1.1.2',
    'connection'       => strtolower(receiptEnv('PRINTER_CONNECTION', 'usb')),
    'device'           => receiptEnv('PRINTER_DEVICE', '/dev/usb/lp0'),
    'host'             => receiptEnv('PRINTER_HOST', '192.168.1.100'),
    'port'             => receiptInt('PRINTER_PORT', 9100, 1, 65535),
    'auto_cut'         => receiptBool('PRINTER_CUT', true),
    'max_chars'        => 500,
    'image_width'      => receiptInt('PRINTER_IMAGE_WIDTH', 576, 8, 1024),
    'image_max_height' => receiptInt('PRINTER_IMAGE_MAX_HEIGHT', 2000, 1, 3000),
    // PHP container upload_max_filesize is 5M; never exceed it here.
    'image_max_mb'     => receiptInt('PRINTER_IMAGE_MAX_MB', 5, 1, 5),
    'source_max_edge'  => 8000,
    'source_max_pixels'=> 20_000_000,
    'image_mode'       => receiptEnv('PRINTER_IMAGE_MODE', 'dither'),
    'image_command'    => receiptEnv('PRINTER_IMAGE_COMMAND', 'graphics'),
    'print_poster'     => receiptBool('PRINTER_PRINT_POSTER', true),
    'reverse_dns'      => receiptBool('PRINTER_REVERSE_DNS', true),
    'print_datetime'   => receiptBool('PRINTER_PRINT_DATETIME', true),
    'timezone'         => receiptEnv('PRINTER_TIMEZONE', 'America/New_York'),
    'datetime_format'  => receiptEnv('PRINTER_DATETIME_FORMAT', 'm/d/y g:i A'),
    // Comma-separated exact IPs of trusted HTTP proxies. Empty = no trust.
    'trusted_proxy_ips' => array_map('trim', explode(',', receiptEnv('PRINTER_TRUSTED_PROXY_IPS', ''))),
];

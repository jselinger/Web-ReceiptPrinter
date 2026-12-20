<?php

// Change these defaults for a non-Docker installation.
// Docker environment variables override these values.
return [
    'connection' => getenv('PRINTER_CONNECTION') ?: 'usb',
    'device'     => getenv('PRINTER_DEVICE') ?: '/dev/usb/lp0',
    'host'       => getenv('PRINTER_HOST') ?: '192.168.1.100',
    'port'       => (int) (getenv('PRINTER_PORT') ?: 9100),
    'auto_cut'   => filter_var(
        getenv('PRINTER_CUT') === false ? 'true' : getenv('PRINTER_CUT'),
        FILTER_VALIDATE_BOOLEAN
    ),
    'max_chars'  => 500,
];

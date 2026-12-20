<?php
declare(strict_types=1);

final class ReceiptInputException extends RuntimeException {}

function imageMode(mixed $mode, array $config): string
{
    $default = in_array($config['image_mode'], ['threshold', 'dither'], true)
        ? $config['image_mode'] : 'dither';
    if ($mode === null) {
        return $default;
    }
    if (!is_string($mode) || !in_array($mode, ['threshold', 'dither'], true)) {
        throw new ReceiptInputException('Select a valid image processing mode.');
    }
    return $mode;
}

function uploadedImagePath(mixed $file, array $config): ?string
{
    if ($file === null) {
        return null;
    }
    if (!is_array($file) || !isset($file['error']) || !is_int($file['error'])) {
        throw new ReceiptInputException('Invalid image upload.');
    }
    if ($file['error'] === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if (in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
        throw new ReceiptInputException('Image exceeds the upload size limit.');
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        throw new ReceiptInputException('Image upload failed. Please select the file again.');
    }
    $path = $file['tmp_name'] ?? null;
    if (!is_string($path) || !is_uploaded_file($path)) {
        throw new ReceiptInputException('Invalid uploaded file.');
    }
    return $path;
}

function cleanupUpload(mixed $file): void
{
    if (is_array($file) && is_string($file['tmp_name'] ?? null)
        && is_uploaded_file($file['tmp_name'])) {
        @unlink($file['tmp_name']);
    }
}

function inspectReceiptImage(string $path, array $config): array
{
    if (!extension_loaded('gd') || !extension_loaded('fileinfo') || !extension_loaded('exif')) {
        throw new RuntimeException('PHP GD, Fileinfo and EXIF extensions are required.');
    }

    $size = @filesize($path);
    if ($size === false || $size < 1 || $size > $config['image_max_mb'] * 1024 * 1024) {
        throw new ReceiptInputException('Image must be no larger than ' . $config['image_max_mb'] . ' MB.');
    }

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
    $info = @getimagesize($path);
    $allowed = [
        IMAGETYPE_JPEG => 'image/jpeg',
        IMAGETYPE_PNG  => 'image/png',
    ];
    if ($info === false || !isset($allowed[$info[2]]) || $mime !== $allowed[$info[2]]) {
        throw new ReceiptInputException('Only valid JPEG and PNG images are supported.');
    }

    [$width, $height] = $info;
    if ($width < 1 || $height < 1
        || $width > $config['source_max_edge'] || $height > $config['source_max_edge']
        || $width > intdiv($config['source_max_pixels'], $height)) {
        throw new ReceiptInputException('Image dimensions are too large. Maximum: '
            . $config['source_max_edge'] . ' pixels per side and '
            . number_format($config['source_max_pixels'] / 1_000_000) . ' megapixels.');
    }

    return [$width, $height, $info[2]];
}

// EXIF tag 0x0112 in a TIFF IFD0 block, used by PNG eXIf chunks.
// Read only the orientation; no unbounded offset traversal or metadata retention.
function tiffOrientation(string $data): int
{
    if (strlen($data) < 8) {
        return 1;
    }
    $order = substr($data, 0, 2);
    if ($order !== 'II' && $order !== 'MM') {
        return 1;
    }
    $short = $order === 'II' ? 'v' : 'n';
    $long  = $order === 'II' ? 'V' : 'N';
    if (unpack($short, substr($data, 2, 2))[1] !== 42) {
        return 1;
    }
    $offset = unpack($long, substr($data, 4, 4))[1];
    if ($offset < 8 || $offset > strlen($data) - 2) {
        return 1;
    }
    $count = unpack($short, substr($data, $offset, 2))[1];
    $start = $offset + 2;
    $count = min($count, intdiv(strlen($data) - $start, 12));
    for ($i = 0; $i < $count; $i++) {
        $entry = substr($data, $start + $i * 12, 12);
        $tag = unpack($short, substr($entry, 0, 2))[1];
        $type = unpack($short, substr($entry, 2, 2))[1];
        $number = unpack($long, substr($entry, 4, 4))[1];
        if ($tag === 0x0112 && $type === 3 && $number === 1) {
            $value = unpack($short, substr($entry, 8, 2))[1];
            return ($value >= 1 && $value <= 8) ? $value : 1;
        }
    }
    return 1;
}

function pngOrientation(string $path): int
{
    // The file has already passed the upload byte limit and PNG type checks.
    $data = @file_get_contents($path);
    if ($data === false || substr($data, 0, 8) !== "\x89PNG\r\n\x1a\n") {
        return 1;
    }
    $total = strlen($data);
    for ($offset = 8; $offset <= $total - 12;) {
        $length = unpack('N', substr($data, $offset, 4))[1];
        if ($length > $total - $offset - 12) {
            return 1;
        }
        $type = substr($data, $offset + 4, 4);
        if ($type === 'eXIf') {
            return tiffOrientation(substr($data, $offset + 8, $length));
        }
        if ($type === 'IEND') {
            break;
        }
        $offset += $length + 12;
    }
    return 1;
}

function sourceOrientation(string $path, int $type): int
{
    if ($type === IMAGETYPE_PNG) {
        return pngOrientation($path);
    }
    // Many phone JPEGs store rotation in EXIF rather than in their pixels.
    $exif = @exif_read_data($path, 'IFD0', true, false);
    $orientation = (int) ($exif['IFD0']['Orientation'] ?? 1);
    return ($orientation >= 1 && $orientation <= 8) ? $orientation : 1;
}

function orientReceiptImage(GdImage $image, int $orientation): GdImage
{
    // The source has already been reduced to receipt dimensions.
    if (in_array($orientation, [2, 5, 7], true)) {
        imageflip($image, IMG_FLIP_HORIZONTAL);
    } elseif ($orientation === 4) {
        imageflip($image, IMG_FLIP_VERTICAL);
    }

    $angle = match ($orientation) {
        3 => 180,
        5, 8 => 90,
        6, 7 => -90,
        default => 0,
    };
    if ($angle === 0) {
        return $image;
    }

    $rotated = imagerotate($image, $angle, 0xffffff);
    if ($rotated === false) {
        throw new RuntimeException('Unable to rotate image.');
    }
    return $rotated;
}

function monochromeReceiptImage(GdImage $image, string $mode): GdImage
{
    $width = imagesx($image);
    $height = imagesy($image);
    $dither = $mode === 'dither';
    // Floyd–Steinberg diffusion uses two rows of error values, not a full
    // image-sized PHP array. The one-bit result is shared by preview and print.
    $errors = array_fill(0, $width + 2, 0.0);
    $next = $errors;
    for ($y = 0; $y < $height; $y++) {
        for ($x = 0; $x < $width; $x++) {
            $rgb = imagecolorat($image, $x, $y);
            $r = ($rgb >> 16) & 255;
            $g = ($rgb >> 8) & 255;
            $b = $rgb & 255;
            $value = 0.299 * $r + 0.587 * $g + 0.114 * $b;
            if ($dither) {
                $value = max(0.0, min(255.0, $value + $errors[$x + 1]));
            }
            $level = $value < 128 ? 0 : 255;
            imagesetpixel($image, $x, $y, $level === 0 ? 0x000000 : 0xffffff);
            if ($dither) {
                $error = $value - $level;
                $errors[$x + 2] += $error * 7 / 16;
                $next[$x]       += $error * 3 / 16;
                $next[$x + 1]   += $error * 5 / 16;
                $next[$x + 2]   += $error / 16;
            }
        }
        if ($dither) {
            $errors = $next;
            $next = array_fill(0, $width + 2, 0.0);
        }
    }
    return $image;
}

function processReceiptImage(string $path, string $mode, array $config): GdImage
{
    $mode = imageMode($mode, $config);
    [$width, $height, $type] = inspectReceiptImage($path, $config);
    $orientation = sourceOrientation($path, $type);
    $swap = $orientation >= 5;
    $outWidth = $swap ? $height : $width;
    $outHeight = $swap ? $width : $height;

    // Fit both axes without stretching or enlarging smaller images.
    $scale = min(1.0, $config['image_width'] / $outWidth,
        $config['image_max_height'] / $outHeight);
    $scaledWidth = max(1, (int) floor($width * $scale));
    $scaledHeight = max(1, (int) floor($height * $scale));

    $source = $type === IMAGETYPE_JPEG
        ? @imagecreatefromjpeg($path) : @imagecreatefrompng($path);
    if ($source === false) {
        throw new ReceiptInputException('Cannot decode the image. It may be damaged.');
    }

    $scaled = imagecreatetruecolor($scaledWidth, $scaledHeight);
    if ($scaled === false) {
        throw new RuntimeException('Unable to allocate resized image.');
    }
    // Blend transparent PNG pixels onto white paper before monochrome conversion.
    imagefill($scaled, 0, 0, 0xffffff);
    imagealphablending($scaled, true);
    if (!imagecopyresampled($scaled, $source, 0, 0, 0, 0,
        $scaledWidth, $scaledHeight, $width, $height)) {
        throw new RuntimeException('Image resize failed.');
    }
    unset($source);
    $scaled = orientReceiptImage($scaled, $orientation);
    return monochromeReceiptImage($scaled, $mode);
}

# Web-ReceiptPrinter

Stage 2 · v1.1.0

A standalone PHP form for sending plain text, JPEG/PNG images, or both to an ESC/POS receipt printer. Reuses the independent mike42/escpos-php library. No Laravel, database, permanent image storage or JavaScript build system.

- Project: https://github.com/jselinger/Web-ReceiptPrinter
- Docker image: https://hub.docker.com/r/jselinger/web-receiptprinter

## Upgrade from Stage 1

Copy the contents of this upgrade folder into the **root** of your existing GitHub checkout, preserving the repository's existing LICENSE and .github/workflows directory. These are intentionally not overwritten by the update package. Commit the changes and push to main. Your existing multi-architecture GitHub Actions workflow should build and publish both linux/amd64 and linux/arm64 to Docker Hub.

The Dockerfile installs GD (including JPEG/PNG support) and EXIF, and runs PHP lint plus hardware-free smoke tests as part of each build. The version is defined in config.php. Wait for the workflow to succeed before pulling the new image.

## Portainer — deploy published image

After the new image is published, create or update a **Docker standalone** stack using the repository
https://github.com/jselinger/Web-ReceiptPrinter, branch refs/heads/main, Compose path docker-compose.yml.

The included docker-compose.yml uses the published image, maps /dev/usb/lp0 to the same path in the container and serves HTTP on port 8080 on all interfaces. Redeploy the existing stack and explicitly pull the updated image. For a standalone container, enable the device under Advanced container settings / Runtime & Resources / Devices, then recreate the container using the new image.

For Ethernet printing, remove the devices section, set PRINTER_CONNECTION to network and enter the printer's actual PRINTER_HOST and PRINTER_PORT (typically 9100). A USB device must exist on the Docker host when the USB stack is deployed.

Open http://YOUR-DOCKER-HOST-IP:8080/.

**LAN test only:** this version does not include account sign-in or rate limiting. Do not expose it directly to the public internet. Restrict access to trusted LAN clients. The device mapping is a deployment setting, not a Dockerfile setting.

## Configuration

The environment takes precedence over config.php. In the Portainer stack, change values in the environment section. For a local Compose build, copy .env.example to .env and edit it.

| Variable | Default | Purpose |
| --- | --- | --- |
| PRINTER_CONNECTION | usb | usb or network |
| PRINTER_DEVICE | /dev/usb/lp0 | Device path inside the container |
| PRINTER_HOST | 192.168.1.100 | Network printer IP or hostname (replace example) |
| PRINTER_PORT | 9100 | Raw TCP port |
| PRINTER_CUT | true | Set false if the printer has no cutter |
| PRINTER_IMAGE_WIDTH | 576 | Printable width in dots; commonly 384 for 58mm paper, 576 for 80mm |
| PRINTER_IMAGE_MAX_HEIGHT | 2000 | Maximum printed image height in dots |
| PRINTER_IMAGE_MAX_MB | 5 | JPEG/PNG upload limit, configurable 1–5 MB |
| PRINTER_IMAGE_MODE | dither | Default: dither or threshold |
| PRINTER_IMAGE_COMMAND | graphics | graphics, bitImage, or bitImageColumnFormat |
| PRINTER_PRINT_POSTER | true | Print a sender footer |
| PRINTER_REVERSE_DNS | true | Resolve the request peer's IP address to a PTR hostname; IP fallback |
| PRINTER_GID | 7 | Local Docker build argument: host printer group ID |
| BIND_ADDRESS | 0.0.0.0 | Local Compose build bind address |
| WEB_PORT | 8080 | Local Compose build host port |

Printer widths vary by model, even with the same paper width. Start with a small image. If the image is cropped, reduce PRINTER_IMAGE_WIDTH. If graphics are not printed, choose bitImage or bitImageColumnFormat and try again. Do not automatically retry failed jobs: the first job may have partially printed.

## Using the page

1. Type a message, select a JPEG/PNG, or do both. At least one is required.
2. Select Dithering (photographs) or Black & white (logos/text).
3. The browser uploads the selected image to the server for an actual processed PNG preview. Changing the file or mode refreshes the preview. Preview never contacts the printer. JavaScript is optional for printing but required for live preview.
4. Click Print Receipt. The server validates and deterministically reprocesses the selected file, sends text then image, prints the footer and cuts (or feeds) the paper.
5. A success response means the ESC/POS job was sent without a reported exception; it does not confirm that paper physically came out.

Images are decoded on the server, corrected for all eight EXIF orientations (JPEG and PNG eXIf), fitted within the configured width/height without stretching or upscaling, flattened to a white background, and converted to black/white. Floyd–Steinberg error diffusion simulates shades of gray. Output is split into small raster bands for printer compatibility. Some older printers may add spacing between bands; physically test the target model and adjust the image command if needed.

The preview's image uses the same processing as printing. Actual paper density, printer firmware, fonts and word wrapping can differ. The input limit is 5 MB by default, 8,000 dots per source edge and 20 megapixels total. Some large phone photos require resizing or conversion to JPEG first; HEIC and other formats are not supported.

## Sender footer and privacy

Every printed receipt includes a footer such as:

    From: desktop42.example.lan - PC

If there is no valid reverse-DNS record:

    From: 192.168.1.42 - Android

The server uses REMOTE_ADDR, not an untrusted X-Forwarded-For header. Docker networking or a reverse proxy can make REMOTE_ADDR the proxy/bridge address instead of the original browser IP. For reliable PTR results, the Docker runtime must use a DNS resolver that can resolve your LAN reverse zone. DNS may take a few seconds to time out. Set PRINTER_REVERSE_DNS=false to print just the IP, or PRINTER_PRINT_POSTER=false to disable the footer. The printed hostname is not identity verification. Device type is best-effort based on Client Hints and User-Agent; these headers are spoofable, and some iPads in desktop mode look like Macs.

The page discloses sender printing. No message database or image archive exists. The original upload is cleaned up after preview or print, and private PNG bands are deleted in a finally block, including normal error paths. Both Compose deployment methods mount /tmp as temporary RAM-backed storage. A process that is abruptly killed may bypass cleanup; the tmpfs disappears when the container stops. PHP may store the CSRF token and brief print status in its session; no image bytes are retained there.

## Build locally using Docker Compose

For USB:

    cp .env.example .env
    ls -l /dev/usb/lp*
    stat -c '%g' /dev/usb/lp0
    docker compose -f compose.yaml -f compose.usb.yaml up -d --build

Use the numeric GID from stat for PRINTER_GID if it differs from 7. The device must allow the PHP/Apache user to write to it. Change the host device if necessary, and keep container PRINTER_DEVICE consistent with the device mapping. Do not use a privileged container or globally writable device.

For Ethernet, set PRINTER_CONNECTION=network and the printer address in .env, then use:

    docker compose -f compose.yaml up -d --build

The standalone docker-compose.yml instead runs the Docker Hub image:

    docker compose -f docker-compose.yml pull
    docker compose -f docker-compose.yml up -d

## Local PHP (without Docker)

Requires PHP 8.2+, Composer and the GD (JPEG and PNG), EXIF, Fileinfo, Intl, JSON and zlib extensions.

    composer install --no-dev
    php tests/smoke.php
    php -d upload_max_filesize=5M -d post_max_size=6M -d memory_limit=256M -S 0.0.0.0:8080 -t public

For other operating-system or PHP configurations, apply the other settings from php-receipt.ini as appropriate. For a standard Apache or Nginx installation, configure the document root to public/ and copy the upload limits into your local PHP configuration. Keep config.php, lib/, tests/ and vendor/ outside the document root. The vendor directory is installed during the first Composer/Docker build, not bundled in this ZIP.

## Troubleshooting

- Permission denied: check ls -l /dev/usb/lp0 on both host and container. The prebuilt image assumes group ID 7; if the host differs, build locally with PRINTER_GID or adjust device ownership with a host udev rule. The device must permit group writes.
- Printer not found: confirm USB device and mapping, or check network connectivity and port.
- Image not printed: test a small black/white PNG first. Change PRINTER_IMAGE_COMMAND to bitImage if graphics is unsupported.
- Preview unavailable: check GD/EXIF/Fileinfo installation, image dimensions and upload limits. The supplied PHP settings permit up to 5 MB per upload.
- Sender name is an IP: the DNS resolver returned no usable PTR record. This is expected for many DHCP devices.
- Text appears but cutting fails: disable PRINTER_CUT.
- Check logs in Portainer or with docker compose logs.

## Validation

tests/smoke.php creates synthetic PNG and JPEG fixtures and checks resize, threshold and dithering, transparency, JPEG and PNG rotation, size/dimension/type validation, device detection, IP fallback, text sanitization, print modes, text/image combinations and temporary raster cleanup. ESC/POS output goes into an isolated temporary file, not a real printer. Dockerfile runs the checks on both architectures at build time. Physical printer behavior still requires testing.

The original concept was inspired by https://github.com/aschmelyun/ping-receipt. Printer library: https://github.com/mike42/escpos-php.

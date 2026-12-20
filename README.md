# Web-ReceiptPrinter

Stage 2 · v1.1.2

A standalone PHP form for sending plain text, JPEG/PNG images, or both to an ESC/POS receipt printer. Reuses the independent mike42/escpos-php library. No Laravel, database, permanent image storage or JavaScript build system.

- Project: https://github.com/jselinger/Web-ReceiptPrinter
- Docker image: https://hub.docker.com/r/jselinger/web-receiptprinter

## Upgrade from Stage 1 or 2

Copy the contents of this upgrade folder into the **root** of your existing GitHub checkout, preserving the repository's existing LICENSE and .github/workflows directory. These are intentionally not overwritten by the update package. Commit the changes and push to main. Your existing multi-architecture GitHub Actions workflow should build and publish both linux/amd64 and linux/arm64 to Docker Hub.

The v1.1.2 patch contains changed files only. Apply it over v1.1.1 (or the full v1.1.0 Stage 2 source; the patch also retains the v1.1.1 proxy changes). Keep the existing Dockerfile, lib/image.php, public/style.css, PHP configuration, and composer.json.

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
| PRINTER_REVERSE_DNS | true | Resolve the selected client IP to a PTR hostname; IP fallback |
| PRINTER_TRUSTED_PROXY_IPS | empty | Exact comma-separated trusted proxy IPs allowed to supply CF-Connecting-IP |
| PRINTER_PRINT_DATETIME | true | Print short date/time even when the sender footer is disabled |
| PRINTER_TIMEZONE | America/New_York | PHP timezone for the printed date/time, including daylight saving |
| PRINTER_DATETIME_FORMAT | m/d/y g:i A | PHP date/time format, e.g. 12/20/26 5:42 PM |
| PRINTER_DIAGNOSTIC_KEY | empty | Temporary password (at least 16 characters) for /test.php; blank disables it |
| PRINTER_GID | 7 | Local Docker build argument: host printer group ID |
| BIND_ADDRESS | 0.0.0.0 | Local Compose build bind address |
| WEB_PORT | 8080 | Local Compose build host port |

Printer widths vary by model, even with the same paper width. Start with a small image. If the image is cropped, reduce PRINTER_IMAGE_WIDTH. If graphics are not printed, choose bitImage or bitImageColumnFormat and try again. Do not automatically retry failed jobs: the first job may have partially printed.

## Using the page

1. Type a message, select a JPEG/PNG, or do both. At least one is required.
2. Select Dithering (photographs) or Black & white (logos/text).
3. The browser uploads the selected image to the server for an actual processed PNG preview. Changing the file or mode refreshes the preview. Preview never contacts the printer. JavaScript is optional for printing but required for live preview.
4. Click Print Receipt. The server validates and deterministically reprocesses the selected file, sends text then image, prints the sender and date/time footers (when enabled), then cuts (or feeds) the paper.
5. A success response means the ESC/POS job was sent without a reported exception; it does not confirm that paper physically came out.

Images are decoded on the server, corrected for all eight EXIF orientations (JPEG and PNG eXIf), fitted within the configured width/height without stretching or upscaling, flattened to a white background, and converted to black/white. Floyd–Steinberg error diffusion simulates shades of gray. Output is split into small raster bands for printer compatibility. Some older printers may add spacing between bands; physically test the target model and adjust the image command if needed.

The preview's image uses the same processing as printing. Actual paper density, printer firmware, fonts and word wrapping can differ. The input limit is 5 MB by default, 8,000 dots per source edge and 20 megapixels total. Some large phone photos require resizing or conversion to JPEG first; HEIC and other formats are not supported.

## Sender footer and privacy

By default every printed receipt includes a footer such as:

    From: desktop42.example.lan - PC
    12/20/26 5:42 PM

If there is no valid reverse-DNS record:

    From: 192.168.1.42 - Android
    12/20/26 5:42 PM

By default the server uses REMOTE_ADDR, not untrusted forwarded headers. Docker networking or a reverse proxy can make REMOTE_ADDR the proxy/bridge address instead of the original browser IP.

For Cloudflare Tunnel or a controlled Cloudflare reverse proxy, v1.1.1 can select the original visitor's IP from CF-Connecting-IP. Set PRINTER_TRUSTED_PROXY_IPS to the exact IP that the application sees for a **verified, controlled ingress proxy**. For example, if your verified local tunnel traffic arrives from 172.17.0.1:

    PRINTER_TRUSTED_PROXY_IPS=172.17.0.1

Only use that example if the address is exclusive to trusted proxy ingress, or your origin is otherwise isolated from untrusted direct requests; a Docker gateway may also represent ordinary LAN callers. If direct callers can reach the same port and appear from that same address, they could forge CF-Connecting-IP. Prefer a dedicated Docker network and a distinct, controlled proxy address, or firewall restrictions. For direct Cloudflare HTTPS origins, authenticate the Cloudflare-to-origin connection as recommended by Cloudflare. Do not blindly trust every Docker subnet or any incoming header. If the header is missing, invalid, or the peer is not allowlisted, the app falls back to REMOTE_ADDR. X-Forwarded-For is always ignored. IPv4 and IPv6 are supported. This is informational attribution, not an authentication or access-control mechanism.

Reverse DNS of an internet IP usually produces an ISP/network hostname (or no PTR record), not the person's local device hostname. For troubleshooting, temporarily set PRINTER_REVERSE_DNS=false to see the selected IP on the receipt.

Cloudflare references: https://developers.cloudflare.com/support/troubleshooting/restoring-visitor-ips/restoring-original-visitor-ips/ and https://developers.cloudflare.com/fundamentals/reference/http-headers/. For reliable PTR results, the Docker runtime must use a DNS resolver that can resolve your LAN reverse zone. DNS may take a few seconds to time out. Set PRINTER_REVERSE_DNS=false to print just the IP, or PRINTER_PRINT_POSTER=false to disable the sender footer. The printed hostname is not identity verification. Device type is best-effort based on Client Hints, User-Agent, and browser-reported multitouch capability. An iPad advertising a Mac-style user agent plus more than one touch point is inferred to be an iPad. Without JavaScript, a desktop-mode iPad may still appear as a Mac. These signals are spoofable and cannot prove device identity.

The time is generated by PHP at the beginning of the printer write, not taken from the posting browser. The preview shows the time when the page was rendered; the printed receipt uses the actual print time. The date/time footer is independently controlled by PRINTER_PRINT_DATETIME. To switch timezone or format, set PRINTER_TIMEZONE and PRINTER_DATETIME_FORMAT (PHP DateTime format syntax). Invalid timezone names fall back to America/New_York.

## Diagnose client IP and device type

In Portainer, configure a temporary unique PRINTER_DIAGNOSTIC_KEY of at least 16 characters (a random hex string works well), then recreate the container. Both included Compose files expose this setting as a stack environment variable. Leave it blank in source control. Access /test.php from the iPad or other device using the same URL and proxy path as the print form. Use a trusted network or HTTPS, and enter the temporary key in the page.

The report shows the server-only device, browser touch count, actual print-device classification, REMOTE_ADDR, Cloudflare and forwarding headers, selected IP, reverse-DNS results, configured trusted proxies, and the calculated footer and date/time. It never opens the printer, and the diagnostic is disabled by default.

If the report shows REMOTE_ADDR=127.0.0.1 and a valid CF-Connecting-IP, first verify that loopback genuinely represents the controlled Cloudflare ingress and that untrusted clients cannot spoof the header through that same peer. **Only then** set PRINTER_TRUSTED_PROXY_IPS to 127.0.0.1 in Portainer and recreate the container. For a different verified proxy peer, use its actual address instead. If Cloudflare's header is missing, investigate the upstream proxy configuration; the application cannot reconstruct a client IP the proxy did not preserve. Until trusted forwarding is configured, it deliberately reports REMOTE_ADDR.

Run the diagnostic again to confirm the selected IP and reverse lookup. Disable PRINTER_DIAGNOSTIC_KEY after testing. Redact sensitive IP addresses/hostnames if sharing reports publicly.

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

tests/smoke.php creates synthetic PNG and JPEG fixtures and checks resize, threshold and dithering, transparency, JPEG and PNG rotation, size/dimension/type validation, device detection (including desktop-mode iPad), IP fallback and trusted loopback, timezone and footer formatting, text sanitization, print modes, text/image combinations and temporary raster cleanup. ESC/POS output goes into an isolated temporary file, not a real printer. Dockerfile runs the checks on both architectures at build time. Physical printer behavior still requires testing.

The original concept was inspired by https://github.com/aschmelyun/ping-receipt. Printer library: https://github.com/mike42/escpos-php.

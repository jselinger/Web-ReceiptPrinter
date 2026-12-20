# Web-ReceiptPrinter
Web Form to Receipt Printer Demo

# Receipt Printer Test — Stage 1 (v1.0.0)

A standalone PHP form that sends plain text to an ESC/POS-compatible receipt printer using the same independent printer library as Ping Receipt: mike42/escpos-php 4.x.
No Laravel, database, Node.js, JavaScript build system or account registration.

**Local test only.** This version has no login or rate limiting. Do not expose it to the internet, and only permit trusted users to connect. A successful response means the job was sent without a reported exception; it does not prove paper came out.

## Option 1: Docker / Compose (Linux)

Extract the ZIP on the Docker host and change into the extracted directory:

    cd ping-receipt-stage1
    cp .env.example .env

### USB printer

On the Docker host, plug the printer in, turn it on, and check:

    ls -l /dev/usb/lp*
    stat -c '%g' /dev/usb/lp0

If the printer device is different, update HOST_PRINTER_DEVICE and PRINTER_DEVICE in .env. Set PRINTER_GID to the numeric group ID from stat. The printer device must permit group writes; consult the host's udev/permissions configuration if it does not. Avoid chmod 777 or privileged containers.

Start the application:

    docker compose -f compose.yaml -f compose.usb.yaml up -d --build

### Ethernet printer

Edit .env:

    PRINTER_CONNECTION=network
    PRINTER_HOST=192.168.1.100
    PRINTER_PORT=9100

Replace the IP with your printer's real LAN address. The printer must support raw TCP ESC/POS (commonly port 9100). The PHP server must be able to reach it.

Start without the USB device mapping:

    docker compose up -d --build

### Open the page

On the Docker host:

    http://localhost:8080/

For a browser on another LAN computer, set BIND_ADDRESS to the Docker host's LAN IP, restart the Compose deployment using the same Compose files, and browse http://YOUR-DOCKER-HOST-IP:8080/. Restrict the port to your trusted LAN.

Enter text and click **Print Receipt**. The printer should print the text, then cut or feed if cutting is disabled.

View logs:

    docker compose logs --tail=100 receipt

If using USB, include the same -f compose.yaml -f compose.usb.yaml arguments for Compose operations.

### Portainer

The ZIP contains a Dockerfile and Compose configuration. Build the image on the Docker host with the Compose instructions above (or import the project into a Git-backed stack that supports local build contexts). Portainer's ordinary web-editor stack does not automatically receive a local Dockerfile from your PC. For a web-editor stack, first build the local image on the target Docker host:

    docker build --build-arg PRINTER_GID=7 -t receipt-stage1:1.0.0 .

Change 7 if the host device uses another group. Then deploy a stack using that image, replacing the build section with image only and including the relevant ports, environment and USB devices from the Compose examples.

## Option 2: Existing local PHP server (no Docker)

Requires PHP 8.2+, Composer and the intl, JSON and zlib PHP extensions. USB printing requires the PHP process to have write permission on the printer device, or network printing requires a reachable printer.

In the extracted project directory:

    composer install --no-dev

Edit config.php to select the connection type and your actual device/IP address. Run a local test server:

    php -S 127.0.0.1:8080 -t public

Then open http://localhost:8080/. For Apache or Nginx, configure the document root to the public folder. Keep config.php and vendor outside the document root.

The vendor folder is intentionally not bundled. The Docker build or Composer install downloads the library and its dependencies. The first install/build requires internet access.

## Troubleshooting

- **Printer library is missing:** Run composer install or rebuild the Docker image. Do not delete the vendor folder.
- **Printer device not found:** Check the actual device name on the host and the Docker devices mapping.
- **No write access:** Check the device group/permissions and rebuild with the correct PRINTER_GID. If needed, configure host udev rules to retain permissions after reconnecting.
- **Network error:** Check printer power, IP, TCP port, ESC/POS support and connectivity from the server/container.
- **Cut fails or unsupported:** Set PRINTER_CUT=false or auto_cut=false in config.php.
- **No output despite a success message:** Check printer paper, offline status, printer command language and connection. Do not immediately resubmit if the first job might have printed.
- **Changing .env:** Recreate the container with the same Compose command; rebuild if PRINTER_GID changed.

## Reference

Original concept: https://github.com/aschmelyun/ping-receipt
Printer library: https://github.com/mike42/escpos-php

The application is an independent minimal implementation. The printer library is installed through Composer.

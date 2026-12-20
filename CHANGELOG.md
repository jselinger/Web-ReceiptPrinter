# Changelog

## 1.1.2 — Device, diagnostics and date/time

- Detect desktop-mode iPads using the Mac-style user agent and browser-reported multitouch capability.
- Print a short, configurable date/time on its own line below the sender; defaults to Eastern time.
- Add a password-gated, opt-in /test.php diagnostic for device detection, request headers, selected client IP, reverse DNS and date/time. No printer access.
- Allow Portainer stack environment settings for trusted proxy IPs and diagnostics. Retain safe IP fallback and no trusted peers by default.
- Expand smoke tests for device detection, explicitly trusted loopback, timezone conversion and independent footer options.
- Image processing and default 0.0.0.0 listener are unchanged.

## 1.1.1 — Cloudflare sender attribution

- Optional exact trusted-proxy allowlist for CF-Connecting-IP.
- Reverse DNS uses a validated original visitor IP when supplied by a configured trusted proxy.
- Safe fallback to direct peer IP; ignore arbitrary X-Forwarded-For.
- Added trusted/untrusted, IPv4/IPv6, invalid and missing header tests.
- Image printing is unchanged.

## 1.1.0 — Stage 2

- Print text, JPEG/PNG images, or both.
- Server-generated monochrome preview; threshold and Floyd–Steinberg dithering.
- Aspect-preserving resize with configurable printer width/height and EXIF orientation.
- File-content and dimension limits, private temporary files and cleanup.
- Print sender reverse DNS (IP fallback) and detected device type; both configurable.
- USB/network ESC/POS options and legacy image command selection.
- Portainer-ready USB stack, default listener 0.0.0.0:8080, RAM-backed image temp space.
- Keep existing AMD64/ARM64 GitHub publishing workflow.
- Versioned user interface, documentation and build-time smoke tests.

# Changelog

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

'use strict';
const form = document.querySelector('#receipt-form');
const message = document.querySelector('#message');
const file = document.querySelector('#image');
const mode = document.querySelector('#image-mode');
const printButton = document.querySelector('#print-button');
const removeImage = document.querySelector('#remove-image');
const refresh = document.querySelector('#refresh-preview');
const previewImage = document.querySelector('#preview-image');
const previewText = document.querySelector('#preview-text');
const emptyPreview = document.querySelector('#empty-preview');
const dimensions = document.querySelector('#preview-dimensions');
const previewStatus = document.querySelector('#preview-status');
const errorBox = document.querySelector('#form-error');
let previewUrl = null;
let request = null;
let generation = 0;
let pending = false;
let imageValid = false;
let submitting = false;

function syncDevice() {
    const raw = navigator.maxTouchPoints;
    const touches = Number.isInteger(raw) && raw >= 0 && raw <= 32 ? raw : 0;
    form.elements.browser_max_touch_points.value = String(touches);
    const previewDevice = document.querySelector('#preview-device');
    // PHP provides the same classification used on the print request.
    if (previewDevice && touches > 1) {
        previewDevice.textContent = previewDevice.dataset.touchDevice;
    }
}

function setError(text) {
    errorBox.textContent = text;
    errorBox.hidden = !text;
}

function syncForm() {
    const text = message.value;
    previewText.textContent = text;
    previewText.hidden = text.trim() === '';
    document.querySelector('#char-count').textContent = Array.from(text).length;
    emptyPreview.hidden = !previewText.hidden || !previewImage.hidden;
    printButton.disabled = submitting || pending || (file.files.length > 0 && !imageValid)
        || (text.trim() === '' && file.files.length === 0);
}

function clearPreview() {
    if (previewUrl) {
        URL.revokeObjectURL(previewUrl);
        previewUrl = null;
    }
    previewImage.removeAttribute('src');
    previewImage.hidden = true;
    dimensions.textContent = '';
}

async function updatePreview() {
    const id = ++generation;
    if (request) request.abort();
    request = null;
    clearPreview();
    imageValid = false;
    pending = false;
    setError('');
    const selected = file.files[0];
    removeImage.hidden = !selected;
    refresh.hidden = !selected;
    if (!selected) {
        previewStatus.textContent = 'Image preview uses the same processing as printing.';
        syncForm();
        return;
    }
    if (selected.size > Number(form.dataset.maxBytes)) {
        previewStatus.textContent = 'Image is too large.';
        setError('Choose a smaller JPEG or PNG file.');
        syncForm();
        return;
    }

    pending = true;
    previewStatus.textContent = 'Processing image…';
    syncForm();
    request = new AbortController();
    const data = new FormData();
    data.set('csrf_token', form.elements.csrf_token.value);
    data.set('action', 'preview');
    data.set('image_mode', mode.value);
    data.set('image', selected);

    try {
        const response = await fetch(location.href, {
            method: 'POST',
            body: data,
            cache: 'no-store',
            signal: request.signal
        });
        if (id !== generation) return;
        if (!response.ok) {
            const body = await response.text();
            throw new Error(body.length < 500 ? body : 'The server could not process this image.');
        }
        if (!response.headers.get('Content-Type')?.startsWith('image/png')) {
            throw new Error('Unexpected preview response. Try reloading the page.');
        }
        const blob = await response.blob();
        if (id !== generation) return;
        previewUrl = URL.createObjectURL(blob);
        previewImage.src = previewUrl;
        // Verify that the PNG can actually be decoded before allowing print.
        await previewImage.decode();
        if (id !== generation) return;
        previewImage.style.width = Math.min(100, previewImage.naturalWidth / Number(form.dataset.printWidth) * 100) + '%';
        previewImage.hidden = false;
        dimensions.textContent = previewImage.naturalWidth + ' × ' + previewImage.naturalHeight + ' dots';
        previewStatus.textContent = 'Preview ready. The printer will receive this monochrome image.';
        imageValid = true;
    } catch (err) {
        if (id !== generation || err.name === 'AbortError') return;
        clearPreview();
        setError(err.message || 'Unable to generate preview.');
        previewStatus.textContent = 'Preview unavailable.';
    } finally {
        if (id === generation) {
            pending = false;
            request = null;
            syncForm();
        }
    }
}

message.addEventListener('input', syncForm);
file.addEventListener('change', updatePreview);
mode.addEventListener('change', updatePreview);
refresh.addEventListener('click', updatePreview);
removeImage.addEventListener('click', () => {
    file.value = '';
    updatePreview();
});

form.addEventListener('submit', (event) => {
    if (submitting || pending || (file.files.length && !imageValid)
        || (message.value.trim() === '' && !file.files.length)) {
        event.preventDefault();
        return;
    }
    syncDevice();
    submitting = true;
    printButton.disabled = true;
    printButton.textContent = 'Sending to printer…';
});

// Handle back/forward cache without leaving a disabled button or stale preview.
window.addEventListener('pageshow', (event) => {
    if (event.persisted) {
        // A successful POST consumes the form token; reload to obtain a new one.
        location.reload();
    }
});
window.addEventListener('pagehide', () => {
    if (previewUrl) URL.revokeObjectURL(previewUrl);
});
syncDevice();
if (file.files.length) {
    updatePreview();
} else {
    syncForm();
}

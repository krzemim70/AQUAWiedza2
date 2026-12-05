/**
 * Wielokrotnego użytku moduł skanowania kodów kreskowych aparatem w przeglądarce
 * oparty na wbudowanym API `BarcodeDetector` oraz `navigator.mediaDevices.getUserMedia`.
 * Bez zewnętrznych zależności — do użycia w spisie z natury, sprzedaży z lady i dostawach.
 */

export const DEFAULT_BARCODE_FORMATS = [
    'ean_13',
    'ean_8',
    'upc_a',
    'upc_e',
    'code_128',
    'code_39',
    'qr_code',
];

export function isCameraBarcodeSupported() {
    return typeof window !== 'undefined'
        && 'BarcodeDetector' in window
        && typeof navigator !== 'undefined'
        && Boolean(navigator.mediaDevices && typeof navigator.mediaDevices.getUserMedia === 'function');
}

async function buildDetector(preferredFormats) {
    const Detector = window.BarcodeDetector;
    if (typeof Detector.getSupportedFormats === 'function') {
        try {
            const supported = await Detector.getSupportedFormats();
            const filtered = preferredFormats.filter((fmt) => supported.includes(fmt));
            if (filtered.length > 0) {
                return new Detector({ formats: filtered });
            }
        } catch {
            // Fallback do domyślnych formatów przeglądarki.
        }
    }

    return new Detector();
}

export function createCameraBarcodeScanner({
    videoEl,
    onDetect,
    onStatus = () => {},
    onError = () => {},
    formats = DEFAULT_BARCODE_FORMATS,
    cooldownMs = 1200,
    scanIntervalMs = 140,
} = {}) {
    let stream = null;
    let detector = null;
    let active = false;
    let timerId = null;
    let lastCode = '';
    let lastCodeAt = 0;

    const stop = () => {
        active = false;
        if (timerId !== null) {
            window.clearTimeout(timerId);
            timerId = null;
        }
        if (stream) {
            stream.getTracks().forEach((track) => track.stop());
            stream = null;
        }
        if (videoEl) {
            videoEl.pause();
            videoEl.srcObject = null;
        }
    };

    const scheduleNext = () => {
        if (!active) {
            return;
        }
        timerId = window.setTimeout(tick, scanIntervalMs);
    };

    const tick = async () => {
        if (!active || !videoEl || !detector) {
            return;
        }

        if (videoEl.readyState >= 2) {
            try {
                const barcodes = await detector.detect(videoEl);
                const first = Array.isArray(barcodes)
                    ? barcodes.find((entry) => typeof entry?.rawValue === 'string' && entry.rawValue.trim() !== '')
                    : null;

                if (first) {
                    const value = first.rawValue.trim();
                    const now = Date.now();
                    if (value !== lastCode || now - lastCodeAt >= cooldownMs) {
                        lastCode = value;
                        lastCodeAt = now;
                        onDetect(value, first.format || '');
                    }
                }
            } catch {
                // Pojedyncza klatka może nie być gotowa do dekodowania; ponawiamy przy kolejnym cyklu.
            }
        }

        scheduleNext();
    };

    const start = async () => {
        if (!isCameraBarcodeSupported()) {
            onError('Ta przeglądarka nie obsługuje skanowania kodów aparatem.');

            return false;
        }
        if (!videoEl) {
            onError('Brak elementu podglądu aparatu.');

            return false;
        }

        stop();

        try {
            onStatus('Uruchamianie aparatu…');
            detector = await buildDetector(formats);
            stream = await navigator.mediaDevices.getUserMedia({
                video: { facingMode: { ideal: 'environment' } },
                audio: false,
            });
            videoEl.srcObject = stream;
            await videoEl.play();
            active = true;
            onStatus('Skieruj aparat na kod kreskowy produktu lub etykietę 29…');
            scheduleNext();

            return true;
        } catch {
            stop();
            onError('Nie udało się uruchomić aparatu. Sprawdź uprawnienia kamery w przeglądarce lub wpisz kod ręcznie.');

            return false;
        }
    };

    return {
        start,
        stop,
        isRunning: () => active,
    };
}

export function attachBarcodeScanner(root) {
    if (!root || root.dataset.barcodeScannerBound === '1') {
        return null;
    }

    const trigger = root.querySelector('[data-barcode-trigger]');
    const input = root.querySelector('[data-barcode-input]');
    const form = root.querySelector('[data-barcode-form]');
    const panel = root.querySelector('[data-barcode-panel]');
    const video = root.querySelector('[data-barcode-video]');
    const closeBtn = root.querySelector('[data-barcode-close]');
    const liveStatus = root.querySelector('[data-barcode-live]');

    if (!trigger || !input || !panel || !video) {
        return null;
    }

    root.dataset.barcodeScannerBound = '1';

    if (!isCameraBarcodeSupported()) {
        trigger.hidden = true;
        panel.hidden = true;

        return null;
    }

    trigger.hidden = false;
    const continuous = root.dataset.barcodeContinuous === '1';

    const announce = (message) => {
        if (liveStatus) {
            liveStatus.textContent = message;
        }
    };

    const scanner = createCameraBarcodeScanner({
        videoEl: video,
        onStatus: (msg) => announce(msg),
        onError: (msg) => {
            closePanel(false);
            announce(msg);
        },
        onDetect: (code) => {
            input.value = code;
            input.dispatchEvent(new Event('input', { bubbles: true }));
            input.dispatchEvent(new Event('change', { bubbles: true }));
            announce(`Zeskanowano kod ${code}.`);

            if (!continuous) {
                closePanel(false);
            }

            if (form && typeof form.requestSubmit === 'function') {
                form.requestSubmit();
            } else if (form) {
                form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
            }

            if (!continuous) {
                input.focus();
            }
        },
    });

    const closePanel = (returnFocusToTrigger = true) => {
        scanner.stop();
        panel.hidden = true;
        trigger.setAttribute('aria-expanded', 'false');
        if (returnFocusToTrigger) {
            trigger.focus();
        }
    };

    const openPanel = async () => {
        panel.hidden = false;
        trigger.setAttribute('aria-expanded', 'true');
        const started = await scanner.start();
        if (started && closeBtn) {
            closeBtn.focus();
        }
    };

    trigger.addEventListener('click', () => {
        if (scanner.isRunning()) {
            closePanel(true);
        } else {
            openPanel();
        }
    });

    if (closeBtn) {
        closeBtn.addEventListener('click', () => {
            closePanel(true);
            announce('Zatrzymano skanowanie aparatem.');
        });
    }

    panel.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            event.preventDefault();
            closePanel(true);
            announce('Zatrzymano skanowanie aparatem.');
        }
    });

    window.addEventListener('pagehide', () => scanner.stop());
    document.addEventListener('livewire:navigating', () => scanner.stop());

    return scanner;
}

export function initBarcodeScanners(scope = document) {
    scope.querySelectorAll('[data-barcode-scanner]').forEach((el) => {
        attachBarcodeScanner(el);
    });
}

if (typeof window !== 'undefined') {
    window.AikwariumBarcodeScanner = {
        DEFAULT_BARCODE_FORMATS,
        isCameraBarcodeSupported,
        createCameraBarcodeScanner,
        attachBarcodeScanner,
        initBarcodeScanners,
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => initBarcodeScanners());
    } else {
        initBarcodeScanners();
    }

    document.addEventListener('livewire:navigated', () => initBarcodeScanners());
}

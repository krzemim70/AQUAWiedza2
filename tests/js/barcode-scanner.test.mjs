import test from 'node:test';
import assert from 'node:assert/strict';

function createElement(tag, attrs = {}) {
    const listeners = new Map();
    const el = {
        tagName: tag.toUpperCase(),
        dataset: {},
        attributes: { ...attrs },
        hidden: Boolean(attrs.hidden),
        value: '',
        textContent: '',
        focused: false,
        readyState: 4,
        srcObject: null,
        submitted: 0,
        addEventListener(type, fn) {
            if (!listeners.has(type)) {
                listeners.set(type, []);
            }
            listeners.get(type).push(fn);
        },
        dispatchEvent(event) {
            const handlers = listeners.get(event.type) ?? [];
            for (const fn of handlers) {
                fn(event);
            }
            return true;
        },
        setAttribute(name, value) {
            this.attributes[name] = String(value);
        },
        getAttribute(name) {
            return this.attributes[name] ?? null;
        },
        focus() {
            this.focused = true;
        },
        pause() {},
        async play() {},
        requestSubmit() {
            this.submitted += 1;
            this.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
        },
    };
    return el;
}

function createScannerRoot() {
    const trigger = createElement('button', { hidden: true });
    const input = createElement('input');
    const form = createElement('form');
    const panel = createElement('div', { hidden: true });
    const video = createElement('video');
    const closeBtn = createElement('button');
    const live = createElement('div');

    const map = {
        '[data-barcode-trigger]': trigger,
        '[data-barcode-input]': input,
        '[data-barcode-form]': form,
        '[data-barcode-panel]': panel,
        '[data-barcode-video]': video,
        '[data-barcode-close]': closeBtn,
        '[data-barcode-live]': live,
    };

    const root = {
        dataset: {},
        querySelector(selector) {
            return map[selector] ?? null;
        },
    };

    return { root, trigger, input, form, panel, video, closeBtn, live };
}

function installGlobals({ supported = true, detectedCode = '5901234567893' } = {}) {
    const trackStopped = { count: 0 };
    const winListeners = new Map();
    const docListeners = new Map();

    globalThis.window = {
        setTimeout,
        clearTimeout,
        addEventListener(type, fn) {
            winListeners.set(type, fn);
        },
    };

    globalThis.document = {
        readyState: 'complete',
        addEventListener(type, fn) {
            docListeners.set(type, fn);
        },
        querySelectorAll() {
            return [];
        },
    };

    if (supported) {
        globalThis.window.BarcodeDetector = class FakeBarcodeDetector {
            static async getSupportedFormats() {
                return ['ean_13', 'ean_8', 'upc_a'];
            }

            async detect() {
                return [{ rawValue: detectedCode, format: 'ean_13' }];
            }
        };

        Object.defineProperty(globalThis, 'navigator', {
            configurable: true,
            value: {
                mediaDevices: {
                    async getUserMedia() {
                        return {
                            getTracks() {
                                return [{ stop() { trackStopped.count += 1; } }];
                            },
                        };
                    },
                },
            },
        });
    } else {
        Object.defineProperty(globalThis, 'navigator', {
            configurable: true,
            value: {},
        });
    }

    return { trackStopped };
}

test('hides camera trigger when browser lacks BarcodeDetector support', async () => {
    installGlobals({ supported: false });
    const mod = await import(`../../resources/js/barcode-scanner.js?case=unsupported`);
    const { root, trigger, panel } = createScannerRoot();

    assert.equal(mod.isCameraBarcodeSupported(), false);
    const scanner = mod.attachBarcodeScanner(root);
    assert.equal(scanner, null);
    assert.equal(trigger.hidden, true);
    assert.equal(panel.hidden, true);
});

test('shows camera trigger, scans barcode into input, submits form and closes camera panel', async () => {
    const { trackStopped } = installGlobals({ supported: true, detectedCode: '5901234567893' });
    const mod = await import(`../../resources/js/barcode-scanner.js?case=supported`);
    const { root, trigger, input, form, panel, live } = createScannerRoot();

    const events = [];
    input.addEventListener('input', () => events.push('input'));
    input.addEventListener('change', () => events.push('change'));

    assert.equal(mod.isCameraBarcodeSupported(), true);
    const scanner = mod.attachBarcodeScanner(root);
    assert.ok(scanner);
    assert.equal(trigger.hidden, false);

    trigger.dispatchEvent(new Event('click'));

    await new Promise((resolve) => setTimeout(resolve, 220));

    assert.equal(input.value, '5901234567893');
    assert.deepEqual(events, ['input', 'change']);
    assert.equal(form.submitted, 1);
    assert.equal(panel.hidden, true);
    assert.equal(scanner.isRunning(), false);
    assert.ok(trackStopped.count >= 1);
    assert.match(live.textContent, /5901234567893/);
});

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { RETAKE_DELAY_SECONDS, Widget } from '../ui';

/**
 * Retaking the screenshot.
 *
 * The first capture happens the moment the panel opens, which is the wrong moment for
 * a bug that needs a menu open. A retake steps the panel aside, counts down, captures,
 * and comes back — without losing what the reporter typed.
 */
describe('retaking the screenshot', () => {
    let shots: number;
    let widget: Widget;

    const root = () => document.querySelector('[data-buggie-widget]')!.shadowRoot!;
    const panel = () => root().querySelector('.panel') as HTMLElement;
    const buttons = () => [...root().querySelectorAll('.expand')] as HTMLButtonElement[];
    const retake = () => buttons()[0];
    const tick = (ms: number) => vi.advanceTimersByTimeAsync(ms);

    beforeEach(() => {
        vi.useFakeTimers();
        shots = 0;
        document.body.innerHTML = '';
        vi.stubGlobal('fetch', vi.fn(async () => ({ ok: true, json: async () => ({}) })));

        (window as unknown as { html2canvas: unknown }).html2canvas = vi.fn(async () => {
            shots++;
            const canvas = document.createElement('canvas');
            canvas.width = 10 + shots; // so a new image is distinguishable from the old
            return canvas;
        });

        widget = new Widget({
            endpoint: 'https://buggie.test', key: 'pk_test',
            requireEmail: false, captureScreenshot: true, launcher: false,
        });
    });

    afterEach(() => {
        vi.useRealTimers();
        delete (window as unknown as { html2canvas?: unknown }).html2canvas;
    });

    async function open() {
        const shown = widget.show();
        await tick(100);
        await shown;
    }

    it('offers a retake once there is an image', async () => {
        await open();

        expect(shots).toBe(1);
        expect(retake()).toBeTruthy();
    });

    it('steps the panel aside, counts down, then replaces the image and keeps what was typed', async () => {
        await open();
        (root().querySelector('#buggie-title') as HTMLInputElement).value = 'Checkout broke';
        const before = root().querySelector('.shot canvas') as HTMLCanvasElement;

        retake().click();
        await tick(10);

        expect(panel().style.display).toBe('none');
        expect(root().querySelector('.pill')?.textContent).toContain(`Screenshot in ${RETAKE_DELAY_SECONDS}`);
        expect(shots).toBe(1); // not yet: the reporter is arranging the page

        await tick(RETAKE_DELAY_SECONDS * 1000 + 200);

        expect(shots).toBe(2);
        expect(panel().style.display).toBe('');
        expect(root().querySelector('.pill')).toBeNull();
        expect((root().querySelector('.shot canvas') as HTMLCanvasElement).width).toBe(12);
        expect(root().querySelector('.shot canvas')).not.toBe(before);
        expect((root().querySelector('#buggie-title') as HTMLInputElement).value).toBe('Checkout broke');
    });

    it('cancelling puts the panel back and keeps the earlier image', async () => {
        await open();

        retake().click();
        await tick(10);
        (root().querySelector('.pill button') as HTMLButtonElement).click();
        await tick(RETAKE_DELAY_SECONDS * 1000 + 200);

        expect(shots).toBe(1);
        expect(panel().style.display).toBe('');
        expect((root().querySelector('.shot canvas') as HTMLCanvasElement).width).toBe(11);
    });

    it('keeps the earlier image when the retake fails', async () => {
        await open();
        (window as unknown as { html2canvas: unknown }).html2canvas = vi.fn(async () => {
            throw new Error('tainted');
        });
        vi.spyOn(console, 'warn').mockImplementation(() => {});

        retake().click();
        await tick(RETAKE_DELAY_SECONDS * 1000 + 200);

        expect(root().querySelector('.shot canvas')).toBeTruthy();
        expect(root().querySelector('.retake-note')?.textContent).toContain('earlier one is kept');
        expect(panel().style.display).toBe('');
    });

    it('asks before throwing away marks', async () => {
        await open();
        // Marking happens in the editor; drive the same flag the annotator sets.
        (widget as unknown as { annotated: boolean }).annotated = true;

        retake().click();
        await tick(10);

        expect(retake().textContent).toContain('Discard marks?');
        expect(shots).toBe(1);
        expect(root().querySelector('.pill')).toBeNull();

        retake().click();
        await tick(RETAKE_DELAY_SECONDS * 1000 + 200);

        expect(shots).toBe(2);
    });
});

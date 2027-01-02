// Run from the checkout with Playwright available, CHROME_BIN set to a sandboxed
// Chromium binary and a new output directory as the only argument.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { chromium } = require('playwright');
const { buildSync } = require('esbuild');

async function exercise({ width, height, orientation, noise, late }) {
    const canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = height;
    const ctx = canvas.getContext('2d');
    ctx.fillStyle = 'white';
    ctx.fillRect(0, 0, width, height);
    const png = noise === 'png';
    if (noise) {
        const strip = ctx.createImageData(png ? 128 : width, 64);
        let seed = 77;
        for (let i = 0; i < strip.data.length; i += 4) {
            seed = (Math.imul(seed, 1664525) + 1013904223) >>> 0;
            strip.data.fill(png ? (seed >>> 31) * 255 : 190 + (seed >>> 26), i, i + 3);
            strip.data[i + 3] = 255;
        }
        for (let y = png ? 850 : 0; y < height; y += strip.height) {
            for (let x = 0; x < width; x += strip.width) ctx.putImageData(strip, x, y);
        }
    }
    if (orientation === 2) {
        ctx.transform(-1, 0, 0, 1, width, 0);
    } else if (orientation === 4) {
        ctx.transform(1, 0, 0, -1, 0, height);
    } else if (orientation === 5) {
        ctx.transform(0, 1, 1, 0, 0, 0);
    } else if (orientation === 7) {
        ctx.transform(0, -1, -1, 0, width, height);
    } else if (orientation === 6) {
        ctx.translate(0, height);
        ctx.rotate(-Math.PI / 2);
    } else if (orientation === 8) {
        ctx.translate(width, 0);
        ctx.rotate(Math.PI / 2);
    }
    ctx.fillStyle = 'red';
    ctx.fillRect(0, 0, 100, 100);
    ctx.fillStyle = 'black';
    ctx.font = '36px sans-serif';
    ctx.direction = 'rtl';
    ctx.textAlign = 'left';
    for (let i = 0; i < 12; i++) {
        ctx.fillText('دفتر مربعات    ١٢٫٣٥    ×    ٣    =    ٣٧٫٠٥     |    12.35 × 3 = 37.05', 125, 90 + i * 64);
    }
    const source = await new Promise(resolve => canvas.toBlob(resolve, png ? 'image/png' : 'image/jpeg', 0.95));
    canvas.width = canvas.height = 0;
    const exif = Uint8Array.of(255, 225, 0, 34, 69, 120, 105, 102, 0, 0, 73, 73, 42, 0, 8, 0, 0, 0,
        1, 0, 18, 1, 3, 0, 1, 0, 0, 0, orientation, 0, 0, 0, 0, 0, 0, 0);
    // Use lossless compression comparable to an optimized scan. Chromium's
    // fast canvas encoder alone makes even a repeating pattern multi-megabyte.
    const base64 = blob => new Promise((resolve, reject) => {
        const reader = new FileReader();
        reader.onload = () => resolve(reader.result.split(',')[1]);
        reader.onerror = () => reject(reader.error);
        reader.readAsDataURL(blob);
    });
    let offset = 2;
    if (late) {
        const bytes = new Uint8Array(await source.arrayBuffer());
        offset = bytes.findIndex((value, i) => value === 255 && bytes[i + 1] === 218);
        if (offset < 2) throw Error('Missing JPEG scan');
    }
    const file = png
        ? await fetch('data:image/png;base64,' + await window.compressScan(await base64(source))).then(r => r.blob())
        : new Blob([source.slice(0, offset), exif, source.slice(offset)], { type: 'image/jpeg' });
    const media = invoicePhoto.mediaInput();
    await media.select(file);
    if (!media.prepared) throw Error(media.error || 'No prepared image');
    const image = new Image();
    image.src = media.url;
    await image.decode();
    const crop = document.createElement('canvas');
    crop.width = 800;
    crop.height = 240;
    const output = crop.getContext('2d');
    output.drawImage(image, 0, 0);
    const pixel = [...output.getImageData(10, 10, 1, 1).data];
    const src = new Uint8Array(await media.file.arrayBuffer());
    const preview = new Uint8Array(await (await fetch(media.url)).arrayBuffer());
    const same = src.length === preview.length && src.every((v, i) => v === preview[i]);
    const data = await base64(media.file);
    media.clear();
    if (media.file || media.url) throw Error('Removal failed');
    return { size: file.size, prepared: src.length, w: image.naturalWidth, h: image.naturalHeight,
        pixel, same, data, crop: crop.toDataURL().split(',')[1] };
}

async function run() {
    const directory = process.argv[2];
    fs.mkdirSync(directory, { mode: 0o700 });
    const bundle = buildSync({ entryPoints: ['resources/js/assistant/media.js'], bundle: true,
        globalName: 'invoicePhoto', write: false }).outputFiles[0].text;
    const browser = await chromium.launch({ chromiumSandbox: true, executablePath: process.env.CHROME_BIN,
        args: ['--disable-gpu', '--num-raster-threads=1'] });
    try {
        const cases = [[4032, 3024, 1, false], [4032, 3024, 6, false], [6000, 4000, 8, true], [8064, 6048, 1, false]];
        for (const orientation of [2, 4, 5, 7]) cases.push([1600, 1200, orientation, false]);
        for (const orientation of [2, 4]) cases.push([1600, 1200, orientation, false, true]);
        cases.push([3200, 2500, 1, 'png']);
        for (const [width, height, orientation, noise, late = false] of cases) {
            const page = await browser.newPage();
            if (noise === 'png') {
                await page.exposeFunction('compressScan', base64 => execFileSync('php', ['-r',
                    'imagepng(imagecreatefromstring(stream_get_contents(STDIN)), null, 9);'],
                    { input: Buffer.from(base64, 'base64'), maxBuffer: 8 * 1024 * 1024 }).toString('base64'));
            }
            let requests = 0;
            await page.route('**/*', route => {
                requests++;
                return route.abort();
            });
            await page.addScriptTag({ content: bundle });
            const { data, crop, ...summary } = await page.evaluate(exercise, { width, height, orientation, noise, late });
            const input = Buffer.from(data, 'base64');
            const normalized = execFileSync('php', ['-r', String.raw`require "vendor/autoload.php";
                echo strlen(App\Application\AI\Media\MediaDecoder::decode("image/jpeg", stream_get_contents(STDIN)));`], { input });
            console.log(JSON.stringify({ width, height, orientation, late, ...summary, requests, serverBytes: Number(normalized) }));
            fs.writeFileSync(path.join(directory, width + '-' + orientation + (late ? '-late' : '') + '.png'), Buffer.from(crop, 'base64'));
            assert.equal(requests, 0);
            assert.ok(summary.same && summary.pixel[0] > 200 && summary.pixel[1] < 40);
            assert.ok(input.length === summary.prepared && input.length <= 1700 * 1024);
            assert.ok(Number(normalized) > 0 && Number(normalized) <= 2097152);
            assert.ok(summary.w * summary.h <= 8000000);
            assert.ok(Math.abs(summary.w / summary.h - (orientation < 5 ? width / height : height / width)) < 0.002);
            if (width === 4032) assert.ok(summary.size < 2097152);
            if (noise === true) assert.ok(summary.size > 2097152);
            if (noise === 'png') assert.ok(summary.size <= 1700 * 1024 && summary.w < width);
            await page.close();
        }
    } finally {
        await browser.close();
    }
}

run().catch(error => {
    console.error(error);
    process.exitCode = 1;
});

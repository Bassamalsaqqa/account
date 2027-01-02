// Leave room for the server's separate quality-88 JPEG normalization.
const preparedLimit = 1700 * 1024;

// Bitmap resize dimensions refer to the oriented image. Read only IFD0 within
// this APP1 segment so offsets cannot point into another JPEG field.
function exifOrientation(data, offset, length) {
    const tiff = new DataView(data.buffer, offset + 8, length - 8);
    const little = tiff.getUint16(0) === 0x4949;
    const short = i => tiff.getUint16(i, little);
    const long = i => tiff.getUint32(i, little);
    if ((!little && short(0) !== 0x4d4d) || short(2) !== 42) throw Error('photo_invalid');
    const start = long(4);
    const count = short(start);
    for (let i = 0; i < count; i++) {
        const entry = start + 2 + 12 * i;
        if (short(entry) !== 0x0112) continue;
        if (short(entry + 2) !== 3 || long(entry + 4) !== 1) throw Error('photo_invalid');
        const orientation = short(entry + 8);
        if (orientation < 1 || orientation > 8) throw Error('photo_invalid');
        return orientation;
    }
    return 1;
}

// Bound camera input before asking the browser to allocate decoded pixels.
function dimensions(data, type) {
    const word = offset => data.getUint16(offset);
    if (type === 'image/png' && data.getUint32(0) === 0x89504e47 && data.getUint32(4) === 0x0d0a1a0a
        && data.getUint32(8) === 13 && data.getUint32(12) === 0x49484452) {
        // Never turn an animation into a seemingly complete single invoice.
        for (let at = 33; at + 12 <= data.byteLength; at += data.getUint32(at) + 12) {
            const chunk = data.getUint32(at + 4);
            if (chunk === 0x6163544c || chunk === 0x65584966) throw Error('photo_invalid'); // acTL, eXIf
            if (chunk === 0x49444154) return [data.getUint32(16), data.getUint32(20)]; // IDAT
        }
        throw Error('photo_invalid');
    }
    if (type === 'image/jpeg' && word(0) === 0xffd8) {
        let offset = 2, orientation = 1, width, height;
        while (offset < data.byteLength && data.getUint8(offset++) === 0xff) {
            while (data.getUint8(offset) === 0xff) offset++;
            const marker = data.getUint8(offset++);
            const length = word(offset);
            if (length < 2 || marker === 0xd9) break;
            // APP1 can follow the frame. Resolve orientation only at the first scan.
            if (marker === 0xda) {
                if (!width || !height) break;
                return orientation >= 5 ? [height, width, orientation] : [width, height, orientation];
            }
            if (marker === 0xe1 && length >= 8 && data.getUint32(offset + 2) === 0x45786966 && word(offset + 6) === 0) {
                orientation = exifOrientation(data, offset, length);
            }
            if ([0xc0, 0xc1, 0xc2].includes(marker) && length >= 8) {
                width = word(offset + 5);
                height = word(offset + 3);
            }
            offset += length;
        }
    }
    throw Error('photo_invalid');
}

async function encode(bitmap, browser, current, original) {
    const canvas = browser.document.createElement('canvas');
    try {
        for (const factor of [1, 0.8, 0.64, 0.5]) {
            canvas.width = Math.max(1, Math.floor(bitmap.width * factor));
            canvas.height = Math.max(1, Math.floor(bitmap.height * factor));
            const context = canvas.getContext('2d');
            context.fillStyle = 'white';
            context.fillRect(0, 0, canvas.width, canvas.height);
            context.imageSmoothingQuality = 'high';
            context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
            for (const quality of [0.94, 0.90]) {
                const blob = await new Promise(resolve => canvas.toBlob(resolve, 'image/jpeg', quality));
                if (!current()) return;
                if (!blob?.size || blob.type !== 'image/jpeg') throw Error('photo_invalid');
                if (blob.size <= preparedLimit) {
                    return original && factor === 1 && quality === 0.94 ? original : blob;
                }
            }
        }
        throw Error('photo_large');
    } finally {
        canvas.width = canvas.height = 0;
    }
}

export async function preparePhoto(file, image, browser, current) {
    if (!['image/jpeg', 'image/png'].includes(file.type) || !file.size) throw Error('photo_invalid');
    if (file.size > 16 * 1024 * 1024) throw Error('photo_large');
    const header = await file.slice(0, 1024 * 1024).arrayBuffer();
    if (!current()) return;
    const [width, height, orientation = 1] = dimensions(new DataView(header), file.type);
    if (!width || !height) throw Error('photo_invalid');
    if (Math.max(width, height) > 10000 || width * height > 52000000) throw Error('photo_large');

    // Ask for the target size during decoding, before creating a second pixel buffer.
    const scale = Math.min(1, 4096 / Math.max(width, height), Math.sqrt(8000000 / (width * height)));
    const w = Math.max(1, Math.floor(width * scale));
    const h = Math.max(1, Math.floor(height * scale));
    const bitmap = await image(file, {
        imageOrientation: 'from-image',
        ...(scale < 1 && { resizeWidth: w, resizeHeight: h, resizeQuality: 'high' }),
    });
    try {
        if (!current()) return;
        if (w !== bitmap.width || h !== bitmap.height) throw Error('photo_invalid');
        // A small lossless file can expand beyond the normalized JPEG cap.
        // Keep its original bytes only if the high-quality trial also fits.
        const original = scale === 1 && file.size <= preparedLimit ? file : null;
        // The server accepts rotations but cannot apply mirrored EXIF transforms.
        if ([2, 4, 5, 7].includes(orientation)) return await encode(bitmap, browser, current, null);
        if (original?.type === 'image/jpeg') return original;
        return await encode(bitmap, browser, current, original);
    } finally {
        bitmap.close();
    }
}

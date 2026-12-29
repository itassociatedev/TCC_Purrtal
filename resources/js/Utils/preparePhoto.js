import smallerPhoto from '@/Utils/smallerPhoto';
import { createPhotoTray, trayStore } from '@/Utils/photoTray.mjs';

const THUMB = 320;
const MAX_MB = 10; // AssetPhotoController::submit

const isIphoneFormat = file => /^image\/hei[cf]$/i.test(file.type) || /\.hei[cf]$/i.test(file.name);

async function thumbnail(file) {
    const picture = await createImageBitmap(file, { imageOrientation: 'from-image' });
    try {
        const scale = Math.min(1, THUMB / Math.max(picture.width, picture.height));
        const canvas = document.createElement('canvas');
        canvas.width = Math.max(1, Math.round(picture.width * scale));
        canvas.height = Math.max(1, Math.round(picture.height * scale));
        const pen = canvas.getContext('2d');
        pen.fillStyle = '#fff';
        pen.fillRect(0, 0, canvas.width, canvas.height);
        pen.drawImage(picture, 0, 0, canvas.width, canvas.height);
        const blob = await new Promise(resolve => canvas.toBlob(resolve, 'image/jpeg', 0.75));
        if (!blob) throw new Error('No picture');
        return blob;
    } finally {
        picture.close?.();
    }
}

/** Makes a dropped photo small enough to send, with a small picture for the tray. Says so now when the server would refuse it. */
export async function preparePhoto(original) {
    const file = await smallerPhoto(original);
    if (isIphoneFormat(file)) throw new Error('this browser cannot open iPhone HEIC photos. Add it from the iPhone itself, or save it as JPG first.');
    let thumb;
    try {
        thumb = await thumbnail(file);
    } catch {
        throw new Error('this is not a photo that can be opened.');
    }
    if (!/^image\/(jpeg|png|webp)$/i.test(file.type)) throw new Error('only JPG, PNG and WebP photos can be sent.');
    if (file.size > MAX_MB * 1024 * 1024) throw new Error(`this photo is larger than ${MAX_MB} MB.`);
    return { file, thumb };
}

let tray = null;

/** One tray for the whole visit, so photos keep being added while another page is open. */
export function photoTrayFor(user) {
    if (tray?.user !== user) {
        tray?.stop();
        tray = createPhotoTray({ user, store: trayStore(), prepare: preparePhoto });
    }
    return tray;
}

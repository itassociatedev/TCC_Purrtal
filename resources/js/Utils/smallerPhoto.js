const LONGEST_SIDE = 2200; // ImageOptimizer::MAX_REVIEW_DIMENSION: the server keeps no more than this
const SMALL_ENOUGH = 500 * 1024;

/** A phone photo is 3 to 10 MB, minutes on mobile data. Sends the size the server would keep anyway, or the original when that fails. */
export default async function smallerPhoto(file) {
    const iphone = /^image\/hei[cf]$/i.test(file?.type) || /\.hei[cf]$/i.test(file?.name); // the server does not take it, so always make it a JPEG
    if (!file || (!iphone && (!/^image\/(jpeg|png|webp)$/i.test(file.type) || file.size <= SMALL_ENOUGH))) return file;
    let picture;
    try {
        picture = await createImageBitmap(file, { imageOrientation: 'from-image' });
        const scale = Math.min(1, LONGEST_SIDE / Math.max(picture.width, picture.height));
        const canvas = document.createElement('canvas');
        canvas.width = Math.round(picture.width * scale);
        canvas.height = Math.round(picture.height * scale);
        const pen = canvas.getContext('2d');
        pen.fillStyle = '#fff'; // JPEG has no transparency
        pen.fillRect(0, 0, canvas.width, canvas.height);
        pen.drawImage(picture, 0, 0, canvas.width, canvas.height);
        const blob = await new Promise(resolve => canvas.toBlob(resolve, 'image/jpeg', 0.82));
        if (!blob || (!iphone && blob.size >= file.size)) return file;
        return new File([blob], `${file.name.replace(/\.[^.]+$/, '')}.jpg`, { type: 'image/jpeg', lastModified: file.lastModified });
    } catch {
        return file;
    } finally {
        picture?.close?.();
    }
}

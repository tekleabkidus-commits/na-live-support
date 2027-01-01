// A drawing (SVG) as pixels (PNG), twice as large as it stands in an email, so it is sharp on a phone.
const HIGH = 120;
const MOST_WIDE = 1200;

export async function pixelsOf(url: string): Promise<Blob | null> {
    const image = new Image();
    image.src = url;
    try {
        await image.decode();
    } catch {
        return null;
    }
    const shape = image.naturalHeight > 0 ? image.naturalWidth / image.naturalHeight : 0;
    if (!(shape > 0)) return null;
    const canvas = document.createElement('canvas');
    canvas.height = HIGH;
    canvas.width = Math.min(MOST_WIDE, Math.max(1, Math.round(HIGH * shape)));
    canvas.getContext('2d')?.drawImage(image, 0, 0, canvas.width, canvas.height);
    return await new Promise((done) => canvas.toBlob(done, 'image/png'));
}

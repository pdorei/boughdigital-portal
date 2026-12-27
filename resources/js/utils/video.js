/**
 * How a video link plays inside the portal: { type: 'frame' | 'file', src }, or null when the site
 * allows no player. Only the id is taken from the link, so nothing else of it reaches the frame.
 */
export function videoPlayer(link) {
    let url;
    try {
        url = new URL(link);
    } catch {
        return null;
    }
    if (url.protocol !== 'https:') return null;
    const host = url.hostname.replace(/^(www|m)\./, '');
    const part = url.pathname.split('/').filter(Boolean);
    const id = (value) => (/^[\w-]{5,80}$/.test(value || '') ? value : null);
    const frame = (value, src) => (id(value) ? { type: 'frame', src: src(value) } : null);

    if (host === 'youtu.be') return frame(part[0], (video) => `https://www.youtube-nocookie.com/embed/${video}`);
    if (host === 'youtube.com') return frame(url.searchParams.get('v') || (['embed', 'shorts', 'live'].includes(part[0]) ? part[1] : null), (video) => `https://www.youtube-nocookie.com/embed/${video}`);
    if (host === 'vimeo.com') return frame(part.find((item) => /^\d+$/.test(item)), (video) => `https://player.vimeo.com/video/${video}`);
    if (host === 'loom.com') return frame(part[1], (video) => `https://www.loom.com/embed/${video}`);
    if (host === 'drive.google.com' && part[0] === 'file') return frame(part[2], (video) => `https://drive.google.com/file/d/${video}/preview`);
    if (/\.(mp4|webm)$/i.test(url.pathname)) return { type: 'file', src: url.href };

    return null;
}

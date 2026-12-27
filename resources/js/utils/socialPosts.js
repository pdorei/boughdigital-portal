const WIDE = /[^\u0000-\u10FF\u2000-\u200D\u2010-\u201F\u2032-\u2037]/u;

/** The same count as SocialPlatform::length() on the server: X counts a link as 23 and emoji as two. */
export function postLength(platform, text) {
    if (platform !== 'x') return [...text].length;
    const short = text.replace(/https?:\/\/\S+/gu, 'x'.repeat(23));

    return [...new Intl.Segmenter().segment(short)].reduce((total, { segment }) => total + (WIDE.test(segment) ? 2 : [...segment].length), 0);
}

/** The posts in the text of a piece: each one stands under a heading with the name of its platform. */
export function postsIn(body, platforms) {
    const posts = Object.fromEntries(platforms.map(({ value }) => [value, []]));
    let current = null;
    body.split('\n').forEach((line) => {
        const heading = line.match(/^#{1,3} (.+)$/);
        if (heading) current = platforms.find(({ label }) => label.toLowerCase() === heading[1].replace(/[*_]/g, '').trim().toLowerCase())?.value || null;
        else if (current) posts[current].push(line);
    });

    return Object.fromEntries(Object.entries(posts).map(([platform, lines]) => [platform, lines.join('\n').trim()]));
}

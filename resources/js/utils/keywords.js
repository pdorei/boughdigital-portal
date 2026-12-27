import { plainText } from '@/editor/format';

export function countWords(text) {
    // Heading and list marks are not words.
    return text.replace(/<[^>]*>/g, '').replace(/^\s*(?:#{1,3}|-|\d+\.)\s+/gm, '').trim().split(/\s+/).filter(Boolean).length;
}

function occurrences(text, keyword) {
    const escaped = keyword.trim().toLowerCase().replace(/[.*+?^${}()|[\]\\]/g, '\\$&').replace(/\s+/g, '\\s+');

    return escaped ? (text.toLowerCase().match(new RegExp(`(?<![\\p{L}\\p{N}])${escaped}(?![\\p{L}\\p{N}])`, 'gu')) || []).length : 0;
}

/**
 * How a keyword is used: count, share of the words, and whether it is in the
 * title and the first 100 words. 0.5% to 2.5% is the target; above 3% reads as stuffing.
 */
export function keywordUse(keyword, title, body) {
    const plain = plainText(body).replace(/<[^>]*>/g, ' ');
    const words = countWords(body);
    const count = occurrences(plain, keyword);
    const density = words ? (count * countWords(keyword) * 100) / words : 0;

    return {
        keyword,
        count,
        density,
        inTitle: occurrences(title, keyword) > 0,
        inIntro: occurrences(plain.trim().split(/\s+/).slice(0, 100).join(' '), keyword) > 0,
        verdict: !count ? 'missing' : density > 3 ? 'stuffed' : density > 2.5 ? 'high' : density < 0.5 ? 'low' : 'good',
    };
}

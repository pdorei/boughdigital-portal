/**
 * Pieces are stored as plain text, one line per paragraph, with a little
 * Markdown: headings, lists, bold, italic and links. Reading and writing the
 * same text always gives the same text back: a line that could not be written
 * back exactly stays as it is. Shared by the editor, the reading view and the
 * collaboration server.
 */
const INLINE = /\[([^[\]]+)\]\((https?:\/\/[^\s()]+|mailto:[^\s()]+)\)|\*\*(?=\S)(.+?)(?<=\S)\*\*(?!\*)|\*(?=[^\s*])([^*]+?)(?<=[^\s*])\*(?!\*)/;
const ITEM = /^((?: {2})*)(-|(\d{1,9})\.) (.*)$/;

function parseInline(text, marks = []) {
    const nodes = [];
    let rest = text;
    while (rest) {
        const match = INLINE.exec(rest);
        const plain = match ? rest.slice(0, match.index) : rest;
        if (plain) nodes.push({ type: 'text', text: plain, ...(marks.length ? { marks } : {}) });
        if (!match) break;
        const [all, label, href, bold, italic] = match;
        const mark = href ? { type: 'link', attrs: { href } } : { type: bold ? 'bold' : 'italic' };
        nodes.push(...parseInline(label ?? bold ?? italic, [...marks, mark]));
        rest = rest.slice(match.index + all.length);
    }

    return nodes;
}

const ORDER = ['link', 'bold', 'italic'];

function writeInline(nodes = [], level = 0) {
    if (level === ORDER.length) return nodes.map((node) => node.text ?? '').join('');
    const markOf = (node) => node.marks?.find((mark) => mark.type === ORDER[level]);
    const same = (a, b) => (a && b ? a.attrs?.href === b.attrs?.href : a === b);
    let out = '';
    for (let start = 0; start < nodes.length;) {
        const mark = markOf(nodes[start]);
        let end = start + 1;
        while (end < nodes.length && same(markOf(nodes[end]), mark)) end += 1;
        const inner = writeInline(nodes.slice(start, end), level + 1);
        start = end;
        if (!mark || !inner.trim()) {
            out += inner;
            continue;
        }
        // Marks sit against the words, never against a space.
        const [, before, words, after] = inner.match(/^(\s*)([\s\S]*?)(\s*)$/);
        out += before + (mark.type === 'link' ? `[${words}](${mark.attrs.href})` : mark.type === 'bold' ? `**${words}**` : `*${words}*`) + after;
    }

    return out;
}

function parseLine(line) {
    const heading = /^(#{1,3}) (.+)$/.exec(line);
    const block = (text) => (heading ? { type: 'heading', attrs: { level: heading[1].length }, content: text } : { type: 'paragraph', ...(text.length ? { content: text } : {}) });
    const parsed = block(parseInline(heading ? heading[2] : line));

    return writeBlock(parsed) === line ? parsed : { type: 'paragraph', content: [{ type: 'text', text: line }] };
}

/** Lines of one list, with deeper lines as lists inside the item above them. */
function parseList(rows) {
    const [{ depth, number }] = rows;
    const list = { type: number === null ? 'bulletList' : 'orderedList', ...(number === null ? {} : { attrs: { start: number } }), content: [] };
    for (let index = 0; index < rows.length;) {
        let end = index + 1;
        while (end < rows.length && rows[end].depth > depth) end += 1;
        const text = parseInline(rows[index].text);
        const inner = rows.slice(index + 1, end);
        list.content.push({ type: 'listItem', content: [{ type: 'paragraph', ...(text.length ? { content: text } : {}) }, ...(inner.length ? [parseList(inner)] : [])] });
        index = end;
    }

    return list;
}

function writeList(list, depth) {
    return list.content.map((item, index) => {
        const mark = list.type === 'orderedList' ? `${(list.attrs?.start ?? 1) + index}.` : '-';

        return item.content.map((block, position) => (position && block.type !== 'paragraph' ? writeList(block, depth + 1) : `${'  '.repeat(position ? depth + 1 : depth)}${position ? '' : `${mark} `}${writeInline(block.content)}`)).join('\n');
    }).join('\n');
}

function writeBlock(block) {
    if (block.type === 'bulletList' || block.type === 'orderedList') return writeList(block, 0);

    return (block.type === 'heading' ? `${'#'.repeat(block.attrs.level)} ` : '') + writeInline(block.content);
}

export function toText(doc) {
    return (doc?.content || []).map(writeBlock).join('\n');
}

export function toDoc(text) {
    const lines = (text || '').replace(/\r\n?/g, '\n').split('\n');
    const content = [];
    for (let index = 0; index < lines.length;) {
        const rows = [];
        for (let match; index + rows.length < lines.length && (match = ITEM.exec(lines[index + rows.length]));) {
            const row = { depth: match[1].length / 2, number: match[3] === undefined ? null : Number(match[3]), text: match[4] };
            if (rows.length ? row.depth === 0 && (row.number === null) !== (rows[0].number === null) : row.depth) break;
            rows.push(row);
        }
        const list = rows.length ? parseList(rows) : null;
        if (list && writeList(list, 0) === lines.slice(index, index + rows.length).join('\n')) {
            content.push(list);
            index += rows.length;
        } else {
            content.push(parseLine(lines[index]));
            index += 1;
        }
    }

    return { type: 'doc', content };
}

/** The words a reader sees, without marks or link addresses. */
export function plainText(text) {
    const read = (node) => node.text ?? (node.content || []).map(read).join(node.type === 'paragraph' || node.type === 'heading' ? '' : '\n');

    return read(toDoc(text));
}

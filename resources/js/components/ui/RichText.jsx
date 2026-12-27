import React, { useMemo } from 'react';
import { toDoc } from '@/editor/format';

const LIST = { bulletList: 'ul', orderedList: 'ol' };

function inline(node, key) {
    return (node.marks || []).reduceRight((inner, mark) => {
        if (mark.type === 'link') return <a key={key} href={mark.attrs.href} target="_blank" rel="noopener noreferrer nofollow">{inner}</a>;

        return mark.type === 'bold' ? <strong key={key}>{inner}</strong> : <em key={key}>{inner}</em>;
    }, <React.Fragment key={key}>{node.text}</React.Fragment>);
}

function block(node, key) {
    if (LIST[node.type]) {
        const Tag = LIST[node.type];

        return <Tag key={key} start={node.attrs?.start}>{node.content.map((item, index) => <li key={index}>{item.content.map(block)}</li>)}</Tag>;
    }
    // One level down: the page itself already has the main heading.
    const Tag = node.type === 'heading' ? `h${node.attrs.level + 1}` : 'p';

    return <Tag key={key}>{node.content ? node.content.map(inline) : <br />}</Tag>;
}

/** The text of a piece for reading. Built from elements, so nothing in the text can run as HTML. */
export default function RichText({ text }) {
    const doc = useMemo(() => toDoc(text), [text]);

    return <div className="reading piece-text">{doc.content.map(block)}</div>;
}

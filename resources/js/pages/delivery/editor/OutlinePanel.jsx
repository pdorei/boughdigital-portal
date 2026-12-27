import React from 'react';
import { ListTree } from 'lucide-react';
import EmptyState from '@/components/ui/EmptyState';

/** The planned outline next to the headings written so far. Choosing a heading finds it in the text. */
export default function OutlinePanel({ piece, draft, find }) {
    const headings = draft.body.split('\n').map((line) => line.match(/^(#{1,3}) (.+)$/)).filter(Boolean).map(([, marks, text]) => ({ level: marks.length, text: text.replace(/[*_]/g, '') }));
    if (!piece.brief.outline && !headings.length) return <EmptyState icon={ListTree} title="No outline yet" copy="Add an outline to the brief, or start with headings in the text." />;

    return (
        <div className="form-stack">
            {piece.brief.outline ? <section><h3 className="card-title">Planned</h3><p className="preserve-lines">{piece.brief.outline}</p></section> : null}
            <section>
                <h3 className="card-title">Written</h3>
                {headings.length ? (
                    <ul className="outline-list">{headings.map((heading, index) => <li key={`${index}-${heading.text}`} style={{ '--level': heading.level }}><button className="client-link link-button" type="button" onClick={() => find(heading.text)}>{heading.text}</button></li>)}</ul>
                ) : <p className="muted">No headings in the text yet.</p>}
            </section>
        </div>
    );
}

import React, { useState } from 'react';
import { CalendarDays, Copy, Link2, Sparkles } from 'lucide-react';
import { planPosts } from '@/api/delivery';
import FormModal from '@/components/forms/FormModal';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { copyText } from '@/utils/copyText';
import { formatNumber } from '@/utils/formatNumber';
import { postLength, postsIn } from '@/utils/socialPosts';

/** One post per platform, taken from the text of the piece. A person copies and places them. */
export default function PostsPanel({ piece, body, busy, act, workspaceSlug, notify, running, onGenerate }) {
    const { formatDate } = useDateFormatter();
    const [modal, setModal] = useState(null);
    const { platforms, dates, website } = piece.posts;
    const posts = postsIn(body, platforms);
    const written = body.trim() !== '';

    return (
        <div className="form-stack">
            <p className="muted text-sm">Each post stands in the text under the name of its platform, so it is checked and approved with the piece. The portal does not post anything: copy a post and place it yourself.</p>
            <div className="inline-actions">
                {piece.can.draft && piece.ai_available ? <Button icon={Sparkles} variant="secondary" disabled={busy || running} aria-live="polite" onClick={() => setModal('write')}>{running ? 'Writing the posts…' : 'Write posts from a page'}</Button> : null}
                {piece.can.plan_posts ? <Button icon={CalendarDays} variant="secondary" disabled={busy} onClick={() => setModal('dates')}>Plan dates</Button> : null}
            </div>
            {piece.can.draft && !piece.ai_available ? <p className="muted text-sm">Claude is not connected, so the posts are written by hand. Start each one with a heading, such as "## Facebook".</p> : null}
            {platforms.map(({ value, label, limit }) => {
                const length = postLength(value, posts[value]);

                return (
                    <section className="score-block" key={value}>
                        <div className="between-row"><strong>{label}</strong>{posts[value] ? <Badge status={length > limit ? 'overdue' : 'done'}>{formatNumber(length)} of {formatNumber(limit)} characters</Badge> : null}</div>
                        <p className="muted text-sm">{dates[value] ? `Planned for ${formatDate(dates[value])}` : 'No date planned'}</p>
                        {posts[value] ? <p className="preserve-lines cell-break">{posts[value]}</p> : <p className="muted">Nothing written yet.</p>}
                        {length > limit ? <p className="text-warning text-sm">This post is too long for {label}. Shorten it in the text.</p> : null}
                        {posts[value] ? <div><Button icon={Copy} variant="secondary" onClick={() => copyText(posts[value], notify, `${label} post copied.`)}>Copy</Button></div> : null}
                    </section>
                );
            })}
            {modal === 'write' ? (
                <FormModal
                    title="Write posts from a page"
                    description={written ? "Claude reads the page and replaces the text of this piece. The current text stays in the history." : "Claude reads one page of the client's own website and writes a post for each platform."}
                    fields={[{ name: 'url', label: 'Address of the page', type: 'url', icon: Link2, value: website, placeholder: 'https://', required: true }]}
                    submitLabel={written ? 'Replace the text' : 'Write posts'}
                    onClose={() => setModal(null)}
                    onSubmit={async ({ url }) => { await onGenerate(url, written); setModal(null); }}
                />
            ) : null}
            {modal === 'dates' ? (
                <FormModal
                    title="Plan dates"
                    description="A reminder for the person who places the posts. Nothing is posted by the portal."
                    fields={platforms.map(({ value, label }) => ({ name: value, label, type: 'date', icon: CalendarDays, value: dates[value] }))}
                    onClose={() => setModal(null)}
                    onSubmit={async (values) => { if (await act(() => planPosts(workspaceSlug, piece.id, values), 'Dates saved.')) setModal(null); }}
                />
            ) : null}
        </div>
    );
}

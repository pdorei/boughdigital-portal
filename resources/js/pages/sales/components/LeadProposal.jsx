import React, { useState } from 'react';
import { ExternalLink, Pencil, Sparkles } from 'lucide-react';
import { publishProposal, queueProposal, saveProposal } from '@/api/sales';
import FormModal from '@/components/forms/FormModal';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import ConfirmDialog from '@/components/ui/ConfirmDialog';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { usePermissions } from '@/hooks/usePermissions';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatNumber } from '@/utils/formatNumber';

const LISTS = { findings: 'What we found', gaps: 'Gaps', quick_wins: 'Quick wins', plan: 'Plan' };

/** A lead's private proposal page: build, edit, then make visible. */
export default function LeadProposal({ lead, busy, change }) {
    const { can } = usePermissions();
    const { workspaceSlug } = useWorkspace();
    const { formatDateTime } = useDateFormatter();
    const [editing, setEditing] = useState(false);
    const [rebuilding, setRebuilding] = useState(false);
    const { proposal } = lead;

    if (!proposal) {
        return (
            <div className="form-stack">
                <p className="muted">No proposal page yet.</p>
                {can('sales.proposals.create') ? <div><Button icon={Sparkles} loading={busy} onClick={() => change(() => queueProposal(workspaceSlug, lead.id), 'Proposal queued.')}>Build proposal page</Button></div> : null}
            </div>
        );
    }

    const editable = can('sales.proposals.update');

    return (
        <div className="form-stack">
            <div className="inline-actions"><Badge status={proposal.stage}>{proposal.stage_label}</Badge><Badge status={proposal.is_public ? 'live' : 'draft'}>{proposal.is_public ? 'Visible by link' : 'Private'}</Badge></div>
            {proposal.note ? <p className="notice notice-warning">{proposal.note}</p> : null}
            <p className="muted text-sm">{proposal.views ? `Opened ${proposal.views} times, last on ${formatDateTime(proposal.last_viewed_at)}.` : 'Not opened yet.'}</p>
            {proposal.figures ? (
                <p className="muted text-sm">
                    {[proposal.figures.traffic !== undefined && `${formatNumber(proposal.figures.traffic)} visits a month`, proposal.figures.gap !== undefined && `${formatNumber(proposal.figures.gap)} missing keywords`, proposal.figures.value && `US$${formatNumber(proposal.figures.value)} in ad clicks`].filter(Boolean).join(' · ')}
                    {proposal.figures.competitors?.length ? `. Competitors: ${proposal.figures.competitors.join(', ')}` : ''}
                </p>
            ) : null}
            {proposal.review ? (
                <details className="notice">
                    <summary>What we looked at (staff only)</summary>
                    {[['Good', proposal.review.strengths], ['To improve', proposal.review.improvements], ['Not available', proposal.review.missing]].map(([label, lines]) => (lines?.length ? <div key={label}><strong>{label}</strong><ul className="plain-list">{lines.map((line) => <li key={line}>{line}</li>)}</ul></div> : null))}
                    {proposal.review.pages?.length ? <><strong>Pages read</strong><ul className="plain-list">{proposal.review.pages.map((url) => <li className="cell-break" key={url}>{url}</li>)}</ul></> : null}
                    {proposal.review.contact_url ? <p><a className="link" href={proposal.review.contact_url} target="_blank" rel="noopener noreferrer">Contact page</a></p> : null}
                </details>
            ) : null}
            {proposal.content?.headline ? <h3 className="card-title">{proposal.content.headline}</h3> : null}
            {Object.entries(LISTS).map(([key, label]) => (proposal.content?.[key]?.length ? <div key={key}><strong>{label}</strong><ul className="plain-list">{proposal.content[key].map((line) => <li key={line}>{line}</li>)}</ul></div> : null))}
            {proposal.content?.examples?.length ? <div><strong>Examples of our work</strong><ul className="plain-list">{proposal.content.examples.map((example) => <li key={example.id}><a className="link break-all" href={example.url} target="_blank" rel="noopener noreferrer">{example.title}</a></li>)}</ul></div> : null}
            <div className="inline-actions">
                {editable ? <Button icon={Pencil} variant="secondary" onClick={() => setEditing(true)}>Edit page</Button> : null}
                {editable && proposal.content?.headline ? <Button variant={proposal.is_public ? 'secondary' : 'accent'} loading={busy} onClick={() => change(() => publishProposal(workspaceSlug, lead.id, !proposal.is_public), proposal.is_public ? 'The page is private again.' : 'Anyone with the link can now open the page.')}>{proposal.is_public ? 'Make private' : 'Make visible by link'}</Button> : null}
                {proposal.is_public ? <Button icon={ExternalLink} variant="secondary" href={proposal.url} target="_blank" rel="noopener noreferrer">Open page</Button> : null}
                {can('sales.proposals.create') && ['ready', 'blocked'].includes(proposal.stage) ? <Button icon={Sparkles} variant="secondary" loading={busy} onClick={() => (proposal.content?.headline ? setRebuilding(true) : change(() => queueProposal(workspaceSlug, lead.id), 'Proposal queued again.'))}>Build again</Button> : null}
            </div>
            {rebuilding ? (
                <ConfirmDialog
                    title="Write this page again?"
                    description={proposal.is_public ? 'Make the page private first, so nobody sees the new text before you.' : 'The new text replaces the current one, with your edits. If it fails, the current text stays.'}
                    confirmLabel="Build again"
                    loading={busy}
                    onCancel={() => setRebuilding(false)}
                    onConfirm={async () => {
                        await change(() => queueProposal(workspaceSlug, lead.id, true), 'Proposal queued again.');
                        setRebuilding(false);
                    }}
                />
            ) : null}
            {editing ? (
                <FormModal
                    title="Edit proposal page"
                    description="Write one point per line."
                    wide
                    fields={[
                        { name: 'headline', label: 'Headline', value: proposal.content?.headline, required: true },
                        ...Object.entries(LISTS).map(([name, label]) => ({ name, label, type: 'textarea', rows: 5, value: (proposal.content?.[name] || []).join('\n') })),
                        { name: 'booking_url', label: 'Booking link (empty uses the one under Schedule)', type: 'url', value: proposal.content?.booking_url },
                    ]}
                    onClose={() => setEditing(false)}
                    onSubmit={async (values) => {
                        const lines = Object.fromEntries(Object.keys(LISTS).map((name) => [name, (values[name] || '').split('\n').map((line) => line.trim()).filter(Boolean)]));
                        await saveProposal(workspaceSlug, lead.id, { ...values, ...lines });
                        setEditing(false);
                        change(() => Promise.resolve({}), 'Proposal page saved.');
                    }}
                />
            ) : null}
        </div>
    );
}

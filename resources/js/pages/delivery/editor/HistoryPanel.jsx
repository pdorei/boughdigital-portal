import React from 'react';
import { RotateCcw } from 'lucide-react';
import { restoreBrief, restoreVersion } from '@/api/delivery';
import DetailList from '@/components/ui/DetailList';
import RowActions from '@/components/ui/RowActions';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { BRIEF_PARTS } from '@/pages/delivery/editor/briefParts';
import { formatNumber } from '@/utils/formatNumber';

const REASONS = { autosave: 'Before an editing session', submitted: 'Submitted', replaced: 'Before restoring an older version', unsaved: 'Typed while the text was changed elsewhere', before_ai: 'Before a draft by Claude', ai_draft: 'Draft by Claude' };
const SOURCES = { person: 'Written by hand', ai: 'Written by Claude', restored: 'Restored' };

export default function HistoryPanel({ piece, act, workspaceSlug }) {
    const { formatDateTime } = useDateFormatter();

    return (
        <div className="form-stack">
            <h3 className="card-title">Saved versions</h3>
            {piece.versions.length ? (
                <ul className="list">
                    {piece.versions.map((version) => (
                        <li className="list-row list-row-center" key={version.id}>
                            <span><strong>{REASONS[version.reason] || version.reason}</strong><span className="cell-sub">{formatNumber(version.words || 0)} words · {version.by || 'Former member'} · {formatDateTime(version.at)}</span></span>
                            {piece.can.edit ? <RowActions label={`Open actions for version ${version.revision}`} actions={[{ label: 'Restore', icon: RotateCcw, confirm: { title: 'Restore this version?', description: 'The current text is replaced. A copy of it stays in the history.', confirmLabel: 'Restore' }, onClick: () => act(() => restoreVersion(workspaceSlug, piece.id, version.id), 'Version restored.') }]} /> : null}
                        </li>
                    ))}
                </ul>
            ) : <p className="muted">Versions are kept once the piece has text.</p>}
            {piece.brief_versions.length ? (
                <>
                    <h3 className="card-title">Earlier briefs</h3>
                    <ul className="list">
                        {piece.brief_versions.map((version, index) => (
                            <li className="list-row" key={version.id}>
                                <details className="grow">
                                    <summary><strong>Version {version.version}{index === 0 ? ', in use' : ''}</strong><span className="cell-sub">{SOURCES[version.source] || version.source} · {version.by || 'Former member'} · {formatDateTime(version.at)}</span></summary>
                                    <DetailList single items={Object.entries(version.brief || {}).filter(([, text]) => text).map(([part, text]) => ({ label: BRIEF_PARTS[part] || part, value: <span className="preserve-lines">{text}</span>, block: true }))} />
                                </details>
                                {index > 0 && piece.can.manage ? <RowActions label={`Open actions for brief version ${version.version}`} actions={[{ label: 'Restore', icon: RotateCcw, confirm: { title: 'Restore this brief?', description: 'The current brief stays in the history.', confirmLabel: 'Restore' }, onClick: () => act(() => restoreBrief(workspaceSlug, piece.id, version.id), 'Brief restored.') }]} /> : null}
                            </li>
                        ))}
                    </ul>
                </>
            ) : null}
            <h3 className="card-title">Steps</h3>
            <ul className="list">
                {piece.transitions.map((row) => <li className="list-row" key={row.id}><span><strong>{row.to}</strong><span className="cell-sub">{row.by || 'Automatic'} · {formatDateTime(row.at)}</span>{row.note ? <span className="cell-sub preserve-lines">{row.note}</span> : null}</span></li>)}
            </ul>
        </div>
    );
}

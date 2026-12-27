import React, { useState } from 'react';
import { Award } from 'lucide-react';
import { confirmWriterOfMonth, getWriterRanking } from '@/api/people';
import Select from '@/components/forms/Select';
import Resource from '@/components/ui/Resource';
import RowActions from '@/components/ui/RowActions';
import Table from '@/components/ui/Table';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMonthYear } from '@/utils/date';
import { formatNumber } from '@/utils/formatNumber';

const monthName = (month) => formatMonthYear(`${month}-01`);
const figure = (value, format = String) => (value === null ? '—' : format(value));

/** Writers of one finished month, best first. An Admin confirms the writer of the month. */
export default function WriterRanking() {
    const { workspaceSlug } = useWorkspace();
    const { feedback, run } = useAction();
    const [month, setMonth] = useState('');
    const resource = useResource(() => getWriterRanking(workspaceSlug, month ? { month } : {}), [month]);

    async function confirm(row) {
        const response = await run(() => confirmWriterOfMonth(workspaceSlug, { month: resource.data.month, writer: row.id }), `${row.name} is writer of the month.`);
        if (response) resource.setData(response.data);
    }

    return (
        <div className="form-stack">
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <Resource resource={resource} label="Comparing writers">
                {(ranking) => (
                    <>
                        <Select label="Month" value={ranking.month} onChange={(event) => setMonth(event.target.value)} options={ranking.months.map((value) => ({ value, label: monthName(value) }))} />
                        {ranking.award ? <p><Award size={16} aria-hidden="true" /> Writer of the month: <strong>{ranking.award.name}</strong></p> : null}
                        {ranking.proposal ? <p>The figures point to <strong>{ranking.proposal.name}</strong>. Open the actions of a writer to confirm, or choose someone else.</p> : null}
                        <Table wide rows={ranking.rows} rowKey={(row) => row.id} columns={[
                            { key: 'name', label: 'Writer', render: (row) => <strong>{row.name}</strong> },
                            { key: 'points', label: 'Points', render: (row) => figure(row.points) },
                            { key: 'score', label: 'Score', render: (row) => figure(row.score) },
                            { key: 'output', label: 'Output', render: (row) => <>{formatNumber(row.words)} words<span className="cell-sub">{row.pieces} pieces</span></> },
                            { key: 'on_time', label: 'On time', render: (row) => figure(row.on_time, (value) => `${value}%`) },
                            { key: 'results', label: 'Results', render: (row) => <>{figure(row.clicks, formatNumber)} clicks a piece<span className="cell-sub">{figure(row.keywords, formatNumber)} keywords in the top 10</span></> },
                            ranking.can.confirm && { key: 'actions', label: 'Actions', render: (row) => <RowActions label={`Open actions for ${row.name}`} actions={[row.points !== null && row.id !== ranking.award?.id ? { label: 'Make writer of the month', icon: Award, confirm: { title: `Make ${row.name} writer of the month?`, description: `For ${monthName(ranking.month)}. ${row.name} gets a notification.`, confirmLabel: 'Confirm' }, onClick: () => confirm(row) } : null]} /> },
                        ].filter(Boolean)} />
                        <p className="muted text-sm">Points are the average of four parts: the Team Leader score, words against the most productive writer, pieces on time, and clicks per live piece against the best writer. A part without figures does not count. Without a score there are no points.</p>
                    </>
                )}
            </Resource>
        </div>
    );
}

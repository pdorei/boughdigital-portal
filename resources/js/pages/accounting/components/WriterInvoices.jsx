import React, { useState } from 'react';
import { CalendarDays, CheckCheck, CloudUpload, Download, Eye, MessageCircleQuestion, UserRound } from 'lucide-react';
import { approveMatchedInvoices, getWriterInvoices, reviewWriterInvoice, writerInvoiceUrl } from '@/api/money';
import FormModal from '@/components/forms/FormModal';
import Input from '@/components/forms/Input';
import Badge from '@/components/ui/Badge';
import ConfirmDialog from '@/components/ui/ConfirmDialog';
import Button from '@/components/ui/Button';
import EmptyState from '@/components/ui/EmptyState';
import Modal from '@/components/ui/Modal';
import Resource from '@/components/ui/Resource';
import RowActions from '@/components/ui/RowActions';
import MoreTable from '@/components/ui/MoreTable';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { usePermissions } from '@/hooks/usePermissions';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';
import PayLines from '@/pages/accounting/components/PayLines';
import { formatNumber } from '@/utils/formatNumber';
import { formatMoney } from '@/utils/money';

export default function WriterInvoices() {
    const { can } = usePermissions();
    const { workspaceSlug } = useWorkspace();
    const { formatDateTime } = useDateFormatter();
    const { busy, feedback, notify, run } = useAction();
    const { formatDate } = useDateFormatter();
    const [extra, setExtra] = useState({});
    const { xero } = extra;
    const [month, setMonth] = useState(() => new Date().toLocaleDateString('en-CA').slice(0, 7));
    const [modal, setModal] = useState(null);
    const resource = useResource(() => getWriterInvoices(workspaceSlug, month).then((response) => { setExtra(response); return response; }), [month]);

    const matched = (resource.data || []).filter((row) => row.invoice?.status === 'matched');
    const sum = (rows, read) => formatMoney(rows.reduce((total, row) => total + Number(read(row) || 0), 0));

    async function approveAll() {
        const response = await run(() => approveMatchedInvoices(workspaceSlug, month));
        setModal(null);
        if (!response) return;
        notify(`${response.data.approved} approved for payment.`);
        resource.reload();
    }

    async function toXero(row) {
        if (await run(() => reviewWriterInvoice(workspaceSlug, row.invoice.id, 'xero', null), 'Saved in Xero as a draft bill.')) resource.reload();
    }

    return (
        <div className="form-stack">
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <div className="filter-bar"><Input icon={CalendarDays} type="month" label="Month" value={month} onChange={(event) => event.target.value && setMonth(event.target.value)} />{matched.length && can('money.payments.approve') ? <Button icon={CheckCheck} variant="accent" onClick={() => setModal({ type: 'all' })}>Approve all that match ({matched.length})</Button> : null}</div>
            <p className="muted text-sm">Pay is worked out from pieces the client approved in the month, up to the words in the brief. Approving allows the payment. It does not pay.{extra.pay_run ? ` Pay day for this month is ${formatDate(extra.pay_run)}.` : ''}</p>
            <Resource resource={resource} label="Loading writer invoices">
                {(rows) => (rows.length ? (
                    <>
                    <p>Calculated <strong>{sum(rows, (row) => row.calculated)}</strong>, invoiced <strong>{sum(rows, (row) => row.invoice?.amount)}</strong>, approved <strong>{sum(rows.filter((row) => row.invoice?.status === 'approved'), (row) => row.invoice.amount)}</strong>. {rows.filter((row) => row.invoice).length} of {rows.length} uploaded, {rows.filter((row) => row.invoice && Number(row.invoice.difference) !== 0).length} with a difference.</p>
                    <MoreTable rows={rows} rowKey={(row) => row.writer.id} columns={[
                        { key: 'writer', label: 'Writer', render: (row) => <><strong>{row.writer.name}</strong><span className="cell-sub">{row.pieces} pieces, {formatNumber(row.words)} paid words</span></> },
                        { key: 'calculated', label: 'Calculated', cellClassName: 'cell-nowrap', render: (row) => <>{formatMoney(row.calculated)}{row.missing_rates ? <span className="cell-sub">{row.missing_rates} without a rate</span> : null}</> },
                        { key: 'amount', label: 'Invoice', cellClassName: 'cell-nowrap', render: (row) => (row.invoice ? formatMoney(row.invoice.amount) : <span className="table-muted">Not uploaded</span>) },
                        { key: 'difference', label: 'Difference', cellClassName: 'cell-nowrap', render: (row) => (row.invoice ? formatMoney(row.invoice.difference) : '—') },
                        { key: 'status', label: 'Status', render: (row) => (row.invoice ? <><Badge status={row.invoice.status}>{row.invoice.status_label}</Badge>{row.invoice.xero ? <span className="cell-sub">Xero: {row.invoice.xero.toLowerCase()}</span> : null}</> : '—') },
                        { key: 'actions', label: 'Actions', render: (row) => {
                            const open = row.invoice && row.invoice.status !== 'approved';

                            return <RowActions label={`Open actions for ${row.writer.name}`} actions={[
                                { label: 'View details', icon: Eye, onClick: () => setModal({ type: 'view', row }) },
                                row.invoice ? { label: 'Download invoice', icon: Download, href: writerInvoiceUrl(workspaceSlug, row.invoice.id) } : null,
                                open && can('money.writer_invoices.review') ? { label: 'Ask the writer', icon: MessageCircleQuestion, onClick: () => setModal({ type: 'query', row }) } : null,
                                xero && row.invoice?.status === 'approved' && !row.invoice.xero && can('money.payments.approve') ? { label: 'Create draft bill in Xero', icon: CloudUpload, confirm: { title: 'Create this bill in Xero?', description: `${formatMoney(row.invoice.amount)} for ${row.writer.name}, saved as a draft. It does not pay.`, confirmLabel: 'Create draft' }, onClick: () => toXero(row) } : null,
                                open && can('money.payments.approve') ? { label: 'Approve for payment', icon: CheckCheck, onClick: () => setModal({ type: 'approve', row }) } : null,
                            ]} />;
                        } },
                    ]} />
                    </>
                ) : <EmptyState icon={UserRound} title="No writers" copy="Active writers of this workspace appear here." />)}
            </Resource>
            {modal?.type === 'all' ? <ConfirmDialog title="Approve all that match?" description={`${matched.length} invoices, ${sum(matched, (row) => row.invoice.amount)} together. Each one matches what the portal worked out. This does not pay.`} confirmLabel="Approve all" variant="accent" loading={Boolean(busy)} onCancel={() => setModal(null)} onConfirm={approveAll} /> : null}
            {modal?.type === 'view' ? (
                <Modal title={modal.row.writer.name} description={`Pieces for ${month}`} wide onClose={() => setModal(null)}>
                    <PayLines lines={modal.row.lines} />
                    {modal.row.invoice ? <ul className="list">{modal.row.invoice.events.map((event) => <li className="list-row" key={`${event.action}-${event.at}`}><span><strong className="capitalize">{event.action}</strong>{event.by ? ` by ${event.by}` : ''}{event.note ? <span className="cell-sub">{event.note}</span> : null}</span><span className="muted">{formatDateTime(event.at)}</span></li>)}</ul> : null}
                </Modal>
            ) : null}
            {['query', 'approve'].includes(modal?.type) ? (
                <FormModal
                    title={modal.type === 'query' ? `Ask ${modal.row.writer.name}` : `Approve ${formatMoney(modal.row.invoice.amount)} for ${modal.row.writer.name}?`}
                    description={modal.type === 'approve' && modal.row.invoice.status !== 'matched' ? 'The amounts do not match. Say why you approve the difference.' : null}
                    fields={[{ name: 'note', label: modal.type === 'query' ? 'What should they check?' : 'Note', type: 'textarea', rows: 4 }]}
                    submitLabel={modal.type === 'query' ? 'Send question' : 'Approve'}
                    onClose={() => setModal(null)}
                    onSubmit={async ({ note }) => {
                        await reviewWriterInvoice(workspaceSlug, modal.row.invoice.id, modal.type, note);
                        setModal(null);
                        notify(modal.type === 'query' ? 'The writer was told.' : 'Approved for payment.');
                        resource.reload();
                    }}
                />
            ) : null}
        </div>
    );
}

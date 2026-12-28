import React, { useState } from 'react';
import { BadgeDollarSign, Ban, BellRing, CalendarPlus, CircleCheck, CloudUpload, Eye, FileCheck2, FileDown, FilePen, Hourglass, Landmark, ListChecks, Pencil, Plus, Printer, ReceiptText, TriangleAlert } from 'lucide-react';
import { actOnInvoice, draftNextMonth, getInvoices, invoiceDocumentUrl, invoicePdfUrl, invoiceWordUrl } from '@/api/money';
import FilterBar from '@/components/forms/FilterBar';
import FormModal from '@/components/forms/FormModal';
import Select from '@/components/forms/Select';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import DetailList from '@/components/ui/DetailList';
import EmptyState from '@/components/ui/EmptyState';
import ErrorState from '@/components/ui/ErrorState';
import LoadingState from '@/components/ui/LoadingState';
import Modal from '@/components/ui/Modal';
import Pagination from '@/components/ui/Pagination';
import RowActions from '@/components/ui/RowActions';
import StatsGrid from '@/components/ui/StatsGrid';
import Table from '@/components/ui/Table';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { usePaginatedList } from '@/hooks/usePaginatedList';
import { usePermissions } from '@/hooks/usePermissions';
import { useWorkspace } from '@/hooks/useWorkspace';
import InvoiceChecks from '@/pages/accounting/components/InvoiceChecks';
import InvoiceDetails from '@/pages/accounting/components/InvoiceDetails';
import InvoiceForm from '@/pages/accounting/components/InvoiceForm';
import { formatMoney } from '@/utils/money';
import { NEEDS_ATTENTION } from '@/utils/statTones';

const STATUSES = { draft: 'Draft', issued: 'Outstanding', overdue: 'Overdue', paid: 'Paid', void: 'Void' };

export default function Invoices() {
    const { can } = usePermissions();
    const { workspaceSlug } = useWorkspace();
    const { formatDate } = useDateFormatter();
    const { busy, feedback, notify, run } = useAction();
    const [extra, setExtra] = useState(null);
    const [modal, setModal] = useState(null);
    const list = usePaginatedList((params) => getInvoices(workspaceSlug, params).then((response) => { setExtra(response); return response; }), { initialFilters: { status: '', client_id: '' }, perPage: 25 });

    async function act(invoice, action, message) {
        if (await run(() => actOnInvoice(workspaceSlug, invoice.id, action), message)) list.reload();
    }

    async function draftAll() {
        const response = await run(() => draftNextMonth(workspaceSlug));
        if (!response) return;
        const { created } = response.data;
        notify(created ? `${created} ${created === 1 ? 'draft' : 'drafts'} created for next month. Check each one before it is issued.` : 'Nothing to draft: every active client already has an invoice for next month, or has no approved pieces to charge for.');
        list.reload();
    }

    const actions = (invoice) => {
        const open = ['issued', 'overdue'].includes(invoice.status);

        return [
            { label: 'View', icon: Eye, onClick: () => setModal({ type: 'view', invoice }) },
            { label: 'Download as PDF', icon: FileDown, onClick: () => window.location.assign(invoicePdfUrl(workspaceSlug, invoice.id)) },
            { label: 'Print', icon: Printer, onClick: () => window.open(invoiceDocumentUrl(workspaceSlug, invoice.id), '_blank', 'noopener') },
            { label: 'Download as Word', icon: FileDown, onClick: () => window.location.assign(invoiceWordUrl(workspaceSlug, invoice.id)) },
            invoice.status === 'draft' && can('money.invoices.update') ? { label: 'Edit', icon: Pencil, onClick: () => setModal({ type: 'form', invoice }) } : null,
            invoice.status === 'draft' && extra?.can_approve ? { label: 'Issue', icon: FileCheck2, confirm: { title: `Issue invoice ${invoice.number || ''}?`, description: 'Its amounts and exchange rate are fixed. Nothing is sent to Xero or to the client.', confirmLabel: 'Issue' }, onClick: () => act(invoice, 'issue', 'Invoice issued.') } : null,
            open && extra?.xero && extra?.can_approve && !invoice.xero ? { label: 'Create draft in Xero', icon: CloudUpload, confirm: { title: `Create invoice ${invoice.number} in Xero?`, description: 'It is saved there as a draft. Someone still approves and sends it in Xero.', confirmLabel: 'Create draft' }, onClick: () => act(invoice, 'xero', 'Saved in Xero as a draft.') } : null,
            open && can('money.invoices.remind') ? { label: 'Write a reminder', icon: BellRing, onClick: () => act(invoice, 'remind', 'The reminder is in the outbox. A Super Admin approves it first, then the Team Leader.') } : null,
            open && can('money.invoices.update') ? { label: 'Mark as paid', icon: BadgeDollarSign, onClick: () => setModal({ type: 'paid', invoice }) } : null,
            open && extra?.can_approve ? { label: 'Void', icon: Ban, variant: 'danger', confirm: { title: `Void invoice ${invoice.number}?`, description: 'It no longer counts as income. This cannot be undone.', confirmLabel: 'Void invoice' }, onClick: () => act(invoice, 'void', 'Invoice voided.') } : null,
        ];
    };
    const total = (row, note) => ({ value: formatMoney(row.aud, 'AUD', 0), trend: `${row.count} ${note}` });

    return (
        <div className="form-stack">
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            {extra ? (
                <StatsGrid stats={[
                    { label: 'Paid this month', ...total(extra.totals.paid, 'invoices, in AUD'), icon: CircleCheck, variant: 'emerald' },
                    { label: 'Outstanding', ...total(extra.totals.outstanding, 'not due yet'), icon: Hourglass, variant: 'blue' },
                    { label: 'Overdue', ...total(extra.totals.overdue, 'past the due date'), icon: TriangleAlert, ...(extra.totals.overdue.count ? NEEDS_ATTENTION : { variant: 'success' }) },
                    { label: 'Drafts', value: extra.totals.drafts, trend: 'Not issued', icon: FilePen, variant: 'violet' },
                ]} />
            ) : null}
            <div className="inline-actions"><Button icon={ListChecks} variant="secondary" onClick={() => setModal({ type: 'checks' })}>Invoice checks</Button><Button icon={Landmark} variant="secondary" onClick={() => setModal({ type: 'details' })}>Invoice details</Button></div>
            <FilterBar>
                <Select label="Status" value={list.filters.status} onChange={(event) => list.setFilter('status', event.target.value)} options={[{ value: '', label: 'Any status' }, ...Object.entries(STATUSES).map(([value, label]) => ({ value, label }))]} />
                <Select label="Client" value={list.filters.client_id} onChange={(event) => list.setFilter('client_id', event.target.value)} options={[{ value: '', label: 'All clients' }, ...(extra?.clients || [])]} />
                {can('money.invoices.create') ? <Button icon={CalendarPlus} variant="secondary" loading={busy} onClick={draftAll}>Draft next month</Button> : null}
                {can('money.invoices.create') ? <Button icon={Plus} variant="accent" onClick={() => setModal({ type: 'form', invoice: null })} disabled={!extra}>New invoice</Button> : null}
            </FilterBar>
            {list.error ? <ErrorState title="Could not load invoices" copy={list.error} /> : null}
            {list.loading ? <LoadingState label="Loading invoices" /> : list.rows.length ? (
                <>
                    <Table rows={list.rows} rowKey={(invoice) => invoice.id} columns={[
                        { key: 'number', label: 'Invoice', render: (invoice) => <><button className="client-link link-button" type="button" onClick={() => setModal({ type: 'view', invoice })}>{invoice.number ? `No. ${invoice.number}` : 'Draft'}</button><span className="cell-sub">{invoice.client.name}</span></> },
                        { key: 'status', label: 'Status', render: (invoice) => <><Badge status={invoice.status}>{STATUSES[invoice.status]}</Badge>{invoice.xero ? <span className="cell-sub">Xero: {invoice.xero.toLowerCase()}</span> : null}</> },
                        { key: 'issue_date', label: 'Issued', cellClassName: 'cell-nowrap', render: (invoice) => formatDate(invoice.issue_date) },
                        { key: 'due_date', label: 'Due', cellClassName: 'cell-nowrap', render: (invoice) => formatDate(invoice.due_date) },
                        { key: 'total', label: 'Total', cellClassName: 'cell-nowrap', render: (invoice) => <>{formatMoney(invoice.total, invoice.currency)}{invoice.currency !== 'AUD' && invoice.total_aud !== null ? <span className="cell-sub">{invoice.rate_fixed ? '' : 'About '}{formatMoney(invoice.total_aud)} at {Number(invoice.rate_to_aud)}</span> : null}</> },
                        { key: 'actions', label: 'Actions', render: (invoice) => <RowActions label={`Open actions for invoice ${invoice.number || invoice.id}`} actions={actions(invoice)} /> },
                    ]} />
                    <Pagination meta={list.meta} onPageChange={list.setPage} />
                </>
            ) : <EmptyState icon={ReceiptText} title="No invoices" copy="Create the first invoice or change the filters." />}
            {modal?.type === 'checks' ? <InvoiceChecks onClose={() => setModal(null)} /> : null}
            {modal?.type === 'details' ? <InvoiceDetails onClose={() => setModal(null)} onSaved={() => { setModal(null); notify('Invoice details saved.'); }} /> : null}
            {modal?.type === 'form' ? <InvoiceForm invoice={modal.invoice} clients={extra.clients} currencies={extra.currencies} onClose={() => setModal(null)} onSaved={() => { setModal(null); notify('Invoice saved as a draft.'); list.reload(); }} /> : null}
            {modal?.type === 'paid' ? <FormModal title="Mark as paid" description={`Invoice ${modal.invoice.number}, ${formatMoney(modal.invoice.total, modal.invoice.currency)}. This records the payment. It does not move money.`} fields={[{ name: 'paid_at', label: 'Paid on', type: 'date', icon: BadgeDollarSign, value: new Date().toLocaleDateString('en-CA'), required: true }]} submitLabel="Mark as paid" onClose={() => setModal(null)} onSubmit={async (values) => { await actOnInvoice(workspaceSlug, modal.invoice.id, 'paid', values); setModal(null); notify('Payment recorded.'); list.reload(); }} /> : null}
            {modal?.type === 'view' ? (
                <Modal title={modal.invoice.number ? `Invoice ${modal.invoice.number}` : 'Draft invoice'} description={modal.invoice.client.name} wide onClose={() => setModal(null)}>
                    <Table rows={modal.invoice.lines.map((line, index) => ({ ...line, index }))} rowKey={(line) => line.index} columns={[{ key: 'description', label: 'Description' }, { key: 'quantity', label: 'Quantity', render: (line) => Number(line.quantity) }, { key: 'unit_price', label: 'Price', cellClassName: 'cell-nowrap', render: (line) => formatMoney(line.unit_price, modal.invoice.currency) }, { key: 'amount', label: 'Amount', cellClassName: 'cell-nowrap', render: (line) => formatMoney(line.amount, modal.invoice.currency) }]} />
                    <DetailList single items={[
                        modal.invoice.bill_to && { label: 'Client address', value: modal.invoice.bill_to },
                        { label: 'Subtotal', value: formatMoney(modal.invoice.subtotal, modal.invoice.currency) },
                        { label: 'GST', value: modal.invoice.gst ? formatMoney(modal.invoice.gst_amount, modal.invoice.currency) : 'Not charged' },
                        { label: 'Total', value: <strong>{formatMoney(modal.invoice.total, modal.invoice.currency)}</strong> },
                        modal.invoice.currency !== 'AUD' && { label: 'In AUD', value: modal.invoice.total_aud === null ? 'Fixed when the invoice is issued' : `${modal.invoice.rate_fixed ? '' : 'About '}${formatMoney(modal.invoice.total_aud)} at ${Number(modal.invoice.rate_to_aud)}${modal.invoice.rate_fixed ? '' : '. Fixed when the invoice is issued'}` },
                        modal.invoice.paid_at && { label: 'Paid on', value: formatDate(modal.invoice.paid_at) },
                    ]} />
                </Modal>
            ) : null}
        </div>
    );
}

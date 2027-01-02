import React, { useState } from 'react';
import { CalendarDays, Clock, Eye, FileText, Settings2, Trash2 } from 'lucide-react';
import { getRetention, previewRetention, removeExpired, saveRetention } from '@/api/operations';
import FormModal from '@/components/forms/FormModal';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import ConfirmDialog from '@/components/ui/ConfirmDialog';
import DetailList from '@/components/ui/DetailList';
import Resource from '@/components/ui/Resource';
import Modal from '@/components/ui/Modal';
import Table from '@/components/ui/Table';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { useResource } from '@/hooks/useResource';
import { formatNumber } from '@/utils/formatNumber';

// An earlier setting may still be shorter than a day.
const period = (hours) => (hours % 24 ? `${hours} hours` : hours === 24 ? '1 day' : `${hours / 24} days`);
const expired = (service) => service.stock.reduce((sum, row) => sum + row.expired, 0);

const TERMS = {
    upwork: 'Upwork allows its data to be kept for 24 hours, longer only with its written permission. Shortly before the time is over the portal removes jobs without a proposal and empties the job of the others. Your letters, bids and answers stay.',
    semrush: 'Semrush allows its data to be kept for one month, longer only with its written consent. Keywords and figures people typed or imported, and figures of Google, stay.',
};

function Stock({ rows, removes = false }) {
    return (
        <Table rows={rows} rowKey={(row) => row.key} columns={[
            { key: 'label', label: 'Data' },
            { key: 'stored', label: 'Stored', render: (row) => formatNumber(row.stored) },
            { key: 'expired', label: removes ? 'Would go now' : 'Expired', render: (row) => formatNumber(row.expired) },
            removes ? { key: 'stays', label: 'Stays', render: (row) => formatNumber(row.stored - row.expired) } : null,
        ].filter(Boolean)} />
    );
}

function Service({ service, busy, onEdit, onPreview, onRemove }) {
    const { formatDate, formatDateTime } = useDateFormatter();
    const removes = service.mode === 'delete';

    return (
        <section className="form-stack" aria-label={service.label}>
            <div className="between-row">
                <h3 className="card-title">{service.label} <Badge status={removes ? 'active' : 'check'}>{removes ? 'Removes expired data' : 'Only counts, removes nothing'}</Badge></h3>
                <div className="inline-actions">
                    <Button icon={Settings2} variant="secondary" onClick={onEdit}>Change</Button>
                    <Button icon={Eye} variant="secondary" loading={busy} onClick={onPreview}>Preview</Button>
                    {removes ? <Button icon={Trash2} variant="secondary" disabled={busy || !expired(service)} onClick={onRemove}>Remove now</Button> : null}
                </div>
            </div>
            <p className="muted text-sm">{TERMS[service.key]}</p>
            {service.capped ? <p className="notice notice-warning" role="status">{period(service.capped)} was saved, but no written permission of {service.label} is on record. Data is kept for {period(service.hours)} until you record the permission under Change.</p> : null}
            {service.blocked ? <p className="text-sm" role="status">{service.blocked}</p> : null}
            <DetailList items={[
                { label: 'Kept for', value: period(service.hours) },
                { label: 'Longest allowed', value: period(service.consent ? service.limit_with_consent : service.limit) },
                { label: 'Last removal', value: service.removed_at ? formatDateTime(service.removed_at) : 'Never' },
                { label: 'Written permission', value: service.consent ? `${service.consent.date ? `${formatDate(service.consent.date)}. ` : ''}${service.consent.reference} (${service.consent.by}, ${formatDateTime(service.consent.at)})` : 'None' },
                service.key === 'semrush' ? { label: 'Claude may read it', value: service.consent?.ai ? 'Yes' : 'No' } : null,
            ].filter(Boolean)} />
            <Stock rows={service.stock} />
        </section>
    );
}

/** How long data of Upwork and Semrush is kept. Nothing is removed until a Super Admin switches it on. */
export default function DataRetention() {
    const { formatDateTime } = useDateFormatter();
    const { busy, feedback, notify, run } = useAction();
    const resource = useResource(getRetention);
    const [modal, setModal] = useState(null);
    const service = modal?.service;

    async function preview(chosen) {
        const response = await run(() => previewRetention(chosen.key), null);
        if (response) {
            setModal({ type: 'preview', service: chosen, result: response.data });
            resource.reload();
        }
    }

    async function remove() {
        const response = await run(() => removeExpired(service.key), null);
        setModal(null);
        if (response) {
            notify(response.data.error ? 'Not everything was removed. The next run goes on from there.' : `${formatNumber(response.data.total)} expired records removed.`, response.data.error ? 'error' : 'success');
            resource.reload();
        }
    }

    return (
        <div className="form-stack">
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <Resource resource={resource} label="Loading data retention">
                {({ services, history }) => (
                    <div className="page-stack">
                        {services.map((row) => <Service key={row.key} service={row} busy={busy} onEdit={() => setModal({ type: 'edit', service: row })} onPreview={() => preview(row)} onRemove={() => setModal({ type: 'remove', service: row })} />)}
                        <section className="form-stack" aria-label="History">
                            <h3 className="card-title">History</h3>
                            {history.length ? <Table rows={history} rowKey={(row) => row.id} columns={[
                                { key: 'at', label: 'When', cellClassName: 'cell-nowrap', render: (row) => formatDateTime(row.at) },
                                { key: 'service', label: 'Service' },
                                { key: 'mode', label: 'What', render: (row) => (row.error ? 'Stopped by a problem' : row.mode === 'delete' ? 'Removed' : 'Counted only') },
                                { key: 'total', label: 'Records', render: (row) => formatNumber(row.total) },
                                { key: 'by', label: 'By', render: (row) => row.by || 'Schedule' },
                            ]} /> : <p className="muted">Nothing was counted or removed yet.</p>}
                        </section>
                    </div>
                )}
            </Resource>
            {modal?.type === 'edit' ? (
                <FormModal
                    title={`${service.label} data`}
                    description={`While expired data is only counted, the portal reads nothing new from this service. Once removal is on, it runs every hour and cannot be undone.${service.key === 'upwork' ? ' More than 1 day needs the written permission of Upwork, with its date and a note.' : ''}`}
                    fields={[
                        { name: 'mode', label: 'When data has expired', type: 'select', value: service.mode, options: [{ value: 'preview', label: 'Only count it' }, { value: 'delete', label: 'Remove it' }] },
                        { name: 'period', label: 'Days to keep it', type: 'number', icon: Clock, min: 1, max: service.limit_with_consent / 24, value: Math.max(1, Math.round(service.hours / 24)), required: true },
                        service.key === 'upwork' ? { name: 'granted_on', label: 'Written permission of Upwork: date', type: 'date', icon: CalendarDays, value: service.consent?.date } : null,
                        service.key === 'upwork' ? { name: 'reference', label: 'Written permission of Upwork: note', icon: FileText, value: service.consent?.reference, placeholder: 'Who gave it and where it is kept', maxLength: 300 } : null,
                        service.key === 'semrush' ? { name: 'reference', label: 'Written consent of Semrush: where is it kept?', icon: FileText, value: service.consent?.reference, placeholder: 'Leave empty without consent', maxLength: 300 } : null,
                        service.key === 'semrush' ? { name: 'ai', label: 'The consent says that Claude may read Semrush data', type: 'checkbox', value: service.consent?.ai } : null,
                    ]}
                    onClose={() => setModal(null)}
                    onSubmit={async (values) => {
                        await saveRetention(service.key, values);
                        setModal(null);
                        notify('Data retention saved.');
                        resource.reload();
                    }}
                >
                    <Stock rows={service.stock} removes />
                </FormModal>
            ) : null}
            {modal?.type === 'preview' ? (
                <Modal title={`What would go now: ${service.label}`} description={modal.result.total ? `${formatNumber(modal.result.total)} records have expired. Nothing was removed.` : 'Nothing has expired. Nothing was removed.'} onClose={() => setModal(null)} footer={<Button variant="secondary" onClick={() => setModal(null)}>Close</Button>}>
                    <p className="muted text-sm">{TERMS[service.key]}</p>
                    <Stock rows={modal.result.stock} removes />
                </Modal>
            ) : null}
            {modal?.type === 'remove' ? (
                <ConfirmDialog title={`Remove expired ${service.label} data?`} description={`${formatNumber(expired(service))} records are older than ${period(service.hours)}. They cannot be brought back.`} confirmLabel="Remove" loading={busy} onCancel={() => setModal(null)} onConfirm={remove} />
            ) : null}
        </div>
    );
}

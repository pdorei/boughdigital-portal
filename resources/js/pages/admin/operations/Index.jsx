import React, { useState } from 'react';
import { BadgeCheck, CalendarDays, CircleDollarSign, Pencil, Plus, RotateCcw } from 'lucide-react';
import { getPrompts, getRates, getServices, restorePrompt, savePrompt, saveRate, verifyPrompt } from '@/api/operations';
import FormModal from '@/components/forms/FormModal';
import PageHeader from '@/components/layout/PageHeader';
import ServiceStatusTable from '@/components/ServiceStatusTable';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import Card from '@/components/ui/Card';
import Modal from '@/components/ui/Modal';
import Resource from '@/components/ui/Resource';
import RowActions from '@/components/ui/RowActions';
import Table from '@/components/ui/Table';
import Tabs, { TabPanel } from '@/components/ui/Tabs';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { useResource } from '@/hooks/useResource';
import { useUrlTab } from '@/hooks/useUrlTab';
import DataRetention from '@/pages/admin/operations/components/DataRetention';
import { PromptText } from '@/pages/settings/PlatformInfo';

const TABS = ['Services', 'Prompts', 'Exchange rates', 'Data retention'];

function Services() {
    const resource = useResource(getServices);

    return <Resource resource={resource} label="Loading services">{(rows) => <ServiceStatusTable rows={rows} />}</Resource>;
}

function Prompts() {
    const { formatDateTime } = useDateFormatter();
    const { busy, feedback, notify, run } = useAction();
    const resource = useResource(getPrompts);
    const [modal, setModal] = useState(null);
    const models = resource.response?.models || [];

    async function restore(prompt, version) {
        if (await run(() => restorePrompt(prompt.key, version), `Version ${version} is in use again, as a new version.`)) {
            setModal(null);
            resource.reload();
        }
    }

    async function verify(prompt) {
        if (await run(() => verifyPrompt(prompt.key), 'Prompt verified.')) resource.reload();
    }

    return (
        <>
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <Resource resource={resource} label="Loading prompts">
                {(prompts) => (
                    <Table rows={prompts} rowKey={(prompt) => prompt.key} columns={[
                        { key: 'name', label: 'Prompt', render: (prompt) => <><strong>{prompt.name}</strong><span className="cell-sub">{prompt.description}</span></> },
                        { key: 'version', label: 'Version', render: (prompt) => <button type="button" className="client-link link-button" onClick={() => setModal({ type: 'history', prompt })}>{prompt.version}</button> },
                        { key: 'model', label: 'Model', render: (prompt) => <>{prompt.model_used}{prompt.model ? null : <span className="cell-sub">Standard for this prompt</span>}</> },
                        { key: 'verified', label: 'Checked', render: (prompt) => <Badge status={prompt.verified ? 'verified' : 'check'}>{prompt.verified ? 'Verified' : 'Not verified'}</Badge> },
                        { key: 'actions', label: 'Actions', render: (prompt) => <RowActions label={`Open actions for ${prompt.name}`} actions={[{ label: 'Edit', icon: Pencil, onClick: () => setModal({ type: 'edit', prompt }) }, prompt.verified ? null : { label: 'Mark as verified', icon: BadgeCheck, onClick: () => verify(prompt) }]} /> },
                    ]} />
                )}
            </Resource>
            {modal?.type === 'edit' ? (
                <FormModal
                    title={modal.prompt.name}
                    description="Saving makes a new version. Earlier versions are kept, and the new one needs to be verified again. Keep the words in curly brackets."
                    wide
                    fields={[{ name: 'system', label: 'Instructions', type: 'textarea', rows: 10, value: modal.prompt.system }, { name: 'template', label: 'Message', type: 'textarea', rows: 8, value: modal.prompt.template }, { name: 'model', label: 'Model', type: 'select', value: modal.prompt.model, options: [{ value: '', label: 'Standard for this prompt' }, ...models] }]}
                    onClose={() => setModal(null)}
                    onSubmit={async (values) => { await savePrompt(modal.prompt.key, values); setModal(null); notify('New version saved.'); resource.reload(); }}
                />
            ) : null}
            {modal?.type === 'history' ? (
                <Modal wide title={`${modal.prompt.name}: versions`} description="Restoring puts an earlier text back as a new version. It has to be verified again." onClose={() => setModal(null)}>
                    {modal.prompt.history.map((row) => (
                        <details key={row.version}>
                            <summary><strong>Version {row.version}</strong> <span className="muted">{row.by}, {formatDateTime(row.at)}{row.verified ? ', verified' : ''}</span></summary>
                            <PromptText text={row} />
                            {row.version === modal.prompt.version ? <p className="muted text-sm">In use now.</p> : <Button icon={RotateCcw} variant="secondary" loading={busy} onClick={() => restore(modal.prompt, row.version)}>Restore version {row.version}</Button>}
                        </details>
                    ))}
                </Modal>
            ) : null}
        </>
    );
}

function Rates() {
    const { formatDate } = useDateFormatter();
    const { feedback, notify } = useAction();
    const resource = useResource(getRates);
    const [adding, setAdding] = useState(false);
    const currencies = resource.response?.currencies || [];

    return (
        <div className="form-stack">
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <div className="between-row"><p className="muted">One rate per currency and week. An invoice keeps the rate of the week it was issued in.</p><Button icon={Plus} variant="accent" onClick={() => setAdding(true)} disabled={!currencies.length}>Add rate</Button></div>
            <Resource resource={resource} label="Loading rates">
                {(weeks) => (weeks.length ? <Table rows={weeks} rowKey={(week) => week.week} columns={[{ key: 'week', label: 'Week from', cellClassName: 'cell-nowrap', render: (week) => formatDate(week.week) }, ...currencies.map((currency) => ({ key: currency.value, label: `${currency.value} to AUD`, render: (week) => (week.rates[currency.value] ? Number(week.rates[currency.value]) : '—') }))]} /> : <p className="muted">No rates yet. Invoices in other currencies cannot be issued until the week has a rate.</p>)}
            </Resource>
            {adding ? <FormModal title="Add exchange rate" fields={[{ name: 'currency', label: 'Currency', type: 'select', options: currencies, value: currencies[0].value, half: true }, { name: 'date', label: 'Any day of the week', type: 'date', icon: CalendarDays, value: new Date().toLocaleDateString('en-CA'), required: true, half: true }, { name: 'rate', label: 'One unit in AUD', type: 'number', min: 0, step: '0.000001', icon: CircleDollarSign, required: true }]} onClose={() => setAdding(false)} onSubmit={async (values) => { await saveRate(values); setAdding(false); notify('Rate saved.'); resource.reload(); }} /> : null}
        </div>
    );
}

export default function Operations() {
    const [tab, setTab] = useUrlTab(TABS);

    return (
        <div className="page-stack">
            <PageHeader eyebrow="Platform" title="Prompts and services" description="The AI prompts, exchange rates, what each outside service does today and how long its data is kept." />
            <Card>
                <Tabs tabs={TABS} activeTab={tab} onChange={setTab} label="Prompts and services sections" />
                <TabPanel tab={tab}><div className="card-pad">{tab === 'Services' ? <Services /> : tab === 'Prompts' ? <Prompts /> : tab === 'Data retention' ? <DataRetention /> : <Rates />}</div></TabPanel>
            </Card>
        </div>
    );
}

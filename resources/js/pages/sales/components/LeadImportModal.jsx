import React, { useState } from 'react';
import { FileSpreadsheet } from 'lucide-react';
import { deleteImportProfile, importLeads } from '@/api/sales';
import Checkbox from '@/components/forms/Checkbox';
import FormField from '@/components/forms/FormField';
import Input from '@/components/forms/Input';
import Select from '@/components/forms/Select';
import Button from '@/components/ui/Button';
import DetailList from '@/components/ui/DetailList';
import ErrorState from '@/components/ui/ErrorState';
import Modal from '@/components/ui/Modal';
import Table from '@/components/ui/Table';
import { usePermissions } from '@/hooks/usePermissions';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatNumber } from '@/utils/formatNumber';
import { labelize } from '@/utils/text';

/** Every row that is not imported, with the reason. */
function RefusedRows({ rows }) {
    if (!rows.length) return null;

    return (
        <section aria-label="Rows that are not imported">
            <h3 className="card-title">Rows that are not imported ({formatNumber(rows.length)})</h3>
            <div className="scroll-box">
                <Table rows={rows} rowKey={(row) => row.row} columns={[
                    { key: 'row', label: 'Row' },
                    { key: 'company', label: 'Company', render: (row) => row.company || '—' },
                    { key: 'reason', label: 'Reason' },
                ]} />
            </div>
        </section>
    );
}

/** Choose a file, check the columns and the counts, then import. Nothing is saved before the last step. */
export default function LeadImportModal({ choices, onClose, onImported }) {
    const { can } = usePermissions();
    const { workspaceSlug } = useWorkspace();
    const [file, setFile] = useState(null);
    const [type, setType] = useState('');
    const [preview, setPreview] = useState(null);
    const [proposals, setProposals] = useState(choices.claude);
    const [semrush, setSemrush] = useState(false);
    const [source, setSource] = useState({ email_source: '', email_source_note: '' });
    const [remember, setRemember] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState(null);
    const [done, setDone] = useState(null);

    async function send(isPreview, chosen = file, mapping = preview?.mapping, profile = null) {
        const form = new FormData();
        if (profile) form.set('profile_id', profile);
        form.set('file', chosen);
        form.set('preview', isPreview ? '1' : '0');
        if (!isPreview) {
            form.set('sales_type_id', type);
            Object.entries(source).forEach(([name, value]) => value && form.set(name, value));
            if (remember.trim()) form.set('remember', remember.trim());
            form.set('semrush', semrush ? '1' : '0');
            form.set('proposals', proposals && can('sales.proposals.create') ? '1' : '0');
        }
        Object.entries(mapping || {}).forEach(([field, column]) => column !== null && form.set(`mapping[${field}]`, column));
        setBusy(true);
        setError(null);

        try {
            const { data } = await importLeads(workspaceSlug, form);
            if (isPreview) setPreview(data);
            else {
                setDone(data);
                onImported();
            }
        } catch (sendError) {
            setError(sendError.message);
        } finally {
            setBusy(false);
        }
    }

    async function forget() {
        setBusy(true);
        setError(null);
        try {
            await deleteImportProfile(workspaceSlug, preview.profile_id);
            setPreview({ ...preview, profile_id: null, profiles: preview.profiles.filter((item) => item.id !== preview.profile_id) });
        } catch (deleteError) {
            setError(deleteError.message);
        } finally {
            setBusy(false);
        }
    }

    function choose(event) {
        const chosen = event.target.files[0] || null;
        setFile(chosen);
        setPreview(null);
        if (chosen) send(true, chosen, null);
    }

    if (done) {
        return (
            <Modal title="Import finished" wide onClose={onClose} footer={<Button onClick={onClose}>Done</Button>}>
                <div className="form-stack">
                    <p className="notice notice-success" role="status">{`Imported: ${formatNumber(done.created)}. Already here: ${formatNumber(done.duplicates)}. Refused: ${formatNumber(done.invalid)}.${done.prepared ? ' Their proposal pages are being built.' : ''}`}</p>
                    <RefusedRows rows={done.refused} />
                </div>
            </Modal>
        );
    }

    const withAddresses = preview && preview.mapping.email !== null;

    return (
        <Modal
            title="Import leads"
            description="CSV or Excel, up to 10 MB. Companies that are already in the list are skipped, never changed."
            wide
            busy={busy}
            onClose={onClose}
            footer={(
                <>
                    <Button variant="secondary" onClick={onClose} disabled={busy}>Cancel</Button>
                    <Button onClick={() => send(false)} loading={busy} disabled={!preview || !type || (withAddresses && !source.email_source) || !preview.new || preview.mapping.company === null}>{preview ? `Import ${formatNumber(preview.new)} leads` : 'Import'}</Button>
                </>
            )}
        >
            <div className="form-stack">
                {error ? <ErrorState title="Could not read the file" copy={error} /> : null}
                <div className="form-row">
                    <FormField label="File"><span className="field-shell"><FileSpreadsheet size={17} aria-hidden="true" /><input type="file" accept=".csv,.txt,.xlsx" onChange={choose} disabled={busy} /></span></FormField>
                    <Select label="Sales type for these leads" value={type} onChange={(event) => setType(event.target.value)} options={[{ value: '', label: 'Choose a type' }, ...choices.types.filter((item) => item.active)]} />
                </div>
                {withAddresses ? (
                    <div className="form-row">
                        <Select label="Where did the email addresses come from?" value={source.email_source} onChange={(event) => setSource({ ...source, email_source: event.target.value })} options={[{ value: '', label: 'Choose a source' }, ...choices.email_sources]} />
                        <Input icon={FileSpreadsheet} label="Details of the source" placeholder="Empty uses the name of the file" maxLength={200} value={source.email_source_note} onChange={(event) => setSource({ ...source, email_source_note: event.target.value })} />
                    </div>
                ) : null}
                {can('sales.proposals.create') ? <Checkbox checked={proposals} onChange={(event) => setProposals(event.target.checked)}>Build a proposal page for each new lead{choices.automatic ? ', and plan the first email' : ''}</Checkbox> : null}
                <Checkbox checked={semrush} onChange={(event) => setSemrush(event.target.checked)}>This file is an export of Semrush. Its search figures are removed after a month, and columns without a field are not kept.</Checkbox>
                {preview ? (
                    <>
                        <DetailList items={[
                            { label: 'Rows in the file', value: formatNumber(preview.total) },
                            { label: 'New', value: formatNumber(preview.new) },
                            { label: 'Already in the list', value: formatNumber(preview.duplicates) },
                            { label: 'Refused', value: formatNumber(preview.invalid_total) },
                        ]} />
                        <RefusedRows rows={preview.refused} />
                        <h3 className="card-title">Columns</h3>
                        {preview.profiles.length ? (
                            <div className="form-row">
                                <Select label="Saved columns" value={preview.profile_id ?? ''} disabled={busy} onChange={(event) => (event.target.value ? send(true, file, null, event.target.value) : setPreview({ ...preview, profile_id: null }))} options={[{ value: '', label: 'Not used' }, ...preview.profiles.map((item) => ({ value: item.id, label: item.name }))]} />
                                {preview.profile_id ? <div className="inline-actions"><Button variant="secondary" onClick={forget} disabled={busy}>Forget these columns</Button></div> : null}
                            </div>
                        ) : null}
                        <div className="form-row form-row-3">
                            {preview.fields.map((field) => (
                                <Select
                                    key={field}
                                    label={labelize(field)}
                                    value={preview.mapping[field] ?? ''}
                                    disabled={busy}
                                    onChange={(event) => {
                                        const mapping = { ...preview.mapping, [field]: event.target.value === '' ? null : Number(event.target.value) };
                                        setPreview({ ...preview, mapping });
                                        send(true, file, mapping);
                                    }}
                                    options={[{ value: '', label: 'Not in the file' }, ...preview.headers.map((header, index) => ({ value: index, label: header || `Column ${index + 1}` }))]}
                                />
                            ))}
                        </div>
                        <Input icon={FileSpreadsheet} label="Remember these columns as (optional)" placeholder="For example: Agency list" maxLength={120} value={remember} onChange={(event) => setRemember(event.target.value)} />
                        {preview.sample.length ? <Table rows={preview.sample} rowKey={(row) => `${row.company}-${row.website}`} columns={['company', 'website', 'country', 'email'].map((key) => ({ key, label: labelize(key), cellClassName: key === 'company' ? undefined : 'cell-break', render: (row) => row[key] || '—' }))} /> : null}
                    </>
                ) : null}
            </div>
        </Modal>
    );
}

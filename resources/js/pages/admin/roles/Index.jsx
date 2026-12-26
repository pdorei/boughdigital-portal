import React, { useEffect, useState } from 'react';
import { Save, Search, RotateCcw } from 'lucide-react';
import { fetchRole, saveRole, resetRole } from '@/api/roles';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import PageHeader from '@/components/layout/PageHeader';
import Button from '@/components/ui/Button';
import Card from '@/components/ui/Card';
import ConfirmDialog from '@/components/ui/ConfirmDialog';
import ErrorState from '@/components/ui/ErrorState';
import LoadingState from '@/components/ui/LoadingState';
import Toast from '@/components/ui/Toast';
import Select from '@/components/forms/Select';
import Input from '@/components/forms/Input';
import Checkbox from '@/components/forms/Checkbox';

export default function Roles() {
    const [data, setData] = useState(null);
    const [selected, setSelected] = useState([]);
    const [search, setSearch] = useState('');
    const [filter, setFilter] = useState('all');
    const [busy, setBusy] = useState(false);
    const [dialog, setDialog] = useState(null);
    const [error, setError] = useState('');
    const [notice, setNotice] = useState('');
    const { formatDateTime } = useDateFormatter();

    async function perform(action, role) {
        setBusy(true);
        setError('');
        setNotice('');
        try {
            const response = action === 'load' ? await fetchRole(role)
                : action === 'reset' ? await resetRole(data.role, data.revision)
                    : await saveRole(data.role, data.revision, selected);
            setData(response);
            setSelected(response.selected);
            if (action === 'load') {
                setSearch('');
                setFilter('all');
            } else setNotice(action === 'reset' ? 'Approved defaults restored.' : 'Permissions saved across all workspaces.');
        } catch (e) {
            setError(e.errors?.permissions?.[0] || e.message);
        } finally {
            setBusy(false);
            setDialog(null);
        }
    }

    useEffect(() => { perform('load', 'admin'); }, []);
    const dirty = data && (selected.length !== data.selected.length || selected.some(key => !data.selected.includes(key)));
    useEffect(() => {
        if (!dirty) return;
        const warn = e => { e.preventDefault(); e.returnValue = ''; };
        window.addEventListener('beforeunload', warn);
        return () => window.removeEventListener('beforeunload', warn);
    }, [dirty]);

    if (!data) return <div className="page-stack">
        <PageHeader eyebrow="Configuration" title="Roles & Permissions" />
        {error ? <ErrorState title="Could not load permissions" copy={error} /> : <LoadingState label="Loading permissions" />}
    </div>;
    const enabled = item => !item.configurable || selected.includes(item.key);
    const groups = new Map();
    for (const item of data.items) {
        if (![item.key, item.module, item.label, item.description].join(' ').toLowerCase().includes(search.trim().toLowerCase())) continue;
        if (filter !== 'all' && (filter === 'enabled') !== enabled(item)) continue;
        if (!groups.has(item.module)) groups.set(item.module, []);
        groups.get(item.module).push(item);
    }

    function toggle(items, checked) {
        const next = new Set(selected);
        function add(item) {
            if (!item?.configurable || next.has(item.key)) return;
            next.add(item.key);
            if (item.requires) add(data.items.find(i => i.key === item.requires));
        }
        function remove(item) {
            if (!item.configurable || !next.delete(item.key)) return;
            data.items.filter(i => i.requires === item.key).forEach(remove);
        }
        items.forEach(checked ? add : remove);
        setSelected([...next]);
        setNotice('');
    }

    const label = data.roles.find(r => r.value === data.role)?.label;
    return <div className="page-stack">
        <PageHeader eyebrow="Configuration" title="Roles & Permissions" description="Changes affect everyone assigned to this role across all workspaces." />
        <Card padded>
            <div className="form-row form-row-3">
                <Select label="Workspace role" value={data.role} options={data.roles} disabled={busy || dirty} onChange={e => perform('load', e.target.value)} />
                <Input icon={Search} type="search" label="Search permissions" value={search} onChange={e => setSearch(e.target.value)} />
                <Select label="Show" value={filter} onChange={e => setFilter(e.target.value)} options={[{value:'all',label:'All permissions'},{value:'enabled',label:'Selected'},{value:'disabled',label:'Unselected'}]} />
            </div>
            <p className="field-hint mt-3">Only approved actions are listed. Selecting an action includes required views. Clearing a view removes dependent actions across groups. Protected actions stay enabled.</p>
        </Card>
        {!groups.size && <Card padded>{data.items.length ? 'No matching permissions.' : 'No workspace actions have been approved for this role.'}</Card>}
        {[...groups].map(([group, items]) => <Card key={data.role + group} padded>
            <details open>
                <summary className="section-summary">{group} · {items.filter(enabled).length} / {items.length}</summary>
                <div className="inline-actions my-3">
                    <Button variant="secondary" disabled={busy} onClick={() => toggle(items,true)}>Select all shown</Button>
                    <Button variant="secondary" disabled={busy} onClick={() => toggle(items,false)}>Clear shown</Button>
                </div>
                <div className="grid gap-x-8 gap-y-3 md:grid-cols-2 xl:grid-cols-3">
                    {items.map(item => <Checkbox key={item.key} checked={enabled(item)} disabled={busy || !item.configurable} onChange={e => toggle([item],e.target.checked)}>
                        <span>{item.label}{!item.configurable && ' (protected)'}<small className="muted block">{item.description}</small></span>
                    </Checkbox>)}
                </div>
            </details>
        </Card>)}
        <Card title="Recent changes" padded>
            {!data.history.length && <p className="muted">No recorded changes for this role.</p>}
            {data.history.map((entry,i) => <details className="my-2" key={i}>
                <summary className="cursor-pointer">{formatDateTime(entry.time)} · {entry.actor || 'Former administrator'} · {entry.action.endsWith('reset') ? 'Reset' : 'Saved'} · {entry.added.length} added, {entry.removed.length} removed</summary>
                <p className="break-words">Added {entry.added.join(', ') || 'none'}</p>
                <p className="break-words">Removed {entry.removed.join(', ') || 'none'}</p>
            </details>)}
        </Card>
        {error && <Toast message={error} tone="error" />}
        <Toast message={notice} />
        <div className="inline-actions sticky-actions">
            <Button icon={Save} variant="accent" disabled={!dirty || busy} onClick={() => setDialog('save')}>Save changes</Button>
            <Button variant="secondary" disabled={!dirty || busy} onClick={() => { setSelected(data.selected); setError(''); }}>Cancel</Button>
            <Button icon={RotateCcw} variant="secondary" disabled={busy || !data.items.length} onClick={() => setDialog('reset')}>Reset to defaults</Button>
            <strong>{dirty ? 'Unsaved changes · ' : ''}{data.items.filter(enabled).length} of {data.items.length} selected</strong>
        </div>
        {dialog && <ConfirmDialog title={(dialog === 'reset' ? 'Restore defaults for ' : 'Change permissions for ') + label + '?'}
            description="This affects all workspaces immediately. Existing sessions will use the new permissions on their next request."
            loading={busy} confirmLabel={dialog === 'reset' ? 'Reset permissions' : 'Save permissions'} onCancel={() => setDialog(null)} onConfirm={() => perform(dialog)} />}
    </div>;
}

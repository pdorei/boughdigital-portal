import React, { useCallback, useEffect, useState } from 'react';
import { Activity, Briefcase, HardDrive, History, KeyRound, Mail, MailCheck, MapPin, MessageCircle, MessageSquare, PlugZap, ReceiptText, Save, SearchCheck, ShieldCheck, Sparkles, Unplug } from 'lucide-react';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import CollapsibleCard from '@/components/ui/CollapsibleCard';
import ConfirmDialog from '@/components/ui/ConfirmDialog';
import ErrorState from '@/components/ui/ErrorState';
import LoadingState from '@/components/ui/LoadingState';
import Toast from '@/components/ui/Toast';
import DisplayField from '@/components/forms/DisplayField';
import Input from '@/components/forms/Input';
import PasswordInput from '@/components/forms/PasswordInput';
import Select from '@/components/forms/Select';
import { checkUpworkPermissions, checkUpworkSchema, disconnectConnection, getConnectionHistory, getConnections, testUpworkConnection, UPWORK_CONNECT_URL, updateClaudeConnection, updateUpworkApp } from '@/api/platformSettings';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { formatNumber } from '@/utils/formatNumber';
import ConnectionHistory from '@/components/ConnectionHistory';
import ConnectionHealth, { connectionStatus } from '@/pages/admin/connections/components/ConnectionHealth';
import { UpworkPermissions, UpworkSteps } from '@/pages/admin/connections/components/UpworkSetup';
import ServiceCard from '@/pages/admin/connections/components/ServiceCard';

function money(value) {
    return `$${Number(value || 0).toFixed(2)}`;
}

function upworkStatusLabel(connection) {
    if (connection.test_data) return 'Test data';
    if (connection.connected) return 'Connected';
    if (connection.needs_reconnect) return 'Needs reconnection';

    return 'Not connected';
}

const SCHEMA_GROUP_LABELS = { discovery: 'Job search and details', apply: 'Sending proposals', connects: 'Connects balance', messages: 'Message rooms', outcomes: 'Results of sent proposals', contracts: 'Contract status' };

function UpworkAppForm({ connection, onSaved, onError }) {
    const [form, setForm] = useState({ client_id: '', client_secret: '' });
    const [errors, setErrors] = useState({});
    const [error, setError] = useState(null);
    const [saving, setSaving] = useState(false);

    async function save(event) {
        event.preventDefault();
        setSaving(true);
        setErrors({});
        setError(null);

        const payload = { client_id: form.client_id.trim() };
        if (form.client_secret.trim()) payload.client_secret = form.client_secret.trim();

        try {
            const response = await updateUpworkApp(payload);
            setForm({ client_id: '', client_secret: '' });
            onSaved(response.data, response.message);
        } catch (apiError) {
            setErrors(apiError.errors || {});
            setError(apiError.message);
            onError();
        } finally {
            setSaving(false);
        }
    }

    const set = (field) => (event) => setForm((current) => ({ ...current, [field]: event.target.value }));

    return (
        <form className="form-stack divided" onSubmit={save} noValidate>
            <p className="section-copy">
                API key from the Upwork developer portal. Both values are stored encrypted and are never shown again.
            </p>
            {error ? <div className="notice notice-error" role="alert">{error}</div> : null}
            <div className="field-grid">
                <Input
                    icon={KeyRound}
                    name="client_id"
                    label="Client ID"
                    value={form.client_id}
                    onChange={set('client_id')}
                    autoComplete="off"
                    placeholder={connection.app_client_id_configured ? 'Configured ✓  Enter it again to change the key' : 'Client ID'}
                    error={errors.client_id?.[0]}
                />
                <PasswordInput
                    name="client_secret"
                    label="Client secret"
                    value={form.client_secret}
                    onChange={set('client_secret')}
                    autoComplete="off"
                    placeholder={connection.app_secret_configured ? 'Configured ✓  Leave blank to keep it' : 'Client secret'}
                    error={errors.client_secret?.[0]}
                />
            </div>
            <div className="inline-actions action-group-end">
                <Button type="submit" icon={Save} variant="secondary" loading={saving}>Save API key</Button>
            </div>
        </form>
    );
}

// "Could not check" says nothing about the fields; "missing" means that Upwork answered without them.
function SchemaGroupState({ group }) {
    if (group.state === 'passed') {
        return 'Fields confirmed';
    }

    return (
        <>
            {group.state === 'unchecked' ? (
                <div>
                    <strong>Locked: could not check{group.failed_type ? ` ${group.failed_type}` : ''}.</strong> {group.problem}
                    {group.total ? <div className="muted text-sm">{group.checked} of {group.total} types answered.</div> : null}
                </div>
            ) : null}
            {group.missing.length > 0 ? <div><strong>{group.state === 'missing' ? 'Locked: field missing.' : 'Field missing so far:'}</strong> {group.missing.join(', ')}</div> : null}
            {group.next_step ? <div className="muted text-sm">Next step: {group.next_step}</div> : null}
        </>
    );
}

function SchemaCheckStatus({ check }) {
    const { formatDateTime } = useDateFormatter();

    if (!check) {
        return <p className="field-hint">The Upwork schema has not been checked yet. Search and sending stay locked until it is.</p>;
    }

    return (
        <div className="form-stack">
            {check.error ? <div className="notice notice-warning">Last schema check failed: {check.error}</div> : null}
            <div className="field-grid">
                <DisplayField label="Schema checked">{formatDateTime(check.checked_at, 'Never')}</DisplayField>
                {Object.entries(check.groups || {}).map(([name, group]) => (
                    <DisplayField key={name} label={SCHEMA_GROUP_LABELS[name] || name}>
                        <SchemaGroupState group={group} />
                    </DisplayField>
                ))}
            </div>
        </div>
    );
}

function UpworkCard({ connection, open, onOpenChange, onDisconnect, onResult }) {
    const { formatDateTime } = useDateFormatter();
    const fixtures = connection.driver === 'fake';
    const [busy, setBusy] = useState(null);
    const [history, setHistory] = useState(false);
    const statusLabel = upworkStatusLabel(connection);

    async function run(name, action) {
        setBusy(name);
        try {
            const response = await action();
            onResult(response.data, response.message, response.ok !== false);
        } catch (apiError) {
            onResult(null, apiError.message, false);
        } finally {
            setBusy(null);
        }
    }

    return (
        <CollapsibleCard
            icon={Briefcase}
            title="Upwork"
            description="Reads new jobs through Upwork's official GraphQL API with OAuth (at most 500 API calls a day). Proposals are only sent after a person confirms each one."
            status={<Badge status={fixtures ? 'disconnected' : connection.connected ? 'connected' : connection.status}>{statusLabel}</Badge>}
            open={open}
            onOpenChange={onOpenChange}
        >
            <div className="form-stack">
                {connection.driver_problem ? (
                    <div className="notice notice-error" role="alert">{connection.driver_problem}</div>
                ) : null}
                {fixtures ? (
                    <div className="notice notice-info">
                        Test data is on (UPWORK_DRIVER=fake). Upwork is not really connected: jobs are invented, no Upwork API calls are made and proposals cannot be sent.
                    </div>
                ) : null}
                {connection.redirect_elsewhere ? (
                    <div className="notice notice-warning">Connecting ends on {connection.redirect_elsewhere}, because the callback address points there. Open the portal at {connection.redirect_elsewhere} to connect.</div>
                ) : null}
                {connection.needs_reconnect ? (
                    <div className="notice notice-error" role="alert">Upwork rejected the connection. Reconnect Upwork to search and send again.</div>
                ) : null}
                {connection.rate_limited_until && new Date(connection.rate_limited_until) > new Date() ? (
                    <div className="notice notice-warning">Upwork rate-limited the account. No calls are made until {formatDateTime(connection.rate_limited_until)}.</div>
                ) : null}
                {connection.last_error ? <div className="notice notice-warning">{connection.last_error}</div> : null}
                {!fixtures ? <UpworkSteps connection={connection} /> : null}
                <div className="field-grid">
                    <DisplayField label="Account">{connection.account_name || 'Not connected'}</DisplayField>
                    <DisplayField label="Status">{statusLabel}</DisplayField>
                    <DisplayField label="Connected">{formatDateTime(connection.connected_at, 'Never')}</DisplayField>
                    <DisplayField label="Last token refresh">{formatDateTime(connection.last_refreshed_at, 'Never')}</DisplayField>
                    <DisplayField label="Refresh token valid until (estimate)">{formatDateTime(connection.refresh_token_expires_at, '—')}</DisplayField>
                    <DisplayField label="Last successful test">{formatDateTime(connection.last_tested_at, 'Never')}</DisplayField>
                    {connection.apply_identity ? <DisplayField label="Proposals are sent as">{connection.apply_identity}</DisplayField> : null}
                </div>
                {!fixtures ? <SchemaCheckStatus check={connection.schema_check} /> : null}
                {!fixtures ? <UpworkPermissions connection={connection} /> : null}
                <div className="inline-actions action-group-end">
                    <Button icon={PlugZap} href={UPWORK_CONNECT_URL} variant={connection.connected ? 'secondary' : 'primary'} aria-disabled={!connection.app_configured || Boolean(connection.driver_problem)}>
                        {connection.connected ? 'Reconnect' : 'Connect Upwork'}
                    </Button>
                    {connection.connected ? (
                        <Button icon={Activity} variant="secondary" onClick={() => run('test', testUpworkConnection)} disabled={busy !== null}>{busy === 'test' ? 'Testing...' : 'Test connection'}</Button>
                    ) : null}
                    {connection.connected && !fixtures ? (
                        <Button icon={KeyRound} variant="secondary" onClick={() => run('permissions', checkUpworkPermissions)} disabled={busy !== null}>{busy === 'permissions' ? 'Checking...' : 'Check permissions'}</Button>
                    ) : null}
                    {connection.connected && !fixtures ? (
                        <Button icon={ShieldCheck} variant="secondary" onClick={() => run('schema', checkUpworkSchema)} disabled={busy !== null}>{busy === 'schema' ? 'Checking...' : 'Check schema'}</Button>
                    ) : null}
                    <Button icon={History} variant="secondary" onClick={() => setHistory(true)}>History</Button>
                    {connection.connected ? <Button icon={Unplug} variant="danger" onClick={onDisconnect} disabled={busy !== null}>Disconnect</Button> : null}
                </div>
                {history ? <ConnectionHistory title="Upwork" load={() => getConnectionHistory('upwork')} onClose={() => setHistory(false)} /> : null}
                {!fixtures ? <UpworkAppForm connection={connection} onSaved={(data, message) => onResult(data, message, true)} onError={() => onOpenChange(true)} /> : null}
            </div>
        </CollapsibleCard>
    );
}

function ClaudeCard({ connection, open, onOpenChange, onSaved, onResult, onDisconnect }) {
    const [status, statusLabel] = connectionStatus(connection);
    const [form, setForm] = useState({
        api_key: '',
        model: connection.model,
        fit_model: connection.fit_model,
        monthly_cap_usd: String(connection.monthly_cap_usd ?? ''),
    });
    const [errors, setErrors] = useState({});
    const [error, setError] = useState(null);
    const [saving, setSaving] = useState(false);
    const usage = connection.usage_this_month || {};
    const modelOptions = connection.models || [];

    async function save(event) {
        event.preventDefault();
        setSaving(true);
        setErrors({});
        setError(null);

        const payload = { model: form.model, fit_model: form.fit_model, monthly_cap_usd: Number(form.monthly_cap_usd) };
        if (form.api_key.trim()) payload.api_key = form.api_key.trim();

        try {
            const response = await updateClaudeConnection(payload);
            setForm((current) => ({ ...current, api_key: '' }));
            onSaved(response.data, response.message);
        } catch (apiError) {
            setErrors(apiError.errors || {});
            setError(apiError.message);
            onOpenChange(true);
        } finally {
            setSaving(false);
        }
    }

    const set = (field) => (event) => setForm((current) => ({ ...current, [field]: event.target.value }));

    return (
        <CollapsibleCard
            icon={Sparkles}
            title="Claude (Anthropic)"
            description="Scores job fit and drafts cover letters. The key is stored encrypted and is never shown again."
            status={<Badge status={status}>{statusLabel}</Badge>}
            open={open}
            onOpenChange={onOpenChange}
        >
            <form className="form-stack" onSubmit={save}>
                {error ? <div className="notice notice-error" role="alert">{error}</div> : null}
                <ConnectionHealth connection={connection} usable={connection.credential_configured} onResult={onResult} />
                <PasswordInput
                    name="api_key"
                    label="API key"
                    value={form.api_key}
                    onChange={set('api_key')}
                    autoComplete="off"
                    placeholder={connection.credential_configured ? 'Configured ✓  Enter a new key to replace it' : 'sk-ant-...'}
                    error={errors.api_key?.[0]}
                />
                <div className="form-row form-row-3">
                    <Select label="Proposal model" value={form.model} onChange={set('model')} options={modelOptions} error={errors.model?.[0]} />
                    <Select label="Fit check model" value={form.fit_model} onChange={set('fit_model')} options={modelOptions} error={errors.fit_model?.[0]} />
                    <Input icon={KeyRound} type="number" min="0" step="1" label="Monthly cap (USD)" value={form.monthly_cap_usd} onChange={set('monthly_cap_usd')} error={errors.monthly_cap_usd?.[0]} />
                </div>
                <DisplayField label="Used this month (estimate)">
                    {`${money(usage.cost_usd)} of ${money(connection.monthly_cap_usd)} · ${formatNumber(usage.input_tokens || 0)} in / ${formatNumber(usage.output_tokens || 0)} out tokens`}
                </DisplayField>
                <div className="inline-actions action-group-end">
                    <Button type="submit" icon={Save} loading={saving}>Save Claude settings</Button>
                    {connection.credential_configured ? <Button icon={Unplug} variant="danger" onClick={onDisconnect} disabled={saving}>Remove key</Button> : null}
                </div>
            </form>
        </CollapsibleCard>
    );
}

const SERVICES = {
    google: { icon: MailCheck, description: 'One account for email, documents, tracker sheets, Analytics, Search Console and reviews.', disconnect: 'Mail is no longer read, and figures, sheets and documents stop until Google is connected again. Everything saved in the portal stays.' },
    xero: { icon: ReceiptText, description: 'Issued invoices and approved writer invoices go to Xero as drafts. Payments are read back.', disconnect: 'Invoices already in Xero stay there. Payments are no longer read.' },
    whatsapp: { icon: MessageCircle, description: 'Client messages arrive in the inbox. Replies need the Team Leader’s approval.', disconnect: 'The saved keys are removed and new WhatsApp messages no longer arrive in the inbox.' },
    google_places: { icon: MapPin, description: 'Lets the lead finder search for real businesses. Google charges for each search.', disconnect: 'The saved key is removed and the lead finder only has a dry run.' },
    semrush: { icon: SearchCheck, description: 'Keyword positions, competitors, keyword gaps and figures for leads. Every answer costs API units.', disconnect: 'The saved key is removed. Without a key in the server settings, positions and competitor figures are no longer read. Figures already read stay.' },
    slack: { icon: MessageSquare, description: 'Copies of notifications for staff who ask for them. Slack has no harmless test: the next copy shows whether it works.', disconnect: 'The saved address is removed and copies are no longer posted, unless one is in the server settings.' },
    mail: { icon: Mail, description: 'The server that sends approved emails. It is set up in the server settings. The test signs in and sends nothing.' },
    storage: { icon: HardDrive, description: 'Where client files are kept. It is set up under Settings. The test writes one small file and removes it.' },
};

const BUILT_IN = {
    upwork: { title: 'Disconnect Upwork?', description: 'Stored tokens are deleted and nothing is read or sent until Upwork is connected again. Jobs and proposals are kept.', confirmLabel: 'Disconnect' },
    anthropic: { title: 'Remove the Claude API key?', description: 'Fit checks and drafts stop until a new key is saved. Usage history is kept.', confirmLabel: 'Remove key' },
};

export default function ConnectionsSettings() {
    const [connections, setConnections] = useState(null);
    const [error, setError] = useState(null);
    const [message, setMessage] = useState(null);
    const [confirm, setConfirm] = useState(null);
    const [busy, setBusy] = useState(false);
    // Kept here because the Claude card remounts when its key is saved or removed.
    const [openCards, setOpenCards] = useState({});
    const cardState = (name) => ({
        open: Boolean(openCards[name]),
        onOpenChange: (open) => setOpenCards((current) => ({ ...current, [name]: open })),
    });

    const load = useCallback(async () => {
        try {
            setConnections((await getConnections()).data);
        } catch (apiError) {
            setError(apiError.message);
        }
    }, []);

    useEffect(() => {
        load();
    }, [load]);

    function show(data, resultMessage, ok) {
        if (data) setConnections(data);
        setError(ok ? null : resultMessage);
        setMessage(ok ? resultMessage : null);
    }

    async function disconnect() {
        setBusy(true);
        try {
            const response = await disconnectConnection(confirm);
            setConnections(response.data);
            setMessage(response.message);
            setConfirm(null);
        } catch (apiError) {
            setError(apiError.message);
        } finally {
            setBusy(false);
        }
    }

    if (error && !connections) return <ErrorState title="Could not load connections" copy={error} />;
    if (!connections) return <LoadingState label="Loading connections" variant="lines" />;

    return (
        <div className="form-stack">
            <Toast message={message} />
            {error ? <Toast message={error} tone="error" /> : null}
            <div className="collapsible-list">
                <UpworkCard
                    connection={connections.upwork}
                    {...cardState('upwork')}
                    onDisconnect={() => setConfirm('upwork')}
                    onResult={show}
                />
                <ClaudeCard
                    key={connections.anthropic.credential_configured ? 'configured' : 'empty'}
                    connection={connections.anthropic}
                    {...cardState('anthropic')}
                    onSaved={(data, savedMessage) => {
                        setConnections(data);
                        setMessage(savedMessage);
                    }}
                    onResult={show}
                    onDisconnect={() => setConfirm('anthropic')}
                />
                {Object.entries(SERVICES).map(([name, service]) => (
                    <ServiceCard
                        // Clears typed secrets after they were saved.
                        key={`${name}:${JSON.stringify(connections[name].fields)}:${connections[name].status}`}
                        connection={connections[name]}
                        icon={service.icon}
                        description={service.description}
                        {...cardState(name)}
                        onSaved={(data, savedMessage) => {
                            setConnections(data);
                            setMessage(savedMessage);
                        }}
                        onResult={show}
                        onDisconnect={() => setConfirm(name)}
                    />
                ))}
            </div>
            {confirm ? (
                <ConfirmDialog
                    {...(BUILT_IN[confirm] || { title: `Disconnect ${connections[confirm].label}?`, description: SERVICES[confirm].disconnect, confirmLabel: 'Disconnect' })}
                    loading={busy}
                    onCancel={() => setConfirm(null)}
                    onConfirm={disconnect}
                />
            ) : null}
        </div>
    );
}

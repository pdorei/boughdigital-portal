import React, { useCallback, useEffect, useState } from 'react';
import { Copy, ExternalLink, KeyRound, Link2, Save, Send, Trash2, Unplug } from 'lucide-react';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import Card from '@/components/ui/Card';
import ConfirmDialog from '@/components/ui/ConfirmDialog';
import ErrorState from '@/components/ui/ErrorState';
import LoadingState from '@/components/ui/LoadingState';
import RowActions from '@/components/ui/RowActions';
import Table from '@/components/ui/Table';
import Toast from '@/components/ui/Toast';
import DisplayField from '@/components/forms/DisplayField';
import Input from '@/components/forms/Input';
import PasswordInput from '@/components/forms/PasswordInput';
import Select from '@/components/forms/Select';
import {
    clearUpworkTask,
    createUpworkMcpToken,
    disconnectConnection,
    getConnections,
    revokeUpworkMcpToken,
    saveUpworkTask,
    testUpworkTask,
    updateClaudeConnection,
} from '@/api/platformSettings';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { copyText } from '@/pages/admin/upwork/utils';
import { formatNumber } from '@/utils/formatNumber';

function money(value) {
    return `$${Number(value || 0).toFixed(2)}`;
}

function SessionLink({ url }) {
    if (!url) return <span className="muted">None</span>;

    return <a className="strong-link" href={url} target="_blank" rel="noopener noreferrer">Open session <ExternalLink size={13} aria-hidden="true" /></a>;
}

/**
 * One Claude scheduled task (discovery or apply): its fire URL and write-only
 * token, a test fire, and the last fire.
 */
function TaskCard({ task, connection, onChanged, onError }) {
    const { formatDateTime } = useDateFormatter();
    const [form, setForm] = useState({ fire_url: connection.fire_url || '', token: '' });
    const [errors, setErrors] = useState({});
    const [busy, setBusy] = useState(null);
    const [result, setResult] = useState(null);
    const [confirmClear, setConfirmClear] = useState(false);

    async function act(name, action) {
        setBusy(name);
        setErrors({});
        setResult(null);
        try {
            return await action();
        } catch (apiError) {
            setErrors(apiError.errors || {});
            onError(apiError.message);

            return null;
        } finally {
            setBusy(null);
        }
    }

    const save = (event) => {
        event.preventDefault();
        act('save', async () => {
            const payload = { fire_url: form.fire_url.trim() };
            if (form.token.trim()) payload.token = form.token.trim();
            const response = await saveUpworkTask(task, payload);
            setForm((current) => ({ ...current, token: '' }));
            onChanged(response.data, response.message);
        });
    };

    const test = () => act('test', async () => {
        const response = await testUpworkTask(task);
        setResult({ ok: response.ok, message: response.message, url: response.session_url });
        onChanged(response.data, null);
    });

    const clear = () => act('clear', async () => {
        const response = await clearUpworkTask(task);
        setForm({ fire_url: '', token: '' });
        setConfirmClear(false);
        onChanged(response.data, response.message);
    });

    return (
        <Card
            title={`${connection.label} task`}
            action={<Badge status={connection.configured ? 'connected' : 'disconnected'}>{connection.configured ? 'Set up' : 'Not set up'}</Badge>}
        >
            <form className="card-pad form-stack" onSubmit={save} noValidate>
                <p className="section-copy">
                    {task === 'discovery'
                        ? 'Fired by the scheduler (and Run now) with run_id. It searches Upwork with Claude\'s Upwork connector and saves jobs through Bough Upwork.'
                        : 'Fired only when you press Apply on an approved proposal and confirm. It submits that one proposal and reports the result.'}
                </p>
                {connection.last_fire_error ? <div className="notice notice-warning">{connection.last_fire_error}</div> : null}
                {result ? (
                    <div className={`notice notice-${result.ok ? 'info' : 'error'}`} role={result.ok ? 'status' : 'alert'}>
                        {result.message} {result.url ? <SessionLink url={result.url} /> : null}
                    </div>
                ) : null}
                <Input
                    icon={Link2}
                    label="Fire URL (or trig_ id)"
                    value={form.fire_url}
                    onChange={(event) => setForm({ ...form, fire_url: event.target.value })}
                    placeholder="https://api.anthropic.com/v1/claude_code/routines/trig_.../fire"
                    autoComplete="off"
                    error={errors.fire_url?.[0]}
                />
                <PasswordInput
                    label="Token"
                    value={form.token}
                    onChange={(event) => setForm({ ...form, token: event.target.value })}
                    autoComplete="off"
                    placeholder={connection.token_configured ? 'Configured ✓  Enter a new token to replace it' : 'sk-ant-oat01-...'}
                    error={errors.token?.[0]}
                />
                <div className="field-grid">
                    <DisplayField label="Last fire">{formatDateTime(connection.last_fired_at, 'Never')}</DisplayField>
                    <DisplayField label="Last Claude session"><SessionLink url={connection.last_session_url} /></DisplayField>
                </div>
                <div className="inline-actions">
                    <Button type="submit" icon={Save} disabled={Boolean(busy)}>{busy === 'save' ? 'Saving...' : 'Save task'}</Button>
                    {connection.configured ? <Button icon={Send} variant="secondary" onClick={test} disabled={Boolean(busy)}>{busy === 'test' ? 'Firing...' : 'Send test fire'}</Button> : null}
                    {connection.fire_url || connection.token_configured ? <Button icon={Unplug} variant="danger" onClick={() => setConfirmClear(true)} disabled={Boolean(busy)}>Remove</Button> : null}
                </div>
            </form>
            {confirmClear ? (
                <ConfirmDialog
                    title={`Remove the ${connection.label} task?`}
                    description="Its fire URL and token are deleted from the portal. The task itself stays in Claude."
                    confirmLabel="Remove task"
                    loading={busy === 'clear'}
                    onCancel={() => setConfirmClear(false)}
                    onConfirm={clear}
                />
            ) : null}
        </Card>
    );
}

/**
 * Sanctum tokens for the "Bough Upwork" custom connector in Claude. A new
 * token is shown once; the list shows only names and dates.
 */
function McpTokenCard({ mcp, onChanged, onError }) {
    const { formatDateTime } = useDateFormatter();
    const [busy, setBusy] = useState(null);
    const [created, setCreated] = useState(null);
    const [copied, setCopied] = useState(null);

    async function create() {
        setBusy('create');
        try {
            const response = await createUpworkMcpToken();
            setCreated(response.token);
            onChanged(response.data, response.message);
        } catch (apiError) {
            onError(apiError.message);
        } finally {
            setBusy(null);
        }
    }

    async function revoke(token) {
        setBusy('revoke');
        try {
            const response = await revokeUpworkMcpToken(token.id);
            onChanged(response.data, response.message);
        } catch (apiError) {
            onError(apiError.message);
        } finally {
            setBusy(null);
        }
    }

    async function copy(label, text) {
        setCopied((await copyText(text)) ? label : null);
    }

    return (
        <Card title="Bough Upwork connector">
            <div className="card-pad form-stack">
                <p className="section-copy">
                    Add a custom connector in Claude (claude.ai, Customize, Connectors) with this URL, and a request header
                    {' '}<code>Authorization</code> set to <code>Bearer</code> followed by a token below. Only these Upwork tools are on this endpoint.
                </p>
                <DisplayField label="Connector URL" icon={Link2}>
                    <span className="inline-actions">
                        <code>{mcp.url}</code>
                        <Button variant="secondary" icon={Copy} onClick={() => copy('url', mcp.url)}>{copied === 'url' ? 'Copied' : 'Copy'}</Button>
                    </span>
                </DisplayField>
                {created ? (
                    <div className="notice notice-warning" role="status">
                        <strong>Copy this token now. It will not be shown again.</strong>
                        <div className="inline-actions">
                            <code className="token-once">{created}</code>
                            <Button variant="secondary" icon={Copy} onClick={() => copy('token', `Bearer ${created}`)}>{copied === 'token' ? 'Copied' : 'Copy header value'}</Button>
                            <Button variant="secondary" onClick={() => setCreated(null)}>Done</Button>
                        </div>
                    </div>
                ) : null}
                {mcp.tokens.length ? (
                    <Table
                        rowKey={(token) => token.id}
                        rows={mcp.tokens}
                        columns={[
                            { key: 'name', label: 'Token', render: (token) => `${token.name} #${token.id}` },
                            { key: 'owner', label: 'Created by', render: (token) => token.owner || '—' },
                            { key: 'created_at', label: 'Created', render: (token) => formatDateTime(token.created_at) },
                            { key: 'last_used_at', label: 'Last used', render: (token) => formatDateTime(token.last_used_at, 'Never') },
                            {
                                key: 'actions',
                                label: <span className="sr-only">Actions</span>,
                                render: (token) => (
                                    <RowActions
                                        label={`Actions for token #${token.id}`}
                                        actions={[{
                                            label: 'Revoke',
                                            icon: Trash2,
                                            variant: 'danger',
                                            onClick: () => revoke(token),
                                            confirm: {
                                                title: `Revoke token #${token.id}?`,
                                                description: 'The Bough Upwork connector stops working until it has a new token. Runs and submissions in progress will fail.',
                                                confirmLabel: 'Revoke token',
                                            },
                                        }]}
                                    />
                                ),
                            },
                        ]}
                    />
                ) : <p className="muted">No Upwork MCP tokens yet.</p>}
                <div className="inline-actions">
                    <Button icon={KeyRound} onClick={create} disabled={Boolean(busy)}>{busy === 'create' ? 'Creating...' : 'Create Upwork MCP token'}</Button>
                </div>
            </div>
        </Card>
    );
}

/**
 * The prompt for each Claude task, generated by the server, with Copy buttons.
 */
function TaskInstructionsCard({ instructions }) {
    const [copied, setCopied] = useState(null);

    return (
        <Card title="Claude task instructions">
            <div className="card-pad form-stack">
                <p className="section-copy">Paste each into its scheduled task in Claude (claude.ai/code/routines). Both tasks need the Upwork connector and the Bough Upwork connector.</p>
                {[['discovery', 'Discovery task'], ['apply', 'Apply task']].map(([key, label]) => (
                    <section key={key} className="form-section">
                        <div className="inline-actions">
                            <h3>{label}</h3>
                            <Button variant="secondary" icon={Copy} onClick={async () => setCopied((await copyText(instructions[key])) ? key : null)}>
                                {copied === key ? 'Copied' : 'Copy'}
                            </Button>
                        </div>
                        <pre className="instructions-block">{instructions[key]}</pre>
                    </section>
                ))}
            </div>
        </Card>
    );
}

function ClaudeCard({ connection, onSaved, onDisconnect }) {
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
        } finally {
            setSaving(false);
        }
    }

    const set = (field) => (event) => setForm((current) => ({ ...current, [field]: event.target.value }));

    return (
        <Card
            title="Claude (Anthropic)"
            action={<Badge status={connection.credential_configured ? 'connected' : 'disconnected'}>{connection.credential_configured ? 'Configured ✓' : 'Not configured'}</Badge>}
        >
            <form className="card-pad form-stack" onSubmit={save}>
                <p className="section-copy">Scores job fit and drafts cover letters. The key is stored encrypted and is never shown again.</p>
                {error ? <div className="notice notice-error" role="alert">{error}</div> : null}
                <PasswordInput
                    name="api_key"
                    label="API key"
                    value={form.api_key}
                    onChange={set('api_key')}
                    autoComplete="off"
                    placeholder={connection.credential_configured ? 'Configured ✓  Enter a new key to replace it' : 'sk-ant-...'}
                    error={errors.api_key?.[0]}
                />
                <div className="field-grid">
                    <Select label="Proposal model" value={form.model} onChange={set('model')} options={modelOptions} error={errors.model?.[0]} />
                    <Select label="Fit check model" value={form.fit_model} onChange={set('fit_model')} options={modelOptions} error={errors.fit_model?.[0]} />
                    <Input icon={KeyRound} type="number" min="0" step="1" label="Monthly cap (USD)" value={form.monthly_cap_usd} onChange={set('monthly_cap_usd')} error={errors.monthly_cap_usd?.[0]} />
                    <DisplayField label="Used this month (estimate)">
                        {`${money(usage.cost_usd)} of ${money(connection.monthly_cap_usd)} · ${formatNumber(usage.input_tokens || 0)} in / ${formatNumber(usage.output_tokens || 0)} out tokens`}
                    </DisplayField>
                </div>
                <div className="inline-actions">
                    <Button type="submit" icon={Save} disabled={saving}>{saving ? 'Saving...' : 'Save Claude settings'}</Button>
                    {connection.credential_configured ? <Button icon={Unplug} variant="danger" onClick={onDisconnect} disabled={saving}>Remove key</Button> : null}
                </div>
            </form>
        </Card>
    );
}

export default function ConnectionsSettings() {
    const [connections, setConnections] = useState(null);
    const [error, setError] = useState(null);
    const [message, setMessage] = useState(null);
    const [confirm, setConfirm] = useState(null);
    const [busy, setBusy] = useState(false);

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

    function changed(data, changedMessage) {
        setConnections(data);
        setError(null);
        if (changedMessage) setMessage(changedMessage);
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
    if (!connections) return <LoadingState label="Loading connections" />;

    return (
        <div className="form-stack">
            <Toast message={message} />
            {error ? <Toast message={error} tone="error" /> : null}
            <div className="grid-two">
                <ClaudeCard
                    key={connections.anthropic.credential_configured ? 'configured' : 'empty'}
                    connection={connections.anthropic}
                    onSaved={(data, savedMessage) => {
                        setConnections(data);
                        setMessage(savedMessage);
                    }}
                    onDisconnect={() => setConfirm('anthropic')}
                />
                <McpTokenCard mcp={connections.upwork.mcp} onChanged={changed} onError={setError} />
            </div>
            <div className="grid-two">
                {['discovery', 'apply'].map((task) => (
                    <TaskCard
                        key={`${task}-${connections.upwork.tasks[task].fire_url || 'none'}`}
                        task={task}
                        connection={connections.upwork.tasks[task]}
                        onChanged={changed}
                        onError={setError}
                    />
                ))}
            </div>
            <TaskInstructionsCard instructions={connections.upwork.instructions} />
            {confirm ? (
                <ConfirmDialog
                    title="Remove the Claude API key?"
                    description="Fit checks and drafts stop until a new key is saved. Usage history is kept."
                    confirmLabel="Remove key"
                    loading={busy}
                    onCancel={() => setConfirm(null)}
                    onConfirm={disconnect}
                />
            ) : null}
        </div>
    );
}

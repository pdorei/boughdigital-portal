import React, { useState } from 'react';
import { Copy, KeyRound, PlugZap, Save, Unplug } from 'lucide-react';
import { saveServiceConnection, serviceConnectUrl } from '@/api/platformSettings';
import DisplayField from '@/components/forms/DisplayField';
import Input from '@/components/forms/Input';
import PasswordInput from '@/components/forms/PasswordInput';
import Select from '@/components/forms/Select';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import CollapsibleCard from '@/components/ui/CollapsibleCard';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import ConnectionHealth, { connectionStatus } from '@/pages/admin/connections/components/ConnectionHealth';

/** Keys, sign-in and health of one outside service. Saved secrets are never sent back. */
export default function ServiceCard({ connection, icon, description, open, onOpenChange, onSaved, onResult, onDisconnect }) {
    const { formatDateTime } = useDateFormatter();
    const [errors, setErrors] = useState({});
    const [error, setError] = useState(null);
    const [saving, setSaving] = useState(false);
    const [copied, setCopied] = useState(false);

    async function save(event) {
        event.preventDefault();
        const form = new FormData(event.currentTarget);
        setSaving(true);
        setErrors({});
        setError(null);

        try {
            const response = await saveServiceConnection(connection.provider, Object.fromEntries([...form].map(([name, value]) => [name, value === '' ? null : value])));
            onSaved(response.data, response.message);
        } catch (apiError) {
            setErrors(apiError.errors || {});
            setError(apiError.message);
        } finally {
            setSaving(false);
        }
    }

    async function copy() {
        await navigator.clipboard?.writeText(connection.callback_url);
        setCopied(true);
    }

    const status = connectionStatus(connection);
    const signedIn = connection.oauth ? connection.needs_reconnect || (connection.connected && Boolean(connection.account_name)) : connection.credential_configured;

    return (
        <CollapsibleCard icon={icon} title={connection.label} description={description} status={<Badge status={status[0]}>{status[1]}</Badge>} open={open} onOpenChange={onOpenChange}>
            <form className="form-stack" onSubmit={save} noValidate>
                {error ? <div className="notice notice-error" role="alert">{error}</div> : null}
                {connection.expected_account ? <div className="notice notice-warning">This is not the shared account {connection.expected_account}. Documents would be created and email sent from {connection.account_name}. Connect again with the shared account.</div> : null}
                {connection.account_name ? (
                    <div className="field-grid">
                        <DisplayField label="Account">{connection.account_name}</DisplayField>
                        <DisplayField label="Connected">{formatDateTime(connection.connected_at, '—')}</DisplayField>
                    </div>
                ) : null}
                {connection.server_setting && !connection.credential_configured && connection.fields.length ? <p className="muted">The value from the server settings is used until you save one here.</p> : null}
                <ConnectionHealth connection={connection} usable={connection.connected || connection.needs_reconnect} onResult={onResult} />
                {connection.features.length ? (
                    <DisplayField label="Allowed by this account">
                        {connection.features.map((feature) => `${feature.label}: ${feature.allowed ? 'yes' : 'no'}`).join(' · ')}
                    </DisplayField>
                ) : null}
                {connection.fields.length ? <div className="field-grid">
                    {connection.shared ? null : <Select name="workspace_id" label="Workspace that uses it" defaultValue={connection.workspace_id || ''} options={[{ value: '', label: 'Choose a workspace', disabled: true }, ...connection.workspaces]} error={errors.workspace_id?.[0]} />}
                    {connection.fields.map((field) => (field.secret ? (
                        <PasswordInput key={field.name} name={field.name} label={field.label} autoComplete="new-password" placeholder={field.saved ? 'Saved. Leave blank to keep it.' : ''} error={errors[field.name]?.[0]} />
                    ) : (
                        <Input key={field.name} icon={KeyRound} name={field.name} label={`${field.label}${field.required ? '' : ' (optional)'}`} autoComplete="off" defaultValue={field.value || ''} error={errors[field.name]?.[0]} />
                    )))}
                </div> : null}
                {connection.callback_url ? (
                    <DisplayField label={connection.oauth ? 'Redirect address to enter at the provider' : 'Webhook address to enter at Meta'}>
                        <span className="flex flex-wrap items-center gap-3"><span className="min-w-0 break-all">{connection.callback_url}</span><Button icon={Copy} variant="secondary" onClick={copy}>{copied ? 'Copied' : 'Copy'}</Button></span>
                    </DisplayField>
                ) : null}
                {connection.fields.length ? <div className="inline-actions action-group-end">
                    <Button type="submit" icon={Save} loading={saving}>Save settings</Button>
                    {connection.oauth ? <Button icon={PlugZap} variant="accent" href={connection.can_connect ? serviceConnectUrl(connection.provider) : undefined} disabled={!connection.can_connect || saving}>{signedIn ? 'Connect again' : 'Connect'}</Button> : null}
                    {signedIn ? <Button icon={Unplug} variant="danger" onClick={onDisconnect} disabled={saving}>Disconnect</Button> : null}
                </div> : null}
            </form>
        </CollapsibleCard>
    );
}

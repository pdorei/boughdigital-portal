import React, { useState } from 'react';
import { Copy, KeyRound, Plus, Tag } from 'lucide-react';
import { getMcpCalls, getMcpTokens, issueMcpToken, revokeMcpToken } from '@/api/workspacePlatform';
import FormModal from '@/components/forms/FormModal';
import McpCallTable from '@/components/McpCallTable';
import McpTokenTable from '@/components/McpTokenTable';
import Button from '@/components/ui/Button';
import Modal from '@/components/ui/Modal';
import Resource from '@/components/ui/Resource';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';

const SCOPE = 'scope:';

/** Tokens with which Claude may use this workspace for the signed-in person. */
export default function McpTokens() {
    const { workspaceSlug } = useWorkspace();
    const { formatDateTime } = useDateFormatter();
    const { feedback, notify, run } = useAction();
    const resource = useResource(() => getMcpTokens(workspaceSlug));
    const [adding, setAdding] = useState(false);
    const [token, setToken] = useState(null);
    const { scopes = [], lifetimes = [], history = [], url = '', manages = false } = resource.response || {};

    async function issue(values) {
        const chosen = Object.keys(values).filter((name) => name.startsWith(SCOPE) && values[name]).map((name) => name.slice(SCOPE.length));
        if (!chosen.length) throw new Error('Choose at least one thing the token may do.');
        const response = await issueMcpToken(workspaceSlug, { name: values.name, days: Number(values.days), password: values.password, scopes: chosen });
        setAdding(false);
        setToken(response.data.token);
        resource.reload();
    }

    const copy = (text) => navigator.clipboard.writeText(text).then(() => notify('Copied.'), () => notify('Copying was blocked. Select the text and copy it.', 'error'));

    return (
        <div className="form-stack">
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <div className="between-row">
                <p className="muted">A token lets Claude work in this workspace as you. It can never do more than your role allows, and you can revoke it at any time.</p>
                <Button icon={Plus} variant="accent" onClick={() => setAdding(true)} disabled={!scopes.length}>New token</Button>
            </div>
            <Resource resource={resource} label="Loading tokens">
                {(rows) => (
                    <>
                        <McpTokenTable rows={rows} showOwner={manages} onRevoke={async (row) => { if (await run(() => revokeMcpToken(workspaceSlug, row.id), 'Token revoked.')) resource.reload(); }} />
                        <p className="muted text-sm">Address for Claude: <span className="cell-break">{url}</span></p>
                        {history.length ? (
                            <details>
                                <summary>Issued and revoked tokens</summary>
                                <ul className="list">{history.map((line) => <li className="list-row" key={line.id}><span><strong>{line.action}: {line.name}</strong><span className="cell-sub">Token of {line.owner}</span></span><span className="muted">{line.by}, {formatDateTime(line.at)}</span></li>)}</ul>
                            </details>
                        ) : null}
                        <h3 className="card-title">What Claude did</h3>
                        <McpCallTable fetcher={(params) => getMcpCalls(workspaceSlug, params)} showPerson={manages} />
                    </>
                )}
            </Resource>
            {adding ? (
                <FormModal
                    title="New token"
                    description="Choose only what Claude needs. You see the token once."
                    submitLabel="Make token"
                    fields={[
                        { name: 'name', label: 'Name', icon: Tag, value: 'Claude', maxLength: 100, required: true, half: true },
                        { name: 'days', label: 'Ends after', type: 'select', value: 30, options: lifetimes.map((days) => ({ value: days, label: `${days} days` })), half: true },
                        ...scopes.map((scope) => ({ name: `${SCOPE}${scope.value}`, label: scope.label, type: 'checkbox', value: false })),
                        { name: 'password', label: 'Your password', type: 'password', icon: KeyRound, autoComplete: 'current-password', required: true },
                    ]}
                    onClose={() => setAdding(false)}
                    onSubmit={issue}
                />
            ) : null}
            {token ? (
                <Modal title="Copy your token now" description="It is not shown again. Keep it like a password." onClose={() => setToken(null)}>
                    <div className="form-stack">
                        <code className="secret-text">{token}</code>
                        <div className="inline-actions action-group-end"><Button icon={Copy} onClick={() => copy(token)}>Copy token</Button></div>
                    </div>
                </Modal>
            ) : null}
        </div>
    );
}

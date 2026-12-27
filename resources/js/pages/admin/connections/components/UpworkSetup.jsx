import React, { useState } from 'react';
import { CircleCheck, CircleDashed, Copy } from 'lucide-react';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import Table from '@/components/ui/Table';
import Toast from '@/components/ui/Toast';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { copyText } from '@/utils/copyText';

const KEYS_URL = 'https://www.upwork.com/developer/keys/apply';
const WHEN = { now: 'Needed now', later: 'Only later', optional: 'Optional' };
const STATES = { granted: ['connected', 'Granted'], missing: ['error', 'Missing'], unknown: ['default', 'Not checked'] };

/** What to do, in order, with what is already done. */
export function UpworkSteps({ connection }) {
    const [copied, setCopied] = useState(null);
    const needed = connection.permissions.filter((row) => row.when === 'now');
    const steps = [
        {
            title: 'Create a key at Upwork',
            done: connection.app_configured,
            copy: <>Open <a href={KEYS_URL} target="_blank" rel="noreferrer">the Upwork API Center</a>, ask for a key of the type OAuth 2.0 and choose the permissions marked &quot;Needed now&quot; below. Upwork may take time to approve it.</>,
        },
        {
            title: 'Register this exact callback address on the key',
            done: connection.app_configured,
            copy: <><code className="cell-break">{connection.redirect_uri}</code><span className="cell-sub">If the address differs, Upwork shows its own error page and does not come back here.</span></>,
            action: <Button className="mt-2" icon={Copy} variant="secondary" onClick={() => copyText(connection.redirect_uri, (message, tone = 'success') => setCopied({ message, tone }), 'Callback address copied.')}>Copy</Button>,
        },
        { title: 'Save the client ID and secret below', done: connection.app_configured, copy: 'They are stored encrypted and never shown again.' },
        { title: 'Press Connect Upwork', done: connection.connected, copy: 'Sign in at Upwork with the freelancer account and allow access.' },
        { title: 'Press Test connection', done: connection.connected && Boolean(connection.last_tested_at) && new Date(connection.last_tested_at) >= new Date(connection.connected_at), copy: 'One small question that changes nothing.' },
        { title: 'Press Check permissions', done: needed.every((row) => row.state === 'granted'), copy: 'Every permission that is needed now should say "Granted".' },
    ];

    return (
        <section aria-label="Steps to connect Upwork">
            {copied ? <Toast {...copied} /> : null}
            <h3>Steps to connect</h3>
            <ol className="list">
                {steps.map((step, index) => (
                    <li className="list-row list-row-fixed" key={step.title}>
                        <span><strong>{index + 1}. {step.title}</strong><span className="cell-sub">{step.copy}</span>{step.action}</span>
                        {step.done ? <CircleCheck size={18} className="change-up shrink-0" aria-label="Done" /> : <CircleDashed size={18} className="shrink-0" aria-label="Not done" />}
                    </li>
                ))}
            </ol>
        </section>
    );
}

export function UpworkPermissions({ connection }) {
    const { formatDateTime } = useDateFormatter();

    return (
        <section aria-label="Upwork permissions">
            <h3>Permissions of the key</h3>
            <p className="field-hint">
                {connection.permissions_checked_at ? `Last checked ${formatDateTime(connection.permissions_checked_at)}.` : 'Not checked yet.'} After you change permissions at Upwork, connect Upwork again.
            </p>
            <Table rows={connection.permissions} rowKey={(row) => row.name} columns={[
                { key: 'permission', label: 'Permission at Upwork', render: (row) => <strong>{row.permission}</strong> },
                { key: 'use', label: 'Used to', render: (row) => <>{row.use}{row.note ? <span className="cell-sub">{row.note}</span> : null}</> },
                { key: 'when', label: 'When', cellClassName: 'cell-nowrap', render: (row) => WHEN[row.when] },
                { key: 'state', label: 'State', render: (row) => <Badge status={STATES[row.state][0]}>{STATES[row.state][1]}</Badge> },
            ]} />
        </section>
    );
}

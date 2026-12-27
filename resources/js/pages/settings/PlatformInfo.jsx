import React, { useState } from 'react';
import { getPlatformDefaults, getPlatformPrompts, getPlatformRoles, getPlatformServices } from '@/api/workspacePlatform';
import Badge from '@/components/ui/Badge';
import DetailList from '@/components/ui/DetailList';
import Modal from '@/components/ui/Modal';
import Resource from '@/components/ui/Resource';
import ServiceStatusTable from '@/components/ServiceStatusTable';
import Table from '@/components/ui/Table';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';

function useInfo(load) {
    const { workspaceSlug } = useWorkspace();

    return useResource(() => load(workspaceSlug));
}

export function Services() {
    const resource = useInfo(getPlatformServices);

    return <Resource resource={resource} label="Loading services">{(rows) => <ServiceStatusTable rows={rows} />}</Resource>;
}

export function DefaultFigures() {
    const resource = useInfo(getPlatformDefaults);
    const sender = resource.response?.sender;

    return (
        <Resource resource={resource} label="Loading defaults">
            {(rows) => (
                <div className="form-stack">
                    <p className="muted">These figures are the same in every workspace. A Super Admin can change them.</p>
                    <DetailList single items={[
                        ...rows.map((row) => ({ label: row.label, value: row.value })),
                        { label: 'Sender of commercial email', value: sender?.name },
                        { label: 'Postal address of the sender', value: sender?.address || 'Not set. Outreach stays switched off.' },
                    ]} />
                </div>
            )}
        </Resource>
    );
}

export function RoleOverview() {
    const resource = useInfo(getPlatformRoles);

    return (
        <Resource resource={resource} label="Loading roles">
            {(roles) => (
                <div className="form-stack">
                    <p className="muted">What each role may do today. A Super Admin can change it. Client access still limits everyone except Admins.</p>
                    {roles.map((role) => (
                        <details key={role.role}>
                            <summary><strong>{role.label}</strong></summary>
                            <DetailList single items={[
                                ...role.groups.map((group) => ({ label: group.module, value: group.items.join(', '), block: true })),
                                role.off.length ? { label: 'Switched off', value: role.off.join(', '), block: true } : null,
                            ]} />
                        </details>
                    ))}
                </div>
            )}
        </Resource>
    );
}

export function PromptTexts() {
    const resource = useInfo(getPlatformPrompts);
    const [open, setOpen] = useState(null);

    return (
        <>
            <Resource resource={resource} label="Loading prompts">
                {(rows) => (
                    <Table rows={rows} rowKey={(row) => row.key} columns={[
                        { key: 'name', label: 'Prompt', render: (row) => <><button type="button" className="client-link link-button" onClick={() => setOpen(row)}>{row.name}</button><span className="cell-sub">{row.description}</span></> },
                        { key: 'version', label: 'Version' },
                        { key: 'model', label: 'Model' },
                        { key: 'verified', label: 'Checked', render: (row) => <Badge status={row.verified ? 'verified' : 'check'}>{row.verified ? 'Verified' : 'Not verified'}</Badge> },
                    ]} />
                )}
            </Resource>
            {open ? <Modal wide title={`${open.name}, version ${open.version}`} description="A Super Admin can change this text." onClose={() => setOpen(null)}><PromptText text={open} /></Modal> : null}
        </>
    );
}

export function PromptText({ text }) {
    return <DetailList single items={[{ label: 'Instructions', value: <span className="keep-lines">{text.system}</span>, block: true }, { label: 'Message', value: <span className="keep-lines">{text.template}</span>, block: true }]} />;
}

import React from 'react';
import { Activity, History, Pencil, RefreshCw, Trash2, Unplug } from 'lucide-react';
import Badge from '@/components/ui/Badge';
import RowActions from '@/components/ui/RowActions';
import Table from '@/components/ui/Table';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { useWorkspace } from '@/hooks/useWorkspace';
import { optionLabel } from '@/utils/options';

function statusLabel(integration, options) {
    if (!integration.reference || integration.status === 'error') return optionLabel(options.integration_statuses, integration.status);
    if (integration.syncs) return integration.last_used_at ? 'Connected' : 'Waiting for first read';

    return integration.saved_secrets.length ? 'Ready for uploads' : 'Recorded';
}

export default function IntegrationTable({ integrations, onEdit, onSync, onTest, onHistory, onDisconnect, onDelete }) {
    const { formatDateTime } = useDateFormatter();
    const { options } = useWorkspace();

    return (
        <Table wide
            columns={[
                {
                    key: 'name',
                    label: 'Integration',
                    render: (integration) => (
                        <>
                            <strong>{integration.display_name}</strong>
                            {integration.name ? <span className="cell-sub">{integration.provider_label}</span> : null}
                        </>
                    ),
                },
                { key: 'auth', label: 'Authentication', render: (integration) => integration.auth_type_label },
                {
                    key: 'status',
                    label: 'Status',
                    render: (integration) => (
                        <>
                            <Badge status={integration.syncs && !integration.last_used_at && integration.status === 'connected' ? 'pending' : integration.status}>{statusLabel(integration, options)}</Badge>
                            {integration.last_error ? <span className="cell-sub">{integration.last_error}</span> : integration.syncs && integration.last_used_at ? <span className="cell-sub">Read {formatDateTime(integration.last_used_at)}</span> : null}
                            {integration.last_error && integration.last_used_at ? <span className="cell-sub">Last read {formatDateTime(integration.last_used_at)}</span> : null}
                            {integration.last_tested_at ? <span className="cell-sub">Tested {formatDateTime(integration.last_tested_at)}</span> : null}
                        </>
                    ),
                },
                {
                    key: 'credential',
                    label: 'Credential',
                    render: (integration) => (integration.private ? <span className="table-muted">Hidden for your role</span> : integration.reference ? (/^https:\/\//i.test(integration.reference) ? <a className="link break-all" href={integration.reference} target="_blank" rel="noopener noreferrer">Open</a> : integration.reference) : integration.credential_configured
                        ? `${integration.auth_type_label} configured`
                        : <span className="table-muted">Not configured</span>),
                },
                { key: 'connected_at', label: 'Connected', cellClassName: 'cell-nowrap', render: (integration) => formatDateTime(integration.connected_at, '—') },
                {
                    key: 'actions',
                    label: 'Actions',
                    render: (integration) => (
                        <RowActions
                            label={`Open actions for ${integration.display_name}`}
                            actions={[
                                integration.can?.update ? { label: 'Edit', icon: Pencil, onClick: () => onEdit(integration) } : null,
                                integration.can?.update && integration.testable && integration.credential_configured ? { label: 'Test connection', icon: Activity, onClick: () => onTest(integration) } : null,
                                integration.can?.update && integration.syncs && integration.credential_configured ? { label: integration.status === 'error' ? 'Try again' : 'Read now', icon: RefreshCw, onClick: () => onSync(integration) } : null,
                                integration.can?.update ? { label: 'History', icon: History, onClick: () => onHistory(integration) } : null,
                                integration.can?.disconnect && integration.credential_configured ? {
                                    label: 'Disconnect',
                                    icon: Unplug,
                                    confirm: {
                                        title: `Disconnect ${integration.display_name}?`,
                                        description: 'The saved credential is removed. The integration stays listed so it can be reconnected later.',
                                        confirmLabel: 'Disconnect',
                                    },
                                    onClick: () => onDisconnect(integration),
                                } : null,
                                integration.can?.delete ? {
                                    label: 'Delete',
                                    icon: Trash2,
                                    variant: 'danger',
                                    confirm: {
                                        title: `Delete ${integration.display_name}?`,
                                        description: 'The integration and its saved credential are removed from this client permanently.',
                                        confirmLabel: 'Delete integration',
                                    },
                                    onClick: () => onDelete(integration),
                                } : null,
                            ]}
                        />
                    ),
                },
            ]}
            rows={integrations}
            rowKey={(integration) => integration.id}
        />
    );
}

import React from 'react';
import { Trash2 } from 'lucide-react';
import Badge from '@/components/ui/Badge';
import MoreTable from '@/components/ui/MoreTable';
import RowActions from '@/components/ui/RowActions';
import { useDateFormatter } from '@/hooks/useDateFormatter';

/** MCP tokens, in a workspace or for the whole platform. The token itself is never in this list. */
export default function McpTokenTable({ rows, showOwner = false, showWorkspace = false, onRevoke }) {
    const { formatDate, formatDateTime } = useDateFormatter();

    return (
        <MoreTable rows={rows} rowKey={(row) => row.id} empty="No tokens yet." columns={[
            { key: 'name', label: 'Token', render: (row) => <><strong>{row.name}</strong>{showOwner ? <span className="cell-sub">{row.owner}</span> : null}{showWorkspace ? <span className="cell-sub">{row.workspace}</span> : null}</> },
            { key: 'scopes', label: 'May', render: (row) => row.scopes.join(', ') || 'Nothing' },
            { key: 'last_used_at', label: 'Last used', render: (row) => formatDateTime(row.last_used_at, 'Never') },
            { key: 'expires_at', label: 'Ends', render: (row) => (row.expired ? <Badge status="expired">Ended</Badge> : formatDate(row.expires_at, 'No end')) },
            { key: 'actions', label: 'Actions', render: (row) => <RowActions label={`Open actions for ${row.name}`} actions={[{ label: 'Revoke', icon: Trash2, variant: 'danger', confirm: { title: `Revoke "${row.name}"?`, description: 'Whatever uses this token stops working at once. This cannot be undone.', confirmLabel: 'Revoke' }, onClick: () => onRevoke(row) }]} /> },
        ]} />
    );
}

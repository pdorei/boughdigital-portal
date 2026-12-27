import React from 'react';
import { Database } from 'lucide-react';
import { getAllMcpCalls, getAllMcpTokens, revokeAnyMcpToken } from '@/api/workspacePlatform';
import McpCallTable from '@/components/McpCallTable';
import McpTokenTable from '@/components/McpTokenTable';
import Badge from '@/components/ui/Badge';
import Card from '@/components/ui/Card';
import Resource from '@/components/ui/Resource';
import Toast from '@/components/ui/Toast';
import AdminListPage from '@/pages/admin/components/AdminListPage';
import { getAdminMcp } from '@/api/adminPlatform';
import { useAction } from '@/hooks/useAction';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { useResource } from '@/hooks/useResource';

function workspaceOptions(pageData) {
    return [{ value: '', label: 'All Workspaces' }, ...(pageData.filter_workspaces || []).map((workspace) => ({ value: workspace.id, label: workspace.name }))];
}

function Tokens() {
    const { feedback, run } = useAction();
    const resource = useResource(getAllMcpTokens);

    return (
        <Card title="Tokens" padded>
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <Resource resource={resource} label="Loading tokens">
                {(rows) => <McpTokenTable rows={rows} showOwner showWorkspace onRevoke={async (row) => { if (await run(() => revokeAnyMcpToken(row.id), 'Token revoked.')) resource.reload(); }} />}
            </Resource>
            <p className="muted text-sm">People make their own tokens in a workspace, under Settings, Claude access.</p>
        </Card>
    );
}

export default function AdminMcp() {
    return <div className="page-stack"><Workspaces /><Tokens /><Card title="What Claude did" padded><McpCallTable fetcher={getAllMcpCalls} showPerson showWorkspace /></Card></div>;
}

function Workspaces() {
    const { formatDateTime } = useDateFormatter();

    return (
        <AdminListPage
            title="MCP"
            description="What Claude can reach in each workspace, and every token in use."
            icon={Database}
            fetcher={getAdminMcp}
            searchPlaceholder="Search workspaces"
            emptyTitle="No MCP workspaces found"
            emptyCopy="Active workspace MCP summaries will appear here."
            filters={[
                { name: 'workspace_id', label: 'Workspace', options: workspaceOptions },
            ]}
            columns={[
                { key: 'workspace', label: 'Workspace', render: (row) => row.workspace?.name || 'Workspace' },
                { key: 'status', label: 'MCP status', render: (row) => <Badge status={row.status}>{row.status}</Badge> },
                {
                    key: 'tools',
                    label: 'Available tools',
                    render: (row) => (row.tools.length ? (
                        <details>
                            <summary>{row.tools.length} tools</summary>
                            <span className="cell-sub">{row.tools.join(', ')}</span>
                        </details>
                    ) : 'None'),
                },
                { key: 'last_activity', label: 'Last activity', cellClassName: 'cell-nowrap', render: (row) => formatDateTime(row.last_activity, 'No activity') },
                { key: 'errors_count', label: 'Errors', render: (row) => row.errors_count || 0 },
            ]}
        />
    );
}

import React from 'react';
import { Activity } from 'lucide-react';
import AdminListPage from '@/pages/admin/components/AdminListPage';
import { getAdminActivity } from '@/api/adminPlatform';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { labelize } from '@/utils/text';

function workspaceOptions(pageData) {
    return [{ value: '', label: 'All Workspaces' }, ...(pageData.filter_workspaces || []).map((workspace) => ({ value: workspace.id, label: workspace.name }))];
}

function userOptions(pageData) {
    return [{ value: '', label: 'All Users' }, ...(pageData.filter_users || []).map((user) => ({ value: user.id, label: user.name }))];
}

export default function AdminActivity() {
    const { formatDateTime } = useDateFormatter();

    return (
        <AdminListPage
            title="Activity"
            description="Inspect platform and workspace activity without exposing sensitive payloads."
            icon={Activity}
            fetcher={getAdminActivity}
            searchPlaceholder="Filter actions"
            emptyTitle="No activity found"
            emptyCopy="Activity records will appear here as users work in the portal."
            filters={[
                { name: 'workspace_id', label: 'Workspace', options: workspaceOptions },
                { name: 'user_id', label: 'User', options: userOptions },
            ]}
            columns={[
                { key: 'action', label: 'Action', render: (activity) => labelize(activity.action.replace('.', ' ')) },
                { key: 'user', label: 'User', render: (activity) => activity.user?.name || 'System' },
                { key: 'workspace', label: 'Workspace', render: (activity) => activity.workspace?.name || 'Platform' },
                { key: 'resource', label: 'Resource', render: (activity) => (activity.entity_type ? `${labelize(activity.entity_type.split('\\').pop())}${activity.entity_id ? ` #${activity.entity_id}` : ''}` : '—') },
                { key: 'source', label: 'Source', render: (activity) => <>{activity.source || 'portal'}<span className="cell-sub">{activity.ip_address || 'No IP recorded'}</span></> },
                { key: 'created_at', label: 'Time', cellClassName: 'cell-nowrap', render: (activity) => formatDateTime(activity.created_at, 'Recently') },
            ]}
        />
    );
}

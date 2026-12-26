import React from 'react';
import { Edit } from 'lucide-react';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import Card from '@/components/ui/Card';
import DetailList from '@/components/ui/DetailList';
import WorkspaceAvatar from '@/components/ui/WorkspaceAvatar';
import PageHeader from '@/components/layout/PageHeader';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { useWorkspace } from '@/hooks/useWorkspace';
import { optionLabel } from '@/utils/options';

export default function UserShow({ base = '/admin/users' }) {
    const { options, pageData } = useWorkspace();
    const { formatDateTime } = useDateFormatter();
    const user = pageData.selected_user;
    const memberships = user.memberships || (user.role && !user.is_platform_user ? [user] : []);
    const automatic = memberships.filter(m => options.all_client_roles.includes(m.role));
    const assigned = memberships.filter(m => !automatic.includes(m)).reduce((sum, m) => sum + m.client_ids.length, 0);
    const clientAccess = user.is_platform_user || (automatic.length && automatic.length === memberships.length)
        ? { value: 'All clients', trend: 'Automatic for this role' }
        : { value: assigned, trend: automatic.length ? `Assigned, plus all clients in ${automatic.map(m => m.name).join(', ')}` : 'Explicit assignments' };

    return (
        <div className="page-stack">
            <PageHeader
                eyebrow="User"
                title={user.name}
                status={<Badge status={user.is_active ? 'active' : 'on_hold'}>{user.is_active ? 'Active' : 'Inactive'}</Badge>}
                action={user.can?.update ? <Button icon={Edit} variant="secondary" href={`${base}/${user.id}/edit`}>Edit user</Button> : null}
            />
            <Card title={user.memberships ? 'Account' : 'Membership'} padded>
                <DetailList items={[
                    { label: 'Email', value: user.email },
                    !user.memberships?.length && { label: 'Role', value: user.role ? optionLabel(options.roles, user.role) : 'Not set' },
                    !user.memberships?.length && { label: 'Workspace', value: user.is_platform_user ? 'Platform' : (user.workspace_label || '—') },
                    { label: 'Client access', value: <>{clientAccess.value} <span className="cell-sub">{clientAccess.trend}</span></> },
                    { label: 'Last sign-in', value: formatDateTime(user.last_login, 'Never') },
                    { label: 'Created', value: formatDateTime(user.created_at) },
                ]} />
            </Card>
            {user.memberships?.length > 0 && <Card title="Workspace Memberships" padded>
                {user.memberships.map(m => <div className="list-row" key={m.workspace_id}>
                    <span className="flex min-w-0 items-center gap-3"><WorkspaceAvatar id={m.workspace_id} name={m.name} logoUrl={m.logo_url} size={28} /><strong className="min-w-0 break-words">{m.name}</strong></span>
                    <span className="inline-actions">{optionLabel(options.roles, m.role)} <Badge status={m.is_active ? 'active' : 'on_hold'}>{m.is_active ? 'Active' : 'Inactive'}</Badge></span>
                </div>)}
            </Card>}
        </div>
    );
}

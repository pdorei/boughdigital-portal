import React from 'react';
import { CircleCheck, CircleX, Eye, Pencil, Trash2, UserMinus, Users } from 'lucide-react';
import Badge from '@/components/ui/Badge';
import EmptyState from '@/components/ui/EmptyState';
import RowActions from '@/components/ui/RowActions';
import Table from '@/components/ui/Table';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import RoleBadge from '@/pages/team/components/RoleBadge';

const SHOWN_MEMBERSHIPS = 3;

/** Every workspace the account belongs to with its role there, or the platform role. */
function Access({ user }) {
    const memberships = user.memberships || [];

    if (user.is_platform_user) return <RoleBadge role={user.role} />;
    if (!memberships.length) return user.workspace_label || <span className="table-muted">No workspace</span>;

    return (
        <ul className="access-list">
            {memberships.slice(0, SHOWN_MEMBERSHIPS).map((membership) => (
                <li key={membership.workspace_id}>
                    <span>{membership.name}{membership.is_active ? '' : ' (inactive)'}</span>
                    <RoleBadge role={membership.role} />
                </li>
            ))}
            {memberships.length > SHOWN_MEMBERSHIPS ? <li className="table-muted">and {memberships.length - SHOWN_MEMBERSHIPS} more</li> : null}
        </ul>
    );
}

export default function UserTable({ users, base, showWorkspace = false, highlightKey = null, onToggle, onRemoveFromWorkspace, onDelete }) {
    const { formatDateTime } = useDateFormatter();

    if (!users.length) {
        return <EmptyState icon={Users} title="No users found" copy="Try a different search or filter." />;
    }

    return (
        <Table
            columns={[
                {
                    key: 'name',
                    label: 'Name',
                    cellClassName: 'cell-break',
                    render: (user) => <><a className="client-link" href={`${base}/${user.id}`}>{user.name}</a><span className="cell-sub">{user.email}</span></>,
                },
                showWorkspace
                    ? { key: 'access', label: 'Workspace and role', render: (user) => <Access user={user} /> }
                    : { key: 'role', label: 'Role', render: (user) => <RoleBadge role={user.role} /> },
                showWorkspace ? null : { key: 'contact', label: 'Contact', render: (user) => <>{user.phone || <span className="table-muted">No phone</span>}{user.details?.slack || user.details?.location ? <span className="cell-sub">{[user.details.slack, user.details.location].filter(Boolean).join(' · ')}</span> : null}</> },
                showWorkspace ? null : { key: 'hours', label: 'Hours and lead', render: (user) => (user.details?.hours_per_week == null && !user.details?.team_leader ? <span className="table-muted">Not set</span> : <>{user.details.hours_per_week == null ? 'Hours not set' : `${user.details.hours_per_week} a week`}{user.details.team_leader ? <span className="cell-sub">{user.details.team_leader}</span> : null}</>) },
                { key: 'is_active', label: 'Status', render: (user) => <Badge status={user.is_active ? 'active' : 'on_hold'}>{user.is_active ? 'Active' : 'Inactive'}</Badge> },
                { key: 'last_login', label: 'Last sign-in', cellClassName: 'cell-nowrap', render: (user) => formatDateTime(user.last_login, 'Never') },
                {
                    key: 'actions',
                    label: 'Actions',
                    render: (user) => (
                        <RowActions
                            label={`Open actions for ${user.name}`}
                            actions={[
                                { label: 'View', icon: Eye, href: `${base}/${user.id}` },
                                user.can?.update ? { label: 'Edit', icon: Pencil, href: `${base}/${user.id}/edit` } : null,
                                user.can?.deactivate && !user.is_active ? { label: 'Activate', icon: CircleCheck, onClick: () => onToggle(user) } : null,
                                user.can?.deactivate && user.is_active ? {
                                    label: 'Deactivate',
                                    icon: CircleX,
                                    variant: 'danger',
                                    confirm: {
                                        title: `Deactivate ${user.name}?`,
                                        description: !showWorkspace ? 'They lose access to this workspace until reactivated. Other memberships are unchanged.' : 'They are signed out immediately and cannot sign in until reactivated. Their work and history are kept.',
                                        confirmLabel: showWorkspace ? 'Deactivate user' : 'Deactivate membership',
                                    },
                                    onClick: () => onToggle(user),
                                } : null,
                                onRemoveFromWorkspace && user.can?.remove_from_workspace ? {
                                    label: 'Remove from workspace',
                                    icon: UserMinus,
                                    variant: 'danger',
                                    confirm: {
                                        title: `Remove ${user.name} from this workspace?`,
                                        description: 'They lose access to this workspace and its clients. Their platform account, tasks, documents and activity history are kept.',
                                        confirmLabel: 'Remove from workspace',
                                    },
                                    onClick: () => onRemoveFromWorkspace(user),
                                } : null,
                                onDelete && user.can?.delete ? {
                                    label: 'Delete user',
                                    icon: Trash2,
                                    variant: 'danger',
                                    confirm: {
                                        title: `Permanently delete ${user.name}?`,
                                        description: 'The platform account is deleted. Tasks and documents they owned are kept but show no owner. Users with logged time cannot be deleted; deactivate them instead.',
                                        confirmLabel: 'Delete user',
                                    },
                                    onClick: () => onDelete(user),
                                } : null,
                            ]}
                        />
                    ),
                },
            ].filter(Boolean)}
            rows={users}
            rowKey={(user) => user.id}
            highlightKey={highlightKey}
        />
    );
}

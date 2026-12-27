import React from 'react';
import { Archive, ArchiveRestore, BriefcaseBusiness, Eye, FileText, Mail, Pencil, Trash2, UserCheck } from 'lucide-react';
import Badge from '@/components/ui/Badge';
import EmptyState from '@/components/ui/EmptyState';
import RowActions from '@/components/ui/RowActions';
import Table from '@/components/ui/Table';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { formatNumber } from '@/utils/formatNumber';
import { formatMoney } from '@/utils/money';

function monthsWithUs(date, end = null) {
    if (!date) return null;
    const [year, month, day] = date.split('-').map(Number);
    // Counted up to the end date once a client has left.
    const last = end ? new Date(`${end}T00:00:00`) : null;
    const now = last && last < new Date() ? last : new Date();
    const months = (now.getFullYear() - year) * 12 + now.getMonth() + 1 - month - (now.getDate() < day ? 1 : 0);

    return months < 1 ? 'Less than a month' : `${months} ${months === 1 ? 'month' : 'months'}`;
}

const joined = (...parts) => parts.filter(Boolean).join(' · ');

export default function ClientTable({ clients, base, figures = {}, highlightKey = null, onAssign, onFollowUp, onPropose, onArchive, onRestore, onDelete }) {
    const { formatDate } = useDateFormatter();

    if (!clients.length) {
        return <EmptyState icon={BriefcaseBusiness} title="No clients found" copy="Try a different search or filter, or add a new client." />;
    }

    // The server leaves out the figures this person may not see.
    const shows = (key) => Object.values(figures).some((row) => key in row);

    return (
        <Table
            columns={[
                { key: 'name', label: 'Client', cellClassName: 'cell-break', render: (client) => <><a className="client-link" href={`${base}/clients/${client.slug}`}>{client.name}</a><span className="cell-sub">{joined(client.website_url?.replace(/^https?:\/\/(www\.)?/, '').replace(/\/$/, ''), client.country) || 'No website'}</span></> },
                { key: 'status', label: 'Status', render: (client) => <><Badge status={client.is_new ? 'new' : client.status}>{client.is_new ? 'new' : client.status}</Badge><span className="cell-sub">{joined(client.sales_type, figures[client.id]?.billing)}</span></> },
                { key: 'team_leader', label: 'Team leader', render: (client) => <>{client.team_leader_problem ? <span title={client.team_leader_problem}><Badge status="on_hold">Needs one</Badge></span> : client.team_leader?.name}<span className="cell-sub">{joined(monthsWithUs(client.start_date, client.ended_at), client.ended_at && `ended ${formatDate(client.ended_at)}`)}</span></> },
                ...(shows('pieces') ? [{ key: 'work', label: 'This month', render: (client) => { const row = figures[client.id] || {}; return <>{formatNumber(row.pieces || 0)} {row.pieces === 1 ? 'piece' : 'pieces'}<span className="cell-sub">{formatNumber(row.words || 0)}{client.monthly_word_allowance ? ` of ${formatNumber(client.monthly_word_allowance)}` : ''} words</span></>; } }] : []),
                ...(shows('satisfaction') ? [{ key: 'satisfaction', label: 'Satisfaction', render: (client) => figures[client.id]?.satisfaction ?? '—' }] : []),
                ...(shows('billed') ? [{ key: 'billed', label: 'Billed (AUD)', cellClassName: 'cell-nowrap', render: (client) => formatMoney(figures[client.id]?.billed || 0, 'AUD', 0) }] : []),
                { key: 'open_tasks_count', label: 'Open tasks' },
                {
                    key: 'actions',
                    label: 'Actions',
                    render: (client) => (
                        <RowActions
                            label={`Open actions for ${client.name}`}
                            actions={[
                                { label: 'View', icon: Eye, href: `${base}/clients/${client.slug}` },
                                client.can?.update ? { label: 'Edit', icon: Pencil, href: `${base}/clients/${client.slug}/edit` } : null,
                                client.can?.update && onAssign ? { label: client.team_leader_problem ? 'Choose Team Leader' : 'Change Team Leader', icon: UserCheck, onClick: () => onAssign(client) } : null,
                                client.status === 'archived' && onFollowUp ? { label: 'Write a follow-up', icon: Mail, onClick: () => onFollowUp(client) } : null,
                                client.status === 'archived' && onPropose ? { label: 'Prepare a proposal', icon: FileText, onClick: () => onPropose(client) } : null,
                                client.can?.update && client.status !== 'archived' ? {
                                    label: 'Archive',
                                    icon: Archive,
                                    confirm: {
                                        title: `Archive ${client.name}?`,
                                        description: 'The client is hidden from active lists. Its tasks, documents and history are kept and it can be restored at any time.',
                                        confirmLabel: 'Archive client',
                                    },
                                    onClick: () => onArchive(client),
                                } : null,
                                client.can?.update && client.status === 'archived' ? { label: 'Restore', icon: ArchiveRestore, onClick: () => onRestore(client) } : null,
                                client.can?.delete ? {
                                    label: 'Delete',
                                    icon: Trash2,
                                    variant: 'danger',
                                    confirm: {
                                        title: `Delete ${client.name}?`,
                                        description: 'This permanently removes the client. Clients with tasks or documents cannot be deleted; archive them instead.',
                                        confirmLabel: 'Delete client',
                                    },
                                    onClick: () => onDelete(client),
                                } : null,
                            ]}
                        />
                    ),
                },
            ]}
            rows={clients}
            rowKey={(client) => client.id}
            highlightKey={highlightKey}
        />
    );
}

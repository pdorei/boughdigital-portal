import React from 'react';
import { Lock, RotateCcw } from 'lucide-react';
import Badge from '@/components/ui/Badge';
import RowActions from '@/components/ui/RowActions';
import Table from '@/components/ui/Table';

/**
 * Every migration file and whether it has run. Rollback lives in the shared
 * three-dot menu as a danger action, only where the server allows it.
 */
export default function MigrationTable({ migrations, capabilities, busy, formatDateTime, onRollback }) {
    const columns = [
        {
            key: 'name',
            label: 'Migration',
            cellClassName: 'cell-break',
            render: (migration) => (
                <div className="db-migration-name">
                    <code>{migration.name}</code>
                    {migration.problems.map((problem) => <span key={problem} className="db-problem">{problem}</span>)}
                </div>
            ),
        },
        { key: 'batch', label: 'Batch', render: (migration) => migration.batch ?? '—' },
        {
            key: 'status',
            label: 'Status',
            render: (migration) => (migration.ran
                ? <Badge status="completed">Ran</Badge>
                : <Badge status="draft">Pending</Badge>),
        },
        {
            key: 'detail',
            label: 'Notes',
            render: (migration) => {
                if (!migration.ran) return <span className="muted">Uploaded {formatDateTime(migration.modified_at, 'recently')}</span>;
                if (migration.protected) return <span className="db-note"><Lock size={13} aria-hidden="true" /> Foundation, never rolled back</span>;
                if (!capabilities.rollback) return <span className="muted">Rollback disabled here</span>;
                return null;
            },
        },
        {
            key: 'actions',
            label: <span className="sr-only">Actions</span>,
            render: (migration) => (migration.can_roll_back && !busy ? (
                <RowActions
                    label={`Actions for ${migration.name}`}
                    actions={[{ key: 'rollback', label: 'Roll back', icon: RotateCcw, variant: 'danger', onClick: () => onRollback(migration) }]}
                />
            ) : null),
        },
    ];

    return (
        <div className="db-migration-table">
            <Table columns={columns} rows={migrations} rowKey={(migration) => migration.name} />
        </div>
    );
}

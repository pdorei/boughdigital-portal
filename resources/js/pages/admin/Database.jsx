import React, { useEffect, useState } from 'react';
import { Play, RefreshCw } from 'lucide-react';
import { getDatabaseStatus, runPendingMigrations } from '@/api/adminDatabase';
import PageHeader from '@/components/layout/PageHeader';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import Card from '@/components/ui/Card';
import ErrorState from '@/components/ui/ErrorState';
import LoadingState from '@/components/ui/LoadingState';
import Table from '@/components/ui/Table';
import RunMigrationsDialog from '@/pages/admin/database/components/RunMigrationsDialog';

const columns = [
    {
        key: 'name',
        label: 'Migration',
        render: ({ name, problem }) => (
            <>
                <code className="break-all">{name}</code>
                {problem && <div className="status-message status-message-error">{problem}</div>}
            </>
        ),
    },
    { key: 'batch', label: 'Batch', render: ({ batch }) => batch ?? '—' },
    {
        key: 'status',
        label: 'Status',
        render: ({ batch }) => batch === null
            ? <Badge status="draft">Pending</Badge>
            : <Badge status="completed">Applied</Badge>,
    },
];

export default function AdminDatabase() {
    const [status, setStatus] = useState(null);
    const [loading, setLoading] = useState(true);
    const [loadError, setLoadError] = useState(null);
    const [reviewing, setReviewing] = useState(false);
    const [busy, setBusy] = useState(false);
    const [notice, setNotice] = useState(null);

    async function load() {
        setLoading(true);
        setLoadError(null);
        try {
            setStatus((await getDatabaseStatus()).data);
        } catch (error) {
            setLoadError(error.message);
        } finally {
            setLoading(false);
        }
    }

    useEffect(() => {
        load();
    }, []);

    async function run() {
        if (busy) return;

        setBusy(true);
        setNotice(null);
        try {
            const response = await runPendingMigrations(status.revision);
            setNotice({ message: response.message });
        } catch (error) {
            setNotice({ error: true, message: error.payload?.message || error.message });
        } finally {
            setReviewing(false);
            await load();
            setBusy(false);
        }
    }

    const pending = status?.migrations.filter(({ batch }) => batch === null) ?? [];
    const canRun = !loading && !loadError && !busy && pending.length > 0 && pending.every(({ problem }) => !problem);

    return (
        <div className="page-stack">
            <PageHeader
                eyebrow="Super Admin"
                title="Database"
                description="Review and apply Laravel migrations included in the current deployment."
                action={(
                    <div className="inline-actions">
                        <Button variant="secondary" icon={RefreshCw} disabled={loading || busy} onClick={load}>Refresh status</Button>
                        <Button icon={Play} disabled={!canRun} onClick={() => setReviewing(true)}>Run pending migrations</Button>
                    </div>
                )}
            />
            {notice && (
                <div className={`status-message${notice.error ? ' status-message-error' : ''}`} role={notice.error ? 'alert' : 'status'}>
                    {notice.message}
                </div>
            )}
            {loadError && <ErrorState title="Database status unavailable" copy={loadError} />}
            {loading && <LoadingState label="Loading migration status" />}
            {status && !loadError && !loading && (
                <Card title="Migrations">
                    <p className="card-pad section-copy">{pending.length ? `${pending.length} pending` : 'All migrations are up to date.'}</p>
                    <Table columns={columns} rows={status.migrations} rowKey={({ name }) => name} />
                </Card>
            )}
            {reviewing && (
                <RunMigrationsDialog
                    pending={pending}
                    isProduction={status.is_production}
                    busy={busy}
                    onConfirm={run}
                    onClose={() => setReviewing(false)}
                />
            )}
        </div>
    );
}

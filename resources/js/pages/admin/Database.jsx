import React, { useCallback, useEffect, useState } from 'react';
import { Database, Hourglass, Layers, ListChecks, Play, RefreshCw, RotateCcw, ShieldCheck, TriangleAlert } from 'lucide-react';
import Button from '@/components/ui/Button';
import Card from '@/components/ui/Card';
import ConfirmDialog from '@/components/ui/ConfirmDialog';
import ErrorState from '@/components/ui/ErrorState';
import LoadingState from '@/components/ui/LoadingState';
import StatsGrid from '@/components/ui/StatsGrid';
import PageHeader from '@/components/layout/PageHeader';
import { getDatabaseStatus, rollbackLastBatch, rollbackMigration, runPendingMigrations, runSeeder } from '@/api/adminDatabase';
import { useAuth } from '@/hooks/useAuth';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import ConsoleOutput from '@/pages/admin/database/components/ConsoleOutput';
import MigrationTable from '@/pages/admin/database/components/MigrationTable';
import RunMigrationsDialog from '@/pages/admin/database/components/RunMigrationsDialog';
import SeederList from '@/pages/admin/database/components/SeederList';
import TypedConfirmDialog from '@/pages/admin/database/components/TypedConfirmDialog';
import '@/../css/admin-database.css';

/**
 * Admin › Database: Pickleball's migration management, on Portal's service and
 * safeguards. All decisions (environment, locks, protection, data checks,
 * upload checks) are made on the server; this page only reflects them.
 */
export default function AdminDatabase() {
    const { formatDateTime } = useDateFormatter();
    // Set when another admin page redirected here because migrations are pending.
    const { status: redirectNotice } = useAuth();
    const [status, setStatus] = useState(null);
    const [loadError, setLoadError] = useState(null);
    const [busy, setBusy] = useState(false);
    const [consoleResult, setConsoleResult] = useState(null);
    const [notice, setNotice] = useState(null);
    const [dialog, setDialog] = useState(null);
    const [refreshing, setRefreshing] = useState(false);

    const load = useCallback(async () => {
        setRefreshing(true);
        try {
            const response = await getDatabaseStatus();
            setStatus(response.data);
            setLoadError(null);
        } catch (error) {
            setLoadError(error.message);
        } finally {
            setRefreshing(false);
        }
    }, []);

    useEffect(() => {
        load();
    }, [load]);

    async function perform(action) {
        if (busy) return;

        setBusy(true);
        setNotice(null);

        try {
            const response = await action();
            const result = response.data;

            setConsoleResult(result.console);
            setStatus(result.state);
            setNotice({ tone: result.succeeded ? 'success' : 'error', message: `${result.status}.` });
        } catch (error) {
            const payload = error.payload || {};

            if (payload.state) setStatus(payload.state);
            setNotice({ tone: 'error', message: payload.message || error.message, details: payload.details || flattenErrors(payload.errors) });
        } finally {
            setBusy(false);
            setDialog(null);
        }
    }

    if (loadError) return <ErrorState title="Database status unavailable" copy={loadError} />;
    if (!status) return <LoadingState label="Loading database status" />;

    const pending = status.migrations.filter((migration) => !migration.ran);
    const lastBatch = status.totals.last_batch;
    const locked = busy || status.running;

    const stats = [
        { label: 'Connection', value: status.connection.name, trend: [status.connection.driver, status.connection.database, status.connection.account && `account ${status.connection.account}`].filter(Boolean).join(' · '), icon: Database, variant: 'indigo' },
        { label: 'Migrations run', value: status.totals.ran, trend: `of ${status.totals.files} files`, icon: ListChecks, variant: 'blue' },
        { label: 'Pending', value: status.totals.pending, trend: status.totals.pending ? 'Waiting to run' : 'Up to date', icon: status.totals.pending ? Hourglass : ShieldCheck, variant: status.totals.pending ? 'orange' : 'success' },
        { label: 'Last batch', value: lastBatch ?? '—', trend: 'Rolled back as one', icon: Layers, variant: 'violet' },
    ];

    return (
        <div className="page-stack">
            <PageHeader
                eyebrow="Super Admin"
                title="Database"
                description="Review and run migrations deployed with the code. Migrations only run when you start them here."
                action={(
                    <div className="inline-actions">
                        <Button variant="secondary" icon={RefreshCw} onClick={load} disabled={refreshing || busy}>
                            {refreshing ? 'Refreshing...' : 'Refresh status'}
                        </Button>
                        <Button icon={Play} onClick={() => setDialog({ type: 'migrate' })} disabled={!pending.length || locked || refreshing}>
                            Run pending migrations
                        </Button>
                    </div>
                )}
            />

            {status.is_production ? (
                <div className="db-live-warning" role="note">
                    <TriangleAlert size={18} aria-hidden="true" />
                    <p>This is the live database. Back it up before running migrations. Rollbacks and seeders are disabled in production.</p>
                </div>
            ) : null}

            {redirectNotice && status.totals.pending > 0 ? (
                <div className="db-banner" role="status"><p>{redirectNotice}</p></div>
            ) : null}

            {status.running && !busy ? (
                <div className="db-banner" role="status"><p>Another database operation is running. Actions are paused until it finishes.</p></div>
            ) : null}

            {notice ? (
                <div className={`status-message db-refusal${notice.tone === 'error' ? ' status-message-error' : ''}`} role={notice.tone === 'error' ? 'alert' : 'status'}>
                    {notice.message}
                    {notice.details?.length ? <ul>{notice.details.map((detail) => <li key={detail}>{detail}</li>)}</ul> : null}
                </div>
            ) : null}

            <StatsGrid stats={stats} />

            <ConsoleOutput console={consoleResult} />

            <div className="db-layout">
                <Card
                    title="Migrations"
                    action={status.capabilities.rollback ? (
                        <Button
                            variant="secondary"
                            icon={RotateCcw}
                            onClick={() => setDialog({ type: 'batch' })}
                            disabled={!lastBatch || locked}
                        >
                            Roll back last batch
                        </Button>
                    ) : null}
                >
                    <MigrationTable
                        migrations={status.migrations}
                        capabilities={status.capabilities}
                        busy={locked}
                        formatDateTime={formatDateTime}
                        onRollback={(migration) => setDialog({ type: 'migration', migration })}
                    />
                </Card>

                <Card title="Seeders">
                    <SeederList
                        seeders={status.seeders}
                        canSeed={status.capabilities.seed}
                        busy={locked}
                        onRun={(seeder) => setDialog({ type: 'seed', seeder })}
                    />
                    <p className="db-card-note">
                        {status.capabilities.seed
                            ? 'Seeders write data. DevelopmentUserSeeder resets the example accounts’ passwords.'
                            : 'Seeders are disabled in this environment. They only run in local and testing.'}
                    </p>
                </Card>
            </div>

            {dialog?.type === 'migrate' ? (
                <RunMigrationsDialog
                    pending={pending}
                    deployment={status.deployment}
                    isProduction={status.is_production}
                    loading={busy}
                    onCancel={() => setDialog(null)}
                    onConfirm={(names) => perform(() => runPendingMigrations({ pending: names, revision: status.revision, confirm: true, deployment_confirmed: true }))}
                />
            ) : null}

            {dialog?.type === 'batch' ? (
                <TypedConfirmDialog
                    title={`Roll back batch ${lastBatch}?`}
                    description="Every migration in this batch runs its down(). The rollback is refused if it would drop tables or columns that contain data."
                    phrase={`rollback batch ${lastBatch}`}
                    confirmLabel="Roll back batch"
                    loading={busy}
                    onCancel={() => setDialog(null)}
                    onConfirm={(confirmation) => perform(() => rollbackLastBatch(confirmation))}
                />
            ) : null}

            {dialog?.type === 'migration' ? (
                <TypedConfirmDialog
                    title="Roll back this migration?"
                    description="Its down() runs in a transaction, so a failure changes nothing. The rollback is refused if it would drop tables or columns that contain data."
                    phrase={dialog.migration.name}
                    confirmLabel="Roll back migration"
                    loading={busy}
                    onCancel={() => setDialog(null)}
                    onConfirm={(confirmation) => perform(() => rollbackMigration(dialog.migration.name, confirmation))}
                />
            ) : null}

            {dialog?.type === 'seed' ? (
                <ConfirmDialog
                    title={`Run ${dialog.seeder.class}?`}
                    description="It writes data to the database."
                    confirmLabel="Run seeder"
                    variant="primary"
                    loading={busy}
                    onCancel={() => setDialog(null)}
                    onConfirm={() => perform(() => runSeeder(dialog.seeder.class))}
                />
            ) : null}
        </div>
    );
}

function flattenErrors(errors) {
    return errors ? Object.values(errors).flat() : [];
}

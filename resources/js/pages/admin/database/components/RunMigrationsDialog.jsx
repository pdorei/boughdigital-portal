import React, { useState } from 'react';
import { TriangleAlert } from 'lucide-react';
import Button from '@/components/ui/Button';
import Modal from '@/components/ui/Modal';

/**
 * Review step before `php artisan migrate --force`: the exact pending files,
 * any problems found with the uploads, and confirmation that the FTP
 * deployment has finished. The server re-checks all of it under its lock.
 */
export default function RunMigrationsDialog({ pending, deployment, isProduction, loading = false, onConfirm, onCancel }) {
    const [deployed, setDeployed] = useState(false);
    const blocked = pending.some((migration) => migration.problems.length) || !deployment.settled;

    return (
        <Modal
            title={`Run ${pending.length} pending ${pending.length === 1 ? 'migration' : 'migrations'}?`}
            description={isProduction
                ? 'This changes the live database. Make sure it has been backed up first.'
                : 'Laravel will run these migrations in order, each in its own transaction.'}
            onClose={onCancel}
            busy={loading}
            wide
            footer={(
                <>
                    <Button variant="secondary" onClick={onCancel} disabled={loading}>Cancel</Button>
                    <Button onClick={() => onConfirm(pending.map((migration) => migration.name))} disabled={!deployed || blocked || loading}>
                        {loading ? 'Running...' : 'Run migrations'}
                    </Button>
                </>
            )}
        >
            <ol className="db-review-list">
                {pending.map((migration) => (
                    <li key={migration.name}>
                        <code>{migration.name}</code>
                        {migration.problems.map((problem) => <span key={problem} className="db-problem">{problem}</span>)}
                    </li>
                ))}
            </ol>

            {!deployment.settled ? (
                <p className="db-inline-warning" role="alert">
                    <TriangleAlert size={16} aria-hidden="true" />
                    Deployed files changed in the last {deployment.settle_seconds} seconds. Wait for the FTP deployment to finish, then refresh.
                </p>
            ) : null}

            <label className="checkbox-row">
                <input type="checkbox" checked={deployed} onChange={(event) => setDeployed(event.target.checked)} disabled={loading} />
                The deployment has finished uploading and I have reviewed these migrations.
            </label>
        </Modal>
    );
}

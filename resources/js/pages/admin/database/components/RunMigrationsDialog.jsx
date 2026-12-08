import React, { useState } from 'react';
import Button from '@/components/ui/Button';
import Modal from '@/components/ui/Modal';

export default function RunMigrationsDialog({ pending, isProduction, busy, onConfirm, onClose }) {
    const [deploymentConfirmed, setDeploymentConfirmed] = useState(false);

    return (
        <Modal
            title={`Run ${pending.length} pending ${pending.length === 1 ? 'migration' : 'migrations'}?`}
            description={isProduction ? 'Confirm you have a current backup of the production database before proceeding.' : null}
            wide
            busy={busy}
            onClose={onClose}
            footer={(
                <>
                    <Button variant="secondary" disabled={busy} onClick={onClose}>Cancel</Button>
                    <Button disabled={busy || !deploymentConfirmed} onClick={onConfirm}>
                        {busy ? 'Running migrations…' : 'Run migrations'}
                    </Button>
                </>
            )}
        >
            <ol className="max-h-[40vh] list-decimal space-y-1 overflow-y-auto pl-5">
                {pending.map(({ name }) => <li key={name}><code className="break-all">{name}</code></li>)}
            </ol>
            <label className="checkbox-row">
                <input
                    type="checkbox"
                    checked={deploymentConfirmed}
                    disabled={busy}
                    onChange={(event) => setDeploymentConfirmed(event.target.checked)}
                />
                The deployment has finished uploading and I have reviewed these migrations.
            </label>
        </Modal>
    );
}

import React, { useId, useState } from 'react';
import Button from '@/components/ui/Button';
import Modal from '@/components/ui/Modal';

/**
 * Destructive confirmation: the action only enables once the exact phrase is
 * typed. The server checks the same phrase, so this is not the only guard.
 */
export default function TypedConfirmDialog({ title, description, phrase, confirmLabel, loading = false, onConfirm, onCancel }) {
    const [typed, setTyped] = useState('');
    const inputId = useId();
    const matches = typed.trim() === phrase;

    function submit(event) {
        event.preventDefault();
        if (matches && !loading) onConfirm(typed.trim());
    }

    return (
        <Modal
            title={title}
            description={description}
            onClose={onCancel}
            busy={loading}
            role="alertdialog"
            footer={(
                <>
                    <Button variant="secondary" onClick={onCancel} disabled={loading}>Cancel</Button>
                    <Button variant="danger" type="submit" form={inputId + '-form'} disabled={!matches || loading}>
                        {loading ? 'Working...' : confirmLabel}
                    </Button>
                </>
            )}
        >
            <form id={inputId + '-form'} className="db-typed-confirm" onSubmit={submit}>
                <label htmlFor={inputId}>
                    Type <code>{phrase}</code> to confirm
                </label>
                <span className="field-shell">
                    <input
                        id={inputId}
                        value={typed}
                        onChange={(event) => setTyped(event.target.value)}
                        autoComplete="off"
                        spellCheck={false}
                        autoFocus
                        disabled={loading}
                    />
                </span>
            </form>
        </Modal>
    );
}

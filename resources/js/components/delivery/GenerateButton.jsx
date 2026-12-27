import React, { useState } from 'react';
import { Sparkles } from 'lucide-react';
import Button from '@/components/ui/Button';
import ConfirmDialog from '@/components/ui/ConfirmDialog';

const WORDS = {
    brief: ['Replace the brief?', 'Claude writes a new brief in its place. The current brief stays in the history.'],
    draft: ['Replace the text?', 'Claude writes a new draft in its place. The current text stays in the history.'],
};

/** Has Claude write a brief or draft. Existing work is only replaced after a clear yes. */
export default function GenerateButton({ kind, exists, running, busy, onGenerate, variant = 'secondary' }) {
    const [asking, setAsking] = useState(false);
    const label = running ? `Writing the ${kind}…` : `${exists ? 'Regenerate' : 'Generate'} ${kind}`;

    async function go(replace) {
        await onGenerate(replace);
        setAsking(false);
    }

    return (
        <>
            <Button icon={Sparkles} variant={variant} disabled={busy || running} aria-live="polite" onClick={() => (exists ? setAsking(true) : go(false))}>{label}</Button>
            {asking ? <ConfirmDialog title={WORDS[kind][0]} description={WORDS[kind][1]} confirmLabel={`Replace the ${kind === 'draft' ? 'text' : 'brief'}`} loading={busy} onCancel={() => setAsking(false)} onConfirm={() => go(true)} /> : null}
        </>
    );
}

import React, { useState } from 'react';
import { Copy, Sparkles } from 'lucide-react';
import { selfCheckPiece } from '@/api/delivery';
import Button from '@/components/ui/Button';
import { copyText } from '@/utils/copyText';

/** Claude's help with this piece, and the instructions it works from. Nothing here changes the text. */
export default function PromptsPanel({ piece, busy, act, workspaceSlug, notify }) {
    const [check, setCheck] = useState(null);

    return (
        <div className="form-stack">
            {piece.can.edit && piece.ai_available ? <div><Button icon={Sparkles} variant="secondary" loading={busy} onClick={async () => { const response = await act(() => selfCheckPiece(workspaceSlug, piece.id)); if (response) setCheck(response.data.text); }}>Run self-check</Button></div> : null}
            {!piece.ai_available ? <p className="muted">Claude is not connected. The instructions below can be copied and used elsewhere.</p> : null}
            {check ? <p className="notice preserve-lines">{check}</p> : null}
            {piece.prompts.map((prompt) => (
                <details className="notice" key={prompt.name}>
                    <summary>{prompt.name}{prompt.verified ? '' : ' (not checked yet)'}</summary>
                    <p className="preserve-lines">{prompt.text}</p>
                    <Button icon={Copy} variant="ghost" onClick={() => copyText(prompt.text, notify)}>Copy</Button>
                </details>
            ))}
        </div>
    );
}

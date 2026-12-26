import React, { useState } from 'react';
import { Building2 } from 'lucide-react';

/** Matches the .workspace-avatar[data-tone] colours in app.css. */
const TONES = 6;

/** The same workspace always gets the same colour: by ID, or by name where no ID exists. */
function toneFor(id, name) {
    const key = String(id ?? name);
    const hash = /^\d+$/.test(key) ? Number(key) : Array.from(key).reduce((sum, char) => (sum * 31 + char.codePointAt(0)) >>> 0, 0);

    return hash % TONES;
}

/**
 * Workspace logo, or the first letter of its name when there is no logo or it
 * fails to load, or an icon when there is no name either. Every variant fills
 * the same fixed box. Hidden from assistive technology unless `label` is set,
 * because the workspace name is normally written next to it.
 */
export default function WorkspaceAvatar({ id = null, name = '', logoUrl = null, size = 32, width = size, className = '', label = null }) {
    // Remembering which URL failed resets the error as soon as the URL changes.
    const [failedUrl, setFailedUrl] = useState(null);
    const url = (logoUrl || '').trim();
    const cleanName = (name || '').trim();
    const showLogo = url !== '' && url !== failedUrl;
    const letter = Array.from(cleanName)[0]?.toUpperCase();

    return (
        <span
            className={`workspace-avatar ${className}`.trim()}
            style={{ width, height: size, fontSize: Math.round(size * 0.45) }}
            data-tone={showLogo ? undefined : toneFor(id, cleanName)}
            {...(label ? { role: 'img', 'aria-label': label } : { 'aria-hidden': true })}
        >
            {showLogo
                ? <img key={url} src={url} alt="" onError={() => setFailedUrl(url)} />
                : letter || <Building2 size={Math.round(size * 0.55)} />}
        </span>
    );
}

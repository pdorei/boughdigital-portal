import React from 'react';
import { Paperclip } from 'lucide-react';

/** Private files, each opened through its authorized download address. With `preview`, photos show and voice notes play in place. */
export default function FileLinks({ files, preview = false }) {
    if (!files?.length) return null;

    return (
        <ul className="file-links" aria-label="Attached files">
            {files.map((file) => <li key={file.id}><a className="link" href={file.url}><Paperclip size={14} aria-hidden="true" />{file.name}</a>
                    {preview && file.mime?.startsWith('image/') ? <img className="file-preview" src={file.url} alt={file.name} loading="lazy" /> : null}
                    {preview && file.mime?.startsWith('audio/') ? <audio className="file-preview" src={file.url} controls preload="none" aria-label={file.name} /> : null}
                </li>)}
        </ul>
    );
}

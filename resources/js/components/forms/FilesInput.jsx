import React from 'react';
import { Paperclip } from 'lucide-react';
import FormField from '@/components/forms/FormField';

/** The same file types and limit as the document library; the server checks them again. */
export const FILE_TYPES = '.pdf,.doc,.docx,.xls,.xlsx,.csv,.ppt,.pptx,.txt,.png,.jpg,.jpeg,.webp';

const AUDIO_TYPES = ',.mp3,.m4a,.ogg,.aac,.amr';

/** Several files at once. Read them with new FormData(form).getAll(name). */
export default function FilesInput({ name = 'files', label = 'Attach files (optional)', hint = 'Up to 10 files of 20 MB.', error = null, audio = false }) {
    return (
        <FormField label={label} hint={hint} error={error}>
            <span className={`field-shell${error ? ' has-error' : ''}`}><Paperclip size={17} aria-hidden="true" /><input name={name} type="file" multiple accept={audio ? FILE_TYPES + AUDIO_TYPES : FILE_TYPES} /></span>
        </FormField>
    );
}

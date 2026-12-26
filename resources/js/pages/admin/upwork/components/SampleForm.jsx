import React, { useState } from 'react';
import { FileText, Link2, Trophy, Type } from 'lucide-react';
import Button from '@/components/ui/Button';
import Modal from '@/components/ui/Modal';
import Checkbox from '@/components/forms/Checkbox';
import FormField from '@/components/forms/FormField';
import Input from '@/components/forms/Input';
import Select from '@/components/forms/Select';
import TagInput from '@/components/forms/TagInput';
import { createUpworkSample, updateUpworkSample } from '@/api/upwork';
import { useWorkspace } from '@/hooks/useWorkspace';

const ACCEPT = '.pdf,.doc,.docx,.xls,.xlsx,.csv,.ppt,.pptx,.txt,.png,.jpg,.jpeg,.webp';

function initialState(sample, formats) {
    return {
        title: sample?.title || '',
        format: sample?.format || formats[0]?.value || 'article',
        tags: sample?.tags || [],
        url: sample?.url || '',
        result: sample?.result || '',
        client_safe: sample ? Boolean(sample.client_safe) : false,
    };
}

/**
 * Add or edit a work sample. A sample needs a link, a file, or both. Tags are
 * matched against a category's sample tags; only client-safe samples are
 * offered to Claude and suggested for attaching.
 */
export default function SampleForm({ sample = null, onClose, onSaved }) {
    const { options } = useWorkspace();
    const formats = options?.upwork_sample_formats || [];
    const [form, setForm] = useState(() => initialState(sample, formats));
    const [file, setFile] = useState(null);
    const [errors, setErrors] = useState({});
    const [formError, setFormError] = useState(null);
    const [saving, setSaving] = useState(false);

    const set = (key, value) => setForm((current) => ({ ...current, [key]: value }));
    const error = (key) => errors[key]?.[0] || Object.entries(errors).find(([field]) => field.startsWith(`${key}.`))?.[1]?.[0];

    async function submit(event) {
        event.preventDefault();
        if (saving) return;

        setSaving(true);
        setErrors({});
        setFormError(null);

        try {
            const response = sample
                ? await updateUpworkSample(sample.id, form, file)
                : await createUpworkSample(form, file);
            onSaved(response.message || 'Sample saved.', response.data);
        } catch (apiError) {
            setErrors(apiError.errors || {});
            setFormError(apiError.errors ? null : apiError.message);
        } finally {
            setSaving(false);
        }
    }

    return (
        <Modal
            title={sample ? 'Edit sample' : 'Add sample'}
            description="Claude mentions client-safe samples by title only; links and files are never put in a proposal."
            onClose={onClose}
            busy={saving}
            wide
            footer={(
                <>
                    <Button variant="secondary" onClick={onClose} disabled={saving}>Cancel</Button>
                    <Button type="submit" form="upwork-sample-form" loading={saving}>{sample ? 'Save sample' : 'Add sample'}</Button>
                </>
            )}
        >
            <form id="upwork-sample-form" className="form-stack" onSubmit={submit}>
                {formError ? <div className="notice notice-error" role="alert">{formError}</div> : null}
                <Input icon={Type} label="Title" value={form.title} onChange={(event) => set('title', event.target.value)} error={error('title')} required maxLength={255} />
                <Select label="Format" value={form.format} onChange={(event) => set('format', event.target.value)} options={formats} error={error('format')} />
                <TagInput label="Tags" values={form.tags} onChange={(list) => set('tags', list)} max={20} hint="Matched against each category's sample tags, for example SEO, Blog, WordPress." error={error('tags')} />
                <Input icon={Link2} type="url" label="Link (optional)" value={form.url} onChange={(event) => set('url', event.target.value)} placeholder="https://..." error={error('url')} />
                <FormField label={sample?.has_file ? `Replace file (current: ${sample.file_name})` : 'File (optional)'} error={error('file')}>
                    <span className={`field-shell${error('file') ? ' has-error' : ''}`}>
                        <FileText size={17} aria-hidden="true" />
                        <input type="file" accept={ACCEPT} onChange={(event) => setFile(event.target.files?.[0] || null)} />
                    </span>
                </FormField>
                <Input icon={Trophy} label="One-line result (optional)" value={form.result} onChange={(event) => set('result', event.target.value)} maxLength={300} placeholder="e.g. Organic sign-ups up 40% in six months" error={error('result')} />
                <Checkbox checked={form.client_safe} onChange={(event) => set('client_safe', event.target.checked)}>
                    Client-safe: may be named in proposals and shown to clients
                </Checkbox>
                {error('client_safe') ? <div className="field-error">{error('client_safe')}</div> : null}
            </form>
        </Modal>
    );
}

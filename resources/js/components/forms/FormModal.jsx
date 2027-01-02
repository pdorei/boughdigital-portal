import React, { useState } from 'react';
import { Pencil } from 'lucide-react';
import Checkbox from '@/components/forms/Checkbox';
import ColourInput from '@/components/forms/ColourInput';
import FilesInput from '@/components/forms/FilesInput';
import FormField from '@/components/forms/FormField';
import Input from '@/components/forms/Input';
import Select from '@/components/forms/Select';
import Textarea from '@/components/forms/Textarea';
import Button from '@/components/ui/Button';
import ErrorState from '@/components/ui/ErrorState';
import Modal from '@/components/ui/Modal';
import { chosenFiles } from '@/api/client';

function Field({ field, error }) {
    const { name, label, type = 'text', options, value = '', hint, icon = Pencil, rows, half, ...rest } = field;

    if (type === 'select') return <Select name={name} label={label} options={options} defaultValue={value ?? ''} error={error} />;
    if (type === 'textarea') return <Textarea name={name} label={label} rows={rows || 5} defaultValue={value ?? ''} error={error} hint={hint} {...rest} />;
    if (type === 'checkbox') return <Checkbox name={name} defaultChecked={Boolean(value)}>{label}</Checkbox>;
    if (type === 'colour') return <ColourInput name={name} label={label} defaultValue={value} error={error} />;
    if (type === 'files') return <FilesInput name={name} label={label} hint={hint} error={error} audio={rest.audio} />;
    if (type === 'file') {
        const Icon = icon;

        return (
            <FormField label={label} error={error}>
                <span className={`field-shell${error ? ' has-error' : ''}`}><Icon size={17} aria-hidden="true" /><input name={name} type="file" {...rest} /></span>
            </FormField>
        );
    }

    return <Input icon={icon} name={name} type={type} label={label} defaultValue={value ?? ''} error={error} {...rest} />;
}

/**
 * A modal with a plain form.
 *
 * fields: { name, label, type, value, options, half, … }. Two `half` fields in
 * a row share a line. onSubmit receives the values (empty text as null,
 * checkboxes as booleans); throw or reject to keep the form open with its errors.
 * `before` goes above the fields, children below them.
 */
export default function FormModal({ title, description = null, fields, submitLabel = 'Save', submitVariant = 'primary', wide = false, before = null, children = null, onSubmit, onClose }) {
    const [submitting, setSubmitting] = useState(false);
    const [errors, setErrors] = useState({});
    const [formError, setFormError] = useState(null);
    const visible = fields.filter(Boolean);

    async function submit(event) {
        event.preventDefault();
        const form = new FormData(event.currentTarget);
        const values = Object.fromEntries(visible.map(({ name, type }) => {
            if (type === 'checkbox') return [name, form.has(name)];
            if (type === 'files') return [name, chosenFiles(form, name)];
            const value = form.get(name);

            return [name, value === '' ? null : value];
        }));
        setSubmitting(true);
        setErrors({});
        setFormError(null);

        try {
            await onSubmit(values);
        } catch (error) {
            setErrors(error.errors || {});
            // An error shown at its own field is not repeated above the form.
            const named = Object.keys(error.errors || {});
            setFormError(named.length && named.every((name) => visible.some((field) => field.name === name)) ? null : error.message);
            setSubmitting(false);
        }
    }

    const lines = visible.reduce((groups, field) => {
        const last = groups[groups.length - 1];
        if (field.half && last?.[0].half && last.length < 2) last.push(field);
        else groups.push([field]);

        return groups;
    }, []);
    const render = (field) => <Field key={field.name} field={field} error={(errors[field.name] || Object.entries(errors).find(([key]) => key.startsWith(`${field.name}.`))?.[1])?.[0]} />;

    return (
        <Modal title={title} description={description} onClose={onClose} busy={submitting} wide={wide}>
            <form className="form-stack" onSubmit={submit}>
                {formError ? <ErrorState title="Could not save" copy={formError} /> : null}
                {before}
                {lines.map((line) => (line[0].half ? <div className="form-row" key={line[0].name}>{line.map(render)}</div> : render(line[0])))}
                {children}
                <div className="inline-actions action-group-end">
                    <Button variant="secondary" onClick={onClose} disabled={submitting}>Cancel</Button>
                    <Button type="submit" variant={submitVariant} loading={submitting}>{submitLabel}</Button>
                </div>
            </form>
        </Modal>
    );
}

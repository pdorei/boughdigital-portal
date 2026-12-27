import React, { useState } from 'react';
import { Hash, Save } from 'lucide-react';
import { getPortalDefaults, savePortalDefaults } from '@/api/portalDefaults';
import Input from '@/components/forms/Input';
import Button from '@/components/ui/Button';
import Resource from '@/components/ui/Resource';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useResource } from '@/hooks/useResource';

export default function Defaults() {
    const resource = useResource(getPortalDefaults);
    const { busy, feedback, run } = useAction();
    const [errors, setErrors] = useState({});

    async function submit(event) {
        event.preventDefault();
        const values = Object.fromEntries(new FormData(event.currentTarget));
        setErrors({});
        const response = await run(() => savePortalDefaults(values).catch((error) => { setErrors(error.errors || {}); throw error; }), 'Defaults saved.');
        if (response) resource.setData(response.data);
    }

    return (
        <Resource resource={resource} label="Loading defaults">
            {(fields) => (
                <form className="form-stack" onSubmit={submit}>
                    <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
                    <div className="defaults-grid">
                        {fields.map((field) => {
                            const name = field.key.replace('.', '_');

                            return <Input key={field.key} icon={Hash} type="number" name={name} label={field.value === field.standard ? field.label : `${field.label}, normally ${field.standard}`} min={field.min} max={field.max} defaultValue={field.value} required error={errors[name]?.[0]} />;
                        })}
                    </div>
                    <p className="muted text-sm">New terms, invoices, surveys and reports use these figures. Records that already exist keep theirs.</p>
                    <div><Button type="submit" icon={Save} loading={busy}>Save defaults</Button></div>
                </form>
            )}
        </Resource>
    );
}

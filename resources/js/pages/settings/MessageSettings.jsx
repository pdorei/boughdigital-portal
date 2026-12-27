import React from 'react';
import { Link2, Save } from 'lucide-react';
import { getMessageSettings, saveMessageSettings } from '@/api/inbox';
import Input from '@/components/forms/Input';
import Select from '@/components/forms/Select';
import Button from '@/components/ui/Button';
import Resource from '@/components/ui/Resource';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';

/** Who gets billing messages, and the address clients are sent to for a review. */
export default function MessageSettings() {
    const { workspaceSlug } = useWorkspace();
    const { busy, feedback, run } = useAction();
    const resource = useResource(() => getMessageSettings(workspaceSlug));

    async function submit(event) {
        event.preventDefault();
        const form = new FormData(event.currentTarget);
        const response = await run(() => saveMessageSettings(workspaceSlug, {
            billing_owner_id: Number(form.get('billing_owner_id')) || null, google_review_url: form.get('google_review_url').trim() || null,
        }), 'Message settings saved.');
        if (response) resource.setData(response.data);
    }

    return (
        <>
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <Resource resource={resource} label="Loading message settings">
                {(data) => (
                    <form className="form-stack" onSubmit={submit}>
                        <Select name="billing_owner_id" label="Billing messages go to" defaultValue={data.billing_owner_id ?? ''} options={[{ value: '', label: 'The first Admin' }, ...data.people]} />
                        <Input icon={Link2} name="google_review_url" type="url" label="Google review link" defaultValue={data.google_review_url || ''} maxLength={500} placeholder="https://g.page/r/..." />
                        <p className="field-hint">Google gives you this link under Ask for reviews in your Business Profile. A review request to a client needs it.</p>
                        <div><Button icon={Save} type="submit" loading={busy}>Save message settings</Button></div>
                    </form>
                )}
            </Resource>
        </>
    );
}

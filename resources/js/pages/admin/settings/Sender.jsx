import React, { useState } from 'react';
import { Building2, MapPin, Save } from 'lucide-react';
import { getPortalSender, savePortalSender } from '@/api/portalDefaults';
import Input from '@/components/forms/Input';
import Button from '@/components/ui/Button';
import Resource from '@/components/ui/Resource';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useResource } from '@/hooks/useResource';

/** Who commercial email is from. Without an address, live outreach is refused. */
export default function Sender() {
    const resource = useResource(getPortalSender);
    const { busy, feedback, run } = useAction();
    const [errors, setErrors] = useState({});

    async function submit(event) {
        event.preventDefault();
        const values = Object.fromEntries(new FormData(event.currentTarget));
        setErrors({});
        const response = await run(() => savePortalSender(values).catch((error) => { setErrors(error.errors || {}); throw error; }), 'Sender saved.');
        if (response) resource.setData(response.data);
    }

    return (
        <Resource resource={resource} label="Loading the sender">
            {(sender) => (
                <form className="form-stack" onSubmit={submit}>
                    <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
                    {sender.address ? null : <p className="notice">No postal address is set. Outreach stays switched off until there is one, because the law asks for it in every commercial email.</p>}
                    <Input icon={Building2} name="name" label="Business name" defaultValue={sender.name} maxLength={120} required error={errors.name?.[0]} />
                    <Input icon={MapPin} name="address" label="Postal address" defaultValue={sender.address || ''} maxLength={300} error={errors.address?.[0]} />
                    <p className="muted text-sm">Both appear under every email to a lead, next to the link to unsubscribe.</p>
                    <div><Button type="submit" icon={Save} loading={busy}>Save sender</Button></div>
                </form>
            )}
        </Resource>
    );
}

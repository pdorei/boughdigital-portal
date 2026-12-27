import React, { useState } from 'react';
import { CalendarDays, FileText, Globe2, MapPin, Link2, Phone, Save, User, X } from 'lucide-react';
import { getClientOptions } from '@/api/clientProfile';
import Checkbox from '@/components/forms/Checkbox';
import Input from '@/components/forms/Input';
import Select from '@/components/forms/Select';
import TagInput from '@/components/forms/TagInput';
import Button from '@/components/ui/Button';
import ErrorState from '@/components/ui/ErrorState';
import { createClient, updateClient } from '@/api/clients';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';
import { todayIn } from '@/utils/date';
import { flash } from '@/utils/flash';

export default function ClientForm({ client = {}, base }) {
    const { options, workspaceBusinessDatePreferences, workspaceSlug } = useWorkspace();
    const { data: choices, error: choicesError } = useResource(() => getClientOptions(workspaceSlug));
    const [domains, setDomains] = useState(client.other_domains || []);
    const allFolders = options.document_folders || [];
    const [folders, setFolders] = useState(client.folders || allFolders.map((folder) => folder.value));
    const [submitting, setSubmitting] = useState(false);
    const [errors, setErrors] = useState({});
    const [formError, setFormError] = useState(null);
    const isEditing = Boolean(client.id);

    async function handleSubmit(event) {
        event.preventDefault();
        setSubmitting(true);
        setErrors({});
        setFormError(null);

        const form = new FormData(event.currentTarget);
        const payload = {
            name: form.get('name'),
            slug: form.get('slug') || null,
            website_url: form.get('website_url') || null,
            status: form.get('status'),
            other_domains: domains,
            show_writer_names: form.has('show_writer_names'),
            allow_uploads: form.has('allow_uploads'),
            // Every folder chosen means no choice was made, so a new folder joins by itself.
            folders: folders.length === allFolders.length ? null : folders,
        };
        // A choice that is not on the form, for example because it did not load, is left as it is.
        ['country', 'industry', 'registration_number', 'phone', 'address', 'mailing_address', 'start_date', 'ended_at', 'monthly_word_allowance', 'sales_type_id', 'delivery_method', 'team_leader_id', 'lead_writer_id'].forEach((name) => {
            if (form.has(name)) payload[name] = form.get(name) || null;
        });

        try {
            const response = isEditing
                ? await updateClient(workspaceSlug, client.id, payload)
                : await createClient(workspaceSlug, payload);

            flash(isEditing ? 'Client updated successfully.' : 'Client created successfully.');
            window.location.assign(`${base}/clients/${response.data.slug}`);
        } catch (error) {
            setErrors(error.errors);
            setFormError(error.message);
            setSubmitting(false);
        }
    }

    return (
        <form className="form-stack" onSubmit={handleSubmit}>
            {formError ? <ErrorState title="Could not save client" copy={formError} /> : null}
            <div className="form-row">
                <Input icon={User} name="name" label="Client name" defaultValue={client.name || ''} error={errors.name?.[0]} required />
                <Input icon={Link2} name="slug" label="URL slug (optional)" defaultValue={client.slug || ''} error={errors.slug?.[0]} placeholder="Generated from the name" />
                <Input icon={Globe2} name="website_url" type="url" label="Website URL" defaultValue={client.website_url || ''} error={errors.website_url?.[0]} />
                <Select name="status" label="Status" defaultValue={client.status || 'active'} options={options.client_statuses || []} error={errors.status?.[0]} />
            </div>
            <div className="form-row">
                <Input icon={MapPin} name="country" label="Country" defaultValue={client.country || ''} error={errors.country?.[0]} />
                <Input icon={FileText} name="industry" label="Industry" list="industries" defaultValue={client.industry || ''} error={errors.industry?.[0]} />
                <datalist id="industries">{(options.industries || []).map((industry) => <option key={industry} value={industry} />)}</datalist>
                <Input icon={CalendarDays} name="start_date" type="date" label="Start date" defaultValue={isEditing ? client.start_date || '' : todayIn(workspaceBusinessDatePreferences.timezone)} error={errors.start_date?.[0]} />
                <Input icon={CalendarDays} name="ended_at" type="date" label="End date" defaultValue={client.ended_at || ''} error={errors.ended_at?.[0]} />
                <Input icon={FileText} name="monthly_word_allowance" type="number" min="0" label="Words a month" defaultValue={client.monthly_word_allowance ?? ''} error={errors.monthly_word_allowance?.[0]} />
                {choices ? (
                    <>
                        <Select name="sales_type_id" label="Type" defaultValue={client.sales_type_id ?? ''} options={[{ value: '', label: 'Not set' }, ...choices.sales_types]} error={errors.sales_type_id?.[0]} />
                        <Select name="delivery_method" label="Published through" defaultValue={client.delivery_method || ''} options={[{ value: '', label: 'Not set' }, ...choices.delivery_methods]} error={errors.delivery_method?.[0]} />
                        {choices.can_assign ? (
                            <>
                                <Select name="team_leader_id" label="Team Leader" defaultValue={client.team_leader_id ?? ''} options={[{ value: '', label: 'Not assigned' }, ...choices.team_leaders]} error={errors.team_leader_id?.[0]} />
                                <Select name="lead_writer_id" label="Main writer" defaultValue={client.lead_writer_id ?? ''} options={[{ value: '', label: 'Not assigned' }, ...choices.writers]} error={errors.lead_writer_id?.[0]} />
                            </>
                        ) : null}
                    </>
                ) : null}
            </div>
            <div className="form-section"><h3>Business details</h3></div>
            <div className="form-row">
                <Input icon={FileText} name="registration_number" label="Business number (ABN)" maxLength={60} defaultValue={client.registration_number || ''} error={errors.registration_number?.[0]} />
                <Input icon={Phone} name="phone" label="Phone" maxLength={40} defaultValue={client.phone || ''} error={errors.phone?.[0]} />
                <Input icon={MapPin} name="address" label="Main address" maxLength={300} defaultValue={client.address || ''} error={errors.address?.[0]} />
                <Input icon={MapPin} name="mailing_address" label="Mailing address" maxLength={300} placeholder="If it is another address" defaultValue={client.mailing_address || ''} error={errors.mailing_address?.[0]} />
            </div>
            <TagInput label="Other domains" values={domains} onChange={setDomains} max={20} placeholder="shop.example.com" hint="Press Enter after each one." error={Object.entries(errors).find(([key]) => key.startsWith('other_domains'))?.[1]?.[0]} />
            {choicesError ? <p className="muted text-sm">The team and type choices could not be loaded. They stay as they are.</p> : null}
            <Checkbox name="show_writer_names" defaultChecked={Boolean(client.show_writer_names)}>Show writer names in the client portal</Checkbox>
            <Checkbox name="allow_uploads" defaultChecked={Boolean(client.allow_uploads)}>Let the client send files and answer our questions in the client portal</Checkbox>
            <fieldset className="form-stack">
                <legend className="field-label">Document folders</legend>
                <div className="inline-actions">
                    {allFolders.map((folder) => <Checkbox key={folder.value} checked={folders.includes(folder.value)} disabled={['content', 'reports', 'other'].includes(folder.value)} onChange={(event) => setFolders(event.target.checked ? [...folders, folder.value] : folders.filter((value) => value !== folder.value))}>{folder.label}</Checkbox>)}
                </div>
                <p className="muted text-sm">Content, Reports and Other are always there, because the portal files its own documents in them.</p>
            </fieldset>
            <div className="inline-actions">
                <Button icon={Save} type="submit" loading={submitting}>Save client</Button>
                <Button icon={X} variant="secondary" href={isEditing ? `${base}/clients/${client.slug}` : `${base}/clients`}>Cancel</Button>
            </div>
        </form>
    );
}

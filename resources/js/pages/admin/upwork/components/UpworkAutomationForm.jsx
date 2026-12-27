import React, { useEffect, useState } from 'react';
import { Clock, DollarSign, Gauge, Hash, Save } from 'lucide-react';
import Button from '@/components/ui/Button';
import Card from '@/components/ui/Card';
import ErrorState from '@/components/ui/ErrorState';
import LoadingState from '@/components/ui/LoadingState';
import Toast from '@/components/ui/Toast';
import Checkbox from '@/components/forms/Checkbox';
import FormError from '@/components/forms/FormError';
import Input from '@/components/forms/Input';
import Textarea from '@/components/forms/Textarea';
import { getUpworkSettings, updateUpworkSettings } from '@/api/platformSettings';
import SearchFiltersFields from '@/pages/admin/upwork/components/SearchFiltersFields';
import WorkspaceSelect from '@/pages/admin/upwork/components/WorkspaceSelect';


const PROMPTS = [
    { key: 'fit_check', label: 'Fit check', hint: 'Variables: {{categories}} (the enabled categories), {{job}}. Claude must answer with the JSON fit result, including category_slug.' },
    { key: 'cover_letter', label: 'Cover letter', hint: 'Variables: {{category}}, {{guidance}} (the category\'s proposal guidance), {{bid}}, {{fit_reason}}, {{job}}, and from Upwork > Profile: {{profile}} (your summary), {{won_proposals}} (up to 2, the job\'s category first), {{samples}} (up to 3 client-safe samples matched by the category\'s sample tags). Profile items the prompt does not use are added at the end.' },
    { key: 'screening_answers', label: 'Screening answers', hint: 'Variables: {{job}}, {{questions}}, {{profile}}, {{won_proposals}}, {{samples}}. Profile items the prompt does not use are added at the end.' },
];

// The sections this form owns. Other stored keys are kept by the server.
const SECTIONS = ['search', 'fit', 'bidding', 'prompts', 'apply', 'leads'];

function numberOrNull(value) {
    return value === '' || value === null || value === undefined ? null : Number(value);
}

function NumberField({ label, value, onChange, error, icon = Hash, min = 0, step = 1, placeholder }) {
    return (
        <Input
            icon={icon}
            type="number"
            label={label}
            min={min}
            step={step}
            value={value ?? ''}
            placeholder={placeholder}
            onChange={(event) => onChange(event.target.value)}
            error={error}
        />
    );
}

export default function UpworkAutomationForm() {
    const [form, setForm] = useState(null);
    const [loadError, setLoadError] = useState(null);
    const [errors, setErrors] = useState({});
    const [formError, setFormError] = useState(null);
    const [message, setMessage] = useState(null);
    const [saving, setSaving] = useState(false);

    useEffect(() => {
        getUpworkSettings().then((response) => setForm(response.data)).catch((apiError) => setLoadError(apiError.message));
    }, []);

    if (loadError) return <ErrorState title="Could not load Upwork settings" copy={loadError} />;
    if (!form) return <LoadingState label="Loading Upwork settings" variant="lines" />;

    const error = (key) => errors[key]?.[0];
    const update = (path, value) => {
        setForm((current) => {
            const next = structuredClone(current);
            const keys = path.split('.');
            let target = next;
            keys.slice(0, -1).forEach((key) => {
                target[key] = target[key] ?? {};
                target = target[key];
            });
            target[keys[keys.length - 1]] = value;

            return next;
        });
    };

    async function save(event) {
        event.preventDefault();
        setSaving(true);
        setErrors({});
        setFormError(null);
        setMessage(null);

        const payload = Object.fromEntries(SECTIONS.map((key) => [key, form[key]]));
        if (form.automatic_available) payload.automation_enabled = Boolean(form.automation_enabled);
        payload.fit = Object.fromEntries(Object.entries(form.fit).map(([key, value]) => [key, key === 'client_rating_rule' ? Boolean(value) : Number(value)]));
        payload.bidding = Object.fromEntries(Object.entries(form.bidding).map(([key, value]) => [key, key === 'connects_balance' ? numberOrNull(value) : Number(value)]));

        try {
            const response = await updateUpworkSettings(payload);
            setForm(response.data);
            setMessage(response.message || 'Upwork settings saved.');
        } catch (apiError) {
            setErrors(apiError.errors || {});
            setFormError(apiError.message);
            // Save sits at the bottom of a long form; bring the first problem into view.
            window.requestAnimationFrame(() => {
                document.querySelector('.has-error, .notice-error')?.scrollIntoView({ block: 'center', behavior: 'smooth' });
            });
        } finally {
            setSaving(false);
        }
    }


    return (
        <form className="form-stack" onSubmit={save} noValidate>
            <Toast message={message} />
            {formError ? <div className="notice notice-error" role="alert">{formError}</div> : null}

            <Card title="Checking Upwork">
                <div className="card-pad form-stack">
                    <Checkbox checked={Boolean(form.automatic_available && form.automation_enabled)} disabled={!form.automatic_available} onChange={(event) => update('automation_enabled', event.target.checked)}>
                        Check for jobs automatically
                    </Checkbox>
                    <p className="field-hint">{form.automatic_available ? 'Upwork is checked at most once an hour.' : 'Switched off on the server. Upwork is only checked when you press Check for new jobs (Upwork > Overview or Jobs).'} The portal makes at most 500 API calls a day; searches stop at 450 so a few calls stay free for sending. Keywords are set per category in <a className="strong-link" href="/admin/upwork/categories">Categories</a>.</p>
                </div>
            </Card>

            <Card title="Send through Upwork">
                <div className="card-pad form-stack">
                    <Checkbox checked={Boolean(form.apply?.enabled)} onChange={(event) => update('apply.enabled', event.target.checked)}>
                        Allow sending approved proposals through the Upwork API
                    </Checkbox>
                    <p className="field-hint">Off by default. When on, an approved proposal shows a Send to Upwork button; each send is confirmed in a dialog first, with the Connects cost and balance, one proposal at a time, as the freelancer account (never an agency) and never boosted. Sending stays locked until the Upwork schema check on Connections passes.</p>
                    <FormError message={error('apply.enabled')} />
                </div>
            </Card>

            <Card title="Search filters">
                <div className="card-pad form-stack">
                    <p className="section-copy">These apply to every category unless the category has its own filters. Payment type, a single experience level and the client countries are sent to Upwork; the rest is checked here. A job that does not state a value (no budget, no level, no country) is not excluded by it.</p>
                    <SearchFiltersFields
                        values={form.search || {}}
                        onChange={(key, value) => update(`search.${key}`, value)}
                        errorFor={(key) => error(`search.${key}`) || Object.entries(errors).find(([field]) => field.startsWith(`search.${key}.`))?.[1]?.[0]}
                    />
                </div>
            </Card>

            <Card title="Fit rules">
                <div className="card-pad form-stack">
                    <p className="section-copy">Hard rules run in code before Claude and skip a job outright. The score cut-offs then decide accept, review or skip. The hourly floor is the minimum hourly rate under Search (or a category&apos;s own): one value for searching, these rules and bids.</p>
                    <div className="field-grid">
                        <NumberField icon={DollarSign} label="Fixed floor: skip when the budget is under" value={form.fit.min_fixed_budget} onChange={(value) => update('fit.min_fixed_budget', value)} error={error('fit.min_fixed_budget')} />
                        <NumberField label="Maximum proposals already sent" min={1} value={form.fit.max_proposals} onChange={(value) => update('fit.max_proposals', value)} error={error('fit.max_proposals')} />
                        <NumberField icon={Clock} label="Maximum job age (minutes)" min={15} value={form.fit.max_job_age_minutes} onChange={(value) => update('fit.max_job_age_minutes', value)} error={error('fit.max_job_age_minutes')} />
                        <NumberField icon={Gauge} label="Auto-accept score (and above)" min={1} value={form.fit.auto_accept_score} onChange={(value) => update('fit.auto_accept_score', value)} error={error('fit.auto_accept_score')} />
                        <NumberField icon={Gauge} label="Review score (and above)" value={form.fit.review_score} onChange={(value) => update('fit.review_score', value)} error={error('fit.review_score')} />
                    </div>
                    <Checkbox checked={Boolean(form.fit.client_rating_rule)} onChange={(event) => update('fit.client_rating_rule', event.target.checked)}>
                        Skip clients with a low rating
                    </Checkbox>
                    {form.fit.client_rating_rule ? (
                        <div className="field-grid">
                            <NumberField icon={Gauge} label="Skip when the rating is under" min={0} step={0.1} value={form.fit.min_client_rating} onChange={(value) => update('fit.min_client_rating', value)} error={error('fit.min_client_rating')} />
                            <NumberField label="…and the client has at least this many reviews" min={1} value={form.fit.min_client_reviews} onChange={(value) => update('fit.min_client_reviews', value)} error={error('fit.min_client_reviews')} />
                        </div>
                    ) : null}
                    <p className="field-hint">Clients with fewer reviews, or no rating yet, are never skipped by this rule.</p>
                </div>
            </Card>

            <Card title="Bidding and Connects">
                <div className="card-pad form-stack">
                    <p className="section-copy">
                        Hourly: top rate below the minimum is skipped; below the premium threshold (or no rate) bids the standard rate; otherwise the premium rate.
                        Fixed: at or above the minimum budget bids the client&apos;s budget; no budget, or a focus-country job below the minimum, goes to review with an empty bid you set before approving.
                    </p>
                    <div className="field-grid">
                        <NumberField icon={DollarSign} label="Standard hourly bid" min={1} value={form.bidding.hourly_bid_standard} onChange={(value) => update('bidding.hourly_bid_standard', value)} error={error('bidding.hourly_bid_standard')} />
                        <NumberField icon={DollarSign} label="Premium hourly bid (and threshold)" min={1} value={form.bidding.hourly_bid_premium} onChange={(value) => update('bidding.hourly_bid_premium', value)} error={error('bidding.hourly_bid_premium')} />
                        <NumberField label="Daily Connects cap" value={form.bidding.daily_connects_cap} onChange={(value) => update('bidding.daily_connects_cap', value)} error={error('bidding.daily_connects_cap')} />
                        <NumberField label="Current Connects balance (optional)" value={form.bidding.connects_balance} placeholder="Not tracked" onChange={(value) => update('bidding.connects_balance', value)} error={error('bidding.connects_balance')} />
                        <NumberField label="Balance floor" value={form.bidding.connects_balance_floor} onChange={(value) => update('bidding.connects_balance_floor', value)} error={error('bidding.connects_balance_floor')} />
                        <NumberField icon={Clock} label="Send no earlier than (minutes after posting)" value={form.bidding.send_delay_min_minutes} onChange={(value) => update('bidding.send_delay_min_minutes', value)} error={error('bidding.send_delay_min_minutes')} />
                        <NumberField icon={Clock} label="Send no later than (minutes after posting)" value={form.bidding.send_delay_max_minutes} onChange={(value) => update('bidding.send_delay_max_minutes', value)} error={error('bidding.send_delay_max_minutes')} />
                        <NumberField icon={Clock} label="Proposal expires (minutes after posting)" min={30} value={form.bidding.proposal_expiry_minutes} onChange={(value) => update('bidding.proposal_expiry_minutes', value)} error={error('bidding.proposal_expiry_minutes')} />
                    </div>
                    <p className="field-hint">The balance goes down by the Connects entered when a proposal is sent or marked as sent. The cap also counts proposals sent through the API, and those whose outcome is not known yet. Drafting stops when the daily cap is reached or the balance is below the floor.</p>
                </div>
            </Card>

            <Card title="Leads">
                <div className="card-pad form-stack">
                    <p className="section-copy">Count sent proposals with your other sales. The workspace sees the job title, the job link and the client&apos;s country. It never sees the cover letter, the bid or the answers.</p>
                    <WorkspaceSelect label="Add sent proposals to the leads of" none="Off. I add them myself." value={form.leads?.workspace_id} onChange={(value) => update('leads.workspace_id', value)} error={error('leads.workspace_id')} />
                </div>
            </Card>

            <Card title="Prompts">
                <div className="card-pad form-stack">
                    <p className="section-copy">Each change is saved as a new version. See earlier versions, restore one or mark it as verified under <a className="strong-link" href="/admin/operations?tab=prompts">Prompts and services</a>.</p>
                    {PROMPTS.map((prompt) => (
                        <Textarea
                            key={prompt.key}
                            label={prompt.label}
                            rows={10}
                            value={form.prompts?.[prompt.key] || ''}
                            onChange={(event) => update(`prompts.${prompt.key}`, event.target.value)}
                            hint={prompt.hint}
                            error={error(`prompts.${prompt.key}`)}
                        />
                    ))}
                </div>
            </Card>

            <div className="inline-actions action-group-end sticky-actions">
                <Button type="submit" icon={Save} loading={saving}>Save Upwork settings</Button>
            </div>
        </form>
    );
}

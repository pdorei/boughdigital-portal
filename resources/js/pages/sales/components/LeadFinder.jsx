import React, { useState } from 'react';
import { Hash, Search } from 'lucide-react';
import { runLeadFinder } from '@/api/sales';
import Checkbox from '@/components/forms/Checkbox';
import Input from '@/components/forms/Input';
import Select from '@/components/forms/Select';
import Button from '@/components/ui/Button';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { usePermissions } from '@/hooks/usePermissions';
import { useWorkspace } from '@/hooks/useWorkspace';

/** connected: Google Places can be searched. types: the sales types to choose from. automatic: emails are planned by themselves. */
export default function LeadFinder({ connected, types, automatic }) {
    const { can } = usePermissions();
    const { workspaceSlug } = useWorkspace();
    const { busy, feedback, notify, run } = useAction();
    const [result, setResult] = useState(null);

    async function search(event) {
        event.preventDefault();
        const form = new FormData(event.currentTarget);
        const dryRun = event.nativeEvent.submitter?.value !== 'search';
        const response = await run(() => runLeadFinder(workspaceSlug, { query: form.get('query'), count: Number(form.get('count')), sales_type_id: Number(form.get('sales_type_id')) || null, proposals: form.get('proposals') === 'on', dry_run: dryRun }));
        if (!response) return;
        setResult(dryRun ? response.data : null);
        if (!dryRun) notify('The search has started. You get a notification when the leads are ready.');
    }

    return (
        <div className="form-stack">
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <p className="notice notice-info">{connected ? 'A search reads the website of each business and saves new ones as leads. Google charges for every search.' : 'Google Places is not connected. A dry run shows the steps with invented businesses and saves nothing.'}</p>
            {automatic ? <p className="notice notice-warning">Automatic sending is on. Leads with a proposal page also get their first email planned, without another click.</p> : null}
            {can('sales.finder.run') ? (
                <form className="filter-bar" onSubmit={search}>
                    <Input icon={Search} name="query" label="Niche and area" placeholder="Dentists in Parramatta" required />
                    <Input icon={Hash} name="count" type="number" min="1" max="60" label="How many" defaultValue={20} required />
                    {connected ? <Select name="sales_type_id" label="Sales type" options={types.filter((type) => type.active)} /> : null}
                    {connected && can('sales.proposals.create') ? <Checkbox name="proposals">Prepare a proposal page for each lead</Checkbox> : null}
                    {connected ? <Button type="submit" value="search" icon={Search} variant="accent" loading={busy}>Find leads</Button> : null}
                    <Button type="submit" value="dry" icon={Search} variant={connected ? 'secondary' : 'primary'} loading={busy}>Dry run</Button>
                </form>
            ) : null}
            {result ? (
                <div className="grid-two divided">
                    <div><h3 className="card-title">What a real search would do</h3><ol className="plain-list">{result.steps.map((step) => <li key={step}>{step}</li>)}</ol></div>
                    <div><h3 className="card-title">Invented examples, not saved</h3><ul className="list">{result.examples.map((row) => <li className="list-row" key={row.website}><strong>{row.company}</strong><span className="muted">{row.website}</span></li>)}</ul></div>
                </div>
            ) : null}
        </div>
    );
}

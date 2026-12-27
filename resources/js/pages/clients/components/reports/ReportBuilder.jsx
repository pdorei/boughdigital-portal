import React, { useState } from 'react';
import { Calendar, Eye, FileText, Type } from 'lucide-react';
import { getReportOptions, previewReport, saveReport } from '@/api/audits';
import Checkbox from '@/components/forms/Checkbox';
import Input from '@/components/forms/Input';
import Select from '@/components/forms/Select';
import Textarea from '@/components/forms/Textarea';
import Button from '@/components/ui/Button';
import Card from '@/components/ui/Card';
import Resource from '@/components/ui/Resource';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';
import ReportPreview from '@/pages/clients/components/reports/ReportPreview';
import { todayIn } from '@/utils/date';

/** The first and last day of the month before this one. */
function lastMonth() {
    const [year, month] = todayIn().split('-').map(Number);
    const day = (date) => date.toISOString().slice(0, 10);

    return { from: day(new Date(Date.UTC(year, month - 2, 1))), to: day(new Date(Date.UTC(year, month - 1, 0))) };
}

function Builder({ client, options }) {
    const { workspaceSlug } = useWorkspace();
    const { busy, feedback, run } = useAction();
    const [values, setValues] = useState(() => ({ type: options.types[0].value, sections: options.types[0].sections, ...lastMonth(), title: '', summary: '', next: '', crawl_id: '' }));
    const [share, setShare] = useState(false);
    const [preview, setPreview] = useState(null);
    const type = options.types.find((item) => item.value === values.type);
    const audit = values.type === 'audit';

    // A preview only stands for the choices it was made from.
    const change = (next) => { setValues((current) => ({ ...current, ...next })); setPreview(null); };
    const field = (name) => ({ name, value: values[name], onChange: (event) => change({ [name]: event.target.value }) });
    const data = { ...values, crawl_id: values.crawl_id || null, title: values.title || null, summary: values.summary || null, next: values.next || null };
    const toggle = (section) => change({ sections: values.sections.includes(section) ? values.sections.filter((item) => item !== section) : [...values.sections, section] });

    async function look() {
        const response = await run(() => previewReport(workspaceSlug, client.id, data));
        if (response) setPreview(response.data);
    }

    const save = (format) => run(() => saveReport(workspaceSlug, client.id, { ...data, format, share }), (response) => (response.data.release_waiting ? 'Report saved. The Team Leader decides whether the client sees it.' : 'Report saved under Documents.'));

    return (
        <>
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <div className="form-stack">
                <div className="form-row">
                    <Select label="Type" value={values.type} onChange={(event) => change({ type: event.target.value, sections: options.types.find((item) => item.value === event.target.value).sections })} options={options.types} />
                    {audit ? <Select label="Crawl" value={values.crawl_id} onChange={(event) => change({ crawl_id: event.target.value })} options={[{ value: '', label: options.crawls.length ? 'Newest crawl' : 'No crawl uploaded yet' }, ...options.crawls]} /> : <Input label="Title (optional)" icon={Type} maxLength={200} {...field('title')} />}
                </div>
                {audit ? null : <div className="form-row"><Input label="From" type="date" icon={Calendar} {...field('from')} /><Input label="To" type="date" icon={Calendar} {...field('to')} /></div>}
                <fieldset className="form-stack">
                    <legend className="field-label">Sections</legend>
                    {type.sections.map((section) => <Checkbox key={section} name={section} checked={values.sections.includes(section)} onChange={() => toggle(section)}>{options.sections.find((item) => item.value === section).label}</Checkbox>)}
                </fieldset>
                {values.sections.includes('summary') ? <Textarea label="Summary" rows={4} hint="Your own words. Left out when empty." {...field('summary')} /> : null}
                {values.sections.includes('next') ? <Textarea label="Next steps" rows={4} hint="Your own words. Start a line with a dash for a list. Left out when empty." {...field('next')} /> : null}
                {options.can.save && options.can.share ? <Checkbox name="share" checked={share} onChange={() => setShare(!share)}>Ask the Team Leader to share it with the client</Checkbox> : null}
                <div className="inline-actions">
                    <Button icon={Eye} variant="secondary" disabled={busy || !values.sections.length} onClick={look}>Preview</Button>
                    {options.can.save ? <><Button icon={FileText} disabled={busy || !values.sections.length} onClick={() => save('word')}>Save as Word</Button><Button icon={FileText} variant="secondary" disabled={busy || !values.sections.length} onClick={() => save('pdf')}>Save as PDF</Button></> : null}
                </div>
            </div>
            {preview ? <ReportPreview report={preview} /> : null}
        </>
    );
}

/** Puts recorded figures together as a report for the client. */
export default function ReportBuilder({ client }) {
    const { workspaceSlug } = useWorkspace();
    const resource = useResource(() => getReportOptions(workspaceSlug, client.id), [client.id]);

    return (
        <Card title="Build a report" flat>
            <p className="muted text-sm">Only recorded figures are used. Prices and costs are never part of a report.</p>
            <Resource resource={resource} label="Loading report types">{(options) => <Builder client={client} options={options} />}</Resource>
        </Card>
    );
}

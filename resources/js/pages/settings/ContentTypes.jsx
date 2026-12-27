import React, { useState } from 'react';
import { ClipboardCheck, FileText, Pencil, Plus } from 'lucide-react';
import { getContentTypes, saveContentType } from '@/api/delivery';
import FormModal from '@/components/forms/FormModal';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import Card from '@/components/ui/Card';
import Resource from '@/components/ui/Resource';
import RowActions from '@/components/ui/RowActions';
import Table from '@/components/ui/Table';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { usePermissions } from '@/hooks/usePermissions';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';
import { BRIEF_PARTS } from '@/pages/delivery/editor/briefParts';

const PARTS = { brief: 'What the brief needs', steps: 'Steps', quality_check: 'Quality check' };

const BRIEF_FACTS = { primary_keyword: 'Main keyword', word_target: 'Word target', due_date: 'Due date' };
const PUBLISH_NEEDS = { primary_keyword: 'Main keyword', meta_title: 'Page title for search engines', meta_description: 'Description for search engines', slug: 'Page address', draft_doc_url: 'Link to the document' };
const own = ({ label, description, brief, steps, delivered_as, quality_check, is_active }) => ({ name: label, description, brief, steps, delivered_as, quality_check, is_active });
const boxes = (prefix, labels, chosen, text) => Object.entries(labels).map(([name, label]) => ({ name: `${prefix}.${name}`, label: `${text} ${label.toLowerCase()}`, type: 'checkbox', value: chosen.includes(name), half: true }));
const ticked = (prefix, labels, values) => Object.keys(labels).filter((name) => values[`${prefix}.${name}`]);

/** The three forms of a type: what it is, how a piece starts, and what it has to pass. Each saves only its own part. */
const FORMS = {
    about: {
        title: (type) => (type.value ? `Edit ${type.label}` : 'Add content type'),
        description: 'Writers see the process next to every piece of this type.',
        fields: (type) => [
            { name: 'name', label: 'Name', value: type.label, required: true, maxLength: 80, half: true },
            { name: 'delivered_as', label: 'Delivered as', value: type.delivered_as, maxLength: 200, half: true },
            { name: 'description', label: 'Description', type: 'textarea', rows: 2, value: type.description, maxLength: 1000 },
            ...Object.entries(PARTS).map(([name, label]) => ({ name, label, type: 'textarea', rows: 4, value: type[name] })),
            { name: 'is_active', label: 'Can be chosen for new pieces', type: 'checkbox', value: type.is_active ?? true },
        ],
        data: (values) => values,
    },
    start: {
        title: (type) => `${type.label}: brief and starting texts`,
        description: 'New pieces of this type start with these. Pieces that have started keep what they had.',
        fields: ({ rules }) => [
            ...boxes('needs', { ...BRIEF_PARTS, ...BRIEF_FACTS }, rules.required_brief, 'The brief needs:'),
            ...Object.entries(BRIEF_PARTS).map(([name, label]) => ({ name: `template.${name}`, label: `Starting text for ${label.toLowerCase()}`, type: 'textarea', rows: 3, value: rules.brief_template[name], maxLength: 5000 })),
            { name: 'article_template', label: 'Starting text of the piece', type: 'textarea', rows: 8, value: rules.article_template, hint: 'The writer puts it in an empty piece with one click. Use "## " for headings.' },
        ],
        data: (values) => ({ rules: { required_brief: ticked('needs', { ...BRIEF_PARTS, ...BRIEF_FACTS }, values), brief_template: Object.fromEntries(Object.keys(BRIEF_PARTS).map((name) => [name, values[`template.${name}`]])), article_template: values.article_template } }),
    },
    checks: {
        title: (type) => `${type.label}: checks and delivery`,
        description: "The client's Team Leader always releases a piece before the client gets it. That cannot be switched off.",
        fields: ({ rules }, methods) => [
            { name: 'checklist', label: 'Review checklist, one point per line', type: 'textarea', rows: 5, value: rules.checklist.join('\n'), hint: 'The Team Leader ticks every point before release. Empty means there is no checklist.' },
            { name: 'quality_prompt', label: 'Extra instructions for the AI check', type: 'textarea', rows: 4, value: rules.quality_prompt, maxLength: 5000 },
            { name: 'ai_check', label: 'Run the AI check after submitting', type: 'checkbox', value: rules.ai_check },
            { name: 'client_review', label: 'The client reviews the piece', type: 'checkbox', value: rules.client_review },
            { name: 'va_upload', label: 'A VA uploads the piece', type: 'checkbox', value: rules.va_upload },
            ...boxes('method', Object.fromEntries(methods.map((method) => [method, method])), rules.delivery_methods.length ? rules.delivery_methods : methods, 'Deliver by:'),
            ...boxes('publish', PUBLISH_NEEDS, rules.publish_needs, 'To go live it needs:'),
        ],
        data: (values, methods) => {
            const chosen = methods.filter((method) => values[`method.${method}`]);

            return { rules: { checklist: (values.checklist || '').split('\n').map((line) => line.trim()).filter(Boolean), quality_prompt: values.quality_prompt, ai_check: values.ai_check, client_review: values.client_review, va_upload: values.va_upload, delivery_methods: chosen.length === methods.length ? [] : chosen, publish_needs: ticked('publish', PUBLISH_NEEDS, values) } };
        },
    },
};

/** What differs from the usual way of working, in a few words. */
function Rules({ type: { rules, points_missing: missing } }) {
    const lines = [
        rules.checklist.length && `${rules.checklist.length} review ${rules.checklist.length === 1 ? 'point' : 'points'}`, !rules.ai_check && 'No AI check', !rules.client_review && 'No client review', !rules.va_upload && 'No VA upload',
        rules.required_brief.length && `${rules.required_brief.length} required in the brief`, rules.article_template && 'Starting text',
    ].filter(Boolean);

    return <>{lines.length ? lines.join(', ') : <span className="table-muted">Standard</span>}{missing ? <span className="cell-sub">Review points not entered yet</span> : null}</>;
}

export default function ContentTypes() {
    const { can } = usePermissions();
    const { workspaceSlug } = useWorkspace();
    const { feedback, notify } = useAction();
    const resource = useResource(() => getContentTypes(workspaceSlug));
    const [editing, setEditing] = useState(null);
    const editable = can('workspace.settings.update');
    const methods = resource.response?.delivery_methods || [];
    const form = editing ? FORMS[editing.form] : null;
    const missing = (resource.data || []).filter((type) => type.points_missing && type.is_active).map((type) => type.label);

    return (
        <Card title="Content types" action={editable ? <Button icon={Plus} variant="secondary" onClick={() => setEditing({ form: 'about', type: {} })}>Add type</Button> : null} padded>
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            {missing.length ? <p className="notice">{missing.join(', ')} should pass a check with fixed points, but those points were never written down. Bough Digital has to enter them under Checks and delivery. Until then nothing is blocked.</p> : null}
            <Resource resource={resource} label="Loading content types">
                {(types) => (
                    <Table rows={types} rowKey={(type) => type.value} columns={[
                        { key: 'label', label: 'Type', render: (type) => <><strong>{type.label}</strong>{type.description ? <span className="cell-sub">{type.description}</span> : null}{type.delivered_as ? <span className="cell-sub">Delivered as {type.delivered_as}</span> : null}</> },
                        { key: 'process', label: 'Process', render: (type) => { const filled = Object.keys(PARTS).filter((part) => type[part]).map((part) => PARTS[part]); return filled.length ? filled.join(', ') : <span className="table-muted">Not described</span>; } },
                        { key: 'rules', label: 'Rules', render: (type) => <Rules type={type} /> },
                        { key: 'is_active', label: 'State', render: (type) => <Badge status={type.is_active ? 'active' : 'inactive'}>{type.is_active ? 'In use' : 'Hidden'}</Badge> },
                        ...(editable ? [{ key: 'actions', label: 'Actions', render: (type) => <RowActions label={`Open actions for ${type.label}`} actions={[{ label: 'Edit', icon: Pencil, onClick: () => setEditing({ form: 'about', type }) }, { label: 'Brief and starting texts', icon: FileText, onClick: () => setEditing({ form: 'start', type }) }, { label: 'Checks and delivery', icon: ClipboardCheck, onClick: () => setEditing({ form: 'checks', type }) }]} /> }] : []),
                    ]} />
                )}
            </Resource>
            {editing ? (
                <FormModal
                    title={form.title(editing.type)}
                    description={form.description}
                    wide
                    fields={form.fields(editing.type, methods)}
                    onClose={() => setEditing(null)}
                    onSubmit={async (values) => {
                        const response = await saveContentType(workspaceSlug, { ...(editing.type.value ? own(editing.type) : {}), ...form.data(values, methods) }, editing.type.value);
                        resource.setData(response.data);
                        setEditing(null);
                        notify('Content type saved.');
                    }}
                />
            ) : null}
        </Card>
    );
}

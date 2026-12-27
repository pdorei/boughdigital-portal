import { usePermissions } from '@/hooks/usePermissions';
import React, { useEffect, useState } from 'react';
import { Braces, CalendarDays, CircleHelp, FileText, Gauge, Link2, Save, Search, Target, Users } from 'lucide-react';
import Input from '@/components/forms/Input';
import Select from '@/components/forms/Select';
import TagInput from '@/components/forms/TagInput';
import Textarea from '@/components/forms/Textarea';
import Button from '@/components/ui/Button';
import ErrorState from '@/components/ui/ErrorState';
import Modal from '@/components/ui/Modal';
import { createCalendarEntry, getArticles, updateCalendarEntry } from '@/api/content';
import { useWorkspace } from '@/hooks/useWorkspace';

const PLANNING = ['persona', 'funnel_stage', 'business_goal', 'search_volume', 'keyword_difficulty', 'word_target', 'meta_title', 'meta_description', 'schema_markup', 'faq', 'internal_links', 'optimisation_url'];

export default function CalendarFormModal({ client, entry = null, pillars, writers, onClose, onSaved }) {
    const { can } = usePermissions();
    const { options, workspaceSlug } = useWorkspace();
    const [keywords, setKeywords] = useState(entry?.secondary_keywords || []);
    const [articles, setArticles] = useState([]);
    const [submitting, setSubmitting] = useState(false);
    const [errors, setErrors] = useState({});
    const [formError, setFormError] = useState(null);
    const isEditing = Boolean(entry?.id);
    const error = (key) => errors[key]?.[0];

    useEffect(() => {
        if (!can('delivery.articles.view')) return;
        getArticles(workspaceSlug, client.id, { per_page: 100 })
            .then((response) => setArticles(response.data || []))
            .catch(() => setArticles([]));
    }, [workspaceSlug, client.id]);

    // Inactive pillars stay selectable only for entries that already use them.
    const pillarOptions = pillars.filter((pillar) => pillar.active || pillar.id === entry?.content_pillar_id);

    async function handleSubmit(event) {
        event.preventDefault();
        setSubmitting(true);
        setErrors({});
        setFormError(null);

        const form = new FormData(event.currentTarget);
        const payload = {
            title: form.get('title'),
            target_keyword: form.get('target_keyword') || null,
            secondary_keywords: keywords,
            content_type: form.get('content_type'),
            status: form.get('status'),
            search_intent: form.get('search_intent') || null,
            ...(can('delivery.pillars.view') ? { content_pillar_id: form.get('content_pillar_id') || null } : {}),
            assigned_writer_id: form.get('assigned_writer_id') || null,
            ...(can('delivery.articles.view') ? { article_id: form.get('article_id') || null } : {}),
            due_date: form.get('due_date') || null,
            publish_date: form.get('publish_date') || null,
            topic: form.get('topic') || null,
            angle: form.get('angle') || null,
            notes: form.get('notes') || null,
            ...Object.fromEntries(PLANNING.map((name) => [name, form.get(name) || null])),
        };

        try {
            const response = isEditing
                ? await updateCalendarEntry(workspaceSlug, client.id, entry.id, payload)
                : await createCalendarEntry(workspaceSlug, client.id, payload);
            onSaved(response.data, isEditing ? 'Calendar entry updated successfully.' : 'Calendar entry added successfully.');
        } catch (saveError) {
            setErrors(saveError.errors);
            setFormError(saveError.message);
            setSubmitting(false);
        }
    }

    return (
        <Modal title={isEditing ? 'Edit calendar entry' : 'Plan content'} onClose={onClose} busy={submitting} wide>
            <form className="form-stack" onSubmit={handleSubmit}>
                {formError ? <ErrorState title="Could not save calendar entry" copy={formError} /> : null}
                <Input icon={CalendarDays} name="title" label="Title *" defaultValue={entry?.title || ''} error={error('title')} required />
                <div className="form-row">
                    <Input icon={Search} name="target_keyword" label="Target keyword" defaultValue={entry?.target_keyword || ''} error={error('target_keyword')} />
                    <Select name="search_intent" label="Search intent" defaultValue={entry?.search_intent || ''} options={[{ value: '', label: 'Not specified' }, ...(options.search_intents || [])]} error={error('search_intent')} />
                </div>
                <TagInput label="Secondary keywords" values={keywords} onChange={setKeywords} max={20} error={error('secondary_keywords')} />
                <div className="form-row">
                    <Select name="content_type" label="Content type" defaultValue={entry?.content_type || 'article'} options={(options.content_types || []).filter((type) => type.is_active || type.value === (entry?.content_type || 'article'))} error={error('content_type')} />
                    <Select name="status" label="Status" defaultValue={entry?.status || 'planned'} options={options.content_calendar_statuses || []} error={error('status')} />
                </div>
                <div className="form-row">
                    <Select
                        disabled={!can('delivery.pillars.view')} name="content_pillar_id"
                        label="Content pillar"
                        defaultValue={entry?.content_pillar_id ?? ''}
                        options={[{ value: '', label: 'No pillar' }, ...pillarOptions.map((pillar) => ({ value: pillar.id, label: pillar.name }))]}
                        error={error('content_pillar_id')}
                    />
                    <Select name="assigned_writer_id" label="Writer" defaultValue={entry?.assigned_writer_id ?? ''} options={[{ value: '', label: 'Unassigned' }, ...writers]} error={error('assigned_writer_id')} />
                </div>
                <div className="form-row">
                    <Input icon={CalendarDays} name="due_date" type="date" label="Due date" defaultValue={entry?.due_date || ''} error={error('due_date')} />
                    <Input icon={CalendarDays} name="publish_date" type="date" label="Publish date" defaultValue={entry?.publish_date || ''} error={error('publish_date')} />
                </div>
                <Select
                    key={articles.length}
                    disabled={!can('delivery.articles.view')} name="article_id"
                    label="Linked article"
                    defaultValue={entry?.article_id ?? ''}
                    options={[{ value: '', label: 'No article yet' }, ...articles.map((article) => ({ value: article.id, label: article.title }))]}
                    error={error('article_id')}
                />
                <Input icon={Search} name="topic" label="Topic" maxLength={120} defaultValue={entry?.topic || ''} error={error('topic')} />
                <Textarea name="angle" label="Angle" rows={2} defaultValue={entry?.angle || ''} error={error('angle')} hint="What makes this piece different. Claude uses it for the brief." />
                <div className="form-section"><h3>Strategy</h3></div>
                <div className="form-row">
                    <Input icon={Users} name="persona" label="Target persona" maxLength={200} defaultValue={entry?.persona || ''} error={error('persona')} />
                    <Select name="funnel_stage" label="Funnel stage" defaultValue={entry?.funnel_stage || ''} options={[{ value: '', label: 'Not set' }, ...(options.funnel_stages || [])]} error={error('funnel_stage')} />
                </div>
                <div className="form-row">
                    <Input icon={Target} name="business_goal" label="Business goal" maxLength={300} defaultValue={entry?.business_goal || ''} error={error('business_goal')} />
                    <Input icon={FileText} name="word_target" type="number" min="1" label="Word count target" defaultValue={entry?.word_target ?? ''} error={error('word_target')} />
                </div>
                <div className="form-section"><h3>SEO</h3><p className="muted text-sm">Leave volume and difficulty empty to use the figures of the keyword.</p></div>
                <div className="form-row">
                    <Input icon={Search} name="search_volume" type="number" min="0" label="Search volume" defaultValue={entry?.search_volume ?? ''} error={error('search_volume')} />
                    <Input icon={Gauge} name="keyword_difficulty" type="number" min="0" max="100" label="Keyword difficulty (KD)" defaultValue={entry?.keyword_difficulty ?? ''} error={error('keyword_difficulty')} />
                </div>
                <Input icon={FileText} name="meta_title" label="Meta title" maxLength={200} defaultValue={entry?.meta_title || ''} error={error('meta_title')} hint="About 60 characters show in Google." />
                <Textarea name="meta_description" label="Meta description" rows={2} maxLength={500} defaultValue={entry?.meta_description || ''} error={error('meta_description')} hint="About 160 characters show in Google." />
                <div className="form-row">
                    <Input icon={Braces} name="schema_markup" label="Schema markup" maxLength={200} placeholder="FAQPage JSON-LD" defaultValue={entry?.schema_markup || ''} error={error('schema_markup')} />
                    <Input icon={CircleHelp} name="faq" label="FAQ required" maxLength={200} placeholder="Yes, 8 questions" defaultValue={entry?.faq || ''} error={error('faq')} />
                </div>
                <Textarea name="internal_links" label="Internal links to" rows={2} defaultValue={entry?.internal_links || ''} error={error('internal_links')} />
                <Input icon={Link2} name="optimisation_url" type="url" label="Surfer or Semrush link" defaultValue={entry?.optimisation_url || ''} error={error('optimisation_url')} />
                <Textarea name="notes" label="Notes" rows={4} defaultValue={entry?.notes || ''} error={error('notes')} />
                <div className="inline-actions action-group-end">
                    <Button variant="secondary" onClick={onClose} disabled={submitting}>Cancel</Button>
                    <Button icon={Save} type="submit" loading={submitting}>Save entry</Button>
                </div>
            </form>
        </Modal>
    );
}

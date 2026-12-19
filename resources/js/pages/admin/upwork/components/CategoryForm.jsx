import React, { useState } from 'react';
import { Hash, Tag } from 'lucide-react';
import Button from '@/components/ui/Button';
import Modal from '@/components/ui/Modal';
import Checkbox from '@/components/forms/Checkbox';
import Input from '@/components/forms/Input';
import TagInput from '@/components/forms/TagInput';
import Textarea from '@/components/forms/Textarea';
import { createUpworkCategory, updateUpworkCategory } from '@/api/upwork';
import { getUpworkSettings } from '@/api/platformSettings';
import SearchFiltersFields from '@/pages/admin/upwork/components/SearchFiltersFields';

const lines = (list) => (list || []).join('\n');
const toList = (text) => text.split('\n').map((line) => line.trim()).filter(Boolean);

function initialState(category) {
    const filters = category?.filters && Object.keys(category.filters).length ? category.filters : null;

    return {
        name: category?.name || '',
        slug: category?.slug || '',
        enabled: category ? Boolean(category.enabled) : true,
        sort_order: category?.sort_order ?? 0,
        // New categories default to one combined search (fewer API calls).
        combined_search: category ? Boolean(category.combined_search) : true,
        keywords: category?.keywords || [],
        description: category?.description || '',
        good_fit: lines(category?.good_fit),
        not_a_fit: lines(category?.not_a_fit),
        proposal_guidance: category?.proposal_guidance || '',
        sample_tags: category?.sample_tags || [],
        filters,
    };
}

/**
 * Create or edit an Upwork category in a modal. The slug can only be set
 * when creating. Search filters default to the global Search settings; a
 * category can use its own instead.
 */
export default function CategoryForm({ category = null, onClose, onSaved }) {
    const [form, setForm] = useState(() => initialState(category));
    const [errors, setErrors] = useState({});
    const [formError, setFormError] = useState(null);
    const [saving, setSaving] = useState(false);
    const [loadingFilters, setLoadingFilters] = useState(false);

    const set = (key, value) => setForm((current) => ({ ...current, [key]: value }));
    const error = (key) => errors[key]?.[0] || Object.entries(errors).find(([field]) => field.startsWith(`${key}.`))?.[1]?.[0];

    async function toggleOwnFilters(enabled) {
        if (!enabled) {
            set('filters', null);
            return;
        }

        // Start from the current Search settings so only the differences need editing.
        setLoadingFilters(true);
        try {
            const response = await getUpworkSettings();
            set('filters', { ...(response.data?.search || {}) });
        } catch {
            set('filters', { payment_type: 'both', experience_levels: [], client_countries: [], focus_countries: [], focus_any_budget: false });
        } finally {
            setLoadingFilters(false);
        }
    }

    async function submit(event) {
        event.preventDefault();
        if (saving) return;

        setSaving(true);
        setErrors({});
        setFormError(null);

        const payload = {
            name: form.name,
            enabled: form.enabled,
            sort_order: Number(form.sort_order) || 0,
            combined_search: form.combined_search,
            keywords: form.keywords,
            description: form.description || null,
            good_fit: toList(form.good_fit),
            not_a_fit: toList(form.not_a_fit),
            proposal_guidance: form.proposal_guidance || null,
            sample_tags: form.sample_tags,
            filters: form.filters,
        };
        if (!category && form.slug) payload.slug = form.slug;

        try {
            const response = category ? await updateUpworkCategory(category.id, payload) : await createUpworkCategory(payload);
            onSaved(response.message || (category ? 'Category updated.' : 'Category created.'));
        } catch (apiError) {
            setErrors(apiError.errors || {});
            setFormError(apiError.message);
        } finally {
            setSaving(false);
        }
    }

    return (
        <Modal
            wide
            title={category ? `Edit ${category.name}` : 'Add category'}
            description="Claude uses the description and fit lists to place each job in a category, and the guidance when writing the proposal."
            onClose={onClose}
            busy={saving}
            footer={(
                <>
                    <Button variant="secondary" type="button" onClick={onClose} disabled={saving}>Cancel</Button>
                    <Button type="submit" form="upwork-category-form" disabled={saving || loadingFilters}>{saving ? 'Saving...' : (category ? 'Save category' : 'Add category')}</Button>
                </>
            )}
        >
            <form id="upwork-category-form" className="form-stack" onSubmit={submit} noValidate>
                {formError ? <div className="notice notice-error" role="alert">{formError}</div> : null}
                <div className="field-grid">
                    <Input icon={Tag} label="Name" value={form.name} onChange={(event) => set('name', event.target.value)} error={error('name')} />
                    {category ? (
                        <Input icon={Hash} label="Slug" value={form.slug} disabled />
                    ) : (
                        <Input icon={Hash} label="Slug (optional)" value={form.slug} placeholder="Made from the name" onChange={(event) => set('slug', event.target.value)} error={error('slug')} />
                    )}
                    <Input icon={Hash} type="number" min="0" label="Sort order" value={form.sort_order} onChange={(event) => set('sort_order', event.target.value)} error={error('sort_order')} />
                </div>
                <p className="field-hint">{category ? 'The slug never changes; jobs and Claude\'s answers refer to it.' : 'Slug: lowercase letters, numbers and hyphens. It cannot be changed later.'}</p>
                <Checkbox checked={form.enabled} onChange={(event) => set('enabled', event.target.checked)}>
                    Enabled (searched and offered to Claude)
                </Checkbox>
                <TagInput label="Keywords" values={form.keywords} onChange={(list) => set('keywords', list)} max={25} hint="Press Enter after each keyword or phrase." error={error('keywords')} />
                <Checkbox checked={form.combined_search} onChange={(event) => set('combined_search', event.target.checked)}>
                    One combined search (one API call for all keywords)
                </Checkbox>
                <p className="field-hint">Off: one search per keyword, which uses more calls. Use Compare search modes in Check for new jobs to see the difference.</p>
                <Textarea label="Description for Claude" rows={3} value={form.description} onChange={(event) => set('description', event.target.value)} error={error('description')} />
                <div className="field-grid">
                    <Textarea label="Good fit (one per line)" rows={5} value={form.good_fit} onChange={(event) => set('good_fit', event.target.value)} error={error('good_fit')} />
                    <Textarea label="Not a fit (one per line)" rows={5} value={form.not_a_fit} onChange={(event) => set('not_a_fit', event.target.value)} error={error('not_a_fit')} />
                </div>
                <Textarea label="Proposal guidance" rows={4} value={form.proposal_guidance} onChange={(event) => set('proposal_guidance', event.target.value)} error={error('proposal_guidance')} hint="Used as {{guidance}} in the cover letter prompt." />
                <TagInput label="Sample tags" values={form.sample_tags} onChange={(list) => set('sample_tags', list)} max={20} error={error('sample_tags')} />
                <Checkbox checked={form.filters !== null} disabled={loadingFilters} onChange={(event) => toggleOwnFilters(event.target.checked)}>
                    Use different search filters for this category
                </Checkbox>
                {form.filters !== null ? (
                    <SearchFiltersFields
                        values={form.filters}
                        onChange={(key, value) => set('filters', { ...form.filters, [key]: value })}
                        errorFor={(key) => error(`filters.${key}`)}
                    />
                ) : <p className="field-hint">Uses the filters from Search settings.</p>}
            </form>
        </Modal>
    );
}

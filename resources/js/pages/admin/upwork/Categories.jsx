import React, { useCallback, useEffect, useState } from 'react';
import { Pencil, Plus, Power, PowerOff, Tags, Trash2 } from 'lucide-react';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import Card from '@/components/ui/Card';
import EmptyState from '@/components/ui/EmptyState';
import ErrorState from '@/components/ui/ErrorState';
import LoadingState from '@/components/ui/LoadingState';
import RowActions from '@/components/ui/RowActions';
import Table from '@/components/ui/Table';
import Toast from '@/components/ui/Toast';
import PageHeader from '@/components/layout/PageHeader';
import { useRowHighlight } from '@/hooks/useRowHighlight';
import { deleteUpworkCategory, getUpworkCategories, updateUpworkCategory } from '@/api/upwork';
import CategoryForm from '@/pages/admin/upwork/components/CategoryForm';
import ModeNotice from '@/pages/admin/upwork/components/ModeNotice';

export default function UpworkCategories() {
    const [categories, setCategories] = useState(null);
    const [loadError, setLoadError] = useState(null);
    const [message, setMessage] = useState(null);
    const [error, setError] = useState(null);
    // null = closed, 'new' = add, otherwise the category being edited.
    const [editing, setEditing] = useState(null);
    const [highlightKey, highlight] = useRowHighlight();

    const load = useCallback(() => {
        getUpworkCategories()
            .then((response) => setCategories(response.data || []))
            .catch((apiError) => setLoadError(apiError.message));
    }, []);

    useEffect(() => { load(); }, [load]);

    async function act(action) {
        setError(null);
        setMessage(null);
        try {
            const response = await action();
            setMessage(response?.message || 'Category updated.');
            load();
            if (response?.data?.id) highlight(response.data.id);
        } catch (apiError) {
            setError(Object.values(apiError.errors || {})[0]?.[0] || apiError.message);
        }
    }

    function saved(text, category) {
        setEditing(null);
        setMessage(text);
        load();
        if (category?.id) highlight(category.id);
    }

    const enabledCount = (categories || []).filter((category) => category.enabled).length;

    return (
        <div className="page-stack">
            <PageHeader
                eyebrow="Upwork"
                title="Categories"
                description="The kinds of work to look for. Each category has its own keywords, and Claude places every job in one enabled category or skips it."
                action={<Button icon={Plus} onClick={() => setEditing('new')}>Add category</Button>}
            />
            <ModeNotice />
            <Toast message={message} />
            {error ? <Toast message={error} tone="error" /> : null}
            {categories && categories.length && !enabledCount ? (
                <div className="notice notice-warning" role="status">No category is enabled, so checks find nothing. Enable at least one.</div>
            ) : null}
            {loadError ? <ErrorState title="Could not load categories" copy={loadError} /> : null}
            {!categories && !loadError ? <LoadingState label="Loading categories" /> : null}
            {categories ? (
                categories.length ? (
                    <Card>
                        <Table
                            rowKey={(category) => category.id}
                            highlightKey={highlightKey}
                            rows={categories}
                            columns={[
                                {
                                    key: 'name',
                                    label: 'Category',
                                    render: (category) => (
                                        <button type="button" className="link-button table-title-button" onClick={() => setEditing(category)}>{category.name}</button>
                                    ),
                                },
                                { key: 'slug', label: 'Slug', render: (category) => <code>{category.slug}</code> },
                                { key: 'keywords', label: 'Keywords', render: (category) => category.keywords.length },
                                { key: 'search', label: 'Search', render: (category) => (category.combined_search ? 'Combined' : 'Per keyword') },
                                { key: 'filters', label: 'Filters', render: (category) => (Object.keys(category.filters || {}).length ? 'Own' : 'Search settings') },
                                { key: 'jobs', label: 'Jobs', render: (category) => category.jobs_count ?? 0 },
                                { key: 'enabled', label: 'Status', render: (category) => <Badge status={category.enabled ? 'active' : 'inactive'}>{category.enabled ? 'Enabled' : 'Disabled'}</Badge> },
                                {
                                    key: 'actions',
                                    label: 'Actions',
                                    render: (category) => (
                                        <RowActions
                                            label={`Actions for ${category.name}`}
                                            actions={[
                                                { label: 'Edit', icon: Pencil, onClick: () => setEditing(category) },
                                                category.enabled
                                                    ? {
                                                        label: 'Disable',
                                                        icon: PowerOff,
                                                        onClick: () => act(() => updateUpworkCategory(category.id, { enabled: false })),
                                                        confirm: { title: `Disable ${category.name}?`, description: 'It is no longer searched or offered to Claude. Its jobs stay.', confirmLabel: 'Disable' },
                                                    }
                                                    : { label: 'Enable', icon: Power, onClick: () => act(() => updateUpworkCategory(category.id, { enabled: true })) },
                                                category.can?.delete ? {
                                                    label: 'Delete',
                                                    icon: Trash2,
                                                    variant: 'danger',
                                                    onClick: () => act(() => deleteUpworkCategory(category.id)),
                                                    confirm: { title: `Delete ${category.name}?`, description: 'The category is removed permanently. No jobs use it.', confirmLabel: 'Delete category' },
                                                } : null,
                                            ]}
                                        />
                                    ),
                                },
                            ]}
                        />
                        <p className="card-pad field-hint">A category that jobs use cannot be deleted; disable it instead so its history stays.</p>
                    </Card>
                ) : <EmptyState icon={Tags} title="No categories yet" copy="Add a category with the keywords to search for." />
            ) : null}
            {editing ? (
                <CategoryForm
                    key={editing === 'new' ? 'new' : editing.id}
                    category={editing === 'new' ? null : editing}
                    onClose={() => setEditing(null)}
                    onSaved={saved}
                />
            ) : null}
        </div>
    );
}

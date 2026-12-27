import React, { useCallback, useEffect, useState } from 'react';
import { Download, ExternalLink, FileText, Pencil, Plus, Save, Trash2, X } from 'lucide-react';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import Card from '@/components/ui/Card';
import EmptyState from '@/components/ui/EmptyState';
import ErrorState from '@/components/ui/ErrorState';
import LoadingState from '@/components/ui/LoadingState';
import RowActions from '@/components/ui/RowActions';
import Table from '@/components/ui/Table';
import Toast from '@/components/ui/Toast';
import Input from '@/components/forms/Input';
import Select from '@/components/forms/Select';
import Textarea from '@/components/forms/Textarea';
import PageHeader from '@/components/layout/PageHeader';
import { deleteUpworkSample, getUpworkCategories, getUpworkProfile, updateUpworkProfile } from '@/api/upwork';
import { useRowHighlight } from '@/hooks/useRowHighlight';
import SampleForm from '@/pages/admin/upwork/components/SampleForm';
import ModeNotice from '@/pages/admin/upwork/components/ModeNotice';

const MAX_WON = 5;
const emptyWon = () => ({ title: '', category: '', text: '' });

/**
 * Upwork > Profile: what Claude knows about the freelancer when it writes a
 * proposal. The summary and won proposals are saved together; samples are
 * saved one at a time.
 */
export default function UpworkProfile() {
    const [profile, setProfile] = useState(null);
    const [samples, setSamples] = useState(null);
    const [categories, setCategories] = useState([]);
    const [loadError, setLoadError] = useState(null);
    const [errors, setErrors] = useState({});
    const [message, setMessage] = useState(null);
    const [error, setError] = useState(null);
    const [saving, setSaving] = useState(false);
    // null = closed, 'new' = add, otherwise the sample being edited.
    const [editing, setEditing] = useState(null);
    const [highlightKey, highlight] = useRowHighlight();

    const load = useCallback(() => {
        getUpworkProfile()
            .then((response) => {
                const data = response.data || {};
                setProfile({
                    summary: data.summary || '',
                    won_proposals: (data.won_proposals || []).map((item) => ({ title: item.title || '', category: item.category || '', text: item.text || '' })),
                });
                setSamples(data.samples || []);
            })
            .catch((apiError) => setLoadError(apiError.message));
    }, []);

    useEffect(() => {
        load();
        getUpworkCategories().then((response) => setCategories(response.data || [])).catch(() => setCategories([]));
    }, [load]);

    const setWon = (index, key, value) => setProfile((current) => ({
        ...current,
        won_proposals: current.won_proposals.map((item, position) => (position === index ? { ...item, [key]: value } : item)),
    }));

    async function saveProfile(event) {
        event.preventDefault();
        if (saving) return;

        setSaving(true);
        setErrors({});
        setError(null);
        setMessage(null);
        try {
            const response = await updateUpworkProfile({
                summary: profile.summary,
                won_proposals: profile.won_proposals.map((item) => ({ ...item, category: item.category || null })),
            });
            setMessage(response.message || 'Profile saved.');
        } catch (apiError) {
            setErrors(apiError.errors || {});
            setError(apiError.errors ? 'Check the highlighted fields.' : apiError.message);
        } finally {
            setSaving(false);
        }
    }

    async function removeSample(sample) {
        setError(null);
        setMessage(null);
        try {
            const response = await deleteUpworkSample(sample.id);
            setMessage(response.message || 'Sample deleted.');
            load();
        } catch (apiError) {
            setError(apiError.message);
        }
    }

    function saved(text, sample) {
        setEditing(null);
        setMessage(text);
        load();
        if (sample?.id) highlight(sample.id);
    }

    const categoryOptions = [{ value: '', label: 'Any category' }, ...categories.map((category) => ({ value: category.slug, label: category.name }))];

    return (
        <div className="page-stack">
            <PageHeader
                eyebrow="Upwork"
                title="Profile"
                description="What Claude knows about you when it writes a cover letter or answers screening questions: your summary, up to 2 won proposals for tone, and up to 3 client-safe samples matched to the job's category."
                action={<Button icon={Plus} onClick={() => setEditing('new')}>Add sample</Button>}
            />
            <ModeNotice />
            <Toast message={message} />
            {error ? <Toast message={error} tone="error" /> : null}
            {loadError ? <ErrorState title="Could not load the profile" copy={loadError} /> : null}
            {!profile && !loadError ? <LoadingState label="Loading profile" /> : null}

            {profile ? (
                <form className="page-stack" onSubmit={saveProfile}>
                    <Card title="About you">
                        <div className="card-pad form-stack">
                            <Textarea
                                label="Skills and experience"
                                rows={6}
                                value={profile.summary}
                                onChange={(event) => setProfile({ ...profile, summary: event.target.value })}
                                hint={`Plain facts Claude can use: what you do, for whom, for how long, results. ${profile.summary.length} / 4000 characters. Used as {{profile}}.`}
                                error={errors.summary?.[0]}
                            />
                        </div>
                    </Card>

                    <Card title="Proposals that won work">
                        <div className="card-pad form-stack">
                            <p className="field-hint">Paste 3 to 5 proposals that got you hired. Claude reads up to 2 of them for tone and structure, the job&apos;s category first; it does not copy them. Used as {'{{won_proposals}}'}.</p>
                            {errors.won_proposals?.[0] ? <div className="field-error">{errors.won_proposals[0]}</div> : null}
                            {profile.won_proposals.map((item, index) => (
                                // Entries have no id; the position is their identity while editing.
                                <fieldset key={index} className="form-stack fieldset-card">
                                    <legend>Won proposal {index + 1}</legend>
                                    <div className="field-grid">
                                        <Input icon={FileText} label="Title (optional)" value={item.title} onChange={(event) => setWon(index, 'title', event.target.value)} maxLength={120} error={errors[`won_proposals.${index}.title`]?.[0]} />
                                        <Select label="Category" value={item.category} onChange={(event) => setWon(index, 'category', event.target.value)} options={categoryOptions} error={errors[`won_proposals.${index}.category`]?.[0]} />
                                    </div>
                                    <Textarea label="Proposal text" rows={8} value={item.text} onChange={(event) => setWon(index, 'text', event.target.value)} error={errors[`won_proposals.${index}.text`]?.[0]} />
                                    <div>
                                        <Button
                                            variant="secondary"
                                            icon={X}
                                            onClick={() => setProfile({ ...profile, won_proposals: profile.won_proposals.filter((_, position) => position !== index) })}
                                            aria-label={`Remove won proposal ${index + 1}`}
                                        >
                                            Remove
                                        </Button>
                                    </div>
                                </fieldset>
                            ))}
                            {profile.won_proposals.length < MAX_WON ? (
                                <div>
                                    <Button variant="secondary" icon={Plus} onClick={() => setProfile({ ...profile, won_proposals: [...profile.won_proposals, emptyWon()] })}>Add won proposal</Button>
                                </div>
                            ) : <p className="field-hint">You have added the maximum of {MAX_WON}.</p>}
                        </div>
                    </Card>

                    <div>
                        <Button type="submit" icon={Save} loading={saving}>Save profile</Button>
                    </div>
                </form>
            ) : null}

            {samples ? (
                <Card title="Samples">
                    {samples.length ? (
                        <>
                            <Table
                                rowKey={(sample) => sample.id}
                                highlightKey={highlightKey}
                                rows={samples}
                                columns={[
                                    {
                                        key: 'title',
                                        label: 'Sample',
                                        render: (sample) => <button type="button" className="link-button table-title-button" onClick={() => setEditing(sample)}>{sample.title}</button>,
                                    },
                                    { key: 'format', label: 'Format', render: (sample) => sample.format_label },
                                    { key: 'tags', label: 'Tags', render: (sample) => (sample.tags.length ? sample.tags.join(', ') : 'None') },
                                    { key: 'result', label: 'Result', render: (sample) => sample.result || 'None' },
                                    { key: 'source', label: 'Source', render: (sample) => [sample.url ? 'Link' : null, sample.has_file ? 'File' : null].filter(Boolean).join(' + ') },
                                    { key: 'client_safe', label: 'Use in proposals', render: (sample) => <Badge status={sample.client_safe ? 'active' : 'inactive'}>{sample.client_safe ? 'Client-safe' : 'Private'}</Badge> },
                                    {
                                        key: 'actions',
                                        label: 'Actions',
                                        render: (sample) => (
                                            <RowActions
                                                label={`Actions for ${sample.title}`}
                                                actions={[
                                                    { label: 'Edit', icon: Pencil, onClick: () => setEditing(sample) },
                                                    sample.url ? { label: 'Open link', icon: ExternalLink, onClick: () => window.open(sample.url, '_blank', 'noopener,noreferrer') } : null,
                                                    sample.download_url ? { label: 'Download file', icon: Download, onClick: () => { window.location.href = sample.download_url; } } : null,
                                                    {
                                                        label: 'Delete',
                                                        icon: Trash2,
                                                        variant: 'danger',
                                                        onClick: () => removeSample(sample),
                                                        confirm: { title: `Delete ${sample.title}?`, description: 'The sample and its file are removed. Proposals already drafted keep their text.', confirmLabel: 'Delete sample' },
                                                    },
                                                ]}
                                            />
                                        ),
                                    },
                                ]}
                            />
                            <p className="card-pad field-hint">Only client-safe samples are given to Claude (title, format and result, never the link or file). Tags are matched against each category&apos;s sample tags in Categories.</p>
                        </>
                    ) : <EmptyState icon={FileText} title="No samples yet" copy="Add work you can show clients: a link, a file, or both." />}
                </Card>
            ) : null}

            {editing ? (
                <SampleForm
                    key={editing === 'new' ? 'new' : editing.id}
                    sample={editing === 'new' ? null : editing}
                    onClose={() => setEditing(null)}
                    onSaved={saved}
                />
            ) : null}
        </div>
    );
}

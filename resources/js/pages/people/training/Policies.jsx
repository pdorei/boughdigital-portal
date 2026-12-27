import React, { useState } from 'react';
import { BookOpen, Check, Download, FileText, Pencil, Plus } from 'lucide-react';
import { confirmPolicy, getPolicies, savePolicy } from '@/api/people';
import Checkbox from '@/components/forms/Checkbox';
import FormModal from '@/components/forms/FormModal';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import Drawer from '@/components/ui/Drawer';
import EmptyState from '@/components/ui/EmptyState';
import Resource from '@/components/ui/Resource';
import RowActions from '@/components/ui/RowActions';
import Table from '@/components/ui/Table';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useAuth } from '@/hooks/useAuth';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { usePermissions } from '@/hooks/usePermissions';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';
import PolicyReview from '@/pages/people/training/PolicyReview';
import { optionLabel } from '@/utils/options';

const TYPES = [{ value: 'policy', label: 'Policy' }, { value: 'procedure', label: 'Procedure' }, { value: 'document', label: 'Company document' }];
const typeLabel = (type) => optionLabel(TYPES, type);

function PolicyEditor({ policy, onClose, onSaved }) {
    const { options, workspaceSlug } = useWorkspace();
    const roles = options.workspace_roles.filter((role) => role.value !== 'client');
    const approves = useAuth().user.role === 'super_admin';
    const [audience, setAudience] = useState(policy?.audience || roles.map((role) => role.value));

    return (
        <FormModal
            title={policy ? 'Edit document' : 'Add document'}
            description={`${approves ? '' : 'A Super Admin approves it before anyone sees it. '}${policy ? 'New text or a new file is a new version, and everyone confirms it again.' : 'Everyone it applies to is asked to read and confirm it.'}`}
            wide
            fields={[
                { name: 'title', label: 'Title', value: policy?.title, required: true, half: true },
                { name: 'type', label: 'Type', type: 'select', value: policy?.type || 'policy', options: TYPES, half: true },
                { name: 'file', label: policy?.file ? `File (now ${policy.file.name}; choose another to replace it)` : 'File (optional)', type: 'file', icon: FileText },
                { name: 'body', label: 'Text', type: 'textarea', rows: 10, value: policy?.body },
            ]}
            submitLabel={approves ? 'Publish' : 'Send for approval'}
            onClose={onClose}
            onSubmit={async (values) => onSaved(await savePolicy(workspaceSlug, { ...values, file: values.file?.size ? values.file : null, audience }, policy?.id))}
        >
            <fieldset className="checkbox-group">
                <legend className="card-title">Applies to</legend>
                {roles.map((role) => <Checkbox key={role.value} checked={audience.includes(role.value)} onChange={(event) => setAudience(event.target.checked ? [...audience, role.value] : audience.filter((item) => item !== role.value))}>{role.label}</Checkbox>)}
            </fieldset>
        </FormModal>
    );
}

export default function Policies() {
    const { can } = usePermissions();
    const { user } = useAuth();
    const { options, workspaceSlug } = useWorkspace();
    const { formatDate } = useDateFormatter();
    const { busy, feedback, notify, run } = useAction();
    const resource = useResource(() => getPolicies(workspaceSlug));
    const [openId, setOpenId] = useState(null);
    const [reviewId, setReviewId] = useState(null);
    const [editing, setEditing] = useState(null);
    const manages = can('people.policies.manage');
    const open = resource.data?.find((policy) => policy.id === openId);
    const review = resource.data?.find((policy) => policy.id === reviewId);
    const staffRoles = options.workspace_roles.filter((role) => role.value !== 'client');

    async function confirm() {
        const response = await run(() => confirmPolicy(workspaceSlug, open.id, open.version), 'Thank you. Your confirmation is recorded.');
        if (response) resource.setData(response.data);
    }

    return (
        <div className="form-stack">
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            {manages ? <div className="inline-actions action-group-end"><Button icon={Plus} variant="accent" onClick={() => setEditing({})}>Add document</Button></div> : null}
            <Resource resource={resource} label="Loading documents">
                {(policies) => (policies.length ? (
                    <Table rows={policies} rowKey={(policy) => policy.id} columns={[
                        { key: 'title', label: 'Document', render: (policy) => <><button className="client-link link-button" type="button" onClick={() => (policy.published || !policy.waiting ? setOpenId(policy.id) : setReviewId(policy.id))}>{policy.published ? policy.title : policy.waiting?.title || policy.title}</button><span className="cell-sub">{typeLabel(policy.type)}{policy.published ? `, version ${policy.version}` : ', not published yet'}</span></> },
                        ...(manages ? [{ key: 'audience', label: 'For', render: (policy) => (policy.audience.length === staffRoles.length ? 'All staff' : policy.audience.map((role) => optionLabel(options.workspace_roles, role)).join(', ')) }] : []),
                        { key: 'updated_at', label: 'Updated', cellClassName: 'cell-nowrap', render: (policy) => formatDate(policy.updated_at) },
                        { key: 'read', label: 'You', render: (policy) => (policy.applies ? <Badge status={policy.read ? 'done' : 'check'}>{policy.read ? 'Confirmed' : 'Please read'}</Badge> : <span className="table-muted">Does not apply</span>) },
                        ...(manages ? [{ key: 'read_count', label: 'Confirmed by', render: (policy) => (policy.published ? `${policy.read_count} of ${policy.audience_count}` : '—') }, { key: 'waiting', label: 'Change', render: (policy) => (policy.waiting ? <button className="link-button" type="button" onClick={() => setReviewId(policy.id)}><Badge status={policy.waiting.status === 'declined' ? 'on_hold' : 'check'}>{policy.waiting.status === 'declined' ? 'Not approved' : policy.waiting.can_decide ? 'Approve' : 'Waits for approval'}</Badge></button> : <span className="table-muted">None</span>) }] : []),
                        { key: 'actions', label: 'Actions', render: (policy) => <RowActions label={`Open actions for ${policy.title}`} actions={[policy.published ? { label: 'Read', icon: BookOpen, onClick: () => setOpenId(policy.id) } : null, policy.waiting ? { label: 'Look at the change', icon: FileText, onClick: () => setReviewId(policy.id) } : null, manages ? { label: 'Edit', icon: Pencil, onClick: () => setEditing(policy.waiting ? { ...policy, ...policy.waiting } : policy) } : null]} /> },
                    ]} />
                ) : <EmptyState icon={BookOpen} title="No documents yet" copy="Policies, procedures and company documents for your role appear here." />)}
            </Resource>
            {open ? (
                <Drawer title={open.title} subtitle={`Version ${open.version}`} busy={busy} onClose={() => setOpenId(null)} footer={open.applies && !open.read ? <Button icon={Check} loading={busy} onClick={confirm}>I have read this</Button> : null}>
                    <div className="form-stack">
                        {open.file ? <div><Button icon={Download} variant="secondary" href={open.file.url}>{open.file.name}</Button></div> : null}
                        {open.body ? <p className="preserve-lines">{open.body}</p> : null}
                    </div>
                </Drawer>
            ) : null}
            {editing ? <PolicyEditor policy={editing.id ? editing : null} onClose={() => setEditing(null)} onSaved={(response) => { setEditing(null); resource.setData(response.data); notify(user.role === 'super_admin' ? 'Document published.' : 'Sent to a Super Admin for approval.'); }} /> : null}
            {review?.waiting ? <PolicyReview policy={review} typeLabel={typeLabel} onClose={() => setReviewId(null)} onDecided={(response, message) => { setReviewId(null); resource.setData(response.data); notify(message); }} /> : null}
        </div>
    );
}

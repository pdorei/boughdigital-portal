import React, { useState } from 'react';
import { Mail, Save, User, X } from 'lucide-react';
import Checkbox from '@/components/forms/Checkbox';
import MembershipEditor from './MembershipEditor';
import ConfirmDialog from '@/components/ui/ConfirmDialog';
import Input from '@/components/forms/Input';
import PasswordInput from '@/components/forms/PasswordInput';
import WorkspaceRoleSelect from './WorkspaceRoleSelect';
import Button from '@/components/ui/Button';
import Card from '@/components/ui/Card';
import ErrorState from '@/components/ui/ErrorState';
import ClientAccessField from '@/pages/team/components/ClientAccessField';
import { createAdminUser, createWorkspaceUser, updateAdminUser, updateWorkspaceUser } from '@/api/users';
import { useWorkspace } from '@/hooks/useWorkspace';
import { flash } from '@/utils/flash';

export default function UserForm({ user = null, admin = false, base }) {
    const { pageData, workspaceSlug } = useWorkspace();
    const [memberships, setMemberships] = useState((user?.memberships || []).map(({ name, logo_url, ...row }) => row));
    const [confirmPromotion, setConfirmPromotion] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [errors, setErrors] = useState({});
    const [formError, setFormError] = useState(null);
    const [role, setRole] = useState(user?.role || '');
    const [clientIds, setClientIds] = useState(user?.client_ids || []);
    const isEditing = Boolean(user?.id);
    const credentialsLocked = isEditing && !admin;
    const isPlatformUser = admin && role === 'super_admin';

    async function handleSubmit(event) {
        event.preventDefault();
        if (submitting) return;
        setSubmitting(true);
        setErrors({});
        setFormError(null);

        const form = new FormData(event.currentTarget);
        const payload = {
            ...(!credentialsLocked ? { name: form.get('name'), email: form.get('email'), avatar_url: form.get('avatar_url') || null } : {}),
            ...(admin ? { password: form.get('password') || null } : {}),
            is_active: form.get('is_active') === '1',
            ...(admin ? (isPlatformUser ? { role } : { memberships }) : { role, client_ids: clientIds }),
        };

        try {
            const response = admin
                ? (isEditing ? await updateAdminUser(user.id, payload) : await createAdminUser(payload))
                : (isEditing ? await updateWorkspaceUser(workspaceSlug, user.id, payload) : await createWorkspaceUser(workspaceSlug, payload));

            flash(isEditing ? 'User updated successfully.' : admin ? 'User created successfully.' : 'Member added. New users can set a password through Forgot Password.');
            window.location.assign(`${base}/${response.data.id}`);
        } catch (error) {
            setErrors(error.errors || {});
            setFormError(Object.values(error.errors || {}).flat().join(' ') || error.message);
            setSubmitting(false);
        }
    }

    return (
        <Card title={isEditing ? 'Edit user' : 'Create user'} padded>
            {formError ? <ErrorState title="Could not save user" copy={formError} /> : null}
            <form className="form-stack" onSubmit={handleSubmit}>
                <div className="form-row">
                    <Input icon={User} name="name" label="Name" defaultValue={user?.name || ''} error={errors.name?.[0]} readOnly={credentialsLocked} required={admin} />
                    <Input icon={Mail} name="email" type="email" label="Email" defaultValue={user?.email || ''} error={errors.email?.[0]} readOnly={credentialsLocked} required />
                </div>
                {credentialsLocked ? <p className="muted text-sm">Account details are shared across workspaces. You can edit this membership below.</p> :
                    <Input icon={User} name="avatar_url" type="url" label="Avatar URL" defaultValue={user?.avatar_url || ''} error={errors.avatar_url?.[0]} />}
                {!admin && !isEditing && <p className="muted text-sm">Existing accounts keep their details. For a new account, enter a name and ask the member to use Forgot Password to set their password.</p>}
                {admin ? <>
                    <Checkbox checked={isPlatformUser} onChange={e => {
                        if (e.target.checked && memberships.length) setConfirmPromotion(true);
                        else setRole(e.target.checked ? 'super_admin' : '');
                    }}>Super Admin</Checkbox>
                    {confirmPromotion && <ConfirmDialog title="Grant platform access?" description="Saving as Super Admin removes all workspace memberships and client assignments." onCancel={() => setConfirmPromotion(false)} onConfirm={() => { setRole('super_admin'); setConfirmPromotion(false); }} />}
                    {!isPlatformUser && <MembershipEditor rows={memberships} setRows={setMemberships} errors={errors} />}
                    <div className="form-row"><PasswordInput name="password" label={isEditing ? 'New password (optional)' : 'Temporary password (optional)'} autoComplete="new-password" error={errors.password?.[0]} /></div>
                </> : <div className="form-row"><WorkspaceRoleSelect value={role} onChange={e => setRole(e.target.value)} error={errors.role?.[0]} /></div>}
                <Checkbox name="is_active" defaultChecked={user?.is_active ?? true}>{admin ? 'Active account' : 'Active membership'}</Checkbox>
                {!admin ? (
                    <section className="form-section">
                        <h3>Client access</h3>
                        <ClientAccessField role={role} clients={pageData.form_clients || []} selected={clientIds} onChange={setClientIds} />
                    </section>
                ) : null}
                <div className="inline-actions">
                    <Button icon={Save} type="submit" loading={submitting}>Save user</Button>
                    <Button icon={X} variant="secondary" href={isEditing ? `${base}/${user.id}` : base}>Cancel</Button>
                </div>
            </form>
        </Card>
    );
}

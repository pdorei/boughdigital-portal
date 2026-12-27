import React from 'react';
import { Send } from 'lucide-react';
import { inviteAdminUser, inviteWorkspaceUser } from '@/api/users';
import Button from '@/components/ui/Button';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useWorkspace } from '@/hooks/useWorkspace';
import { invitationText } from '@/utils/invitation';

/** Sends the link to choose a password. Only for people who have never signed in. */
export default function InviteButton({ user, admin, onSent }) {
    const { workspaceSlug } = useWorkspace();
    const { busy, feedback, notify, run } = useAction();
    if (!user.can?.invite) return null;

    async function invite() {
        const response = await run(() => (admin ? inviteAdminUser(user.id) : inviteWorkspaceUser(workspaceSlug, user.id)));
        if (!response) return;
        notify(invitationText(response.invitation), response.invitation === 'sent' ? 'success' : 'error');
        onSent(response.data);
    }

    return <><Toast message={feedback.message} tone={feedback.tone} stamp={feedback} /><Button icon={Send} variant="secondary" loading={busy} onClick={invite}>{user.invited_at ? 'Send invitation again' : 'Send invitation'}</Button></>;
}

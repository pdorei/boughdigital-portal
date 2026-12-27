import React from 'react';
import { Save } from 'lucide-react';
import Checkbox from '@/components/forms/Checkbox';
import Button from '@/components/ui/Button';
import Card from '@/components/ui/Card';
import { request } from '@/api/client';
import { useAuth } from '@/hooks/useAuth';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';

/** Whether this person also gets their portal notifications by email or in Slack. */
export default function NotificationCopies({ base }) {
    const { csrf } = useAuth();
    const { notificationCopies } = useWorkspace();
    const choices = useResource(() => request(`${base}/profile/notifications`), [base]);
    if (!notificationCopies) return null;
    // When the answer fails, someone who already gets Slack copies keeps the choice instead of losing it on save.
    const slack = choices.data ? choices.data.slack_available : notificationCopies.slack;

    return (
        <Card title="Notification copies" padded>
            <form className="form-stack" method="post" action={`${base}/profile/notifications`}>
                <input type="hidden" name="_token" value={csrf} />
                <p className="muted">Every notification appears in the portal. You can also get a copy.</p>
                <Checkbox name="email" value="1" defaultChecked={notificationCopies.email}>By email</Checkbox>
                {slack ? <Checkbox name="slack" value="1" defaultChecked={notificationCopies.slack}>In the team&apos;s Slack channel, where others can read it</Checkbox> : null}
                <Button icon={Save} type="submit" disabled={choices.loading}>Save copies</Button>
            </form>
        </Card>
    );
}

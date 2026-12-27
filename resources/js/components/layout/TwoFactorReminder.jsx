import React from 'react';
import { ShieldAlert } from 'lucide-react';
import { useAuth } from '@/hooks/useAuth';
import { useDateFormatter } from '@/hooks/useDateFormatter';

/** Shown to Admins on every page while they still have time to set up two-factor. */
export default function TwoFactorReminder() {
    const { user } = useAuth();
    const { formatDateTime } = useDateFormatter();
    const reminder = user?.two_factor_reminder;

    if (!reminder) return null;

    return (
        <div className="notice notice-warning two-factor-reminder" role="status">
            <ShieldAlert size={18} aria-hidden="true" />
            <span>
                <strong>Set up two-factor sign-in within {reminder.days} {reminder.days === 1 ? 'day' : 'days'}.</strong>{' '}
                After {formatDateTime(reminder.until)} you can&apos;t open the portal without it.
            </span>
            <a className="link" href="/two-factor">Set it up now</a>
        </div>
    );
}

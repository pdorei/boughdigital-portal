import React, { useState } from 'react';
import { KeyRound } from 'lucide-react';
import { beginTwoFactor, confirmTwoFactor, disableTwoFactor, renewRecoveryCodes } from '@/api/operations';
import Input from '@/components/forms/Input';
import PasswordInput from '@/components/forms/PasswordInput';
import Button from '@/components/ui/Button';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useAuth } from '@/hooks/useAuth';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { useWorkspace } from '@/hooks/useWorkspace';
import AuthLayout from '@/layouts/AuthLayout';
import QrCode from '@/pages/auth/components/QrCode';

/** Set up, renew or turn off two-factor sign-in. The secret and recovery codes are shown once and never stored in the page. */
export default function TwoFactorSettings() {
    const { csrf } = useAuth();
    const { pageData } = useWorkspace();
    const { formatDateTime } = useDateFormatter();
    const { busy, feedback, run } = useAction();
    const [enabled, setEnabled] = useState(pageData.enabled);
    const [setup, setSetup] = useState(null);
    const [codes, setCodes] = useState(null);

    async function submit(event) {
        event.preventDefault();
        const form = new FormData(event.currentTarget);
        const action = event.nativeEvent.submitter?.value;

        if (setup) {
            const response = await run(() => confirmTwoFactor(form.get('code')), 'Two-factor sign-in is on.');
            if (response) {
                setCodes(response.data.recovery_codes);
                setSetup(null);
                setEnabled(true);
            }
        } else if (action === 'codes') {
            const response = await run(() => renewRecoveryCodes(form.get('password')), 'Your old recovery codes no longer work.');
            if (response) setCodes(response.data.recovery_codes);
        } else if (enabled) {
            if (await run(() => disableTwoFactor(form.get('password')), 'Two-factor sign-in is off.')) setEnabled(false);
        } else {
            const response = await run(() => beginTwoFactor(form.get('password')));
            if (response) setSetup(response.data);
        }
    }

    const subtitle = codes ? 'Save these recovery codes somewhere safe. Each one works once if you lose your phone.'
        : setup ? 'Scan this with your authenticator app, then type the code it shows.'
            : enabled ? `It is on. ${pageData.recovery_codes_left} of 8 recovery codes are left.`
                : pageData.blocked ? 'Your role needs a second sign-in step. Set it up to continue.'
                    : pageData.reminder ? `Your role needs a second sign-in step by ${formatDateTime(pageData.reminder.until)}.`
                        : 'Add a second step to signing in, using an authenticator app.';

    return (
        <AuthLayout title="Two-factor sign-in" subtitle={subtitle}>
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            {codes ? (
                <div className="form-stack">
                    <ul className="code-list mono">{codes.map((code) => <li key={code}>{code}</li>)}</ul>
                    <Button href="/" full>I have saved them</Button>
                </div>
            ) : (
                <form className="form-stack" onSubmit={submit} key={setup ? 'code' : enabled ? 'on' : 'off'}>
                    {setup ? (
                        <>
                            <QrCode text={setup.uri} label="QR code for your authenticator app" />
                            <div className="notice"><span className="muted">Can&apos;t scan it? Type this key instead.</span><br /><strong className="mono break-all">{setup.secret}</strong><br /><a className="link" href={setup.uri}>Open in an app on this device</a></div>
                            <Input icon={KeyRound} name="code" label="Six-digit code" autoComplete="one-time-code" inputMode="numeric" autoFocus required />
                        </>
                    ) : enabled || pageData.needs_password ? <PasswordInput label="Your password" required /> : null}
                    {enabled && !setup ? <Button type="submit" value="codes" variant="secondary" loading={busy} full>Get new recovery codes</Button> : null}
                    {enabled && pageData.required ? null : <Button type="submit" value="main" variant={enabled ? 'danger' : 'primary'} loading={busy} full>{setup ? 'Turn on' : enabled ? 'Turn off' : 'Set up'}</Button>}
                    {pageData.blocked && !enabled ? null : <a className="link text-center" href="/">Back to the portal</a>}
                </form>
            )}
            {pageData.blocked && !enabled ? (
                <form className="mt-4 text-center" method="post" action="/logout">
                    <input type="hidden" name="_token" value={csrf} />
                    <button className="link" type="submit">Sign out</button>
                </form>
            ) : null}
        </AuthLayout>
    );
}

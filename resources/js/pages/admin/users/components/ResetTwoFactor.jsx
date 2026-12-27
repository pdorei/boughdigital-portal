import React, { useState } from 'react';
import { resetUserTwoFactor } from '@/api/users';
import PasswordInput from '@/components/forms/PasswordInput';
import Button from '@/components/ui/Button';
import Modal from '@/components/ui/Modal';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';

/** For someone who lost both their phone and their recovery codes. */
export default function ResetTwoFactor({ user, onReset }) {
    const [open, setOpen] = useState(false);
    const { busy, feedback, run } = useAction();

    async function submit(event) {
        event.preventDefault();
        const password = new FormData(event.currentTarget).get('password');
        const response = await run(() => resetUserTwoFactor(user.id, password), 'Two-factor sign-in was reset.');
        if (response) {
            setOpen(false);
            onReset(response.data);
        }
    }

    return (
        <>
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            {user.can?.reset_two_factor ? <Button variant="danger" onClick={() => setOpen(true)}>Reset two-factor</Button> : null}
            {open ? (
                <Modal title={`Reset two-factor for ${user.name}?`} description="First make sure this request really comes from them, for example by phone. Their app and recovery codes stop working." onClose={() => setOpen(false)} busy={busy}>
                    <form className="form-stack" onSubmit={submit}>
                        <PasswordInput label="Your own password" required />
                        <div className="inline-actions action-group-end">
                            <Button variant="secondary" onClick={() => setOpen(false)} disabled={busy}>Cancel</Button>
                            <Button type="submit" variant="danger" loading={busy}>Reset two-factor</Button>
                        </div>
                    </form>
                </Modal>
            ) : null}
        </>
    );
}

import React from 'react';
import Button from '@/components/ui/Button';
import { useAuth } from '@/hooks/useAuth';
import { useWorkspace } from '@/hooks/useWorkspace';
import AuthLayout from '@/layouts/AuthLayout';

/** The link is used by this button, not by opening the page, so a mail scanner cannot use it up. */
export default function MagicLinkConfirm() {
    const { csrf } = useAuth();
    const { pageData } = useWorkspace();

    return (
        <AuthLayout title="Sign in to your portal" subtitle="Press the button to finish signing in. The link works once.">
            <form className="form-stack" method="post" action="/client-login/confirm">
                <input type="hidden" name="_token" value={csrf} />
                <input type="hidden" name="token" value={pageData.token} />
                <Button type="submit" full>Sign in</Button>
            </form>
        </AuthLayout>
    );
}

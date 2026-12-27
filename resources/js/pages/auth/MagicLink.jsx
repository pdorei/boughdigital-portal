import React from 'react';
import { Mail } from 'lucide-react';
import Input from '@/components/forms/Input';
import Button from '@/components/ui/Button';
import { useAuth } from '@/hooks/useAuth';
import AuthLayout from '@/layouts/AuthLayout';

export default function MagicLink() {
    const { csrf, errors, old } = useAuth();

    return (
        <AuthLayout title="Client sign-in" subtitle="Enter your email and we will send a link that signs you in. No password needed.">
            <form className="form-stack" method="post" action="/client-login">
                <input type="hidden" name="_token" value={csrf} />
                <Input icon={Mail} name="email" type="email" label="Email" defaultValue={old.email || ''} autoComplete="email" error={errors.email?.[0]} required />
                <Button type="submit" full>Send sign-in link</Button>
                <a className="link text-center" href="/login">Sign in with a password</a>
            </form>
        </AuthLayout>
    );
}

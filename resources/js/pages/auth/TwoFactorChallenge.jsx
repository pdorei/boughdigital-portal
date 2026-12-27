import React from 'react';
import { KeyRound } from 'lucide-react';
import Input from '@/components/forms/Input';
import Button from '@/components/ui/Button';
import { useAuth } from '@/hooks/useAuth';
import AuthLayout from '@/layouts/AuthLayout';

export default function TwoFactorChallenge() {
    const { csrf, errors } = useAuth();

    return (
        <AuthLayout title="Enter your code" subtitle="Open your authenticator app and type the six-digit code. A recovery code also works.">
            <form className="form-stack" method="post" action="/two-factor-challenge">
                <input type="hidden" name="_token" value={csrf} />
                <Input icon={KeyRound} name="code" label="Code" autoComplete="one-time-code" autoFocus error={errors.code?.[0]} required />
                <Button type="submit" full>Continue</Button>
                <a className="link text-center" href="/login">Back to login</a>
            </form>
        </AuthLayout>
    );
}

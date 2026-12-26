import React from 'react';
import { LogOut } from 'lucide-react';
import WorkspaceSwitcher from '@/components/layout/WorkspaceSwitcher';
import Button from '@/components/ui/Button';
import { useAuth } from '@/hooks/useAuth';
import { useWorkspace } from '@/hooks/useWorkspace';

/** Shell without navigation, for roles that cannot open the internal workspace. */
export default function MinimalLayout({ title, children }) {
    const { csrf } = useAuth();
    const { workspaceName } = useWorkspace();

    return (
        <div className="min-h-screen bg-slate-50">
            <header className="border-b border-slate-200 bg-white">
                <div className="mx-auto flex max-w-3xl items-center justify-between gap-3 px-5 py-4">
                    <WorkspaceSwitcher />
                    <form method="post" action="/logout">
                        <input type="hidden" name="_token" value={csrf} />
                        <Button type="submit" variant="secondary" icon={LogOut}>Sign out</Button>
                    </form>
                </div>
            </header>
            <main className="mx-auto max-w-3xl px-5 py-10">
                <p className="muted text-sm">{workspaceName}</p>
                <h1 className="mb-6 text-2xl font-bold">{title}</h1>
                {children}
            </main>
        </div>
    );
}

import React, { useEffect, useState } from 'react';
import { Check, ChevronsUpDown } from 'lucide-react';
import { useAuth } from '@/hooks/useAuth';
import { useWorkspace } from '@/hooks/useWorkspace';
import Modal from '@/components/ui/Modal';
import WorkspaceAvatar from '@/components/ui/WorkspaceAvatar';

function Identity({ item, compact }) {
    return <>
        <WorkspaceAvatar id={item.id} name={item.name} logoUrl={item.logo_url} />
        <span className={compact ? 'hidden min-w-0 text-left md:block' : 'min-w-0 text-left'}>
            <strong className="block truncate">{item.name}</strong>
            <span className="muted block text-xs">{item.role}</span>
        </span>
    </>;
}

export default function WorkspaceSwitcher({ chooser = false }) {
    const { user, csrf } = useAuth();
    const { workspace } = useWorkspace();
    const [open, setOpen] = useState(false);
    const items = user?.memberships || [];
    const current = items.find(item => item.id === workspace?.id);

    useEffect(() => {
        function refresh(event) {
            if (event.persisted) window.location.reload();
        }
        window.addEventListener('pageshow', refresh);
        return () => window.removeEventListener('pageshow', refresh);
    }, []);

    const links = <nav aria-label="Workspaces" className="max-h-[65vh] overflow-auto">
        {items.map(item => <a className="menu-link gap-3" key={item.id} href={`/${item.slug}/dashboard`} aria-current={item === current ? 'true' : undefined}>
            <Identity item={item} />
            {item === current && <Check className="ml-auto shrink-0" size={18} />}
        </a>)}
    </nav>;

    if (chooser) return <main className="mx-auto mt-16 max-w-md p-5">
        <h1 className="mb-4 text-xl font-bold">Choose a workspace</h1>
        <div className="rounded-lg border border-slate-200 bg-white p-2 shadow-sm">{links}</div>
        <form method="post" action="/logout" className="mt-4">
            <input type="hidden" name="_token" value={csrf} />
            <button className="btn btn-secondary">Sign out</button>
        </form>
    </main>;
    if (!current) return null;
    return <>
        <button className="btn btn-secondary max-w-56" aria-label={`Switch workspace, ${current.name}, ${current.role}`} onClick={() => setOpen(true)}>
            <Identity item={current} compact /><ChevronsUpDown className="shrink-0" size={15} />
        </button>
        {open && <Modal title="Choose a workspace" onClose={() => setOpen(false)}>{links}</Modal>}
    </>;
}

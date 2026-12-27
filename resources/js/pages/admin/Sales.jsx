import React, { useMemo, useState } from 'react';
import { BriefcaseBusiness } from 'lucide-react';
import Select from '@/components/forms/Select';
import EmptyState from '@/components/ui/EmptyState';
import { WorkspaceContext } from '@/context/WorkspaceContext';
import { useWorkspace } from '@/hooks/useWorkspace';
import SalesPage from '@/pages/sales/Index';

const REMEMBERED = 'admin-sales-workspace';

/**
 * The Sales section of one workspace, opened from the platform menu. It is the
 * same page the workspace uses, with that workspace's API and checks.
 */
export default function AdminSales() {
    const context = useWorkspace();
    const workspaces = context.pageData.sales_workspaces || [];
    const [slug, setSlug] = useState(() => remembered(workspaces));
    const workspace = workspaces.find((item) => item.slug === slug) || workspaces[0];

    const scoped = useMemo(() => (workspace ? {
        ...context,
        workspace,
        workspaceName: workspace.name,
        workspaceSlug: workspace.slug,
        datePreferences: workspace.date_preferences,
    } : null), [context, workspace]);

    if (!workspace) {
        return <EmptyState icon={BriefcaseBusiness} title="No active workspace" copy="Sales works inside a workspace. Create or activate one first." />;
    }

    function choose(event) {
        setSlug(event.target.value);
        remember(event.target.value);
    }

    // The key starts the page afresh, so nothing of one workspace stays on screen in another.
    return (
        <WorkspaceContext.Provider value={scoped}>
            <SalesPage
                key={workspace.slug}
                action={<Select className="w-full sm:w-64" name="sales_workspace" label="Workspace" value={workspace.slug} onChange={choose} options={workspaces.map((item) => ({ value: item.slug, label: item.name }))} />}
            />
        </WorkspaceContext.Provider>
    );
}

/** A link may name the workspace (?workspace=slug); otherwise the last choice in this browser tab. */
function remembered(workspaces) {
    const known = (slug) => workspaces.some((item) => item.slug === slug);
    const asked = new URLSearchParams(window.location.search).get('workspace');
    if (known(asked)) {
        store(asked);

        return asked;
    }
    try {
        const saved = window.sessionStorage.getItem(REMEMBERED);

        return known(saved) ? saved : null;
    } catch {
        return null;
    }
}

/** The address follows the choice, so a reload or a shared link opens the same workspace. */
function remember(slug) {
    store(slug);
    const url = new URL(window.location.href);
    url.searchParams.set('workspace', slug);
    window.history.replaceState(null, '', url);
}

function store(slug) {
    try {
        window.sessionStorage.setItem(REMEMBERED, slug);
    } catch {
        // Storage can be blocked; the choice then lasts for this page only.
    }
}

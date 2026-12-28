import React, { useEffect, useMemo, useState } from 'react';
import { BriefcaseBusiness } from 'lucide-react';
import Select from '@/components/forms/Select';
import EmptyState from '@/components/ui/EmptyState';
import { WorkspaceContext } from '@/context/WorkspaceContext';
import { readChosenWorkspace, storeChosenWorkspace } from '@/hooks/useChosenWorkspace';
import { useWorkspace } from '@/hooks/useWorkspace';

/**
 * A page of one workspace, opened from the platform menu. It is the same page
 * the workspace uses, with that workspace's API, links and checks. All pages
 * opened this way share one chosen workspace.
 */
function ChosenWorkspace({ page: Page }) {
    const context = useWorkspace();
    const workspaces = context.pageData.workspaces || [];
    const [slug, setSlug] = useState(() => firstChoice(workspaces));
    const workspace = workspaces.find((item) => item.slug === slug) || workspaces[0];

    const scoped = useMemo(() => (workspace ? {
        ...context,
        workspace,
        workspaceName: workspace.name,
        workspaceSlug: workspace.slug,
        datePreferences: workspace.date_preferences,
    } : null), [context, workspace]);

    useEffect(() => { if (workspace) storeChosenWorkspace(workspace); }, [workspace]);

    if (!workspace) {
        return <EmptyState icon={BriefcaseBusiness} title="No active workspace" copy="This page works inside a workspace. Create or activate one first." />;
    }

    function choose(event) {
        startAddress(event.target.value);
        setSlug(event.target.value);
    }

    // The key starts the page afresh, so nothing of one workspace stays on screen in another.
    return (
        <WorkspaceContext.Provider value={scoped}>
            <Page
                key={workspace.slug}
                base={`/${workspace.slug}`}
                action={<Select className="w-full sm:w-64" name="chosen_workspace" label="Workspace" value={workspace.slug} onChange={choose} options={workspaces.map((item) => ({ value: item.slug, label: item.name }))} />}
            />
        </WorkspaceContext.Provider>
    );
}

/** Makes a platform page of a workspace page that takes `base` and `action`. */
export function inChosenWorkspace(page) {
    return function PlatformPage() {
        return <ChosenWorkspace page={page} />;
    };
}

/** A link may name the workspace (?workspace=slug); otherwise the last choice in this browser tab. */
function firstChoice(workspaces) {
    const asked = new URLSearchParams(window.location.search).get('workspace');

    return [asked, readChosenWorkspace()?.slug].find((slug) => workspaces.some((item) => item.slug === slug)) || null;
}

/** The address names the new workspace and keeps the open section. Filters, such as a client, belong to the old one. */
function startAddress(slug) {
    const url = new URL(window.location.href);
    const tab = url.searchParams.get('tab');
    url.search = '';
    if (tab) url.searchParams.set('tab', tab);
    url.searchParams.set('workspace', slug);
    window.history.replaceState(null, '', url);
}

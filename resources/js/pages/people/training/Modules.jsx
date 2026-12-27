import React, { useState } from 'react';
import { BadgeCheck, GraduationCap, Pencil, Play, Plus, Sparkles } from 'lucide-react';
import { getModule, getModules, verifyModule } from '@/api/people';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import EmptyState from '@/components/ui/EmptyState';
import Resource from '@/components/ui/Resource';
import RowActions from '@/components/ui/RowActions';
import Table from '@/components/ui/Table';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { usePermissions } from '@/hooks/usePermissions';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';
import DraftModule, { FORMATS } from '@/pages/people/training/DraftModule';
import ModuleEditor from '@/pages/people/training/ModuleEditor';
import ModuleViewer from '@/pages/people/training/ModuleViewer';
import { optionLabel } from '@/utils/options';

export default function Modules() {
    const { can } = usePermissions();
    const { workspaceSlug } = useWorkspace();
    const { feedback, notify, run } = useAction();
    const resource = useResource(() => getModules(workspaceSlug));
    const [modal, setModal] = useState(null);
    const manages = can('people.training.manage');

    async function open(type, id) {
        const response = await run(() => getModule(workspaceSlug, id));
        if (response) setModal({ type, module: response.data });
    }

    async function verify(id) {
        if (await run(() => verifyModule(workspaceSlug, id), 'Module verified.')) resource.reload();
    }

    return (
        <div className="form-stack">
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            {manages ? <div className="inline-actions action-group-end"><Button icon={Sparkles} variant="secondary" onClick={() => setModal({ type: 'draft' })}>Draft with Claude</Button><Button icon={Plus} variant="accent" onClick={() => setModal({ type: 'edit', module: null })}>Add module</Button></div> : null}
            <Resource resource={resource} label="Loading training">
                {(modules) => (modules.length ? (
                    <Table rows={modules} rowKey={(module) => module.id} columns={[
                        { key: 'title', label: 'Module', render: (module) => <><button className="client-link link-button" type="button" onClick={() => open('view', module.id)}>{module.title}</button><span className="cell-sub">{module.has_quiz ? 'With a quiz' : 'No quiz'}</span></> },
                        { key: 'format', label: 'Format', render: (module) => <Badge>{optionLabel(FORMATS, module.format)}</Badge> },
                        { key: 'progress', label: 'Your progress', render: (module) => <><Badge status={module.completed ? 'done' : module.progress ? 'in_progress' : 'default'}>{module.completed ? 'Completed' : module.progress ? `${module.progress}%` : 'Not started'}</Badge>{module.best_score !== null ? <span className="cell-sub">Best score {module.best_score}%</span> : null}</> },
                        ...(manages ? [{ key: 'published', label: 'Status', render: (module) => <><Badge status={module.published ? 'published' : 'draft'}>{module.published ? 'Published' : 'Draft'}</Badge><span className="cell-sub">{module.verified ? 'Verified' : 'Not verified'}</span></> }] : []),
                        { key: 'actions', label: 'Actions', render: (module) => <RowActions label={`Open actions for ${module.title}`} actions={[
                            { label: 'Open', icon: Play, onClick: () => open('view', module.id) },
                            manages ? { label: 'Edit', icon: Pencil, onClick: () => open('edit', module.id) } : null,
                            manages && can('team.manage') && !module.verified ? { label: 'Mark as verified', icon: BadgeCheck, onClick: () => verify(module.id) } : null,
                        ]} /> },
                    ]} />
                ) : <EmptyState icon={GraduationCap} title="No training yet" copy={manages ? 'Add the first module.' : 'Modules appear here once they are published.'} />)}
            </Resource>
            {modal?.type === 'view' ? <ModuleViewer module={modal.module} onClose={() => { setModal(null); resource.reload(); }} /> : null}
            {modal?.type === 'draft' ? <DraftModule onClose={() => setModal(null)} onDrafted={(module) => { resource.reload(); setModal({ type: 'edit', module }); }} /> : null}
            {modal?.type === 'edit' ? <ModuleEditor module={modal.module} onClose={() => setModal(null)} onSaved={() => { setModal(null); notify('Module saved.'); resource.reload(); }} /> : null}
        </div>
    );
}

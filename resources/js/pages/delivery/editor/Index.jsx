import React, { useState } from 'react';
import { getPiece } from '@/api/delivery';
import PageHeader from '@/components/layout/PageHeader';
import Resource from '@/components/ui/Resource';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';
import EditorWorkspace from '@/pages/delivery/editor/EditorWorkspace';

export default function Editor({ base }) {
    const { pageData, workspaceSlug } = useWorkspace();
    const resource = useResource(() => getPiece(workspaceSlug, pageData.article_id));
    // Loading the latest version replaces the whole editor, including text that could not be saved.
    const [version, setVersion] = useState(0);

    async function loadLatest() {
        await resource.reload();
        setVersion((current) => current + 1);
    }

    return (
        <div className="page-stack">
            {resource.data ? null : <PageHeader eyebrow="Editor" title="Loading piece" />}
            <Resource resource={resource} label="Loading piece">
                {(piece) => <EditorWorkspace key={version} piece={piece} setPiece={resource.setData} reload={resource.reload} loadLatest={loadLatest} base={base} />}
            </Resource>
        </div>
    );
}

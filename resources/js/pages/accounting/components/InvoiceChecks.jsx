import React from 'react';
import { CircleCheck, TriangleAlert } from 'lucide-react';
import { getInvoiceChecks } from '@/api/money';
import Modal from '@/components/ui/Modal';
import Resource from '@/components/ui/Resource';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';

export default function InvoiceChecks({ onClose }) {
    const { workspaceSlug } = useWorkspace();
    const resource = useResource(() => getInvoiceChecks(workspaceSlug));

    return (
        <Modal title="Invoice checks" description="What to look at before invoices go out. Nothing is changed." onClose={onClose}>
            <Resource resource={resource} label="Checking invoices">
                {(checks) => <ul className="list">{checks.map((check) => <li className="list-row list-row-fixed" key={check.text}><span>{check.text}</span>{check.ok ? <CircleCheck size={18} className="change-up" aria-label="Fine" /> : <TriangleAlert size={18} className="change-down" aria-label="Look at this" />}</li>)}</ul>}
            </Resource>
        </Modal>
    );
}

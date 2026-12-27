import React from 'react';
import { getInvoiceDetails, saveInvoiceDetails } from '@/api/money';
import FormModal from '@/components/forms/FormModal';
import DetailList from '@/components/ui/DetailList';
import Modal from '@/components/ui/Modal';
import Resource from '@/components/ui/Resource';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';

const FIELDS = [
    { name: 'business_name', label: 'Business name', maxLength: 200 },
    { name: 'business_number', label: 'Business number, such as an ABN', maxLength: 60 },
    { name: 'address', label: 'Postal address', type: 'textarea', rows: 3, maxLength: 300 },
    { name: 'bank_details', label: 'Bank details', type: 'textarea', rows: 4, maxLength: 600 },
    { name: 'payment_note', label: 'Note at the bottom', type: 'textarea', rows: 3, maxLength: 600 },
];

/** What every invoice says about the business. An issued invoice keeps the details it was issued with. */
export default function InvoiceDetails({ onClose, onSaved }) {
    const { workspaceSlug } = useWorkspace();
    const resource = useResource(() => getInvoiceDetails(workspaceSlug));
    const details = resource.data;
    if (details?.can_change) {
        return <FormModal title="Invoice details" description="These appear on new invoices. Invoices that were issued keep their details." fields={FIELDS.map((field) => ({ ...field, value: details[field.name] }))} onClose={onClose} onSubmit={async (values) => { await saveInvoiceDetails(workspaceSlug, values); onSaved(); }} />;
    }

    return (
        <Modal title="Invoice details" description="Only somebody who approves payments can change these." onClose={onClose}>
            <Resource resource={resource} label="Loading invoice details">{(data) => <DetailList single items={FIELDS.map(({ name, label }) => ({ label, value: data[name] || 'Not set' }))} />}</Resource>
        </Modal>
    );
}

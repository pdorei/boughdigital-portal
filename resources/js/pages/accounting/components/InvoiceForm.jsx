import React, { useState } from 'react';
import { CalendarDays, Hash, Plus, Trash2 } from 'lucide-react';
import { saveInvoice } from '@/api/money';
import Checkbox from '@/components/forms/Checkbox';
import FormModal from '@/components/forms/FormModal';
import Input from '@/components/forms/Input';
import Select from '@/components/forms/Select';
import Textarea from '@/components/forms/Textarea';
import Button from '@/components/ui/Button';
import { useWorkspace } from '@/hooks/useWorkspace';

const blank = () => ({ key: Math.random(), description: '', quantity: '1', unit_price: '' });

/** The preview is a guide; the server works out the amounts again. */
export default function InvoiceForm({ invoice, clients, currencies, onClose, onSaved }) {
    const { workspaceSlug } = useWorkspace();
    const [lines, setLines] = useState(() => (invoice ? invoice.lines.map((line) => ({ ...line, key: Math.random() })) : [blank()]));
    const [head, setHead] = useState({ client_id: invoice?.client.id || '', currency: invoice?.currency || 'AUD', gst: invoice?.gst ?? true, bill_to: invoice?.bill_to || '' });
    const set = (next) => setHead({ ...head, ...next });
    const agreed = clients.find((client) => String(client.value) === String(head.client_id))?.currency;
    const change = (key, next) => setLines(lines.map((line) => (line.key === key ? { ...line, ...next } : line)));
    const subtotal = lines.reduce((sum, line) => sum + (Number(line.quantity) || 0) * (Number(line.unit_price) || 0), 0);

    return (
        <FormModal
            title={invoice ? 'Edit invoice' : 'New invoice'}
            description="It is saved as a draft. Its exchange rate is fixed when it is issued. It is due seven days after the invoice date."
            wide
            fields={[
                { name: 'issue_date', label: 'Invoice date', type: 'date', icon: CalendarDays, value: invoice?.issue_date || new Date().toLocaleDateString('en-CA'), required: true },
            ]}
            submitLabel="Save draft"
            onClose={onClose}
            onSubmit={async (values) => {
                await saveInvoice(workspaceSlug, { ...values, ...head, client_id: head.client_id || null, bill_to: head.bill_to || null, lines: lines.map(({ description, quantity, unit_price, article_id = null }) => ({ description, quantity, unit_price, article_id })) }, invoice?.id);
                onSaved();
            }}
        >
            <div className="form-row">
                <Select label="Client" value={head.client_id} onChange={(event) => {
                    const client = clients.find((item) => String(item.value) === event.target.value);
                    // Everything agreed with this client before is filled in; it can still be changed.
                    set({ client_id: event.target.value, bill_to: client?.bill_to || '', ...(client?.currency ? { currency: client.currency, gst: client.currency === 'AUD' } : {}) });
                }} options={[{ value: '', label: 'Choose a client' }, ...clients]} />
                <Select label="Currency" value={head.currency} onChange={(event) => set({ currency: event.target.value })} options={agreed ? currencies.filter((currency) => currency.value === agreed || currency.value === head.currency) : currencies} />
            </div>
            <Checkbox checked={head.gst} onChange={(event) => set({ gst: event.target.checked })}>Add 10% GST</Checkbox>
            <Textarea label="Client address on the invoice" rows={3} maxLength={500} value={head.bill_to} onChange={(event) => set({ bill_to: event.target.value })} />
            <h3 className="card-title">Lines</h3>
            {lines.map((line, index) => (
                <div className="invoice-line" key={line.key}>
                    <Input label="Description" value={line.description} onChange={(event) => change(line.key, { description: event.target.value })} required />
                    <Input icon={Hash} label="Quantity" type="number" min="0.01" step="0.01" value={line.quantity} onChange={(event) => change(line.key, { quantity: event.target.value })} required />
                    <Input icon={Hash} label="Price" type="number" step="0.01" value={line.unit_price} onChange={(event) => change(line.key, { unit_price: event.target.value })} required />
                    <button className="icon-btn" type="button" aria-label={`Remove line ${index + 1}`} disabled={lines.length === 1} onClick={() => setLines(lines.filter((other) => other.key !== line.key))}><Trash2 size={17} /></button>
                </div>
            ))}
            <div className="between-row"><Button icon={Plus} variant="secondary" onClick={() => setLines([...lines, blank()])}>Add line</Button><span>Subtotal <strong>{Number(subtotal).toLocaleString('en-AU', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}</strong></span></div>
        </FormModal>
    );
}

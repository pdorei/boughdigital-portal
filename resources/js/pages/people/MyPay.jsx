import React, { useState } from 'react';
import { CalendarDays, CircleDollarSign, FileText, Upload } from 'lucide-react';
import { getOwnPay, uploadOwnInvoice, writerInvoiceUrl } from '@/api/money';
import Input from '@/components/forms/Input';
import FormModal from '@/components/forms/FormModal';
import PageHeader from '@/components/layout/PageHeader';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import Card from '@/components/ui/Card';
import Resource from '@/components/ui/Resource';
import StatsGrid from '@/components/ui/StatsGrid';
import Toast from '@/components/ui/Toast';
import { useAction } from '@/hooks/useAction';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { usePermissions } from '@/hooks/usePermissions';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';
import PayLines from '@/pages/accounting/components/PayLines';
import { formatMoney } from '@/utils/money';

export default function MyPay() {
    const { can } = usePermissions();
    const { workspaceName, workspaceSlug } = useWorkspace();
    const { formatDateTime } = useDateFormatter();
    const { feedback, notify } = useAction();
    const [month, setMonth] = useState('');
    const [uploading, setUploading] = useState(false);
    const resource = useResource(() => getOwnPay(workspaceSlug, month), [month]);

    return (
        <div className="page-stack">
            <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
            <PageHeader eyebrow={workspaceName} title="My pay" description="Pieces the client approved in the month, and your invoice for them." />
            <Resource resource={resource} label="Loading your pay">
                {(pay) => (
                    <>
                        <div className="filter-bar">
                            <Input icon={CalendarDays} type="month" label="Month" value={month || pay.month} onChange={(event) => event.target.value && setMonth(event.target.value)} />
                            {can('money.own_pay.submit') && pay.invoice?.status !== 'approved' ? <Button icon={Upload} variant="accent" onClick={() => setUploading(true)}>{pay.invoice ? 'Replace invoice' : 'Upload invoice'}</Button> : null}
                        </div>
                        <StatsGrid stats={[
                            { label: 'Calculated pay', value: formatMoney(pay.total), trend: `${pay.lines.length} approved pieces`, icon: CircleDollarSign, variant: 'emerald' },
                            { label: 'Your invoice', value: pay.invoice ? formatMoney(pay.invoice.amount) : 'Not uploaded', trend: pay.invoice?.status_label, icon: FileText, variant: 'blue' },
                        ]} />
                        {pay.missing_rates ? <p className="notice notice-warning">{pay.missing_rates} pieces have no rate yet, so the total is too low. Ask your Team Leader.</p> : null}
                        <Card title="Pieces" padded><PayLines lines={pay.lines} /></Card>
                        {pay.invoice ? (
                            <Card title="Your invoice" action={<Badge status={pay.invoice.status}>{pay.invoice.status_label}</Badge>} padded>
                                <a className="link" href={writerInvoiceUrl(workspaceSlug, pay.invoice.id)}>{pay.invoice.file}</a>
                                <ul className="list">{pay.invoice.events.map((event) => <li className="list-row" key={`${event.action}-${event.at}`}><span><strong className="capitalize">{event.action}</strong>{event.note ? <span className="cell-sub">{event.note}</span> : null}</span><span className="muted">{formatDateTime(event.at)}</span></li>)}</ul>
                            </Card>
                        ) : null}
                        {uploading ? (
                            <FormModal title="Upload your invoice" description={`For ${pay.month}. The calculated pay is ${formatMoney(pay.total)}.`} fields={[{ name: 'amount', label: 'Invoice total (AUD)', type: 'number', min: 0, step: '0.01', icon: CircleDollarSign, value: pay.total, required: true }, { name: 'file', label: 'File', type: 'file', icon: FileText, accept: '.pdf,.doc,.docx,.png,.jpg,.jpeg', required: true }]} submitLabel="Upload" onClose={() => setUploading(false)} onSubmit={async (values) => {
                                const form = new FormData();
                                form.set('amount', values.amount);
                                form.set('file', values.file);
                                const response = await uploadOwnInvoice(workspaceSlug, pay.month, form);
                                resource.setData(response.data);
                                setUploading(false);
                                notify('Invoice uploaded.');
                            }} />
                        ) : null}
                    </>
                )}
            </Resource>
        </div>
    );
}

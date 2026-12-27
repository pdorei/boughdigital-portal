import React, { useState } from 'react';
import { BellRing, CircleDollarSign, Eye, FileText, Hash, KeyRound, Mail, Pencil, Phone, Plus, Trash2, User } from 'lucide-react';
import { chaseAccess, deleteAccess, deleteContact, deleteTypePrice, getClientOptions, getClientProfile, makeQuestionnaireDocument, revealAccess, saveAccess, saveBackground, saveContact, saveQuestionnaire, saveTerms, saveTypePrice } from '@/api/clientProfile';
import FormModal from '@/components/forms/FormModal';
import QuestionnaireModal from '@/components/forms/QuestionnaireModal';
import Badge from '@/components/ui/Badge';
import Button from '@/components/ui/Button';
import Card from '@/components/ui/Card';
import DetailList from '@/components/ui/DetailList';
import Modal from '@/components/ui/Modal';
import Resource from '@/components/ui/Resource';
import RowActions from '@/components/ui/RowActions';
import Table from '@/components/ui/Table';
import Toast from '@/components/ui/Toast';
import SalesHistory from '@/pages/clients/components/profile/SalesHistory';
import { useAction } from '@/hooks/useAction';
import { useResource } from '@/hooks/useResource';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney } from '@/utils/money';
import { optionLabel } from '@/utils/options';

const amount = (name, label, value, step = '0.01') => ({ name, label, value, type: 'number', min: 0, step, icon: CircleDollarSign, half: true });

const answered = (sections) => sections.flatMap((section) => section.questions).filter((row) => row.answer?.length);

/** Contacts, terms, offer rate and logins. The server leaves out each part this person may not see. */
export default function ClientProfile({ client }) {
    const { options: lists, workspaceSlug } = useWorkspace();
    const { busy, feedback, notify, run } = useAction();
    const resource = useResource(() => getClientProfile(workspaceSlug, client.id));
    const choices = useResource(() => getClientOptions(workspaceSlug));
    const [modal, setModal] = useState(null);
    const options = choices.data || {};

    async function save(action, message) {
        const response = await action();
        resource.setData(response.data);
        setModal(null);
        notify(message);
    }

    async function remove(action, message) {
        const response = await run(action, message);
        if (response) resource.setData(response.data);
    }

    async function reveal(row) {
        const response = await run(() => revealAccess(workspaceSlug, client.id, row.id));
        if (response) setModal({ type: 'login', row, login: response.data });
    }

    return (
        <Resource resource={resource} label="Loading profile">
            {(profile) => {
                const { can, commercial, offer } = profile;
                const money = (value, digits) => (value === null || value === undefined ? 'Not set' : formatMoney(value, commercial.currency, digits));

                return (
                    <div className="page-stack">
                        <Toast message={feedback.message} tone={feedback.tone} stamp={feedback} />
                        {profile.background ? (
                            <Card title="Background and priorities" flat action={can.background ? <Button icon={Pencil} variant="secondary" onClick={() => setModal({ type: 'background' })}>Edit background</Button> : null}>
                                <p className="muted text-sm">For our team only. The client never sees this.</p>
                                {profile.background.some((row) => row.text) ? <DetailList single items={profile.background.filter((row) => row.text).map((row) => ({ label: row.label, value: <span className="preserve-lines">{row.text}</span>, block: true }))} /> : <p className="muted">Nothing written yet.</p>}
                            </Card>
                        ) : null}
                        {profile.questionnaire ? (
                            <Card title="Questions about the business" flat action={(
                                <span className="inline-actions">
                                    {answered(profile.questionnaire).length ? <Button icon={FileText} variant="secondary" disabled={busy} onClick={() => run(() => makeQuestionnaireDocument(workspaceSlug, client.id), 'Content immersion document saved under Documents.')}>Make document</Button> : null}
                                    <Button icon={Pencil} variant="secondary" onClick={() => setModal({ type: 'questionnaire' })}>Answer questions</Button>
                                </span>
                            )}>
                                <p className="muted text-sm">Used for the content immersion document and as background for briefs. The client can answer too when client uploads are on.</p>
                                {answered(profile.questionnaire).length ? <DetailList single items={answered(profile.questionnaire).map((row) => ({ label: row.question, value: <span className="preserve-lines">{Array.isArray(row.answer) ? row.answer.join(', ') : row.answer}</span>, block: true }))} /> : <p className="muted">No answers yet.</p>}
                            </Card>
                        ) : null}
                        {profile.contacts ? (
                            <Card title="Contacts" flat action={can.update ? <Button icon={Plus} variant="secondary" onClick={() => setModal({ type: 'contact', row: {} })}>Add contact</Button> : null}>
                                {profile.contacts.length ? (
                                    <Table rows={profile.contacts} rowKey={(row) => row.id} columns={[
                                        { key: 'name', label: 'Name', render: (row) => <><strong>{row.name}</strong>{row.role ? <span className="cell-sub">{row.role}</span> : null}</> },
                                        { key: 'email', label: 'Email', cellClassName: 'cell-break', render: (row) => row.email || '—' },
                                        { key: 'phone', label: 'Phone', render: (row) => row.phone || '—' },
                                        ...(can.update ? [{ key: 'actions', label: 'Actions', render: (row) => <RowActions label={`Open actions for ${row.name}`} actions={[
                                            { label: 'Edit', icon: Pencil, onClick: () => setModal({ type: 'contact', row }) },
                                            { label: 'Delete', icon: Trash2, variant: 'danger', confirm: { title: `Delete ${row.name}?`, description: 'The contact is removed from this client.', confirmLabel: 'Delete contact' }, onClick: () => remove(() => deleteContact(workspaceSlug, client.id, row.id), 'Contact deleted.') },
                                        ]} /> }] : []),
                                    ]} />
                                ) : <p className="muted">No contacts yet.</p>}
                            </Card>
                        ) : null}
                        {can.terms_view ? (
                            <Card title="Terms" flat action={can.terms_update ? <Button icon={Pencil} variant="secondary" disabled={!choices.data} onClick={() => setModal({ type: 'terms' })}>Edit terms</Button> : null}>
                                {commercial ? (
                                    <DetailList items={[
                                        { label: 'Billing', value: optionLabel(options.billing_models, commercial.billing_model) },
                                        { label: 'Monthly fee', value: money(commercial.retainer_fee) },
                                        { label: 'Price a piece', value: money(commercial.piece_price) },
                                        { label: 'Price a word', value: money(commercial.word_price, 4) },
                                        { label: 'Margin', value: `${Number(commercial.margin_percent)}%` },
                                        { label: 'Value of an enquiry', value: money(commercial.enquiry_value) },
                                    ]} />
                                ) : <p className="muted">No terms recorded yet.</p>}
                            </Card>
                        ) : null}
                        {can.terms_view && commercial ? (
                            <Card title="Prices by content type" flat action={can.terms_update ? <Button icon={Plus} variant="secondary" onClick={() => setModal({ type: 'price', row: {} })}>Add price</Button> : null}>
                                {profile.type_prices.length ? (
                                    <Table rows={profile.type_prices} rowKey={(row) => row.type} columns={[
                                        { key: 'label', label: 'Type', render: (row) => <strong>{row.label}</strong> },
                                        { key: 'piece_price', label: 'A piece', render: (row) => (row.piece_price === null ? '—' : money(row.piece_price)) },
                                        { key: 'word_price', label: 'A word', render: (row) => (row.word_price === null ? '—' : money(row.word_price, 4)) },
                                        ...(can.terms_update ? [{ key: 'actions', label: 'Actions', render: (row) => <RowActions label={`Open actions for ${row.label}`} actions={[
                                            { label: 'Edit', icon: Pencil, onClick: () => setModal({ type: 'price', row }) },
                                            { label: 'Delete', icon: Trash2, variant: 'danger', confirm: { title: `Delete the price for ${row.label}?`, description: 'The general price of this client counts again. Earlier invoices do not change.', confirmLabel: 'Delete price' }, onClick: () => remove(() => deleteTypePrice(workspaceSlug, client.id, row.type), 'Price deleted.') },
                                        ]} /> }] : []),
                                    ]} />
                                ) : <p className="muted">Every type uses the general price.</p>}
                            </Card>
                        ) : null}
                        {offer ? (
                            <Card title="Writer offer" flat>
                                <DetailList items={[
                                    { label: 'A word', value: offer.per_word === null ? 'Not set' : formatMoney(offer.per_word, offer.currency, 4) },
                                    { label: 'A piece', value: offer.per_piece === null ? 'Not set' : formatMoney(offer.per_piece, offer.currency) },
                                    ...offer.types.map((row) => ({ label: row.label, value: [row.per_piece !== null && `${formatMoney(row.per_piece, offer.currency)} a piece`, row.per_word !== null && `${formatMoney(row.per_word, offer.currency, 4)} a word`].filter(Boolean).join(', ') })),
                                ]} />
                            </Card>
                        ) : null}
                        {profile.access ? (
                            <Card title="Access" flat action={can.access_update ? <Button icon={Plus} variant="secondary" disabled={!choices.data} onClick={() => setModal({ type: 'access', row: {} })}>Add access</Button> : null}>
                                {profile.access.length ? (
                                    <Table rows={profile.access} rowKey={(row) => row.id} columns={[
                                        { key: 'service', label: 'Service', render: (row) => <><strong>{row.service}</strong>{row.account_id ? <span className="cell-sub break-all">Account ID: {row.account_id}</span> : null}{row.notes ? <span className="cell-sub preserve-lines">{row.notes}</span> : null}</> },
                                        { key: 'status', label: 'Status', render: (row) => <Badge status={row.status}>{optionLabel(options.access_statuses, row.status)}</Badge> },
                                        { key: 'login', label: 'Login', render: (row) => (row.has_login ? 'Stored' : '—') },
                                        { key: 'actions', label: 'Actions', render: (row) => <RowActions label={`Open actions for ${row.service}`} actions={[
                                            row.has_login && can.access_reveal ? { label: 'Show login', icon: Eye, confirm: { title: `Show the ${row.service} login?`, description: 'The activity log records that you opened it.', confirmLabel: 'Show login' }, onClick: () => reveal(row) } : null,
                                            row.status === 'requested' && can.access_chase ? { label: 'Write a reminder', icon: BellRing, onClick: () => run(() => chaseAccess(workspaceSlug, client.id, row.id), 'The reminder is in the outbox for approval.') } : null,
                                            can.access_update ? { label: 'Edit', icon: Pencil, onClick: () => setModal({ type: 'access', row }) } : null,
                                            can.access_update ? { label: 'Delete', icon: Trash2, variant: 'danger', confirm: { title: `Delete ${row.service}?`, description: 'The stored login is deleted and cannot be restored.', confirmLabel: 'Delete access' }, onClick: () => remove(() => deleteAccess(workspaceSlug, client.id, row.id), 'Access deleted.') } : null,
                                        ]} /> },
                                    ]} />
                                ) : <p className="muted">No access details yet.</p>}
                            </Card>
                        ) : null}
                        {can.history ? <SalesHistory client={client} /> : null}
                        {!profile.contacts && !can.terms_view && !offer && !profile.access ? <p className="muted">There is nothing here for your role.</p> : null}
                        {modal?.type === 'questionnaire' ? <QuestionnaireModal sections={profile.questionnaire} description="The client sees only the answers they gave themselves. Keep internal notes under Background." onClose={() => setModal(null)} onSave={(values) => save(() => saveQuestionnaire(workspaceSlug, client.id, values), 'Answers saved.')} /> : null}
                        {modal?.type === 'background' ? (
                            <FormModal title="Background and priorities" description="For our team only. The client never sees this." wide fields={profile.background.map((row) => ({ name: row.key, label: row.label, type: 'textarea', rows: 3, maxLength: 5000, value: row.text }))} onClose={() => setModal(null)} onSubmit={(values) => save(() => saveBackground(workspaceSlug, client.id, values), 'Background saved.')} />
                        ) : null}
                        {modal?.type === 'contact' ? (
                            <FormModal title={modal.row.id ? 'Edit contact' : 'Add contact'} fields={[
                                { name: 'name', label: 'Name', icon: User, value: modal.row.name, required: true, half: true }, { name: 'role', label: 'Role', icon: User, value: modal.row.role, half: true },
                                { name: 'email', label: 'Email', type: 'email', icon: Mail, value: modal.row.email, half: true }, { name: 'phone', label: 'Phone', icon: Phone, value: modal.row.phone, half: true },
                            ]} onClose={() => setModal(null)} onSubmit={(values) => save(() => saveContact(workspaceSlug, client.id, values, modal.row.id), 'Contact saved.')} />
                        ) : null}
                        {modal?.type === 'terms' ? (
                            <FormModal title="Client terms" description="Writers and Team Leaders never see prices or the margin. Team Leaders see the writer offer worked out from them." fields={[
                                { name: 'billing_model', label: 'Billing', type: 'select', value: commercial?.billing_model, options: options.billing_models, half: true }, { name: 'currency', label: 'Currency', type: 'select', value: commercial?.currency || 'AUD', options: options.currencies, half: true },
                                amount('retainer_fee', 'Monthly fee', commercial?.retainer_fee), amount('piece_price', 'Price a piece', commercial?.piece_price),
                                amount('word_price', 'Price a word', commercial?.word_price, '0.0001'), { ...amount('margin_percent', 'Margin (%)', commercial?.margin_percent ?? profile.standard_margin), max: 100 },
                                amount('enquiry_value', 'Value of an enquiry', commercial?.enquiry_value),
                            ]} onClose={() => setModal(null)} onSubmit={(values) => save(() => saveTerms(workspaceSlug, client.id, values), 'Terms saved.')} />
                        ) : null}
                        {modal?.type === 'price' ? (
                            <FormModal title={modal.row.type ? `Price for ${modal.row.label}` : 'Add a price'} description="Used for this type instead of the general price, on invoices and for the writer offer. Fill in one of the two." fields={[
                                modal.row.type ? null : { name: 'type', label: 'Content type', type: 'select', options: lists.content_types.filter((type) => type.is_active !== false && !profile.type_prices.some((row) => row.type === type.value)) },
                                amount('piece_price', 'Price a piece', modal.row.piece_price), amount('word_price', 'Price a word', modal.row.word_price, '0.0001'),
                            ]} onClose={() => setModal(null)} onSubmit={({ type, ...values }) => save(() => saveTypePrice(workspaceSlug, client.id, modal.row.type || type, values), 'Price saved.')} />
                        ) : null}
                        {modal?.type === 'access' ? (
                            <FormModal title={modal.row.id ? `Edit ${modal.row.service}` : 'Add access'} description={modal.row.has_login ? 'A login is stored. Leave the login and password empty to keep it.' : 'Logins are stored encrypted.'} fields={[
                                { name: 'service', label: 'Service', icon: KeyRound, value: modal.row.service, required: true, half: true, list: 'access-services', placeholder: 'Google Ads, HubSpot CRM' }, { name: 'status', label: 'Status', type: 'select', value: modal.row.status, options: options.access_statuses, half: true },
                                { name: 'account_id', label: 'Account or customer ID', icon: Hash, value: modal.row.account_id, maxLength: 120, hint: 'Shown as normal text, for example the Google Ads customer ID.' },
                                { name: 'login', label: 'Login', icon: User, autoComplete: 'off', half: true }, { name: 'secret', label: 'Password or token', type: 'password', icon: KeyRound, autoComplete: 'new-password', half: true },
                                { name: 'notes', label: 'Notes', type: 'textarea', rows: 3, value: modal.row.notes, hint: 'Shown as normal text. Never write a password here.' },
                            ]} onClose={() => setModal(null)} onSubmit={(values) => save(() => saveAccess(workspaceSlug, client.id, values, modal.row.id), 'Access saved.')}>
                                <datalist id="access-services">{(options.access_services || []).map((service) => <option key={service} value={service} />)}</datalist>
                            </FormModal>
                        ) : null}
                        {modal?.type === 'login' ? <Modal title={`${modal.row.service} login`} onClose={() => setModal(null)}><DetailList single items={[{ label: 'Login', value: modal.login.login || 'Not set' }, { label: 'Password', value: <span className="mono break-all">{modal.login.secret || 'Not set'}</span> }]} /></Modal> : null}
                    </div>
                );
            }}
        </Resource>
    );
}

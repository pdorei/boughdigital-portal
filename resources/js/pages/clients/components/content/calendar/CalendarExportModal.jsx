import React, { useState } from 'react';
import { Download, ExternalLink, Sheet } from 'lucide-react';
import { calendarFileUrl, exportCalendarToGoogle } from '@/api/content';
import Select from '@/components/forms/Select';
import Button from '@/components/ui/Button';
import ErrorState from '@/components/ui/ErrorState';
import Modal from '@/components/ui/Modal';
import { usePermissions } from '@/hooks/usePermissions';
import { useWorkspace } from '@/hooks/useWorkspace';

/** The calendar as Excel, CSV or a new Google Sheet, with the filters of the page. */
export default function CalendarExportModal({ client, filters, onClose }) {
    const { can } = usePermissions();
    const { options, workspaceSlug } = useWorkspace();
    const [layout, setLayout] = useState(options.calendar_layouts?.[0]?.value);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState(null);
    const [url, setUrl] = useState(null);
    const file = (format) => calendarFileUrl(workspaceSlug, client.id, { ...filters, layout, format });

    async function toGoogle() {
        setBusy(true);
        setError(null);
        try {
            const chosen = Object.fromEntries(Object.entries(filters).filter(([, value]) => value !== ''));
            setUrl((await exportCalendarToGoogle(workspaceSlug, client.id, { ...chosen, layout })).data.url);
        } catch (failure) {
            setError(failure.message);
        }
        setBusy(false);
    }

    return (
        <Modal title="Export the calendar" description="The filters of the page also apply to the export." onClose={onClose} busy={busy}>
            <div className="form-stack">
                {error ? <ErrorState title="No sheet was made" copy={error} /> : null}
                <Select label="Columns" value={layout} onChange={(event) => setLayout(event.target.value)} options={options.calendar_layouts || []} />
                <div className="inline-actions">
                    <Button icon={Download} href={file('xlsx')}>Download Excel</Button>
                    <Button icon={Download} variant="secondary" href={file('csv')}>Download CSV</Button>
                    {can('operations.documents.link') ? <Button icon={Sheet} variant="secondary" loading={busy} onClick={toGoogle}>New Google Sheet</Button> : null}
                </div>
                {url ? <p>The sheet is ready and linked under Documents. <a className="link" href={url} target="_blank" rel="noopener noreferrer">Open the sheet <ExternalLink size={14} aria-hidden="true" /></a></p> : null}
            </div>
        </Modal>
    );
}

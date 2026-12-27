import React, { useState } from 'react';
import Button from '@/components/ui/Button';
import Table from '@/components/ui/Table';

const PAGE = 25;

/** A table for reports: 25 rows first, then 25 more at a time. */
export default function MoreTable({ rows, empty, ...table }) {
    const [shown, setShown] = useState(PAGE);
    if (!rows.length) return <p className="muted">{empty}</p>;

    return (
        <>
            <Table rows={rows.slice(0, shown)} {...table} />
            {rows.length > shown ? <div className="show-more"><Button variant="secondary" onClick={() => setShown(shown + PAGE)}>Show more ({rows.length - shown} left)</Button></div> : null}
        </>
    );
}

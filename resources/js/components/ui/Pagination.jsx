import React from 'react';
import Button from '@/components/ui/Button';

export default function Pagination({ meta, onPageChange }) {
    if (!meta || meta.total === 0) {
        return null;
    }

    // While a new page or filter loads, app.css dims the rows beside this element.
    return (
        <nav className={`pagination-row${meta.refreshing ? ' is-refreshing' : ''}`} aria-busy={meta.refreshing || undefined} aria-label="Pagination">
            <span className="muted text-sm">{meta.from}–{meta.to} of {meta.total}</span>
            {meta.last_page > 1 ? (
                <div className="pagination-actions">
                    <Button variant="secondary" disabled={meta.refreshing || meta.current_page <= 1} onClick={() => onPageChange(meta.current_page - 1)}>Previous</Button>
                    <Button variant="secondary" disabled={meta.refreshing || meta.current_page >= meta.last_page} onClick={() => onPageChange(meta.current_page + 1)}>Next</Button>
                </div>
            ) : null}
        </nav>
    );
}

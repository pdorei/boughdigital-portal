import React from 'react';
import Table from '@/components/ui/Table';
import { formatNumber } from '@/utils/formatNumber';
import { formatMoney } from '@/utils/money';

export default function PayLines({ lines }) {
    if (!lines.length) return <p className="muted">No approved pieces in this month.</p>;

    return (
        <Table rows={lines.map((line, index) => ({ ...line, index }))} rowKey={(line) => line.index} columns={[
            { key: 'title', label: 'Piece', render: (line) => <><strong>{line.title}</strong><span className="cell-sub">{line.client}</span></> },
            { key: 'billable', label: 'Paid words', render: (line) => <>{formatNumber(line.billable)}{line.capped ? <span className="cell-sub">Capped at the brief. Written: {formatNumber(line.words)}</span> : null}</> },
            { key: 'rate', label: 'Rate', render: (line) => (line.rate === null ? 'No rate' : `${formatMoney(line.rate, 'AUD', line.rate_type === 'per_piece' ? 2 : 4)} ${line.rate_type === 'per_piece' ? 'a piece' : 'a word'}`) },
            { key: 'amount', label: 'Amount', cellClassName: 'cell-nowrap', render: (line) => formatMoney(line.amount) },
        ]} />
    );
}

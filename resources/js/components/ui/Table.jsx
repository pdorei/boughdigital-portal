import React from 'react';

/**
 * highlightKey: the rowKey of a row that was just created or updated; it gets
 * a short highlight (see useRowHighlight).
 */
export default function Table({ columns, rows, rowKey, highlightKey = null }) {
    return (
        <div className="table-wrap">
            <table className="data-table">
                <thead>
                    <tr>
                        {columns.map((column) => <th key={column.key} className={column.key === 'actions' ? 'table-actions-heading' : undefined}>{column.label}</th>)}
                    </tr>
                </thead>
                <tbody>
                    {rows.map((row) => {
                        const key = rowKey(row);

                        return (
                            <tr key={key} className={highlightKey !== null && highlightKey === key ? 'row-highlight' : undefined}>
                                {columns.map((column) => (
                                    <td key={column.key} className={[column.key === 'actions' ? 'table-actions-cell' : null, column.cellClassName].filter(Boolean).join(' ') || undefined}>
                                        {column.render ? column.render(row) : row[column.key]}
                                    </td>
                                ))}
                            </tr>
                        );
                    })}
                </tbody>
            </table>
        </div>
    );
}

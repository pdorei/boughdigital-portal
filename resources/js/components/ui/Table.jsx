import React from 'react';

/**
 * Data table. When its container is too narrow for the columns, each row
 * becomes a record card (see "Tables" in app.css): the first column is the
 * card title, the others are label/value lines and the actions menu sits in
 * the corner. The explicit roles keep table semantics in that layout.
 *
 * cellClassName: "cell-nowrap" for dates and short codes, "cell-break" for
 * emails, URLs and other long unbroken values.
 *
 * wide: switch to cards earlier (below 940px instead of 620px); the default for
 * tables with more than six columns.
 *
 * highlightKey: the rowKey of a row that was just created or updated; it gets
 * a short highlight (see useRowHighlight).
 *
 * rowClassName: (row) => a class for the row, such as "row-attention".
 */
export default function Table({ columns, rows, rowKey, highlightKey = null, rowClassName = null, wide = columns.length > 6 }) {
    const cellClass = (column) => [column.key === 'actions' ? 'table-actions-cell' : null, column.cellClassName].filter(Boolean).join(' ') || undefined;

    return (
        <div className={`table-wrap${wide ? ' is-wide' : ''}`}>
            <table className="data-table" role="table">
                <thead role="rowgroup">
                    <tr role="row">
                        {columns.map((column) => <th key={column.key} role="columnheader" scope="col" className={column.key === 'actions' ? 'table-actions-heading' : undefined}>{column.label}</th>)}
                    </tr>
                </thead>
                <tbody role="rowgroup">
                    {rows.map((row) => {
                        const key = rowKey(row);

                        return (
                            <tr key={key} role="row" className={[highlightKey !== null && highlightKey === key ? 'row-highlight' : null, rowClassName?.(row)].filter(Boolean).join(' ') || undefined}>
                                {columns.map((column, index) => (
                                    <td
                                        key={column.key}
                                        role="cell"
                                        className={cellClass(column)}
                                        data-label={index > 0 && column.key !== 'actions' && typeof column.label === 'string' ? column.label : undefined}
                                    >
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

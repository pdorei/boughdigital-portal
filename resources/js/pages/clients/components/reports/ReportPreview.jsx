import React from 'react';
import Card from '@/components/ui/Card';
import RichText from '@/components/ui/RichText';
import Table from '@/components/ui/Table';

function Block({ block }) {
    if (block.type === 'heading') return block.level === 2 ? <h3>{block.text}</h3> : <h4>{block.text}</h4>;
    if (block.type !== 'table') return <RichText text={block.type === 'list' ? block.items.map((item) => `- ${item}`).join('\n') : block.text} />;
    const [head, ...rows] = block.rows;

    return <Table rows={rows.map((cells, index) => ({ index, cells }))} rowKey={(row) => row.index} columns={head.map((label, column) => ({ key: String(column), label, cellClassName: 'cell-break', render: (row) => row.cells[column] }))} />;
}

/** The report as it will be saved. */
export default function ReportPreview({ report }) {
    return (
        <Card title={report.title} padded>
            {report.empty.length ? <p className="muted">Nothing to show for: {report.empty.join(', ')}.</p> : null}
            <div className="page-stack">{report.blocks.map((block, index) => <Block key={index} block={block} />)}</div>
        </Card>
    );
}

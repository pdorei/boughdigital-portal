import React from 'react';
import EmptyState from '@/components/ui/EmptyState';
import Badge from '@/components/ui/Badge';
import Modal from '@/components/ui/Modal';
import Resource from '@/components/ui/Resource';
import { useDateFormatter } from '@/hooks/useDateFormatter';
import { useResource } from '@/hooks/useResource';

/** The last changes, tests and problems of one connection. */
export default function ConnectionHistory({ title, load, onClose }) {
    const { formatDateTime } = useDateFormatter();
    const history = useResource(load);

    return (
        <Modal title={`History of ${title}`} onClose={onClose} wide>
            <Resource resource={history} label="Loading history">
                {(rows) => (rows.length ? (
                    <ul className="list">
                        {rows.map((row, index) => (
                            <li className="list-row" key={`${row.at}-${index}`}>
                                <span>
                                    <strong>{row.what}</strong>
                                    <span className="cell-sub">{formatDateTime(row.at)}{row.who ? ` by ${row.who}` : ''}</span>
                                    {row.message ? <span className="cell-sub">{row.message}</span> : null}
                                </span>
                                {row.ok === null ? null : <Badge status={row.ok ? 'connected' : 'error'}>{row.ok ? 'Works' : 'Problem'}</Badge>}
                            </li>
                        ))}
                    </ul>
                ) : <EmptyState title="Nothing yet" copy="Changes, tests and problems appear here." />)}
            </Resource>
        </Modal>
    );
}

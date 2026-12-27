import React from 'react';
import { getUpworkMode } from '@/api/upwork';
import { useResource } from '@/hooks/useResource';

const TITLES = { test: 'Test data', disconnected: 'Not connected', problem: 'Upwork cannot be used' };

/** On every Upwork page: says when what you see is not the real, connected account. */
export default function ModeNotice() {
    const { data, error } = useResource(getUpworkMode);

    if (error) return <div className="notice notice-warning" role="status">The portal could not check whether Upwork is connected. {error}</div>;
    if (!data || data.mode === 'live') return null;

    return (
        <div className={`notice notice-${data.mode === 'problem' ? 'error' : 'warning'}`} role="status">
            <strong>{TITLES[data.mode]}.</strong> {data.text} <a className="strong-link" href="/admin/connections">Open Connections</a>
        </div>
    );
}

import React from 'react';
import { DatabaseZap } from 'lucide-react';
import Button from '@/components/ui/Button';
import '@/../css/admin-database.css';

/**
 * Admin dashboard notice when deployed code has migrations the database hasn't run.
 */
export default function PendingMigrationsBanner({ count }) {
    if (!count) {
        return null;
    }

    return (
        <div className="db-banner" role="status">
            <DatabaseZap size={18} aria-hidden="true" />
            <p>
                The database is {count} {count === 1 ? 'update' : 'updates'} behind the code, so some pages may not work until {count === 1 ? 'it has' : 'they have'} run.
            </p>
            <Button href="/admin/database">Open Database</Button>
        </div>
    );
}

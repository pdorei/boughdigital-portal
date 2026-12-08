import { jsonBody, request } from '@/api/client';

export function getDatabaseStatus() {
    return request('/admin/api/database');
}

export function runPendingMigrations(revision) {
    return request('/admin/api/database/migrate', jsonBody('POST', { revision, deployment_confirmed: true }));
}

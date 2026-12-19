import { jsonBody, request } from '@/api/client';

export function getDatabaseStatus() {
    return request('/admin/api/database');
}

/**
 * @param {{ pending: string[], revision: string, confirm: boolean, deployment_confirmed: boolean }} data
 */
export function runPendingMigrations(data) {
    return request('/admin/api/database/migrate', jsonBody('POST', data));
}

export function rollbackLastBatch(confirmation) {
    return request('/admin/api/database/rollback', jsonBody('POST', { confirmation }));
}

export function rollbackMigration(migration, confirmation) {
    return request('/admin/api/database/rollback-migration', jsonBody('POST', { migration, confirmation }));
}

export function runSeeder(seeder) {
    return request('/admin/api/database/seed', jsonBody('POST', { seeder }));
}

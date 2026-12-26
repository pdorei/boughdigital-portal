import { request, jsonBody } from '@/api/client';

export const fetchRole = role => request('/admin/api/roles/' + role);
export const saveRole = (role, revision, permissions) =>
    request('/admin/api/roles/' + role, jsonBody('PUT', { revision, permissions }));
export const resetRole = (role, revision) =>
    request('/admin/api/roles/' + role + '/reset', jsonBody('POST', { revision }));

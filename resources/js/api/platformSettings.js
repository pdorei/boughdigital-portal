import { jsonBody, request } from '@/api/client';

// Platform connections return configured flags only; keys and tokens never reach the browser.
export function getConnections() {
    return request('/admin/api/connections');
}

export function updateClaudeConnection(data) {
    return request('/admin/api/connections/anthropic', jsonBody('PATCH', data));
}

export function disconnectConnection(provider) {
    return request(`/admin/api/connections/${provider}/disconnect`, { method: 'POST' });
}

// The two Claude tasks (discovery, apply). The token is write-only: a blank one keeps the saved token.
export function saveUpworkTask(task, data) {
    return request(`/admin/api/connections/upwork/tasks/${task}`, jsonBody('PUT', data));
}

export function clearUpworkTask(task) {
    return request(`/admin/api/connections/upwork/tasks/${task}`, { method: 'DELETE' });
}

// Fires the task with a test payload (no run or proposal). The answer says ok or the exact failure.
export function testUpworkTask(task) {
    return request(`/admin/api/connections/upwork/tasks/${task}/test`, { method: 'POST' });
}

// The response carries the new token once; it is never returned again.
export function createUpworkMcpToken() {
    return request('/admin/api/connections/upwork/mcp-tokens', { method: 'POST' });
}

export function revokeUpworkMcpToken(id) {
    return request(`/admin/api/connections/upwork/mcp-tokens/${id}`, { method: 'DELETE' });
}

export function getUpworkSettings() {
    return request('/admin/api/settings/upwork');
}

export function updateUpworkSettings(data) {
    return request('/admin/api/settings/upwork', jsonBody('PATCH', data));
}

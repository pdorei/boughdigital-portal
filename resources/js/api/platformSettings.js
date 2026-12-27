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

// One small read-only Upwork call; the answer says ok or the exact failure.
export function testUpworkConnection() {
    return request('/admin/api/connections/upwork/test', { method: 'POST' });
}

// Asks Upwork which permissions the key has (at most four small read-only calls).
export function checkUpworkPermissions() {
    return request('/admin/api/connections/upwork/permissions', { method: 'POST' });
}

export const UPWORK_CONNECT_URL = '/admin/upwork/oauth/connect';

export function getUpworkSettings() {
    return request('/admin/api/settings/upwork');
}

export function updateUpworkSettings(data) {
    return request('/admin/api/settings/upwork', jsonBody('PATCH', data));
}

// The Upwork API key (client ID and secret). A blank secret keeps the saved one; nothing is ever returned.
export function updateUpworkApp(data) {
    return request('/admin/api/connections/upwork/app', jsonBody('PATCH', data));
}

// Runs the schema-check lock now (one counted Upwork call).
export function checkUpworkSchema() {
    return request('/admin/api/connections/upwork/schema-check', { method: 'POST' });
}

// Google, Xero, WhatsApp and Google Places. A blank secret keeps the saved one.
export function saveServiceConnection(provider, data) {
    return request(`/admin/api/connections/${provider}`, jsonBody('PATCH', data));
}

// One small harmless question; the answer says ok or what to do.
export function testConnection(provider) {
    return request(`/admin/api/connections/${provider}/test`, { method: 'POST' });
}

export function retryConnection(provider) {
    return request(`/admin/api/connections/${provider}/sync`, { method: 'POST' });
}

export function getConnectionHistory(provider) {
    return request(`/admin/api/connections/${provider}/history`);
}

export const serviceConnectUrl = (provider) => `/admin/connections/${provider}/connect`;

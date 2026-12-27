import { jsonBody, request } from '@/api/client';

const base = '/admin/api/operations';

export const getPrompts = () => request(`${base}/prompts`);
export const savePrompt = (key, data) => request(`${base}/prompts/${key}`, jsonBody('PUT', data));
export const verifyPrompt = (key) => request(`${base}/prompts/${key}/verify`, jsonBody('POST', {}));
export const restorePrompt = (key, version) => request(`${base}/prompts/${key}/versions/${version}/restore`, jsonBody('POST', {}));
export const getRates = () => request(`${base}/rates`);
export const saveRate = (data) => request(`${base}/rates`, jsonBody('POST', data));
export const getServices = () => request(`${base}/services`);
export const getRetention = () => request('/admin/api/retention');
export const saveRetention = (provider, data) => request(`/admin/api/retention/${provider}`, jsonBody('PUT', data));
export const previewRetention = (provider) => request(`/admin/api/retention/${provider}/preview`, jsonBody('POST', {}));
export const removeExpired = (provider) => request(`/admin/api/retention/${provider}/remove`, jsonBody('POST', {}));
export const beginTwoFactor = (password) => request('/two-factor', jsonBody('POST', { password }));
export const confirmTwoFactor = (code) => request('/two-factor/confirm', jsonBody('POST', { code }));
export const renewRecoveryCodes = (password) => request('/two-factor/recovery-codes', jsonBody('POST', { password }));
export const disableTwoFactor = (password) => request('/two-factor', jsonBody('DELETE', { password }));

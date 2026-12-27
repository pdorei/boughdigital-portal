import { jsonBody, request } from '@/api/client';

export const getPortalDefaults = () => request('/admin/api/portal-defaults');
export const savePortalDefaults = (data) => request('/admin/api/portal-defaults', jsonBody('PUT', data));
export const getPortalSender = () => request('/admin/api/portal-sender');
export const savePortalSender = (data) => request('/admin/api/portal-sender', jsonBody('PUT', data));

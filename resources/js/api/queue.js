import { request } from '@/api/client';

export const getQueueHealth = () => request('/admin/api/queue');
export const retryFailedJob = (id) => request(`/admin/api/queue/failed/${id}/retry`, { method: 'POST' });
export const forgetFailedJob = (id) => request(`/admin/api/queue/failed/${id}`, { method: 'DELETE' });

import { jsonBody, queryString, workspaceRequest } from '@/api/client';

export function getTasks(workspaceSlug, params = {}) {
    return workspaceRequest(workspaceSlug, `/tasks${queryString(params)}`);
}

export function getTask(workspaceSlug, taskId) {
    return workspaceRequest(workspaceSlug, `/tasks/${taskId}`);
}

export function createTask(workspaceSlug, data) {
    return workspaceRequest(workspaceSlug, '/tasks', jsonBody('POST', data));
}

export function updateTask(workspaceSlug, taskId, data) {
    return workspaceRequest(workspaceSlug, `/tasks/${taskId}`, jsonBody('PATCH', data));
}

export function updateTaskStatus(workspaceSlug, taskId, status) {
    return workspaceRequest(workspaceSlug, `/tasks/${taskId}/status`, jsonBody('PATCH', { status }));
}

export const getTimeEntries = (slug, params) => workspaceRequest(slug, `/time-entries${queryString(params)}`);
export const getTimeTotals = (slug, params) => workspaceRequest(slug, `/time-totals${queryString(params)}`);
export const logTime = (slug, taskId, data) => workspaceRequest(slug, `/tasks/${taskId}/time`, jsonBody('POST', data));
export const updateTime = (slug, id, data) => workspaceRequest(slug, `/time-entries/${id}`, jsonBody('PATCH', data));
export const deleteTime = (slug, id) => workspaceRequest(slug, `/time-entries/${id}`, { method: 'DELETE' });
export const getTaskCategories = (slug) => workspaceRequest(slug, '/task-categories');
export const saveTaskCategory = (slug, data, id = null) => workspaceRequest(slug, `/task-categories${id ? `/${id}` : ''}`, jsonBody(id ? 'PATCH' : 'POST', data));
export const deleteTaskCategory = (slug, id) => workspaceRequest(slug, `/task-categories/${id}`, { method: 'DELETE' });

export function deleteTask(workspaceSlug, taskId) {
    return workspaceRequest(workspaceSlug, `/tasks/${taskId}`, { method: 'DELETE' });
}

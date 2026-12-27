import { jsonBody, queryString, workspaceRequest } from '@/api/client';

export const getProspects = (slug, params) => workspaceRequest(slug, `/links${queryString(params)}`);
export const saveProspect = (slug, data, id = null) => workspaceRequest(slug, `/links${id ? `/${id}` : ''}`, jsonBody(id ? 'PUT' : 'POST', data));
export const deleteProspect = (slug, id) => workspaceRequest(slug, `/links/${id}`, { method: 'DELETE' });
export const addLink = (slug, id, data) => workspaceRequest(slug, `/links/${id}/links`, jsonBody('POST', data));
export const removeLink = (slug, id, link) => workspaceRequest(slug, `/links/${id}/links/${link}`, { method: 'DELETE' });

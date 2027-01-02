import { formBody, jsonBody, queryString, workspaceRequest } from '@/api/client';

export const getMessages = (slug, params) => workspaceRequest(slug, `/inbox${queryString(params)}`);
export const getMessage = (slug, id) => workspaceRequest(slug, `/inbox/${id}`);
export const addMessage = (slug, data) => workspaceRequest(slug, '/inbox', formBody('POST', data));
/** action: confirm, decide, reassign, reply, close or link. */
export const actOnMessage = (slug, id, action, data = {}) => workspaceRequest(slug, `/inbox/${id}/${action}`, data.files?.length ? formBody('POST', data) : jsonBody('POST', data));
export const getOutbox = (slug, params) => workspaceRequest(slug, `/outbox${queryString(params)}`);
export const composeEmail = (slug, data) => workspaceRequest(slug, '/outbox', formBody('POST', data));
export const editEmail = (slug, id, data) => workspaceRequest(slug, `/outbox/${id}`, formBody('PATCH', data));
/** action: approve, hold or send. */
export const actOnEmail = (slug, id, action, data = {}) => workspaceRequest(slug, `/outbox/${id}/${action}`, jsonBody('POST', data));
export const getMessageOwners = (slug) => workspaceRequest(slug, '/inbox-owners');
/** Reads the file of a WhatsApp message again. */
export const fetchMessageFile = (slug, id) => workspaceRequest(slug, `/inbox/${id}/media`, jsonBody('POST', {}));
export const getMessageSettings = (slug) => workspaceRequest(slug, '/message-settings');
export const saveMessageSettings = (slug, data) => workspaceRequest(slug, '/message-settings', jsonBody('PUT', data));
export const getReleases = (slug) => workspaceRequest(slug, '/releases');
/** hash: the content plan as it was read. */
export const decideRelease = (slug, id, approve, note = null, hash = null) => workspaceRequest(slug, `/releases/${id}/decision`, jsonBody('POST', { approve, note, content_hash: hash }));
export const getNotifications = (slug) => workspaceRequest(slug, '/notifications');
export const readNotifications = (slug, id = null) => workspaceRequest(slug, '/notifications/read', jsonBody('POST', id ? { id } : {}));

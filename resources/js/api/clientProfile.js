import { jsonBody, workspaceRequest } from '@/api/client';

const path = (id, rest = '') => `/clients/${id}/profile${rest}`;

export const getClientOptions = (slug) => workspaceRequest(slug, '/client-options');
export const getClientProfile = (slug, id) => workspaceRequest(slug, path(id));
export const getSalesHistory = (slug, id) => workspaceRequest(slug, path(id, '/history'));
export const saveBackground = (slug, id, data) => workspaceRequest(slug, path(id, '/background'), jsonBody('PUT', data));
export const saveQuestionnaire = (slug, id, data) => workspaceRequest(slug, path(id, '/questionnaire'), jsonBody('PUT', data));
export const makeQuestionnaireDocument = (slug, id) => workspaceRequest(slug, path(id, '/questionnaire/document'), jsonBody('POST', {}));
export const saveContact = (slug, id, data, contactId = null) => workspaceRequest(slug, path(id, `/contacts${contactId ? `/${contactId}` : ''}`), jsonBody(contactId ? 'PATCH' : 'POST', data));
export const deleteContact = (slug, id, contactId) => workspaceRequest(slug, path(id, `/contacts/${contactId}`), { method: 'DELETE' });
export const saveTerms = (slug, id, data) => workspaceRequest(slug, path(id, '/terms'), jsonBody('PUT', data));
export const saveTypePrice = (slug, id, type, data) => workspaceRequest(slug, path(id, `/type-prices/${type}`), jsonBody('PUT', data));
export const deleteTypePrice = (slug, id, type) => workspaceRequest(slug, path(id, `/type-prices/${type}`), { method: 'DELETE' });
export const getClientSatisfaction = (slug, id) => workspaceRequest(slug, path(id, '/satisfaction'));
export const saveAccess = (slug, id, data, accessId = null) => workspaceRequest(slug, path(id, `/access${accessId ? `/${accessId}` : ''}`), jsonBody(accessId ? 'PATCH' : 'POST', data));
export const revealAccess = (slug, id, accessId) => workspaceRequest(slug, path(id, `/access/${accessId}/reveal`), jsonBody('POST', {}));
export const deleteAccess = (slug, id, accessId) => workspaceRequest(slug, path(id, `/access/${accessId}`), { method: 'DELETE' });
export const chaseAccess = (slug, id, accessId) => workspaceRequest(slug, path(id, `/access/${accessId}/chase`), jsonBody('POST', {}));
export const followUpClient = (slug, id) => workspaceRequest(slug, path(id, '/follow-up'), jsonBody('POST', {}));
export const proposeToClient = (slug, id) => workspaceRequest(slug, path(id, '/proposal'), jsonBody('POST', {}));
export const addDocumentType = (slug, id, data) => workspaceRequest(slug, path(id, '/checklist'), jsonBody('POST', data));
export const updateDocumentType = (slug, id, typeId, data) => workspaceRequest(slug, path(id, `/checklist/${typeId}`), jsonBody('PUT', data));
export const draftDocument = (slug, id, typeId) => workspaceRequest(slug, path(id, `/checklist/${typeId}/draft`), jsonBody('POST', {}));
export const saveDraftedDocument = (slug, id, typeId, data) => workspaceRequest(slug, path(id, `/checklist/${typeId}/document`), jsonBody('POST', data));
export const verifyDocumentType = (slug, id, typeId) => workspaceRequest(slug, path(id, `/checklist/${typeId}/verify`), jsonBody('POST', {}));
export const getChecklist = (slug, id) => workspaceRequest(slug, path(id, '/checklist'));
export const classifyDocument = (slug, id, documentId, data) => workspaceRequest(slug, path(id, `/documents/${documentId}`), jsonBody('PATCH', data));

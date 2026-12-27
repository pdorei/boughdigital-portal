import { jsonBody, queryString, workspaceRequest } from '@/api/client';

/** The client portal. `clientId` only chooses among the clients the account was given. */
const get = (path) => (slug, clientId) => workspaceRequest(slug, `/portal/${path}${queryString({ client_id: clientId })}`);

export const getOverview = get('overview');
export const getContentPlan = get('content');
export const getClientActionPlan = get('plan');
export const getRequests = get('requests');
export const getAnswers = get('ask');
export const getSurvey = get('survey');
export const getReports = get('reports');
export const getQuestionnaire = get('questionnaire');
export const getContentPiece = (slug, clientId, id) => get(`content/${id}`)(slug, clientId);
export const reportUrl = (slug, clientId, id) => `/${slug}/api/portal/reports/${id}${queryString({ client_id: clientId })}`;

const post = (slug, clientId, path, data) => workspaceRequest(slug, `/portal/${path}${queryString({ client_id: clientId })}`, jsonBody('POST', data));

export const decideOnPiece = (slug, clientId, id, data) => post(slug, clientId, `content/${id}/decision`, data);
export const sendRequest = (slug, clientId, body) => post(slug, clientId, 'requests', { body });
export const sendFile = (slug, clientId, form) => workspaceRequest(slug, `/portal/documents${queryString({ client_id: clientId })}`, { method: 'POST', body: form });
export const answerQuestionnaire = (slug, clientId, data) => workspaceRequest(slug, `/portal/questionnaire${queryString({ client_id: clientId })}`, jsonBody('PUT', data));
/** keyword: { id } for a known one or { keyword } for a new one. */
export const chooseKeyword = (slug, clientId, keyword, follow) => post(slug, clientId, 'keywords', { ...keyword, follow });
export const askQuestion = (slug, clientId, question) => post(slug, clientId, 'ask', { question });
export const answerSurvey = (slug, clientId, data) => post(slug, clientId, 'survey', data);

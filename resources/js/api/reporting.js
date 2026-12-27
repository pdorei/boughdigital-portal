import { jsonBody, workspaceRequest } from '@/api/client';

const client = (id, path) => `/reporting/clients/${id}/${path}`;

export const getAgencyDashboard = (slug) => workspaceRequest(slug, '/reporting/agency');
export const getAiCosts = (slug) => workspaceRequest(slug, '/reporting/ai-costs');
export const getReportingClients = (slug) => workspaceRequest(slug, '/reporting/clients');
export const getPerformance = (slug, id) => workspaceRequest(slug, client(id, 'performance'));
export const findKeywordGap = (slug, id) => workspaceRequest(slug, client(id, 'gap'), { method: 'POST' });
export const importPerformance = (slug, id, form) => workspaceRequest(slug, client(id, 'import'), { method: 'POST', body: form });
export const importMetrics = (slug, id, form) => workspaceRequest(slug, client(id, 'metrics'), { method: 'POST', body: form });
export const trackKeyword = (slug, id, data) => workspaceRequest(slug, client(id, 'keywords'), jsonBody('POST', data));
/** Without a topic: everything the client ranks for. With one: keyword ideas around it. */
export const readSemrush = (slug, id, topic = null) => workspaceRequest(slug, client(id, 'semrush'), jsonBody('POST', { topic }));
export const followKeyword = (slug, id, keywordId, follow) => workspaceRequest(slug, client(id, `keywords/${keywordId}`), jsonBody('PATCH', { follow }));
export const untrackKeyword = (slug, id, keywordId) => workspaceRequest(slug, client(id, `keywords/${keywordId}`), { method: 'DELETE' });
export const getSurveys = (slug) => workspaceRequest(slug, '/reporting/surveys');
export const saveWeights = (slug, weights) => workspaceRequest(slug, '/reporting/weights', jsonBody('PUT', { weights }));
export const sendSurvey = (slug, id) => workspaceRequest(slug, client(id, 'survey'), jsonBody('POST', {}));
export const requestReview = (slug, id) => workspaceRequest(slug, client(id, 'review-request'), jsonBody('POST', {}));
export const addReview = (slug, id, data) => workspaceRequest(slug, client(id, 'reviews'), jsonBody('POST', data));

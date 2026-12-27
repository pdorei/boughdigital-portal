import { jsonBody, queryString, workspaceRequest } from '@/api/client';

const crawls = (id, rest = '') => `/reporting/clients/${id}/crawls${rest}`;
const report = (id, rest = '') => `/reporting/clients/${id}/report${rest}`;

export const getCrawls = (slug, id) => workspaceRequest(slug, crawls(id));
export const uploadCrawl = (slug, id, form) => workspaceRequest(slug, crawls(id), { method: 'POST', body: form });
export const getCrawl = (slug, id, crawlId) => workspaceRequest(slug, crawls(id, `/${crawlId}`));
export const getCrawlPages = (slug, id, crawlId, issue, page) => workspaceRequest(slug, crawls(id, `/${crawlId}/pages${queryString({ issue, page })}`));
export const createCrawlTasks = (slug, id, crawlId, data) => workspaceRequest(slug, crawls(id, `/${crawlId}/tasks`), jsonBody('POST', data));
export const deleteCrawl = (slug, id, crawlId) => workspaceRequest(slug, crawls(id, `/${crawlId}`), { method: 'DELETE' });

export const getReportOptions = (slug, id) => workspaceRequest(slug, report(id));
export const previewReport = (slug, id, data) => workspaceRequest(slug, report(id, '/preview'), jsonBody('POST', data));
export const saveReport = (slug, id, data) => workspaceRequest(slug, report(id), jsonBody('POST', data));

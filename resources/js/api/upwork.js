import { jsonBody, queryString, request } from '@/api/client';

const BASE = '/admin/api/upwork';

export function getUpworkOverview() {
    return request(`${BASE}/overview`);
}

// Whether the pages show the real account, test data or no connection.
export function getUpworkMode() {
    return request(`${BASE}/mode`);
}

export function startUpworkRun() {
    return request(`${BASE}/runs`, { method: 'POST' });
}

export function getUpworkJobs(params = {}) {
    return request(`${BASE}/jobs${queryString(params)}`);
}

export function getUpworkJob(id) {
    return request(`${BASE}/jobs/${id}`);
}

export function reviewUpworkJob(id, decision, reason = null) {
    return request(`${BASE}/jobs/${id}/review`, jsonBody('POST', { decision, reason }));
}

export function sendUpworkJobToReview(id) {
    return request(`${BASE}/jobs/${id}/send-to-review`, { method: 'POST' });
}

export function draftUpworkProposal(id) {
    return request(`${BASE}/jobs/${id}/draft-proposal`, { method: 'POST' });
}

export function getUpworkProposals(params = {}) {
    return request(`${BASE}/proposals${queryString(params)}`);
}

export function getUpworkProposal(id) {
    return request(`${BASE}/proposals/${id}`);
}

export function updateUpworkProposal(id, data) {
    return request(`${BASE}/proposals/${id}`, jsonBody('PATCH', data));
}

export function approveUpworkProposal(id) {
    return request(`${BASE}/proposals/${id}/approve`, { method: 'POST' });
}

export function rejectUpworkProposal(id, reason = null) {
    return request(`${BASE}/proposals/${id}/reject`, jsonBody('POST', { reason }));
}

export function markUpworkProposalSent(id, connectsSpent = null) {
    return request(`${BASE}/proposals/${id}/sent`, jsonBody('POST', { connects_spent: connectsSpent }));
}

// Reads the conversation of a sent proposal. It is shown once and not stored.
export function getUpworkMessages(id) {
    return request(`${BASE}/proposals/${id}/messages`, { method: 'POST' });
}

export function checkUpworkRead(name) {
    return request(`${BASE}/reads/${name}/check`, { method: 'POST' });
}

export function runUpworkRead(name) {
    return request(`${BASE}/reads/${name}`, { method: 'POST' });
}

// Counts the proposal as a lead of the chosen workspace.
export function addUpworkLead(id, workspaceId) {
    return request(`${BASE}/proposals/${id}/lead`, jsonBody('POST', { workspace_id: workspaceId }));
}

// After an unknown send outcome: the person checked Upwork and records what happened.
export function resolveUpworkSubmission(id, sent, connectsSpent = null) {
    return request(`${BASE}/proposals/${id}/resolve-submission`, jsonBody('POST', { sent, connects_spent: sent ? connectsSpent : null }));
}

// Apply step 1: the server checks every gate and returns a single-use token; nothing is sent.
export function requestUpworkApplyToken(id) {
    return request(`${BASE}/proposals/${id}/apply-token`, { method: 'POST' });
}

// Apply step 2: the person confirmed, with the Connects shown on the job. Sends the proposal to Upwork.
export function applyUpworkProposal(id, token, connects) {
    return request(`${BASE}/proposals/${id}/apply`, jsonBody('POST', { token, connects, confirm: true }));
}

export function getUpworkCategories() {
    return request(`${BASE}/categories`);
}

export function createUpworkCategory(data) {
    return request(`${BASE}/categories`, jsonBody('POST', data));
}

export function updateUpworkCategory(id, data) {
    return request(`${BASE}/categories/${id}`, jsonBody('PATCH', data));
}

export function deleteUpworkCategory(id) {
    return request(`${BASE}/categories/${id}`, { method: 'DELETE' });
}

export function previewUpworkCheck({ categoryId = null, compare = false } = {}) {
    return request(`${BASE}/checks/preview${queryString({ category_id: categoryId ?? '', compare: compare ? 1 : '' })}`);
}

export function startUpworkCheck({ categoryId = null, compare = false } = {}) {
    return request(`${BASE}/checks`, jsonBody('POST', { category_id: categoryId, compare }));
}

export function getUpworkCheck(id) {
    return request(`${BASE}/checks/${id}`);
}

export function getUpworkProfile() {
    return request(`${BASE}/profile`);
}

export function updateUpworkProfile(data) {
    return request(`${BASE}/profile`, jsonBody('PATCH', data));
}

function sampleFormData(data, file) {
    const body = new FormData();
    ['title', 'format', 'url', 'result'].forEach((key) => body.append(key, data[key] ?? ''));
    body.append('client_safe', data.client_safe ? '1' : '0');
    // An empty value (sent as null) clears the tags; otherwise one entry per tag.
    if ((data.tags || []).length) {
        data.tags.forEach((tag) => body.append('tags[]', tag));
    } else {
        body.append('tags', '');
    }
    if (file) body.append('file', file);

    return body;
}

export function createUpworkSample(data, file = null) {
    return request(`${BASE}/samples`, { method: 'POST', body: sampleFormData(data, file) });
}

// POST (multipart) so a replacement file can be sent with the details.
export function updateUpworkSample(id, data, file = null) {
    return request(`${BASE}/samples/${id}`, { method: 'POST', body: sampleFormData(data, file) });
}

export function deleteUpworkSample(id) {
    return request(`${BASE}/samples/${id}`, { method: 'DELETE' });
}

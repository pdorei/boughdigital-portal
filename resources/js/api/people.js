import { jsonBody, queryString, workspaceRequest } from '@/api/client';

export const getWriters = (slug) => workspaceRequest(slug, '/people/writers');
export const findWriters = (slug, params) => workspaceRequest(slug, `/people/writers/match${queryString(params)}`);
export const getWriter = (slug, id) => workspaceRequest(slug, `/people/writers/${id}`);
export const updateWriter = (slug, id, data) => workspaceRequest(slug, `/people/writers/${id}`, jsonBody('PATCH', data));
export const getWriterRanking = (slug, params) => workspaceRequest(slug, `/people/writers/ranking${queryString(params)}`);
export const confirmWriterOfMonth = (slug, data) => workspaceRequest(slug, '/people/writers/ranking', jsonBody('POST', data));
export const getWriterReview = (slug, id) => workspaceRequest(slug, `/people/writers/${id}/review`);
export const draftWriterStep = (slug, id, params) => workspaceRequest(slug, `/people/writers/${id}/review/draft${queryString(params)}`);
export const addWriterStep = (slug, id, data) => workspaceRequest(slug, `/people/writers/${id}/review`, jsonBody('POST', data));
export const changeWriterStep = (slug, id, step, data) => workspaceRequest(slug, `/people/writers/${id}/review/${step}`, jsonBody('PATCH', data));
export const markWriterStepSent = (slug, id, step) => workspaceRequest(slug, `/people/writers/${id}/review/${step}/sent`, jsonBody('POST', {}));
export const getOwnProfile = (slug) => workspaceRequest(slug, '/people/me');
export const saveOwnPreferences = (slug, data) => workspaceRequest(slug, '/people/me', jsonBody('PUT', data));
export const getModules = (slug) => workspaceRequest(slug, '/people/training');
export const getModule = (slug, id) => workspaceRequest(slug, `/people/training/${id}`);
export const saveModule = (slug, data, id = null) => workspaceRequest(slug, `/people/training${id ? `/${id}` : ''}`, jsonBody(id ? 'PUT' : 'POST', data));
/** Claude writes an unpublished module; it is checked by a person before anyone else sees it. */
export const draftModule = (slug, data) => workspaceRequest(slug, '/people/training-draft', jsonBody('POST', data));
export const trackModule = (slug, id, slides) => workspaceRequest(slug, `/people/training/${id}/progress`, jsonBody('POST', { slides }));
export const verifyModule = (slug, id) => workspaceRequest(slug, `/people/training/${id}/verify`, jsonBody('POST', {}));
export const submitModule = (slug, id, answers) => workspaceRequest(slug, `/people/training/${id}/submit`, jsonBody('POST', { answers }));
export const getPolicies = (slug) => workspaceRequest(slug, '/people/policies');
/** `file` replaces the current file. A Super Admin publishes at once; anyone else asks for approval. */
export const savePolicy = (slug, { file, ...data }, id = null) => {
    const path = `/people/policies${id ? `/${id}` : ''}`;
    if (!file) return workspaceRequest(slug, path, jsonBody(id ? 'PUT' : 'POST', data));
    const form = new FormData();
    Object.entries(data).forEach(([key, value]) => (Array.isArray(value) ? value.forEach((item) => form.append(`${key}[]`, item)) : form.set(key, value ?? '')));
    form.set('file', file);
    if (id) form.set('_method', 'PUT');

    return workspaceRequest(slug, path, { method: 'POST', body: form });
};
export const confirmPolicy = (slug, id, version) => workspaceRequest(slug, `/people/policies/${id}/confirm`, jsonBody('POST', { version }));
export const decidePolicy = (slug, id, data) => workspaceRequest(slug, `/people/policies/${id}/decision`, jsonBody('POST', data));
export const getNews = (slug, params) => workspaceRequest(slug, `/people/news${queryString(params)}`);
export const pullNews = (slug) => workspaceRequest(slug, '/people/news-pull', jsonBody('POST', {}));
export const addNews = (slug, data) => workspaceRequest(slug, '/people/news', jsonBody('POST', data));
export const removeNews = (slug, id) => workspaceRequest(slug, `/people/news/${id}`, { method: 'DELETE' });
export const addSource = (slug, url) => workspaceRequest(slug, '/people/sources', jsonBody('POST', { url }));
export const removeSource = (slug, id) => workspaceRequest(slug, `/people/sources/${id}`, { method: 'DELETE' });

import { request, workspaceRequest } from '@/api/client';

export function getNavBadges() {
    return request('/admin/api/nav-badges');
}

export const getWorkspaceNavBadges = (slug) => workspaceRequest(slug, '/nav-badges');

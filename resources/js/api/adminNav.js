import { request } from '@/api/client';

export function getNavBadges() {
    return request('/admin/api/nav-badges');
}

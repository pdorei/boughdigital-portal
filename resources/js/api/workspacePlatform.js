import { jsonBody, queryString, request, workspaceRequest } from '@/api/client';

export const getMcpTokens = (slug) => workspaceRequest(slug, '/mcp-tokens');
export const issueMcpToken = (slug, data) => workspaceRequest(slug, '/mcp-tokens', jsonBody('POST', data));
export const revokeMcpToken = (slug, id) => workspaceRequest(slug, `/mcp-tokens/${id}`, jsonBody('DELETE', {}));
export const getAllMcpTokens = () => request('/admin/api/mcp-tokens');
export const revokeAnyMcpToken = (id) => request(`/admin/api/mcp-tokens/${id}`, jsonBody('DELETE', {}));
export const getMcpCalls = (slug, params) => workspaceRequest(slug, `/mcp-tokens/calls${queryString(params)}`);
export const getAllMcpCalls = (params) => request(`/admin/api/mcp-calls${queryString(params)}`);
export const getPlatformServices = (slug) => workspaceRequest(slug, '/platform/services');
export const getPlatformDefaults = (slug) => workspaceRequest(slug, '/platform/defaults');
export const getPlatformRoles = (slug) => workspaceRequest(slug, '/platform/roles');
export const getPlatformPrompts = (slug) => workspaceRequest(slug, '/platform/prompts');

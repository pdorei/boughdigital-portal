<?php

namespace App\Support\Routing;

use App\Models\Article;
use App\Models\Client;
use App\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class IntendedPath
{
    /**
     * Only honour an intended URL inside an area the user can actually open.
     */
    public static function for(Request $request, User $user): string
    {
        $home = HomePath::for($user);
        $intended = $request->session()->pull('url.intended');

        if (! is_string($intended)) {
            return $home;
        }
        $origin = $request->getSchemeAndHttpHost();
        if (str_starts_with($intended, $origin.'/')) {
            $intended = substr($intended, strlen($origin));
        }
        if (! preg_match('~^/([a-z0-9-]+)/[a-zA-Z0-9/_-]+(?:\?[^#]*)?$~D', $intended, $match)
            || str_contains($intended, '\\') || preg_match('/[\x00-\x1f]/', $intended)) {
            return $home;
        }
        if ($user->isSuperAdmin()) {
            return $match[1] === 'admin' ? $intended : $home;
        }
        $workspace = $user->activeWorkspaces()->where('slug', $match[1])->first();
        if (! $workspace) {
            return $home;
        }
        try {
            $route = app('router')->getRoutes()->match(Request::create($intended, 'GET'));
        } catch (HttpExceptionInterface) {
            return $home;
        }
        if (! $route->named('workspace.*') || $route->named('workspace.api.*')) {
            return $home;
        }
        // New feature and client portal pages authorize themselves; opening one is only a convenience.
        if ($route->named('workspace.features.*', 'workspace.portal.*')) {
            return WorkspaceFeatures::canOpen($user, $workspace, (string) $route->defaults['page']) ? $intended : $home;
        }
        if ($user->hasDirectoryAccess($workspace)) {
            if ($route->named('workspace.clients.show')) {
                return $user->grantedClients($workspace->id)->where('clients.slug', $route->parameter('client'))->exists()
                    ? $intended : $home;
            }

            return $route->named('workspace.dashboard', 'workspace.clients') ? $intended : $home;
        }
        if (! $user->hasInternalAccess($workspace)) {
            return $route->named('workspace.dashboard', 'workspace.profile') ? $intended : $home;
        }
        $required = match (explode('/', parse_url($intended, PHP_URL_PATH))[2] ?? '') {
            'team' => 'workspace.members.view','activity' => 'workspace.activity.view','tasks' => 'operations.tasks.view','clients' => 'workspace.clients.view','documents' => 'operations.documents.view','settings' => 'workspace.settings.view',default => null,
        };
        if ($required && ! $user->hasPermission($required, $workspace)) {
            return $home;
        }

        if ($route->named('workspace.clients.create') && ! $user->can('create', [Client::class, $workspace])) {
            return $home;
        }
        if ($route->hasParameter('user') && ! $workspace->memberships()->where('user_id', $route->parameter('user'))->exists()) {
            return $home;
        }
        if ($route->hasParameter('client')) {
            $client = $workspace->clients()->where('slug', $route->parameter('client'))->first();
            if (! $client || ! $user->can($route->named('workspace.clients.edit') ? 'update' : 'view', $client)) {
                return $home;
            }
            if ($route->named('workspace.articles.create') && ! $user->can('create', [Article::class, $client])) {
                return $home;
            }
            if ($route->hasParameter('article')) {
                $article = $client->articles()->find($route->parameter('article'));
                if (! $article || ! $user->can($route->named('workspace.articles.edit') ? 'update' : 'view', $article)) {
                    return $home;
                }
            }
        }

        return $intended;
    }
}

<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Security (SEC-29): admin controllers declare staff permissions in their
 * constructors, almost always as ->only('index'|'create'|'edit'|'destroy').
 * The actions that actually change data (store, update, bulk delete, status
 * toggles, ...) were therefore unprotected: any staff account, whatever its
 * role, could call them.
 *
 * For staff users on non-GET requests, this middleware finds the permission
 * the controller already declares for the corresponding form/delete action
 * and enforces it on the write action:
 *   store / save / add / create*           -> permission of "create"
 *   destroy / *delete* / *remove*          -> permission of "destroy"
 *   any other write (update, status, ...)  -> permission of "edit"
 * Actions the controller already guards are left as they are. Admins and
 * Super Admins are not affected.
 */
class EnforceStaffWritePermissions
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();

        if (!$user || $user->user_type !== 'staff' || $request->isMethodSafe() || $user->hasRole('Super Admin')) {
            return $next($request);
        }

        $route = $request->route();
        $controller = $route ? $route->getController() : null;
        if (!$controller || !method_exists($controller, 'getMiddleware')) {
            return $next($request);
        }

        $method = $route->getActionMethod();
        $declared = collect($controller->getMiddleware())
            ->filter(fn ($entry) => is_string($entry['middleware']) && Str::startsWith($entry['middleware'], 'permission:'));

        if ($declared->isEmpty() || $this->permissionsFor($declared, $method) !== []) {
            return $next($request); // not permission-managed, or already guarded
        }

        $permissions = $this->permissionsFor($declared, $this->sourceAction($method));
        if ($permissions === []) {
            $permissions = $this->permissionsFor($declared, 'edit') ?: $this->permissionsFor($declared, 'index');
        }

        if ($permissions !== [] && !$user->canAny($permissions)) {
            abort(403, translate('You do not have permission to perform this action'));
        }

        return $next($request);
    }

    private function sourceAction(string $method): string
    {
        $name = Str::snake($method);

        if (preg_match('/^(store|save|add|create)/', $name)) {
            return 'create';
        }
        if (preg_match('/(destroy|delete|remove)/', $name)) {
            return 'destroy';
        }

        return 'edit';
    }

    /** Permissions declared for $method, flattened from "permission:a|b" entries. */
    private function permissionsFor($declared, string $method): array
    {
        return $declared
            ->filter(function ($entry) use ($method) {
                $options = $entry['options'] ?? [];
                if (isset($options['only'])) {
                    return in_array($method, (array) $options['only'], true);
                }
                if (isset($options['except'])) {
                    return !in_array($method, (array) $options['except'], true);
                }
                return true;
            })
            ->flatMap(fn ($entry) => explode('|', Str::after($entry['middleware'], 'permission:')))
            ->map(fn ($permission) => trim(explode(',', $permission)[0]))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }
}

<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Exige ao menos uma das permissões informadas: permission:people.edit ou permission:a,b
 */
class RequirePermission
{
    public const DENIED_MESSAGE = 'Você não tem permissão para executar esta ação.';

    public function handle(Request $request, Closure $next, string ...$slugs): Response
    {
        foreach ($slugs as $slug) {
            if ($request->user()?->hasPermission($slug)) {
                return $next($request);
            }
        }

        abort(403, self::DENIED_MESSAGE);
    }
}

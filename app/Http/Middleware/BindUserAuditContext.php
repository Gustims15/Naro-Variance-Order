<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\Audit\AuditContext;
use App\Support\Audit\AuditService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class BindUserAuditContext
{
    public function __construct(private readonly AuditService $audit) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('web');
        abort_unless($user instanceof User, 403);

        return $this->audit->runWithContext(new AuditContext($user->User), fn (): Response => $next($request));
    }
}

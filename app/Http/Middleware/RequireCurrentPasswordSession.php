<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class RequireCurrentPasswordSession extends AuthenticateSession
{
    public function handle(mixed $request, Closure $next): Response
    {
        if (! is_string($request->session()->get('password_hash_web'))) {
            $this->logout($request);
        }

        return parent::handle($request, $next);
    }

    protected function logout(mixed $request): never
    {
        Auth::guard('web')->logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        throw new AuthenticationException('Unauthenticated.', ['web'], route('login'));
    }
}

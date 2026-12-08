<?php

namespace App\Http\Controllers\Auth;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Auth\UserAccountInput;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SessionController extends Controller
{
    public function store(Request $request): RedirectResponse|Response|JsonResponse
    {
        $credentials = $request->validate([
            'nik' => UserAccountInput::identityRules()['nik'],
            'password' => ['bail', 'required', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                if (strlen($value) > 72 || str_contains($value, "\0")) {
                    $fail('Kredensial tidak valid.');
                }
            }],
        ], [
            'nik.required' => 'NIK wajib diisi.',
            'password.required' => 'Password wajib diisi.',
        ]);

        $nik = $credentials['nik'];
        $ip = (string) $request->ip();
        $ipKey = 'login:ip:'.hash('sha256', $ip);
        if (RateLimiter::tooManyAttempts($ipKey, max(1, config('auth.login_limits.ip_attempts')))) {
            return $this->throttled($request, $nik, RateLimiter::availableIn($ipKey));
        }

        $canonicalNik = User::query()->where('Nik', $nik)->value('Nik');
        $credentialKey = 'login:nik:'.hash('sha256', ($canonicalNik ?? Str::lower($nik))."\0".$ip);
        if (RateLimiter::tooManyAttempts($credentialKey, max(1, config('auth.login_limits.credential_attempts')))) {
            return $this->throttled($request, $nik, RateLimiter::availableIn($credentialKey));
        }

        if (! Auth::guard('web')->attempt(['Nik' => $nik, 'IsActive' => true, 'password' => $credentials['password']])) {
            $seconds = max(1, config('auth.login_limits.decay_seconds'));
            RateLimiter::hit($credentialKey, $seconds);
            RateLimiter::hit($ipKey, $seconds);

            throw ValidationException::withMessages(['nik' => 'NIK atau password tidak valid.']);
        }

        RateLimiter::clear($credentialKey);
        $request->session()->regenerate();
        $request->session()->put('password_hash_web', Auth::guard('web')->hashPasswordForCookie($request->user('web')->getAuthPassword()));

        return redirect()->route($this->intendedRoute($request));
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    private function throttled(Request $request, string $nik, int $retryAfter): Response|JsonResponse
    {
        $message = 'Terlalu banyak percobaan masuk. Silakan coba lagi beberapa saat.';

        return ($request->expectsJson()
            ? response()->json(['message' => $message], 429)
            : response()->view('auth.login', ['loginError' => $message, 'nik' => $nik], 429))
            ->header('Retry-After', (string) $retryAfter);
    }

    private function intendedRoute(Request $request): string
    {
        $intended = $request->session()->pull('url.intended');
        if (! is_string($intended)) {
            return 'dashboard';
        }

        $destination = explode('?', $intended, 2)[0];
        $routes = [
            'dashboard' => Permission::ViewDashboard,
            'imports.index' => Permission::ImportOrders,
            'master-cv.index' => Permission::ViewMasterCv,
            'customers.index' => Permission::ManageCustomers,
            'users.index' => Permission::ManageUsers,
            'profile.password' => null,
        ];

        foreach ($routes as $route => $permission) {
            if (($destination === route($route) || $destination === route($route, absolute: false))
                && ($permission === null || $request->user('web')->can($permission->value))) {
                return $route;
            }
        }

        return 'dashboard';
    }
}

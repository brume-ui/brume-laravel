<?php

namespace Brume\Http\Controllers;

use Brume\Facades\Brume;
use Brume\Http\Middleware\Authenticate;
use Brume\Permissions\Permissions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Response;

class AuthController
{
    private const MAX_ATTEMPTS = 5;

    private const DECAY_SECONDS = 60;

    public function show(Request $request): Response
    {
        return Brume::page('brume/login', array_filter([
            'status' => $request->session()->get('status'),
            'loginField' => $this->loginField(),
        ]));
    }

    public function login(Request $request): RedirectResponse
    {
        $email = $this->column() === 'email';

        // The request key stays `username` whatever column it is matched against (spec §6.3).
        $input = $request->validate([
            'username' => $email ? ['required', 'string', 'email'] : ['required', 'string'],
            'password' => ['required', 'string'],
        ], [
            'username.required' => __($email ? 'brume::auth.email_required' : 'brume::auth.username_required'),
            'username.email' => __('brume::auth.email_invalid'),
            'password.required' => __('brume::auth.password_required'),
        ]);
        $login = $input['username'];
        $credentials = [$this->column() => $login, 'password' => $input['password']];

        // Namespaced so it never shares a counter with the host's own login limiter.
        $throttleKey = 'brume-login:'.Str::lower($login).'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_ATTEMPTS)) {
            throw ValidationException::withMessages([
                'username' => __('brume::auth.throttle', ['seconds' => RateLimiter::availableIn($throttleKey)]),
            ]);
        }

        // A disabled account, or one canAccessBrume() refuses (a customer of a shared accounts table),
        // fails exactly like a wrong password, so the form never reveals that the account exists.
        $mayEnter = fn ($user) => app(Permissions::class)->mayEnter($user);

        if (! $this->guard()->attemptWhen($credentials, $mayEnter, $request->boolean('remember'))) {
            RateLimiter::hit($throttleKey, self::DECAY_SECONDS);
            // Only the attempted login: never the password, and no user even when the account exists.
            Brume::log('login_failed', ['user' => null, 'username' => $login]);

            throw ValidationException::withMessages([
                'username' => __('brume::auth.failed'),
            ]);
        }

        RateLimiter::clear($throttleKey);
        $request->session()->regenerate();
        Brume::log('login', ['user' => $this->guard()->user()]);

        return redirect()->to($this->intendedUrl($request) ?? route('brume.home'));
    }

    public function logout(Request $request): RedirectResponse
    {
        Brume::log('logout', ['user' => $this->guard()->user()]);
        $this->guard()->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('brume.login');
    }

    /**
     * The page the guest asked for before being sent to login. Kept under its own session key
     * (the host's url.intended is left alone) and only honoured inside the Brume prefix.
     */
    private function intendedUrl(Request $request): ?string
    {
        $url = $request->session()->pull(Authenticate::INTENDED_KEY);

        if (! is_string($url) || parse_url($url, PHP_URL_HOST) !== $request->getHost()) {
            return null;
        }

        $path = '/'.ltrim((string) parse_url($url, PHP_URL_PATH), '/');
        $home = Brume::url('/');

        return $home === '/' || $path === $home || str_starts_with($path, $home.'/') ? $url : null;
    }

    /** The accounts column the login is matched against (`brume.auth.username`). */
    private function column(): string
    {
        return (string) config('brume.auth.username', 'username');
    }

    /**
     * How the login page shows its first field in email mode; null keeps the UI's own 帳號 text field.
     * The UI still posts the value as `username`.
     *
     * @return array{label: string, type: 'email', autocomplete: 'email'}|null
     */
    private function loginField(): ?array
    {
        return $this->column() === 'email'
            ? ['label' => __('brume::auth.email_label'), 'type' => 'email', 'autocomplete' => 'email']
            : null;
    }

    private function guard()
    {
        return Auth::guard(config('brume.auth.guard'));
    }
}

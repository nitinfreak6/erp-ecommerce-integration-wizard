<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * A visitor login is only valid while the browser's token matches the one on
 * the account. Verifying the email rotates the token (see WizardController),
 * which ends any session opened by someone who signed up with an address they
 * do not own. Admins sign in with a password and are exempt.
 */
class EnsureVisitorSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();

        // The session remembers a login for an account that no longer exists (for example it was
        // deleted). Treat the visitor as new instead of trying to attach work to a missing user.
        if (! $user && $request->session()->has(Auth::getName())) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        if ($user && ! $user->isAdmin()) {
            $token = $request->session()->get('wizard_token');

            if (blank($user->web_session_token) || ! is_string($token) || ! hash_equals($user->web_session_token, $token)) {
                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return redirect()->route('login')->with('status', 'Please sign in again with a link sent to your email.');
            }
        }

        return $next($request);
    }
}

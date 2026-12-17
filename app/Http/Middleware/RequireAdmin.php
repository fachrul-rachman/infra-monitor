<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\AdminAccount;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

final class RequireAdmin
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user instanceof User
            && $user->admin_slot === AdminAccount::SLOT
            && $user->totp_secret !== null
            && $request->session()->get('admin.version') === $user->auth_version) {
            return $next($request);
        }

        if ($user !== null) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return redirect()->route('login');
    }
}

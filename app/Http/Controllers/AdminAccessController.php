<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\AdminAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Timebox;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use PragmaRX\Google2FA\Google2FA;

final class AdminAccessController extends Controller
{
    public function login(): Response
    {
        Inertia::clearHistory();

        return Inertia::render('access', ['mode' => 'login']);
    }

    public function password(Request $request, Timebox $timebox): RedirectResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:32'],
            'password' => ['required', 'string', 'max:72'],
        ]);
        $phone = AdminAccount::normalizePhone($data['phone']);
        $this->limit($request, 'password', $phone ?? 'invalid');

        $user = $timebox->call(static function () use ($phone, $data): ?User {
            $user = $phone === null ? null : User::query()
                ->where('phone', $phone)
                ->where('admin_slot', AdminAccount::SLOT)
                ->first();

            return $user !== null && strlen($data['password']) <= 72 && Hash::check($data['password'], $user->password)
                ? $user : null;
        }, 350_000);

        if ($user === null) {
            AdminAccount::audit('login.password_denied');
            throw ValidationException::withMessages(['phone' => 'The phone number or password is incorrect.']);
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $request->session()->put('pending_admin', [
            'id' => $user->id,
            'version' => $user->auth_version,
            'expires' => now()->addMinutes(5)->timestamp,
        ]);

        return redirect()->route('admin.challenge');
    }

    public function challenge(Request $request, Google2FA $totp): Response|RedirectResponse
    {
        $pending = $this->pending($request);
        if ($pending === null) {
            return $this->restartVerification();
        }

        $user = User::query()->find($pending['id']);
        if ($user === null || $user->auth_version !== $pending['version'] || $user->admin_slot !== AdminAccount::SLOT) {
            return $this->restartVerification();
        }

        if ($user->totp_secret !== null) {
            return Inertia::render('access', ['mode' => 'challenge']);
        }

        $encrypted = $request->session()->get('enrollment_key');
        if (! is_string($encrypted)) {
            $encrypted = Crypt::encryptString($totp->generateSecretKey(32));
            $request->session()->put('enrollment_key', $encrypted);
        }

        return Inertia::render('access', ['mode' => 'enroll'])
            ->flash('setupKey', Crypt::decryptString($encrypted));
    }

    public function confirm(Request $request, Google2FA $totp): RedirectResponse
    {
        $pending = $this->pending($request);
        if ($pending === null) {
            return $this->restartVerification();
        }

        $validator = Validator::make($request->only(['method', 'code']), [
            'method' => ['required', 'in:totp,recovery'],
            'code' => ['required', 'string', 'max:64'],
        ]);
        if ($validator->fails()) {
            throw (new ValidationException($validator))->redirectTo(route('admin.challenge'));
        }

        $data = $validator->validated();
        $this->limit($request, 'factor', (string) $pending['id']);

        $enrollment = $request->session()->get('enrollment_key');
        $result = DB::transaction(static function () use ($pending, $data, $totp, $enrollment): ?array {
            $user = User::query()->lockForUpdate()->find($pending['id']);
            if ($user === null || $user->admin_slot !== AdminAccount::SLOT || $user->auth_version !== $pending['version']) {
                return null;
            }

            $enrolling = $user->totp_secret === null;
            $codes = [];
            if ($data['method'] === 'recovery') {
                $hashes = $user->recovery_hashes ?? [];
                $normalized = strtolower(str_replace(['-', ' '], '', $data['code']));
                $index = array_search(hash('sha256', $normalized), $hashes, true);
                if ($enrolling || $index === false) {
                    return null;
                }

                unset($hashes[$index]);
                $user->recovery_hashes = array_values($hashes);
                AdminAccount::audit('login.recovery_used', $user);
            } else {
                $secret = $user->totp_secret ?? (is_string($enrollment) ? Crypt::decryptString($enrollment) : null);
                if ($secret === null || preg_match('/^[0-9]{6}$/D', $data['code']) !== 1) {
                    return null;
                }

                $step = $totp->verifyKeyNewer($secret, $data['code'], $user->totp_step ?? 0, 1);
                if (! is_int($step)) {
                    return null;
                }

                $user->totp_step = $step;
                if ($enrolling) {
                    for ($number = 0; $number < 8; $number++) {
                        $codes[] = bin2hex(random_bytes(16));
                    }
                    $user->totp_secret = $secret;
                    $user->recovery_hashes = array_map(static fn (string $code): string => hash('sha256', $code), $codes);
                    AdminAccount::audit('admin.totp_enrolled', $user);
                }
            }

            $user->save();
            AdminAccount::audit('login.succeeded', $user);

            return [$user, $codes];
        });

        if ($result === null) {
            AdminAccount::audit('login.factor_denied');
            throw ValidationException::withMessages(['code' => 'The code is invalid, expired, or has already been used.'])
                ->redirectTo(route('admin.challenge'));
        }

        [$user, $codes] = $result;
        $request->session()->forget(['pending_admin', 'enrollment_key']);
        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put('admin.version', $user->auth_version);

        if ($codes !== []) {
            return redirect()->route('admin.recovery-codes')->with('new_codes', Crypt::encrypt($codes));
        }

        return redirect()->route('home');
    }

    public function recoveryCodes(Request $request): Response|RedirectResponse
    {
        $codes = $request->session()->pull('new_codes');
        if (! is_string($codes)) {
            return redirect()->route('home');
        }

        Inertia::clearHistory();
        $request->session()->put('admin.clear_history', true);

        return Inertia::render('access', ['mode' => 'recovery-codes'])
            ->flash('recoveryCodes', Crypt::decrypt($codes));
    }

    public function logout(Request $request): RedirectResponse
    {
        $user = $request->user();
        if ($user instanceof User) {
            AdminAccount::audit('logout.succeeded', $user);
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    /** @return array{id: int, version: int, expires: int}|null */
    private function pending(Request $request): ?array
    {
        $pending = $request->session()->get('pending_admin');
        if (! is_array($pending)
            || ! is_int($pending['id'] ?? null)
            || ! is_int($pending['version'] ?? null)
            || ! is_int($pending['expires'] ?? null)
            || $pending['expires'] <= now()->timestamp) {
            $request->session()->forget(['pending_admin', 'enrollment_key']);

            return null;
        }

        return [
            'id' => $pending['id'],
            'version' => $pending['version'],
            'expires' => $pending['expires'],
        ];
    }

    private function restartVerification(): RedirectResponse
    {
        return redirect()->route('login')
            ->withErrors(['phone' => 'Your verification session is no longer active. Sign in again.']);
    }

    private function limit(Request $request, string $stage, string $identity): void
    {
        $sourceKey = 'admin:'.$stage.':source:'.hash('sha256', (string) $request->ip());
        $accountKey = 'admin:'.$stage.':account:'.hash('sha256', $identity);
        if (RateLimiter::tooManyAttempts($sourceKey, 20) || RateLimiter::tooManyAttempts($accountKey, 8)) {
            abort(429, 'Too many attempts. Try again later.', [
                'Retry-After' => (string) max(RateLimiter::availableIn($sourceKey), RateLimiter::availableIn($accountKey), 1),
            ]);
        }

        RateLimiter::hit($sourceKey, 60);
        RateLimiter::hit($accountKey, 60);
    }
}

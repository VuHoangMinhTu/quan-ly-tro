<?php

namespace App\Http\Controllers\Api;

use App\Custom\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Landlord;
use App\Models\User;
use App\Services\SecurityEventLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Symfony\Component\HttpFoundation\RedirectResponse;

class GoogleAuthController extends Controller
{
    public function redirect(Request $request): RedirectResponse
    {
        $data = $request->validate(['challenge' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/']]);
        /** @var GoogleProvider $provider */
        $provider = Socialite::driver('google');
        $request->session()->put('google_login_flow', [
            'challenge' => $data['challenge'],
            'expires_at' => now()->addMinutes(5)->timestamp,
        ]);

        $response = $provider
            ->enablePKCE()
            ->scopes(['email', 'profile'])
            ->redirect();
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }

    public function callback(Request $request): RedirectResponse
    {
        $frontend = rtrim(config('app.frontend_url'), '/');
        $flow = $request->session()->get('google_login_flow');
        $expectedState = $request->session()->get('state');
        $state = $request->query('state');
        if (! is_array($flow) || $flow['expires_at'] <= now()->timestamp
            || ! is_string($expectedState) || ! is_string($state)
            || ! hash_equals($expectedState, $state)
            || ! Cache::add('google-state-used:'.hash('sha256', $state), true, 300)) {
            SecurityEventLog::sampled('oauth_state_invalid');

            return $this->privateRedirect($frontend.'/auth/google/callback');
        }
        $request->session()->forget('google_login_flow');

        try {
            /** @var GoogleProvider $provider */
            $provider = Socialite::driver('google');

            $google = $provider
                ->enablePKCE()
                ->user();

            $email = $google->getEmail();
            $subject = $google->getId();
            $claims = $google->getRaw();
            if (! is_string($email) || ! filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255
                || ! is_string($subject) || $subject === '' || strlen($subject) > 255
                || ($claims['email_verified'] ?? null) !== true) {
                return $this->privateRedirect($frontend.'/auth/google/callback');
            }
            $email = mb_strtolower($email);
            $authoritativeEmail = str_ends_with($email, '@gmail.com') || ! empty($claims['hd']);

            $user = DB::transaction(function () use ($google, $email, $subject, $authoritativeEmail): ?User {
                $user = User::where('google_id', $subject)->lockForUpdate()->first();
                if (! $user) {
                    $user = User::where('email', $email)->lockForUpdate()->first();
                    if (! $authoritativeEmail || ($user && ($user->google_id !== null || ! $user->hasVerifiedEmail()))) {
                        return null;
                    }
                }
                if (! $user) {
                    $user = User::create(['name' => $google->getName() ?: 'Google User', 'email' => $email, 'google_id' => $subject, 'avatar' => $google->getAvatar(), 'password' => Hash::make(Str::random(40))]);
                    $user->forceFill(['contract_access' => 'DEMO', 'email_verified_at' => now()])->save();
                    Landlord::create(['user_id' => $user->id, 'full_name' => $user->name, 'phone' => '']);
                } else {
                    $user->fill(['google_id' => $subject, 'avatar' => $google->getAvatar()]);
                    if ($authoritativeEmail && mb_strtolower($user->email) === $email) {
                        $user->email_verified_at ??= now();
                    }
                    $user->save();
                    if (! $user->landlord) {
                        Landlord::create(['user_id' => $user->id, 'full_name' => $user->name, 'phone' => '']);
                    }
                }

                return $user;
            });
            if (! $user) {
                return $this->privateRedirect($frontend.'/auth/google/callback');
            }
            $code = Str::random(64);
            Cache::put('google-login:'.hash('sha256', $code), [
                'user_id' => $user->id,
                'challenge' => $flow['challenge'],
            ], now()->addMinutes(2));

            return $this->privateRedirect($frontend.'/auth/google/callback#code='.$code);
        } catch (\Throwable) {
            SecurityEventLog::sampled('oauth_callback_failed');

            return $this->privateRedirect($frontend.'/auth/google/callback');
        }
    }

    public function exchange(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'regex:/\A[A-Za-z0-9]{64}\z/'],
            'verifier' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
        ]);
        $key = 'google-login:'.hash('sha256', $data['code']);
        $pending = Cache::get($key);
        $id = null;
        if (is_array($pending) && hash_equals($pending['challenge'], hash('sha256', $data['verifier']))
            && Cache::add($key.':used', true, 120)) {
            Cache::forget($key);
            $id = $pending['user_id'];
        }
        if (! $id) {
            return ApiResponse::error('Mã đăng nhập Google không hợp lệ hoặc đã hết hạn. Vui lòng đăng nhập lại.', null, 422);
        }
        $user = User::with('landlord')->findOrFail($id);

        $token = $user->createToken('api-token', ['*'], now()->addDays(config('security.token_days')))->plainTextToken;

        return ApiResponse::success(['token' => $token, 'user' => $user, 'landlord' => $user->landlord], 'Đăng nhập bằng Google thành công.')
            ->header('Cache-Control', 'no-store');
    }

    private function privateRedirect(string $url): RedirectResponse
    {
        return redirect()->away($url, 302, ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }
}

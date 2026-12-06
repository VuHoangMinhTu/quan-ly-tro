<?php

namespace Tests\Feature;

use App\Models\User;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Tests\TestCase;

class GoogleOAuthSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_missing_wrong_and_expired_state_never_contact_google(): void
    {
        $this->freezeTime();
        Socialite::shouldReceive('driver')->never();
        $failure = rtrim(config('app.frontend_url'), '/').'/auth/google/callback';
        $this->get('/api/auth/google/callback')->assertRedirect($failure);
        $flow = ['challenge' => str_repeat('c', 64), 'expires_at' => now()->addMinute()->timestamp];
        $this->withSession(['state' => 'session-state', 'google_login_flow' => $flow])
            ->get('/api/auth/google/callback?state=other-state')->assertRedirect($failure);
        $this->travel(2)->minutes();
        $this->get('/api/auth/google/callback?state=session-state')->assertRedirect($failure);
        $this->assertDatabaseCount('users', 0);
    }

    public function test_valid_state_and_browser_verifier_allow_one_exchange(): void
    {
        config(['cache.default' => 'database']);
        $this->fakeGoogle([
            'sub' => 'fixture-google-subject',
            'email' => 'fixture@gmail.com',
            'email_verified' => true,
        ]);
        $verifier = str_repeat('a', 64);
        $challenge = hash('sha256', $verifier);
        $redirect = $this->get('/api/auth/google/redirect?challenge='.$challenge)->assertRedirect();
        parse_str(parse_url($redirect->headers->get('Location'), PHP_URL_QUERY), $googleQuery);
        $this->assertSame('S256', $googleQuery['code_challenge_method']);
        $this->assertNotEmpty($googleQuery['state']);
        $state = $googleQuery['state'];
        $flow = session('google_login_flow');
        $callbackPath = '/api/auth/google/callback?state='.$state.'&code=provider-fixture';
        $callback = $this->get($callbackPath)->assertRedirectContains('#code=');
        parse_str(parse_url($callback->headers->get('Location'), PHP_URL_FRAGMENT), $fragment);

        $this->withSession(['state' => $state, 'google_login_flow' => $flow])
            ->get($callbackPath)->assertRedirect(rtrim(config('app.frontend_url'), '/').'/auth/google/callback');

        $exchange = ['code' => $fragment['code'], 'verifier' => $verifier];
        $this->postJson('/api/auth/google/exchange', array_replace($exchange, ['verifier' => str_repeat('b', 64)]))
            ->assertUnprocessable();
        $this->postJson('/api/auth/google/exchange', $exchange)->assertOk()->assertJsonPath('data.user.email', 'fixture@gmail.com');
        $this->postJson('/api/auth/google/exchange', $exchange)->assertUnprocessable();
        $this->assertDatabaseHas('users', ['email' => 'fixture@gmail.com', 'google_id' => 'fixture-google-subject']);
        $this->assertDatabaseCount('personal_access_tokens', 1);
    }

    public function test_expired_exchange_code_does_not_issue_a_token(): void
    {
        $this->freezeTime();
        $user = User::factory()->create();
        $code = str_repeat('z', 64);
        $verifier = str_repeat('a', 64);
        Cache::put('google-login:'.hash('sha256', $code), ['user_id' => $user->id, 'challenge' => hash('sha256', $verifier)], 120);
        $this->travel(121)->seconds();
        $this->postJson('/api/auth/google/exchange', compact('code', 'verifier'))->assertUnprocessable();
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_unverified_provider_email_does_not_link_an_existing_user(): void
    {
        $user = User::factory()->create(['email' => 'fixture@gmail.com']);
        $this->fakeGoogle(['sub' => 'fixture-google-subject', 'email' => $user->email, 'email_verified' => false]);
        $redirect = $this->get('/api/auth/google/redirect?challenge='.str_repeat('c', 64))->assertRedirect();
        parse_str(parse_url($redirect->headers->get('Location'), PHP_URL_QUERY), $googleQuery);
        $this->get('/api/auth/google/callback?state='.$googleQuery['state'].'&code=provider-fixture')
            ->assertRedirect(rtrim(config('app.frontend_url'), '/').'/auth/google/callback');
        $this->assertNull($user->fresh()->google_id);
    }

    private function fakeGoogle(array $claims): void
    {
        $handler = new MockHandler([
            new Response(200, [], '{"access_token":"fixture-token","token_type":"Bearer"}'),
            new Response(200, [], json_encode($claims, JSON_THROW_ON_ERROR)),
        ]);
        Socialite::shouldReceive('driver')->with('google')->andReturnUsing(fn () => (
            new GoogleProvider(request(), 'test-client', 'test-secret', 'http://127.0.0.1/api/auth/google/callback')
        )->setHttpClient(new Client(['handler' => HandlerStack::create($handler)])));
    }
}

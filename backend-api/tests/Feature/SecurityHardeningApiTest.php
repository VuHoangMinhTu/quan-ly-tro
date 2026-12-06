<?php

namespace Tests\Feature;

use App\Models\Landlord;
use App\Models\User;
use App\Notifications\VerifyEmailNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class SecurityHardeningApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_without_landlord_keeps_delegated_access_without_owner_routes(): void
    {
        $owner = User::factory()->create();
        $landlord = Landlord::create(['user_id' => $owner->id, 'full_name' => $owner->name, 'phone' => '0900000000']);
        $house = $landlord->boardingHouses()->create(['name' => 'Fixture', 'address' => 'Fixture']);
        $manager = User::factory()->create();
        $house->managers()->attach($manager->id);
        $this->actingAs($manager, 'sanctum');

        $this->getJson("/api/boarding-houses/{$house->id}/floors")->assertOk();
        $room = $house->rooms()->create(['room_code' => 'A01', 'status' => 'AVAILABLE']);
        foreach ([
            '/api/boarding-houses', "/api/boarding-houses/{$house->id}", "/api/boarding-houses/{$house->id}/services",
            '/api/tenants', '/api/tenants/1', "/api/rooms/{$room->id}/services", "/api/rooms/{$room->id}/tenants",
            "/api/rooms/{$room->id}/utility-meters", '/api/utility-meters/1/readings', '/api/services/1/price-tiers',
        ] as $path) {
            $this->getJson($path)->assertNotFound();
        }
        $this->postJson('/api/tenants', ['full_name' => 'Fixture tenant'])->assertNotFound();
        $this->assertDatabaseCount('tenants', 0);
        $this->assertDatabaseCount('landlords', 1);
    }

    public function test_unmatched_api_route_is_not_cacheable(): void
    {
        $response = $this->getJson('/api/fixture-missing-route')->assertNotFound();
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->assertTrue($response->headers->hasCacheControlDirective('private'));
    }

    public function test_login_failures_share_normalized_email_bucket_and_return_retry_after(): void
    {
        $this->freezeTime();
        $user = User::factory()->create(['email' => 'auth@example.com']);
        foreach (range(1, 5) as $attempt) {
            $this->postJson('/api/login', [
                'email' => $attempt % 2 ? '  '.strtoupper($user->email).'  ' : $user->email,
                'password' => 'incorrect',
            ])->assertUnauthorized();
        }
        $response = $this->withHeader('X-Forwarded-For', '192.0.2.9')->postJson('/api/login', ['email' => $user->email, 'password' => 'password'])
            ->assertTooManyRequests()->assertHeader('Retry-After', '60')->assertJsonPath('success', false);
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));

        $this->travel(61)->seconds();
        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'password'])->assertOk();
    }

    public function test_login_success_clears_failures_and_keeps_ip_budget(): void
    {
        $user = User::factory()->create();
        $valid = ['email' => $user->email, 'password' => 'password'];
        $invalid = ['email' => $user->email, 'password' => 'incorrect'];
        foreach (range(1, 4) as $attempt) {
            $this->postJson('/api/login', $invalid)->assertUnauthorized();
        }
        $this->postJson('/api/login', $valid)->assertOk();
        foreach (range(1, 5) as $attempt) {
            $this->postJson('/api/login', $invalid)->assertUnauthorized();
        }
        foreach (range(1, 20) as $attempt) {
            $this->postJson('/api/login', [])->assertUnprocessable();
        }
        $this->postJson('/api/login', [])->assertTooManyRequests()->assertHeader('Retry-After');
    }

    public function test_registration_spam_returns_429_without_creating_a_fourth_account(): void
    {
        Notification::fake();
        foreach (range(1, 4) as $attempt) {
            $response = $this->postJson('/api/register', [
                'name' => 'Test Account',
                'email' => "test{$attempt}@example.com",
                'password' => 'test-password',
                'phone' => '0900000000',
            ]);
            if ($attempt < 4) {
                $response->assertCreated();
            } else {
                $response->assertTooManyRequests()->assertHeader('Retry-After');
            }
        }
        $this->assertDatabaseCount('users', 3);
        Notification::assertCount(3);
    }

    public function test_resend_has_uniform_response_and_normalized_email_budget(): void
    {
        Notification::fake();
        $user = User::factory()->unverified()->create(['email' => 'pending@example.com']);
        $verified = User::factory()->create();
        $response = $this->postJson('/api/email/verification-notification', ['email' => $user->email])->assertOk()->json();
        foreach ([$verified->email, 'missing@example.com', $user->email, $user->email] as $email) {
            $this->postJson('/api/email/verification-notification', ['email' => $email])->assertOk()->assertExactJson($response);
        }
        $this->postJson('/api/email/verification-notification', ['email' => strtoupper($user->email)])
            ->assertTooManyRequests()->assertHeader('Retry-After');
        Notification::assertSentToTimes($user, VerifyEmailNotification::class, 3);
        Notification::assertNotSentTo($verified, VerifyEmailNotification::class);
    }

    public function test_new_tokens_expire_while_legacy_tokens_work_until_revoked(): void
    {
        $this->freezeTime();
        $user = User::factory()->create();
        $other = User::factory()->create();
        $legacy = $user->createToken('legacy')->plainTextToken;
        $issued = $this->postJson('/api/login', ['email' => $user->email, 'password' => 'password'])
            ->assertOk()->json('data.token');
        $this->assertEquals(now()->addDays(7)->startOfSecond(), $user->tokens()->where('name', 'api-token')->firstOrFail()->expires_at);
        $profile = $this->withToken($issued)->getJson('/api/me')->assertOk()->assertJsonPath('data.user.id', $user->id);
        $this->assertTrue($profile->headers->hasCacheControlDirective('no-store'));

        $this->travel(8)->days();
        Auth::forgetGuards();
        $this->withToken($issued)->getJson('/api/me')->assertUnauthorized();
        Auth::forgetGuards();
        $this->withToken($other->createToken('other')->plainTextToken)->getJson('/api/me')->assertOk()->assertJsonPath('data.user.id', $other->id);
        Auth::forgetGuards();
        $this->withToken($legacy)->postJson('/api/logout')->assertOk();
        Auth::forgetGuards();
        $this->getJson('/api/me')->assertUnauthorized();
    }
}

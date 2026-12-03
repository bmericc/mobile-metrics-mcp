<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SocialLoginTest extends TestCase
{
    use RefreshDatabase;

    private function fakeProvider(string $provider, string $id, ?string $email, array $claims = []): void
    {
        $socialUser = (new SocialiteUser)->setRaw($claims)->map(['id' => $id, 'name' => 'Ada Lovelace', 'email' => $email, 'avatar' => null]);
        $socialUser->token = 'token';

        $driver = Mockery::mock();
        $driver->shouldReceive('user')->andReturn($socialUser);
        Socialite::shouldReceive('driver')->with($provider)->andReturn($driver);
    }

    public function test_first_login_creates_user_with_personal_workspace(): void
    {
        $this->fakeProvider('google', 'g-1', 'ada@example.com', ['email_verified' => true, 'hd' => 'example.com']);

        $this->get('/auth/google/callback')->assertRedirect('/app');

        $user = User::where('email', 'ada@example.com')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->email_verified_at);
        $this->assertCount(1, $user->workspaces);
        $this->assertSame('owner', $user->workspaces->first()->pivot->role);
    }

    public function test_second_provider_with_same_email_links_to_existing_user(): void
    {
        $this->fakeProvider('google', 'g-1', 'ada@gmail.com', ['email_verified' => true]);
        $this->get('/auth/google/callback');
        auth()->logout();

        $this->fakeProvider('apple', 'a-1', 'ada@gmail.com', ['email_verified' => 'true']);
        $this->get('/auth/apple/callback')->assertRedirect('/app');

        $this->assertSame(1, User::count());
        $this->assertEqualsCanonicalizing(['google', 'apple'], User::first()->socialIdentities->pluck('provider')->all());
        $this->assertCount(1, User::first()->workspaces);
    }

    #[DataProvider('unconfirmedEmailClaims')]
    public function test_unconfirmed_email_uses_a_separate_account(string $provider, array $claims): void
    {
        $existing = User::factory()->create(['email' => 'ada@example.com']);
        $this->fakeProvider($provider, 'provider-1', $existing->email, $claims);

        $this->get("/auth/{$provider}/callback")->assertRedirect('/app');

        $separate = User::whereKeyNot($existing->id)->sole();
        $this->assertAuthenticatedAs($separate);
        $this->assertStringEndsWith('@users.invalid', $separate->email);
        $this->assertNull($separate->email_verified_at);
        $this->assertCount(1, $separate->workspaces);
        $this->assertSame($provider, $separate->socialIdentities()->sole()->provider);
    }

    public static function unconfirmedEmailClaims(): array
    {
        return [
            'missing verification' => ['huawei', []],
            'explicitly unverified' => ['apple', ['email_verified' => 'false']],
            'Google external address' => ['google', ['email_verified' => true]],
        ];
    }

    public function test_existing_identity_can_sign_in_without_an_email_claim(): void
    {
        $existing = User::factory()->create(['email' => 'ada@example.com']);
        $existing->socialIdentities()->create(['provider' => 'apple', 'provider_user_id' => 'a-1']);
        $this->fakeProvider('apple', 'a-1', null);

        $this->get('/auth/apple/callback')->assertRedirect('/app');

        $this->assertAuthenticatedAs($existing);
        $this->assertSame(1, User::count());
    }

    public function test_unknown_or_unconfigured_provider_is_rejected(): void
    {
        config(['services.huawei.client_id' => null]);

        $this->get('/auth/facebook/redirect')->assertNotFound();
        $this->get('/auth/huawei/redirect')->assertNotFound();
    }

    public function test_apple_form_post_is_bounced_to_get_without_touching_the_session(): void
    {
        $response = $this->post('/auth/apple/callback', [
            'code' => 'c-123',
            'state' => 's-456',
            'user' => '{"name":{"firstName":"Ada"}}',
            'ignored' => 'x',
        ]);

        $response->assertStatus(303)->assertCookieMissing(config('session.cookie'));
        $location = $response->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        $this->assertStringEndsWith('/auth/apple/callback?'.parse_url($location, PHP_URL_QUERY), $location);
        $this->assertSame(['code' => 'c-123', 'state' => 's-456', 'user' => '{"name":{"firstName":"Ada"}}'], $query);
    }
}

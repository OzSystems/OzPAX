<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    private function connect(): void
    {
        config([
            'ozsystems.url' => 'https://ozsystems.example.test',
            'ozsystems.client_id' => 'client-id',
            'ozsystems.client_secret' => 'client-secret',
            'ozsystems.redirect' => 'http://localhost/auth/ozsystems/callback',
        ]);
    }

    private function account(bool $active = true): array
    {
        return [
            'cid' => 1234567,
            'active' => $active,
            'name' => ['first' => 'Test', 'short' => 'Test M', 'full' => 'Test M 1234567'],
            'roles' => [],
            'attributes' => [],
            'settings' => (object) [],
            'sessions_valid_from' => null,
        ];
    }

    private function fakeOzSystems(bool $active = true): void
    {
        Http::fake([
            'ozsystems.example.test/oauth/token' => Http::response(['access_token' => 'user-token']),
            'ozsystems.example.test/api/v1/me' => Http::response(['account' => $this->account($active), 'server_time' => now()->toIso8601ZuluString()]),
            // The account sync, which signing in may start
            'ozsystems.example.test/api/v1/accounts*' => Http::response(['accounts' => [], 'next' => null]),
        ]);
    }

    public function test_logging_in_is_unavailable_until_ozsystems_is_set_up(): void
    {
        $this->get('/auth/sso/login')->assertRedirect('/')->assertSessionHas('error');
    }

    public function test_a_pilot_signs_in_through_ozsystems_and_reaches_their_dashboard(): void
    {
        $this->connect();
        $this->fakeOzSystems();

        // Sent to sign in, and on to OzSystems with PKCE
        $this->get('/dashboard')->assertRedirect('/auth/sso/login');
        $authorize = $this->get('/auth/sso/login')->headers->get('Location');
        $this->assertStringStartsWith('https://ozsystems.example.test/oauth/authorize?', $authorize);
        parse_str(parse_url($authorize, PHP_URL_QUERY), $query);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame('http://localhost/auth/ozsystems/callback', $query['redirect_uri']);

        // Back from OzSystems: to their dashboard, signed in
        $this->get('/auth/ozsystems/callback?'.http_build_query(['code' => 'the-code', 'state' => $query['state']]))
            ->assertRedirect('/dashboard');
        $this->assertAuthenticated();
        $this->get('/dashboard')->assertOk()->assertSee("G'day, Test", false)->assertSee('Log out')->assertSee('href="https://ozsystems.example.test/profile">OzSystems Profile</a>', false)->assertSee('My stats')->assertDontSee('Plan a flight');
        $this->get('/my-stats?year=2025')->assertRedirect('/dashboard/stats?year=2025');

        Http::assertSent(fn (Request $request) => $request->url() === 'https://ozsystems.example.test/oauth/token'
            && ($request->data()['grant_type'] ?? null) === 'authorization_code'
            && $request['code'] === 'the-code' && $request['client_secret'] === 'client-secret' && filled($request['code_verifier']));
    }

    public function test_a_suspended_account_is_not_signed_in(): void
    {
        $this->connect();
        $this->fakeOzSystems(active: false);

        parse_str(parse_url($this->get('/auth/sso/login')->headers->get('Location'), PHP_URL_QUERY), $query);

        $this->get('/auth/ozsystems/callback?'.http_build_query(['code' => 'the-code', 'state' => $query['state']]))
            ->assertRedirect('/')->assertSessionHas('error');
        $this->assertGuest();
    }

    public function test_a_callback_nobody_started_signs_nobody_in(): void
    {
        $this->connect();
        Http::fake();

        $this->get('/auth/ozsystems/callback?code=x&state=forged')->assertRedirect('/?sso=expired');
        $this->assertGuest();
        // No code is ever swapped (the account sync may still run)
        Http::assertNotSent(fn (Request $request) => ($request->data()['grant_type'] ?? null) === 'authorization_code');
    }

    public function test_logging_out_signs_out_and_stops_the_silent_sign_in(): void
    {
        $this->connect();
        $this->fakeOzSystems();

        parse_str(parse_url($this->get('/auth/sso/login')->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->get('/auth/ozsystems/callback?'.http_build_query(['code' => 'the-code', 'state' => $query['state']]));
        $this->assertAuthenticated();

        $this->get('/auth/logout')->assertRedirect('/')->assertCookie('ozpax_signed_out');
        $this->assertGuest();
    }

    public function test_a_guest_opening_a_page_is_checked_with_ozsystems_once(): void
    {
        $this->connect();
        $this->fakeOzSystems();
        $navigate = ['Sec-Fetch-Mode' => 'navigate', 'Sec-Fetch-Dest' => 'document'];

        $first = $this->get('/', $navigate);
        $this->assertStringContainsString('prompt=none', (string) $first->headers->get('Location'));

        // Asked once a session: the next page is served as it is
        $this->get('/', $navigate)->assertOk()->assertSee('Log in');
    }
}

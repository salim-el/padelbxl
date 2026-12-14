<?php

namespace Tests\Feature\Padel;

use App\Models\Court;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/** F35 : l'administrateur crée et révoque les clés d'API des appareils du club. */
class AdminApiKeysTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $marc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->admin = User::where('email', 'claire.vermeulen@example.test')->firstOrFail();
        $this->marc = User::where('email', 'marc.dumont@example.test')->firstOrFail();
    }

    public function test_only_the_administrator_manages_keys(): void
    {
        $this->actingAs($this->marc)->get('/admin/api-keys')->assertForbidden();
        $this->actingAs($this->marc)->post('/admin/api-keys', ['name' => 'Borne'])->assertForbidden();
        $this->assertSame(0, PersonalAccessToken::count());
    }

    public function test_a_new_key_is_shown_once_and_opens_the_terminal_api(): void
    {
        $this->actingAs($this->admin)->post('/admin/api-keys', ['name' => 'écran terrain 1'])->assertRedirect();
        $plain = session('api_key');
        $this->assertNotNull($plain);

        $this->actingAs($this->admin)->get('/admin/api-keys')->assertInertia(fn ($page) => $page->component('admin/api-keys')
            ->has('keys', 1)->where('keys.0.name', 'écran terrain 1')->where('keys.0.owner', $this->admin->name)->where('created', $plain));
        // Affichée une seule fois : la page suivante ne la montre plus.
        $this->actingAs($this->admin)->get('/admin/api-keys')->assertInertia(fn ($page) => $page->where('created', null));
        $this->assertSame(1, Activity::where('event', 'device-token-created')->count());

        $court = Court::firstOrFail();
        $this->withToken($plain)->getJson("/api/v1/terminal/courts/{$court->id}/current")->assertOk();
    }

    public function test_a_revoked_key_no_longer_works(): void
    {
        $this->actingAs($this->admin)->post('/admin/api-keys', ['name' => 'Borne']);
        $plain = session('api_key');
        $token = PersonalAccessToken::firstOrFail();

        $this->actingAs($this->admin)->delete("/admin/api-keys/{$token->id}")->assertRedirect();
        $this->assertSame(0, PersonalAccessToken::count());
        $this->assertSame(1, Activity::where('event', 'token-revoked')->count());

        app('auth')->forgetGuards();
        $court = Court::firstOrFail();
        $this->withToken($plain)->getJson("/api/v1/terminal/courts/{$court->id}/current")->assertUnauthorized();
    }

    public function test_a_new_password_keeps_the_terminal_keys(): void
    {
        $this->actingAs($this->admin)->post('/admin/api-keys', ['name' => 'borne entrée']);
        $plain = session('api_key');
        $this->admin->createToken('ancien accès', ['bookings']);

        $this->actingAs($this->admin)->put('/settings/password', [
            'current_password' => DatabaseSeeder::DEMO_PASSWORD, 'password' => 'Nouveau-mot-de-passe-2026!', 'password_confirmation' => 'Nouveau-mot-de-passe-2026!',
        ])->assertSessionHasNoErrors();

        $this->assertSame(1, $this->admin->tokens()->count());
        app('auth')->forgetGuards();
        $court = Court::firstOrFail();
        $this->withToken($plain)->getJson("/api/v1/terminal/courts/{$court->id}/current")->assertOk();
    }

    public function test_a_player_token_is_not_managed_here(): void
    {
        $player = User::where('role', 'player')->firstOrFail();
        $token = $player->createToken('mon téléphone', ['bookings'])->accessToken;

        $this->actingAs($this->admin)->get('/admin/api-keys')->assertInertia(fn ($page) => $page->has('keys', 0));
        $this->actingAs($this->admin)->delete("/admin/api-keys/{$token->id}")->assertNotFound();
        $this->assertTrue(PersonalAccessToken::whereKey($token->id)->exists());
    }
}

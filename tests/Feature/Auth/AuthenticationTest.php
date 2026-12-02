<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_screen_can_be_rendered()
    {
        $response = $this->get('/login');

        $response->assertStatus(200);
    }

    public function test_users_can_authenticate_using_the_login_screen()
    {
        $user = User::factory()->create();

        $response = $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard', absolute: false));
    }

    public function test_users_can_not_authenticate_with_invalid_password()
    {
        $user = User::factory()->create();

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ]);

        $this->assertGuest();
    }

    public function test_five_failures_lock_the_login_for_15_minutes()
    {
        $user = User::factory()->create();
        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['email' => $user->email, 'password' => 'mauvais-mot-de-passe']);
        }

        // Même avec le bon mot de passe, la connexion reste bloquée pendant 15 minutes.
        $this->travel(14)->minutes();
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->travel(2)->minutes();
        $this->post('/login', ['email' => $user->email, 'password' => 'password']);
        $this->assertAuthenticated();
    }

    public function test_changing_ip_address_does_not_give_endless_attempts_on_one_account()
    {
        $user = User::factory()->create();
        // Une adresse IP par essai : le blocage par couple e-mail + IP ne joue jamais, le blocage par compte si.
        for ($i = 1; $i <= 20; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => "203.0.113.$i"])
                ->post('/login', ['email' => $user->email, 'password' => 'mauvais-mot-de-passe']);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])
            ->post('/login', ['email' => $user->email, 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();

        // Le blocage du compte dure aussi 15 minutes.
        $this->travel(16)->minutes();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])->post('/login', ['email' => $user->email, 'password' => 'password']);
        $this->assertAuthenticated();
    }

    public function test_pages_only_share_the_fields_the_layout_needs()
    {
        $user = User::factory()->create();
        $user->forceFill(['phone' => '+32 470 12 34 56'])->save();

        $page = $this->actingAs($user)->get('/settings/profile')->assertOk()->viewData('page');

        $this->assertSame(['id', 'name', 'email', 'email_verified_at', 'role', 'locale'], array_keys($page['props']['auth']['user']));
        // Le téléphone ne voyage qu'avec la page du profil, qui l'affiche.
        $this->assertSame('+32 470 12 34 56', $page['props']['phone']);
    }

    public function test_users_can_logout()
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/logout');

        $this->assertGuest();
        $response->assertRedirect('/');
    }
}

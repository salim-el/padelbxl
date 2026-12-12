<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_reset_password_link_screen_can_be_rendered()
    {
        $response = $this->get('/forgot-password');

        $response->assertStatus(200);
    }

    public function test_reset_password_link_can_be_requested()
    {
        Notification::fake();

        $user = User::factory()->create();

        $this->post('/forgot-password', ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class);
    }

    public function test_reset_link_requests_are_limited_per_minute()
    {
        Notification::fake();

        // Cinq adresses différentes passent ; la sixième demande de la minute est refusée.
        foreach (range(1, 5) as $i) {
            $this->post('/forgot-password', ['email' => "personne{$i}@example.test"])->assertRedirect();
        }
        $this->post('/forgot-password', ['email' => 'personne6@example.test'])->assertTooManyRequests();

        // Depuis l'application, la page ne s'ouvre pas sur l'erreur brute : elle revient avec un message.
        $this->from('/forgot-password')->post('/forgot-password', ['email' => 'personne7@example.test'], ['X-Inertia' => 'true'])
            ->assertRedirect('/forgot-password')
            ->assertSessionHas('error', 'Trop de tentatives. Patientez une minute puis réessayez.');
    }

    public function test_new_password_submissions_are_limited_per_minute()
    {
        $user = User::factory()->create();
        foreach (range(1, 6) as $i) {
            $this->post('/reset-password', ['token' => "faux-$i", 'email' => $user->email, 'password' => 'x', 'password_confirmation' => 'x'])->assertRedirect();
        }

        $this->post('/reset-password', ['token' => 'faux-7', 'email' => $user->email, 'password' => 'x', 'password_confirmation' => 'x'])->assertTooManyRequests();
    }

    public function test_reset_password_screen_can_be_rendered()
    {
        Notification::fake();

        $user = User::factory()->create();

        $this->post('/forgot-password', ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class, function ($notification) {
            $response = $this->get('/reset-password/' . $notification->token);

            $response->assertStatus(200);

            return true;
        });
    }

    public function test_password_can_be_reset_with_valid_token()
    {
        Notification::fake();

        $user = User::factory()->create();

        $this->post('/forgot-password', ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class, function ($notification) use ($user) {
            $response = $this->post('/reset-password', [
                'token' => $notification->token,
                'email' => $user->email,
                'password' => 'mot-de-passe-long-2026',
                'password_confirmation' => 'mot-de-passe-long-2026',
            ]);

            $response
                ->assertSessionHasNoErrors()
                ->assertRedirect(route('login'));

            return true;
        });
    }

    public function test_a_reset_password_revokes_api_tokens()
    {
        Notification::fake();
        $user = User::factory()->create();
        $user->createToken('Application mobile', ['bookings']);

        $this->post('/forgot-password', ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class, function ($notification) use ($user) {
            $this->post('/reset-password', [
                'token' => $notification->token,
                'email' => $user->email,
                'password' => 'mot-de-passe-long-2026',
                'password_confirmation' => 'mot-de-passe-long-2026',
            ])->assertSessionHasNoErrors();

            return true;
        });
        $this->assertSame(0, $user->tokens()->count());
    }
}

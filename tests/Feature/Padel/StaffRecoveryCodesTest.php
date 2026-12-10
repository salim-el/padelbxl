<?php

namespace Tests\Feature\Padel;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/** Codes de secours de la double authentification : le personnel entre sans son téléphone. */
class StaffRecoveryCodesTest extends TestCase
{
    use RefreshDatabase;

    private User $marc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        config(['auth.staff_two_factor' => true]);
        $this->marc = User::where('email', 'marc.dumont@example.test')->firstOrFail();
    }

    /** @return list<string> */
    private function activate(): array
    {
        $this->actingAs($this->marc)->get('/settings/two-factor');
        $this->actingAs($this->marc)->post('/settings/two-factor', ['code' => (new Google2FA())->getCurrentOtp(session('two_factor.setup'))])
            ->assertSessionHasNoErrors();

        return session('two_factor.recovery_codes');
    }

    private function challenge(): void
    {
        auth()->logout();
        $this->withSession(['login.id' => $this->marc->id, 'login.at' => now()->timestamp]);
    }

    public function test_activation_gives_eight_codes_shown_once_and_stored_encrypted(): void
    {
        $codes = $this->activate();
        $this->assertCount(8, $codes);
        $this->assertCount(8, array_unique($codes));

        $this->actingAs($this->marc)->get('/settings/two-factor')
            ->assertInertia(fn ($page) => $page->where('recoveryCodes', $codes)->where('remaining', 8));
        $this->actingAs($this->marc)->get('/settings/two-factor')->assertInertia(fn ($page) => $page->where('recoveryCodes', null));

        $stored = DB::table('users')->where('id', $this->marc->id)->value('two_factor_recovery_codes');
        foreach ($codes as $code) {
            $this->assertStringNotContainsString($code, $stored);
        }
    }

    public function test_a_recovery_code_opens_the_session_only_once(): void
    {
        $code = $this->activate()[0];

        $this->challenge();
        $this->post('/two-factor-challenge', ['code' => strtoupper($code)])->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->marc);
        $this->assertSame(7, count($this->marc->fresh()->two_factor_recovery_codes));
        $this->assertSame(1, Activity::where('event', 'two-factor-recovery-used')->count());

        $this->challenge();
        $this->post('/two-factor-challenge', ['code' => $code])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_new_codes_need_the_password_and_replace_the_old_ones(): void
    {
        $old = $this->activate();
        $this->actingAs($this->marc)->withSession(['two_factor.passed' => true])
            ->post('/settings/two-factor/recovery-codes', ['password' => 'faux mot de passe'])->assertSessionHasErrors('password');
        $this->assertSame($old, $this->marc->fresh()->two_factor_recovery_codes);

        $this->actingAs($this->marc)->withSession(['two_factor.passed' => true])
            ->post('/settings/two-factor/recovery-codes', ['password' => DatabaseSeeder::DEMO_PASSWORD])->assertSessionHasNoErrors();
        $new = $this->marc->fresh()->two_factor_recovery_codes;
        $this->assertCount(8, $new);
        $this->assertSame([], array_intersect($old, $new));
        $this->assertFalse($this->marc->fresh()->useRecoveryCode($old[0]));
    }

    public function test_disabling_two_factor_erases_the_codes(): void
    {
        $this->activate();
        $secret = $this->marc->fresh()->two_factor_secret;
        // Google2FA lit l'horloge réelle : sans ceci, le code de l'activation serait refusé comme un rejeu.
        $this->marc->forceFill(['two_factor_last_counter' => null])->save();
        $this->actingAs($this->marc)->withSession(['two_factor.passed' => true])
            ->delete('/settings/two-factor', ['password' => DatabaseSeeder::DEMO_PASSWORD, 'code' => (new Google2FA())->getCurrentOtp($secret)])
            ->assertSessionHasNoErrors();
        $this->assertNull($this->marc->fresh()->two_factor_recovery_codes);
    }
}

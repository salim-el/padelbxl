<?php

namespace Tests\Feature\Settings;

use App\Models\AccountStatusHistory;
use App\Models\Booking;
use App\Models\BookingPlayer;
use App\Models\Consent;
use App\Models\Court;
use App\Models\Dispute;
use App\Models\User;
use App\Notifications\ShareDeclined;
use App\Services\BookingService;
use App\Services\Clock;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AccountDeletionTest extends TestCase
{
    use RefreshDatabase;

    private function playerWithBooking(string $day): array
    {
        $this->seed(DatabaseSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-10-20 10:00', Clock::ZONE));
        $player = User::where('email', 'lucas.martin@example.test')->first();
        $service = app(BookingService::class);
        $booking = $service->confirmPayment($service->hold($player, Court::where('name', 'Terrain 1')->first(), Clock::slotStart($day, '19:30')), $player);

        return [$player, $booking];
    }

    public function test_a_member_with_past_bookings_is_soft_deleted_and_keeps_his_invoices(): void
    {
        [$player, $booking] = $this->playerWithBooking('2026-10-23');
        $this->travelTo(CarbonImmutable::parse('2026-10-25 10:00', Clock::ZONE));

        $this->actingAs($player)->delete('/settings/profile', ['password' => DatabaseSeeder::DEMO_PASSWORD])->assertRedirect('/');

        $this->assertGuest();
        $this->assertSoftDeleted($player, deletedAtColumn: 'deactivated_at');
        $this->assertSame('deactivated', User::withTrashed()->find($player->id)->status);
        $this->assertSame($player->id, Booking::find($booking->id)->organizer->id);
        $this->assertTrue(DB::table('invoices')->where('booking_id', $booking->id)->exists());
    }

    public function test_a_member_can_ask_for_immediate_erasure(): void
    {
        [$player, $booking] = $this->playerWithBooking('2026-10-23');
        $player->createToken('Application mobile', ['bookings']);
        $this->travelTo(CarbonImmutable::parse('2026-10-25 10:00', Clock::ZONE));
        $name = DB::table('invoices')->where('booking_id', $booking->id)->value('customer_name');

        $this->actingAs($player)->delete('/settings/profile', ['password' => DatabaseSeeder::DEMO_PASSWORD, 'erase_now' => true])->assertRedirect('/');

        // Pas d'attente de trente jours : les données personnelles sont remplacées dans la même requête.
        $erased = User::withTrashed()->find($player->id);
        $this->assertSame('anonymized', $erased->status);
        $this->assertSame("supprime-{$player->id}@padelbxl.invalid", $erased->email);
        $this->assertNotNull($erased->anonymized_at);
        $this->assertSame(0, $erased->tokens()->count());
        $this->assertSame(['deactivated', 'anonymized'], AccountStatusHistory::where('user_id', $player->id)->orderBy('id')->pluck('to_status')->all());
        $this->assertSame($name, DB::table('invoices')->where('booking_id', $booking->id)->value('customer_name'));
        // L'adresse est libérée : la même personne peut recréer un compte.
        $this->assertDatabaseMissing('users', ['email' => 'lucas.martin@example.test']);
    }

    public function test_erasure_also_removes_the_address_typed_by_an_organizer(): void
    {
        [$player] = $this->playerWithBooking('2026-10-23');
        // Inès avait invité Lucas par son adresse : une place liée à son compte, une autre encore sans compte.
        $ines = User::where('email', 'ines.laurent@example.test')->first();
        $service = app(BookingService::class);
        $court = Court::where('name', 'Terrain 2')->first();
        $linked = $service->confirmPayment($service->hold($ines, $court, Clock::slotStart('2026-10-22', '18:00')), $ines);
        $unlinked = $service->confirmPayment($service->hold($ines, $court, Clock::slotStart('2026-10-23', '18:00')), $ines);
        BookingPlayer::create(['booking_id' => $linked->id, 'user_id' => $player->id, 'guest_email' => 'lucas.martin@example.test', 'is_organizer' => false, 'share_cents' => 0, 'status' => 'paid']);
        BookingPlayer::create(['booking_id' => $unlinked->id, 'user_id' => null, 'guest_email' => 'Lucas.Martin@example.test', 'is_organizer' => false, 'share_cents' => 0, 'status' => 'withdrawn']);
        $this->travelTo(CarbonImmutable::parse('2026-10-25 10:00', Clock::ZONE));

        $this->actingAs($player)->delete('/settings/profile', ['password' => DatabaseSeeder::DEMO_PASSWORD, 'erase_now' => true])->assertRedirect('/');

        $this->assertSame(0, BookingPlayer::whereRaw("lower(guest_email) = 'lucas.martin@example.test'")->count());
        $this->assertSame(2, BookingPlayer::where('guest_email', "supprime-{$player->id}@padelbxl.invalid")->count());
    }

    public function test_a_member_must_cancel_upcoming_bookings_first(): void
    {
        [$player] = $this->playerWithBooking('2026-10-23');

        $this->actingAs($player)->from('/settings/profile')->delete('/settings/profile', ['password' => DatabaseSeeder::DEMO_PASSWORD])
            ->assertSessionHasErrors('password')->assertRedirect('/settings/profile');

        $this->assertNotSoftDeleted($player, deletedAtColumn: 'deactivated_at');
    }

    public function test_a_deleted_member_can_no_longer_log_in(): void
    {
        [$player] = $this->playerWithBooking('2026-10-23');
        $this->travelTo(CarbonImmutable::parse('2026-10-25 10:00', Clock::ZONE));
        $this->actingAs($player)->delete('/settings/profile', ['password' => DatabaseSeeder::DEMO_PASSWORD]);

        $this->post('/login', ['email' => 'lucas.martin@example.test', 'password' => DatabaseSeeder::DEMO_PASSWORD]);

        $this->assertGuest();
    }

    public function test_an_account_never_confirmed_is_deleted_after_seven_days_but_never_one_with_a_history(): void
    {
        [$player] = $this->playerWithBooking('2026-10-23');
        $fresh = User::factory()->unverified()->create();
        $suspended = User::factory()->unverified()->create(['status' => 'suspended']);
        // Lucas change son e-mail sans confirmer la nouvelle adresse : son compte a réservé, il reste.
        $player->forceFill(['email_verified_at' => null])->save();

        $this->travelTo(CarbonImmutable::parse('2026-10-26 10:00', Clock::ZONE));
        $this->artisan('accounts:prune-unverified')->assertSuccessful();
        $this->assertNotNull(User::find($fresh->id));

        $this->travelTo(CarbonImmutable::parse('2026-10-28 10:00', Clock::ZONE));
        $this->artisan('accounts:prune-unverified')->assertSuccessful();
        $this->assertNull(User::withTrashed()->find($fresh->id));
        $this->assertNotNull(User::find($player->id));
        $this->assertNotNull(User::find($suspended->id));
    }

    public function test_accounts_are_anonymized_thirty_days_after_deletion_only(): void
    {
        [$player, $booking] = $this->playerWithBooking('2026-10-23');
        $player->createToken('Application mobile', ['bookings']);
        $player->forceFill(['two_factor_secret' => 'JBSWY3DPEHPK3PXP', 'two_factor_confirmed_at' => now()])->save();
        $this->travelTo(CarbonImmutable::parse('2026-10-25 10:00', Clock::ZONE));
        $this->actingAs($player)->delete('/settings/profile', ['password' => DatabaseSeeder::DEMO_PASSWORD]);
        $name = DB::table('invoices')->where('booking_id', $booking->id)->value('customer_name');

        $this->travelTo(CarbonImmutable::parse('2026-11-23 10:00', Clock::ZONE));
        $this->artisan('accounts:anonymize')->assertSuccessful();
        $this->assertNull(User::withTrashed()->find($player->id)->anonymized_at);

        $this->travelTo(CarbonImmutable::parse('2026-11-25 10:00', Clock::ZONE));
        $this->artisan('accounts:anonymize')->assertSuccessful();
        $anonymized = User::withTrashed()->find($player->id);
        $this->assertSame('anonymized', $anonymized->status);
        $this->assertSame("supprime-{$player->id}@padelbxl.invalid", $anonymized->email);
        $this->assertNull($anonymized->phone);
        $this->assertNull($anonymized->two_factor_secret);
        $this->assertSame(0, $anonymized->tokens()->count());
        // La facture garde le nom du client : obligation de conservation pendant sept ans.
        $this->assertSame($name, DB::table('invoices')->where('booking_id', $booking->id)->value('customer_name'));
    }

    public function test_erasure_also_clears_the_ip_the_stripe_customer_the_free_texts_and_the_reset_token(): void
    {
        Storage::fake('local');
        [$player, $booking] = $this->playerWithBooking('2026-10-23');
        $player->forceFill(['stripe_customer_id' => 'cus_test_1'])->save();
        $this->assertGreaterThan(0, Consent::where('user_id', $player->id)->update(['ip_address' => '203.0.113.7']));
        Storage::disk('local')->put('disputes/certificat.pdf', 'pdf');
        Dispute::create(['booking_id' => $booking->id, 'user_id' => $player->id, 'reason' => 'Malade, certificat médical joint.', 'attachment_path' => 'disputes/certificat.pdf', 'status' => 'received']);
        DB::table('password_reset_tokens')->insert(['email' => $player->email, 'token' => 'jeton', 'created_at' => now()]);
        $this->travelTo(CarbonImmutable::parse('2026-10-25 10:00', Clock::ZONE));

        $this->actingAs($player)->delete('/settings/profile', ['password' => DatabaseSeeder::DEMO_PASSWORD, 'erase_now' => true])->assertRedirect('/');

        $this->assertNull(User::withTrashed()->find($player->id)->stripe_customer_id);
        $this->assertSame(0, Consent::where('user_id', $player->id)->whereNotNull('ip_address')->count());
        $this->assertSame(['Supprimé à l’anonymisation.', null], [Dispute::sole()->reason, Dispute::sole()->attachment_path]);
        Storage::disk('local')->assertMissing('disputes/certificat.pdf');
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'lucas.martin@example.test']);
    }

    public function test_an_invited_partner_who_deletes_his_account_frees_his_spot_and_the_organizer_is_told(): void
    {
        $this->seed(DatabaseSeeder::class);
        Notification::fake();
        $this->travelTo(CarbonImmutable::parse('2026-10-20 10:00', Clock::ZONE));
        $lucas = User::where('email', 'lucas.martin@example.test')->firstOrFail();
        $ines = User::where('email', 'ines.laurent@example.test')->firstOrFail();
        $service = app(BookingService::class);
        $booking = $service->confirmPayment($service->hold($lucas, Court::where('name', 'Terrain 1')->firstOrFail(), Clock::slotStart('2026-10-23', '19:30')), $lucas, guests: [$ines->email]);

        $this->actingAs($ines)->delete('/settings/profile', ['password' => DatabaseSeeder::DEMO_PASSWORD])->assertRedirect('/');

        $share = $booking->players()->where('is_organizer', false)->sole();
        $this->assertSame(['invited', null, null], [$share->status, $share->user_id, $share->guest_email]);
        Notification::assertSentTo($lucas, ShareDeclined::class);
    }

    public function test_the_log_purge_needs_no_confirmation_and_the_nightly_tasks_follow_brussels_time(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('activitylog:clean --force')->assertSuccessful();
        // Chaque tâche du club est planifiée : sans elles, les créneaux ne se libèrent plus et les parts ne s'encaissent plus.
        foreach (['bookings:expire-holds', 'bookings:charge-unpaid-shares', 'bookings:remind-unpaid-shares', 'bookings:mark-missed',
            'bookings:remind-matches', 'accounts:anonymize', 'accounts:prune-unverified', 'access-logs:prune',
            'accounts:lift-suspensions', 'credits:remind-expiring'] as $command) {
            $this->artisan('schedule:list')->expectsOutputToContain($command)->assertSuccessful();
        }
        $this->assertSame('Europe/Brussels', config('app.schedule_timezone'));
    }
}

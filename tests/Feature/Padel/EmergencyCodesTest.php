<?php

namespace Tests\Feature\Padel;

use App\Models\Booking;
use App\Models\Court;
use App\Models\EmergencyCode;
use App\Models\User;
use App\Services\AccessService;
use App\Services\BookingService;
use App\Services\Clock;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/** F19 : la borne est en panne, le gérant donne un code de secours à usage unique. */
class EmergencyCodesTest extends TestCase
{
    use RefreshDatabase;

    private User $marc;

    private Booking $booking;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-10-20 10:00', Clock::ZONE));
        $this->marc = User::where('email', 'marc.dumont@example.test')->firstOrFail();
        $lucas = User::where('email', 'lucas.martin@example.test')->firstOrFail();
        $service = app(BookingService::class);
        $this->booking = $service->confirmPayment($service->hold($lucas, $this->court(2), Clock::slotStart('2026-10-23', '19:30')), $lucas);
        $this->travelTo($this->booking->starts_at->subMinutes(10));
    }

    private function court(int $n): Court
    {
        return Court::where('name', "Terrain $n")->firstOrFail();
    }

    private function giveCode(): string
    {
        $this->actingAs($this->marc)->post("/admin/bookings/{$this->booking->public_id}/emergency-code")->assertSessionHasNoErrors();
        preg_match('/\b(\d{8})\b/', (string) session('success'), $m);

        return $m[1];
    }

    public function test_the_code_opens_the_court_once_and_is_kept_only_as_a_hash(): void
    {
        $code = $this->giveCode();

        $stored = EmergencyCode::sole();
        $this->assertSame(hash('sha256', $code), $stored->code_hash);
        $this->assertSame($this->marc->id, $stored->issued_by);
        $this->assertTrue($stored->expires_at->equalTo($this->booking->ends_at));
        $this->assertStringNotContainsString($code, json_encode(Activity::where('event', 'emergency-code-issued')->sole()->toArray()));

        $this->actingAs($this->marc)->post('/kiosk', ['court_id' => $this->court(2)->id, 'token' => $code]);
        $this->assertSame('emergency', session('kiosk_result')['result']);
        $this->assertSame('used', $this->booking->fresh()->status);
        $this->assertSame($stored->id, DB::table('access_logs')->where('result', 'emergency')->value('emergency_code_id'));

        $this->assertSame('already_used', app(AccessService::class)->validate($code, $this->court(2))['reason']);
    }

    public function test_the_code_is_only_valid_on_its_court_and_during_its_slot(): void
    {
        $code = $this->giveCode();
        $access = app(AccessService::class);

        $this->assertSame('wrong_court', $access->validate($code, $this->court(3))['reason']);
        $this->assertSame('unknown', $access->validate('00000000' === $code ? '11111111' : '00000000', $this->court(2))['reason']);
        $this->travelTo($this->booking->ends_at->addMinute());
        $this->assertSame('expired', $access->validate($code, $this->court(2))['reason']);
        $this->assertNull(EmergencyCode::sole()->used_at);
    }

    public function test_only_staff_gives_a_code_and_only_for_a_live_booking(): void
    {
        $lucas = User::where('email', 'lucas.martin@example.test')->firstOrFail();
        $this->actingAs($lucas)->post("/admin/bookings/{$this->booking->public_id}/emergency-code")->assertForbidden();

        $this->travelTo($this->booking->ends_at->addMinute());
        $this->actingAs($this->marc)->post("/admin/bookings/{$this->booking->public_id}/emergency-code")->assertSessionHasErrors('booking');
        $this->assertSame(0, EmergencyCode::count());
    }
}

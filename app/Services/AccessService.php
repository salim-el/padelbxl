<?php

namespace App\Services;

use App\Models\AccessLog;
use App\Models\AccessPass;
use App\Models\Booking;
use App\Models\Court;
use App\Models\EmergencyCode;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class AccessService
{
    // Huit chiffres : facile à dicter au téléphone, et la borne limite les essais (30 par minute).
    public const EMERGENCY_DIGITS = 8;

    public function __construct(private BookingService $bookings)
    {
    }

    /** F19 : le gérant donne un code de secours pour une réservation. Valable une fois, jusqu'à la fin du créneau. */
    public function issueEmergencyCode(Booking $booking, User $manager): string
    {
        $code = str_pad((string) random_int(0, 10 ** self::EMERGENCY_DIGITS - 1), self::EMERGENCY_DIGITS, '0', STR_PAD_LEFT);
        EmergencyCode::create(['booking_id' => $booking->id, 'code_hash' => hash('sha256', $code),
            'issued_by' => $manager->id, 'expires_at' => $booking->ends_at]);

        return $code;
    }

    /** Valide un QR code ou un code de secours à la borne. Chaque passage, autorisé ou refusé, est journalisé. */
    public function validate(string $token, Court $court): array
    {
        if (preg_match('/^\d{' . self::EMERGENCY_DIGITS . '}$/', $token)) {
            return $this->validateEmergency($token, $court);
        }
        $pass = AccessPass::with('bookingPlayer.booking', 'bookingPlayer.user')->where('token_hash', hash('sha256', $token))->first();
        $booking = $pass?->bookingPlayer->booking;

        $reason = match (true) {
            $pass === null => 'unknown',
            $pass->revoked_at !== null || ! in_array($booking->status, ['confirmed', 'used'], true) => 'revoked',
            // Compte suspendu après coup : sa place payée par la garantie (covered) garde son QR code, la borne le refuse quand même.
            $pass->bookingPlayer->user !== null && $pass->bookingPlayer->user->status !== 'active' => 'revoked',
            $booking->court_id !== $court->id => 'wrong_court',
            now()->lt($pass->valid_from) => 'too_early',
            now()->gt($pass->valid_until) => 'expired',
            default => null,
        };

        if ($reason === null) {
            // Usage unique posé de façon atomique : deux scans simultanés ne passent pas tous les deux.
            $updated = DB::table('access_passes')->where('id', $pass->id)->whereNull('used_at')->update(['used_at' => now()]);
            $reason = $updated === 1 ? null : 'already_used';
            if ($reason === null) {
                $this->bookings->markUsed($booking);
            }
        }

        AccessLog::create([
            'court_id' => $court->id,
            'access_pass_id' => $pass?->id,
            'result' => $reason === null ? 'granted' : 'refused',
            'refusal_reason' => $reason,
            'scanned_at' => now(),
        ]);

        return [
            'result' => $reason === null ? 'granted' : 'refused',
            'reason' => $reason,
            'first_name' => $reason === null ? strtok((string) $pass->bookingPlayer->user?->name, ' ') : null,
        ];
    }

    /** F19 : même contrôle qu'un QR code, sur la réservation du code. Le passage est journalisé « emergency ». */
    public function validateEmergency(string $code, Court $court): array
    {
        $emergency = EmergencyCode::with('booking.organizer')->where('code_hash', hash('sha256', $code))->latest('id')->first();
        $booking = $emergency?->booking;

        $reason = match (true) {
            $emergency === null => 'unknown',
            ! in_array($booking->status, ['confirmed', 'used'], true) => 'revoked',
            $booking->court_id !== $court->id => 'wrong_court',
            now()->lt($booking->starts_at->subMinutes(15)) => 'too_early',
            now()->gt($emergency->expires_at) => 'expired',
            default => null,
        };
        if ($reason === null) {
            $updated = DB::table('emergency_codes')->where('id', $emergency->id)->whereNull('used_at')->update(['used_at' => now()]);
            $reason = $updated === 1 ? null : 'already_used';
            if ($reason === null) {
                $this->bookings->markUsed($booking);
            }
        }

        AccessLog::create([
            'court_id' => $court->id,
            'emergency_code_id' => $emergency?->id,
            'result' => $reason === null ? 'emergency' : 'refused',
            'refusal_reason' => $reason,
            'scanned_at' => now(),
        ]);

        return [
            'result' => $reason === null ? 'emergency' : 'refused',
            'reason' => $reason,
            'first_name' => $reason === null ? strtok((string) ($booking->walk_in_name ?? $booking->organizer?->name), ' ') : null,
        ];
    }
}

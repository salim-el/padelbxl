<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;
use PragmaRX\Google2FA\Google2FA;

class User extends Authenticatable implements HasLocalePreference, MustVerifyEmail
{
    use HasApiTokens;
    /** @use HasFactory<UserFactory> */
    use HasFactory;
    use Notifiable;
    use SoftDeletes;

    // Désinscription en soft delete : la colonne prévue par le schéma (T08) marque le compte désactivé.
    public const DELETED_AT = 'deactivated_at';

    /** Le personnel du club. La Gate « manage-club » (AppServiceProvider) s'appuie sur cette seule liste. */
    public const STAFF_ROLES = ['manager', 'admin'];

    public function isStaff(): bool
    {
        return in_array($this->role, self::STAFF_ROLES, true);
    }

    /** F35 : seul l'administrateur gère les comptes du personnel et leurs rôles. */
    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    // Mêmes valeurs par défaut que la base, pour un modèle tout juste créé.
    protected $attributes = ['role' => 'player', 'status' => 'active'];

    /** @var list<string> */
    protected $fillable = [
        'name',
        'email',
        'password',
        'account_type',
        'company_name',
        'vat_number',
        'billing_address',
        'birth_date',
        'guardian_email',
        'level',
    ];

    /** @var list<string> */
    protected $hidden = [
        'password',
        'remember_token',
        'email_canonical',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'stripe_customer_id',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
            'birth_date' => 'date',
            'suspended_until' => 'datetime',
            'remind_match' => 'boolean',
            'remind_share' => 'boolean',
        ];
    }

    /**
     * La boîte aux lettres derrière l'adresse : la casse, un « +alias » et, chez Gmail, les points n'y changent rien.
     * shortcut: le « + » est retiré chez tous les fournisseurs ; un fournisseur où « a+b » est une autre boîte verrait deux adresses confondues.
     */
    /** F23 : un e-mail part dans la langue du compte, pas dans celle de la personne qui agit. */
    public function preferredLocale(): ?string
    {
        return $this->locale;
    }

    public static function canonicalEmail(string $email): string
    {
        $email = mb_strtolower(trim($email));
        $at = strrpos($email, '@');
        if ($at === false) {
            return $email;
        }
        $local = explode('+', substr($email, 0, $at), 2)[0];
        $domain = substr($email, $at + 1);
        if (in_array($domain, ['gmail.com', 'googlemail.com'], true)) {
            [$local, $domain] = [str_replace('.', '', $local), 'gmail.com'];
        }

        return $local . '@' . $domain;
    }

    // Un mutateur et non un événement : anonymize() enregistre sans événements (saveQuietly).
    protected function email(): Attribute
    {
        return Attribute::make(set: fn (string $value) => ['email' => $value, 'email_canonical' => self::canonicalEmail($value)]);
    }

    public function hasTwoFactor(): bool
    {
        return $this->two_factor_confirmed_at !== null;
    }

    /** Vérifie un code de l'application d'authentification et refuse un code déjà utilisé (rejeu dans la même tranche de 30 s). */
    public function verifyTwoFactorCode(string $code): bool
    {
        if (! $this->hasTwoFactor()) {
            return false;
        }
        $counter = (new Google2FA())->verifyKeyNewer($this->two_factor_secret, $code, $this->two_factor_last_counter ?? 0);
        if ($counter === false) {
            return false;
        }
        // Mise à jour conditionnelle : deux requêtes simultanées avec le même code, une seule passe.
        $won = static::whereKey($this->id)
            ->where(fn ($q) => $q->whereNull('two_factor_last_counter')->orWhere('two_factor_last_counter', '<', $counter))
            ->update(['two_factor_last_counter' => $counter]) === 1;
        $this->two_factor_last_counter = $counter;

        return $won;
    }

    public const RECOVERY_CODES = 8;

    // Adresse belge sur une ligne : « Rue de la Loi 16, 1000 Bruxelles ». La virgule sépare la rue du code postal.
    public const BILLING_ADDRESS = '/^(?<street>[^,]+),\s*(?<postcode>\d{4})\s+(?<city>.+)$/u';

    /** Découpe l'adresse d'une facture pour la facture structurée (UBL). */
    public static function splitAddress(?string $address): ?array
    {
        return $address !== null && preg_match(self::BILLING_ADDRESS, $address, $m)
            ? ['street' => trim($m['street']), 'postcode' => $m['postcode'], 'city' => trim($m['city'])]
            : null;
    }

    /**
     * Crée de nouveaux codes de secours et remplace les anciens. Ils sont rendus en clair une seule fois,
     * pour être notés ; la base les garde chiffrés.
     *
     * @return list<string>
     */
    public function generateRecoveryCodes(): array
    {
        $codes = collect(range(1, self::RECOVERY_CODES))->map(fn () => Str::lower(Str::random(5) . '-' . Str::random(5)))->all();
        $this->forceFill(['two_factor_recovery_codes' => $codes])->save();

        return $codes;
    }

    /** Accepte un code de secours une seule fois : il est retiré sous verrou, deux requêtes simultanées ne passent pas toutes les deux. */
    public function useRecoveryCode(string $code): bool
    {
        $code = Str::lower(trim($code));

        return DB::transaction(function () use ($code) {
            $user = static::whereKey($this->id)->lockForUpdate()->first();
            $codes = $user?->two_factor_recovery_codes ?? [];
            $match = collect($codes)->search(fn (string $c) => hash_equals($c, $code));
            if (! $user?->hasTwoFactor() || $match === false) {
                return false;
            }
            unset($codes[$match]);
            $user->forceFill(['two_factor_recovery_codes' => array_values($codes)])->save();
            $this->two_factor_recovery_codes = array_values($codes);

            return true;
        });
    }

    /**
     * Remplace les données personnelles du compte (RGPD, art. 17). Les factures gardent leur copie du nom :
     * le Code de la TVA impose de les conserver sept ans.
     */
    public function anonymize(): void
    {
        // Le jeton de réinitialisation est rangé sous l'ancienne adresse : il part avant qu'elle soit remplacée.
        DB::table('password_reset_tokens')->where('email', $this->email)->delete();
        // L'adresse tapée par l'organisateur reste dans booking_players : elle disparaît aussi.
        BookingPlayer::whereNotNull('guest_email')
            ->where(fn ($q) => $q->where('user_id', $this->id)
                ->orWhere(fn ($q) => $q->whereNull('user_id')->whereRaw('lower(guest_email) = ?', [mb_strtolower($this->email)])))
            ->update(['guest_email' => "supprime-{$this->id}@padelbxl.invalid"]);
        // L'empreinte de la carte n'est pas utile à la facture : elle part avec le compte.
        Payment::where('payer_id', $this->id)->update(['card_fingerprint' => null]);

        AccountStatusHistory::create(['user_id' => $this->id, 'from_status' => $this->status, 'to_status' => 'anonymized', 'reason' => 'Données anonymisées.']);
        $this->forceFill([
            'name' => 'Compte supprimé',
            'email' => "supprime-{$this->id}@padelbxl.invalid",
            'phone' => null,
            'birth_date' => null,
            'guardian_email' => null,
            'account_type' => 'individual',
            'company_name' => null,
            'vat_number' => null,
            'billing_address' => null,
            'password' => Str::random(64),
            'remember_token' => null,
            'two_factor_secret' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_last_counter' => null,
            'two_factor_recovery_codes' => null,
            'stripe_customer_id' => null,
            'status' => 'anonymized',
            'anonymized_at' => now(),
        ])->saveQuietly();
        // Plus aucun jeton d'API ne doit ouvrir ce compte.
        $this->tokens()->delete();
        // RGPD : adresse IP des consentements, textes libres et pièce jointe des demandes, sessions encore ouvertes.
        Consent::where('user_id', $this->id)->update(['ip_address' => null]);
        Storage::disk('local')->delete(Dispute::where('user_id', $this->id)->whereNotNull('attachment_path')->pluck('attachment_path')->all());
        Dispute::where('user_id', $this->id)->update(['reason' => 'Supprimé à l’anonymisation.', 'attachment_path' => null]);
        SuspensionAppeal::where('user_id', $this->id)->update(['message' => 'Supprimé à l’anonymisation.']);
        DB::table('sessions')->where('user_id', $this->id)->delete();
    }
}

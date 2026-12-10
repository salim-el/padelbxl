<?php

namespace App\Models;

use App\Services\LegalConsents;
use Illuminate\Database\Eloquent\Model;

/** Une version d'un document légal, dans une langue. Une version publiée ne change plus : on en publie une nouvelle. */
class LegalDocument extends Model
{
    public $timestamps = false;

    /** Les deux documents que le joueur accepte avant de réserver (F1, F7). */
    public const REQUIRED = ['terms', 'privacy'];

    protected $fillable = ['type', 'version', 'locale', 'content', 'published_at'];

    protected function casts(): array
    {
        return ['published_at' => 'datetime'];
    }

    /**
     * F35 : la version en vigueur quand l'administrateur l'a écrite lui-même, sans fichier dans resources/legal.
     * Null quand le texte en vigueur est celui du code : la page publique garde alors sa mise en forme.
     */
    public static function publishedByAdmin(string $type, string $locale): ?self
    {
        $doc = app(LegalConsents::class)->current($locale)->firstWhere('type', $type);

        return $doc !== null && ! is_file(resource_path("legal/{$type}-{$doc->version}.{$doc->locale}.txt")) ? $doc : null;
    }

    /**
     * T09 : texte complet d'une version, tiré de resources/legal. Comme sur la page, les coordonnées du club viennent
     * du .env et une ligne dont la donnée manque est retirée ; le paiement décrit suit Stripe, actif ou simulé.
     */
    public static function fullText(string $type, string $version, string $locale): string
    {
        $seller = config('invoicing.seller');
        $values = [
            ':name' => $seller['name'] ?? 'Arena Padel Club',
            ':address' => ($seller['street'] ?? null) && ($seller['postcode'] ?? null) && ($seller['city'] ?? null)
                ? "{$seller['street']}, {$seller['postcode']} {$seller['city']}" : null,
            ':email' => $seller['email'] ?? null,
            ':vat' => $seller['vat'] ?? null,
            // Numéro d'entreprise : le numéro de TVA sans le préfixe BE, comme dans l'UBL.
            ':number' => isset($seller['vat']) ? substr($seller['vat'], 2) : null,
        ];
        $stripe = filled(config('services.stripe.secret'));
        $lines = [];
        foreach (file(resource_path("legal/{$type}-{$version}.{$locale}.txt"), FILE_IGNORE_NEW_LINES) as $line) {
            if (preg_match('/^\[(stripe|simulé)\] (.*)$/u', $line, $m)) {
                if (($m[1] === 'stripe') !== $stripe) {
                    continue;
                }
                $line = $m[2];
            }
            foreach ($values as $key => $value) {
                if (str_contains($line, $key)) {
                    if ($value === null) {
                        continue 2;
                    }
                    $line = str_replace($key, $value, $line);
                }
            }
            $lines[] = $line;
        }

        return trim(implode("\n", $lines));
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * F35 : traduction corrigée par l'administrateur. Elle remplace, pour une langue, celle du code (lang/*.json et
 * resources/js/i18n). La clé est le texte français de l'interface, comme dans les dictionnaires.
 */
class Translation extends Model
{
    public $timestamps = false;

    protected $fillable = ['locale', 'key', 'value'];

    protected static function booted(): void
    {
        static::saved(fn (self $t) => Cache::forget("translations.{$t->locale}"));
        static::deleted(fn (self $t) => Cache::forget("translations.{$t->locale}"));
    }

    /** @return array<string, string> les corrections d'une langue, lues une fois puis gardées en cache. */
    public static function overrides(string $locale): array
    {
        return Cache::rememberForever("translations.{$locale}", fn () => static::where('locale', $locale)->pluck('value', 'key')->all());
    }
}

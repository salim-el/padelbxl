<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** F35 : texte d'une page publique dans une langue, modifiable par l'administrateur. */
class Page extends Model
{
    public const CREATED_AT = null;

    protected $fillable = ['slug', 'locale', 'title', 'body', 'updated_by'];

    /** La page dans la langue demandée, sinon en français, la langue du club. */
    public static function forLocale(string $slug, string $locale): ?self
    {
        return static::where('slug', $slug)->whereIn('locale', [$locale, 'fr'])
            ->orderByRaw('locale = ? desc', [$locale])->first();
    }
}

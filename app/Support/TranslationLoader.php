<?php

namespace App\Support;

use App\Models\Translation;
use Illuminate\Contracts\Translation\Loader;
use Illuminate\Database\QueryException;

/**
 * F35 : lit les fichiers lang/*.json comme Laravel, puis y ajoute les traductions corrigées par l'administrateur.
 * Les clés sont des phrases avec des points : Translator::addLines les découperait, d'où ce chargeur.
 */
class TranslationLoader implements Loader
{
    public function __construct(private Loader $files)
    {
    }

    public function load($locale, $group, $namespace = null)
    {
        $lines = $this->files->load($locale, $group, $namespace);
        if ($group !== '*' || $namespace !== '*') {
            return $lines;
        }
        try {
            return [...$lines, ...Translation::overrides($locale)];
        } catch (QueryException) {
            // Base pas encore migrée (installation, build) : les fichiers suffisent.
            return $lines;
        }
    }

    public function addNamespace($namespace, $hint)
    {
        $this->files->addNamespace($namespace, $hint);
    }

    public function addJsonPath($path)
    {
        $this->files->addJsonPath($path);
    }

    public function namespaces()
    {
        return $this->files->namespaces();
    }
}

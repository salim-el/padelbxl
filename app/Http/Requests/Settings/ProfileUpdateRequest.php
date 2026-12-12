<?php

namespace App\Http\Requests\Settings;

use App\Rules\UniqueMailbox;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProfileUpdateRequest extends FormRequest
{
    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],

            'email' => [
                'required',
                'string',
                'lowercase',
                'email',
                'max:255',
                new UniqueMailbox($this->user()->id),
            ],

            // F21 : téléphone facultatif, langue de l'interface et des e-mails, niveau de jeu pour les appels (F11).
            'phone' => ['nullable', 'string', 'max:20', 'regex:/^\+?[0-9 .\/-]{8,20}$/'],
            'locale' => ['sometimes', 'in:fr,nl,en'],
            'level' => ['nullable', 'numeric', 'between:1,7'],
            // F21 : les rappels que le joueur veut recevoir (F16).
            'remind_match' => ['sometimes', 'boolean'],
            'remind_share' => ['sometimes', 'boolean'],

            // Changer d'adresse, c'est changer l'identifiant du compte : on redemande le mot de passe.
            'current_password' => [
                Rule::requiredIf(fn () => mb_strtolower((string) $this->input('email')) !== mb_strtolower($this->user()->email)),
                'nullable',
                'current_password',
            ],
        ];
    }
}

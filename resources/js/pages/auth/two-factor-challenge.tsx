import { Head, useForm } from '@inertiajs/react';
import { LoaderCircle } from 'lucide-react';
import { FormEventHandler } from 'react';

import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AuthLayout from '@/layouts/auth-layout';
import { useT } from '@/lib/i18n';

// Seul le personnel passe par cet écran, juste après son mot de passe.
export default function TwoFactorChallenge() {
    const t = useT();
    const { data, setData, post, processing, errors, reset } = useForm({ code: '' });

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        post('/two-factor-challenge', { onFinish: () => reset('code') });
    };

    return (
        <AuthLayout title="Code de vérification" description="Entrez le code à six chiffres affiché par votre application d’authentification.">
            <Head title={t('Code de vérification')} />

            <form onSubmit={submit} className="space-y-6">
                <div className="grid gap-2">
                    <Label htmlFor="code">{t('Code')}</Label>
                    <Input
                        id="code"
                        autoComplete="one-time-code"
                        maxLength={20}
                        autoFocus
                        value={data.code}
                        onChange={(e) => setData('code', e.target.value)}
                        className="tracking-widest"
                    />
                    <p className="text-muted-foreground text-sm">{t('Téléphone perdu ? Entrez un de vos codes de secours.')}</p>
                    <InputError message={errors.code} />
                </div>
                <Button className="w-full" disabled={processing}>
                    {processing && <LoaderCircle className="h-4 w-4 animate-spin" />}
                    {t('Valider')}
                </Button>
            </form>
        </AuthLayout>
    );
}

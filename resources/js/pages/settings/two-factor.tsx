import HeadingSmall from '@/components/heading-small';
import InputError from '@/components/input-error';
import { PasswordInput } from '@/components/password-input';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { useT } from '@/lib/i18n';
import { Head, useForm } from '@inertiajs/react';
import { FormEventHandler } from 'react';

// Codes de secours : à utiliser une fois chacun si le téléphone est perdu. Ils ne s'affichent qu'à leur création.
function RecoveryCodes({ codes, remaining }: { codes: string[] | null; remaining: number }) {
    const t = useT();
    const form = useForm({ password: '' });

    return (
        <section className="space-y-3 border-t pt-6">
            <HeadingSmall
                title={t('Codes de secours')}
                description={t('Sans votre téléphone, entrez un de ces codes à la place du code à six chiffres. Chacun ne sert qu’une fois.')}
            />
            {codes ? (
                <div role="status" className="rounded-lg border border-[#c8e64a] bg-[#f4fadc] p-3 text-sm">
                    <p className="font-semibold">{t('Notez ces codes et gardez-les à l’abri. Ils ne seront plus affichés.')}</p>
                    <ul className="mt-2 grid grid-cols-2 gap-1 font-mono select-all">
                        {codes.map((c) => (
                            <li key={c}>{c}</li>
                        ))}
                    </ul>
                </div>
            ) : (
                <p className="text-sm">{t('Codes encore valables : :count.', { count: remaining })}</p>
            )}
            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    form.post('/settings/two-factor/recovery-codes', { preserveScroll: true, onFinish: () => form.reset('password') });
                }}
                className="flex flex-wrap items-end gap-2"
            >
                <div className="grid gap-2">
                    <Label htmlFor="recovery-password">{t('Mot de passe actuel')}</Label>
                    <PasswordInput
                        id="recovery-password"
                        autoComplete="current-password"
                        value={form.data.password}
                        onChange={(e) => form.setData('password', e.target.value)}
                    />
                </div>
                <Button variant="outline" disabled={form.processing}>
                    {t('Créer de nouveaux codes')}
                </Button>
                <InputError className="w-full" message={form.errors.password} />
            </form>
        </section>
    );
}

// Écran réservé au personnel : la double authentification protège le tableau de bord, le journal et la borne.
export default function TwoFactor({
    enabled,
    qr,
    secret,
    recoveryCodes = null,
    remaining = 0,
}: {
    enabled: boolean;
    qr: string | null;
    secret: string | null;
    recoveryCodes?: string[] | null;
    remaining?: number;
}) {
    const t = useT();
    const { data, setData, post, delete: destroy, processing, errors, reset } = useForm({ code: '', password: '' });

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        const options = { preserveScroll: true, onFinish: () => reset('code', 'password') };
        if (enabled) destroy('/settings/two-factor', options);
        else post('/settings/two-factor', options);
    };

    return (
        <AppLayout breadcrumbs={[{ title: 'Double authentification', href: '/settings/two-factor' }]}>
            <Head title={t('Double authentification')} />
            <SettingsLayout>
                <div className="space-y-6">
                    <HeadingSmall
                        title={t('Double authentification')}
                        description={t(
                            'Obligatoire pour le personnel : en plus du mot de passe, un code à six chiffres change toutes les 30 secondes sur votre téléphone.',
                        )}
                    />

                    {enabled ? (
                        <p className="rounded-lg bg-[#EEF4D6] px-3 py-2 text-sm text-[#4E6600]">
                            {t('Activée. Le code vous est demandé à chaque connexion.')}
                        </p>
                    ) : (
                        <ol className="list-decimal space-y-4 pl-5 text-sm">
                            <li>
                                {t(
                                    'Installez une application d’authentification sur votre téléphone (Microsoft Authenticator, Google Authenticator, FreeOTP…).',
                                )}
                            </li>
                            <li>
                                {t('Scannez ce code avec l’application.')}
                                {qr && (
                                    <img
                                        src={qr}
                                        alt={t('Code QR à scanner avec l’application d’authentification')}
                                        className="mt-2 size-48 rounded-lg border bg-white p-2"
                                    />
                                )}
                                <span className="mt-2 block">
                                    {t('Pas d’appareil photo ? Saisissez cette clé à la main :')}{' '}
                                    <code className="bg-muted rounded px-1.5 py-0.5 font-sans break-all select-all">{secret}</code>
                                </span>
                            </li>
                            <li>{t('Entrez le code affiché par l’application pour confirmer.')}</li>
                        </ol>
                    )}

                    <form onSubmit={submit} className="space-y-4">
                        {enabled && (
                            <div className="grid gap-2">
                                <Label htmlFor="password">{t('Mot de passe actuel')}</Label>
                                <PasswordInput
                                    id="password"
                                    autoComplete="current-password"
                                    value={data.password}
                                    onChange={(e) => setData('password', e.target.value)}
                                />
                                <InputError message={errors.password} />
                            </div>
                        )}
                        <div className="grid gap-2">
                            <Label htmlFor="code">{t(enabled ? 'Code actuel, pour désactiver' : 'Code à six chiffres')}</Label>
                            <Input
                                id="code"
                                inputMode="numeric"
                                autoComplete="one-time-code"
                                pattern="[0-9]{6}"
                                maxLength={6}
                                value={data.code}
                                onChange={(e) => setData('code', e.target.value)}
                                className="w-40 tracking-widest"
                            />
                            <InputError message={errors.code} />
                        </div>
                        <Button disabled={processing} variant={enabled ? 'outline' : 'default'}>
                            {t(enabled ? 'Désactiver' : 'Activer')}
                        </Button>
                    </form>
                    {enabled && <RecoveryCodes codes={recoveryCodes} remaining={remaining} />}
                </div>
            </SettingsLayout>
        </AppLayout>
    );
}

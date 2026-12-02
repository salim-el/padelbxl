import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import LegalLayout, { clubAddress, type Club } from '@/layouts/legal-layout';
import { useT } from '@/lib/i18n';
import { type SharedData } from '@/types';
import { useForm, usePage } from '@inertiajs/react';
import { CircleCheck, Mail, MapPin, ShieldCheck } from 'lucide-react';
import { FormEventHandler } from 'react';

const MAX_MESSAGE = 2000;

// Écrire au club (T03, F5). Le message part par e-mail au club ; l'application ne le garde pas.
export default function Contact({ club, sent }: { club: Club; sent: boolean }) {
    const t = useT();
    const { auth } = usePage<SharedData>().props;
    // Un joueur connecté n'a pas à retaper son nom et son adresse.
    const { data, setData, post, processing, errors, reset } = useForm({
        name: auth.user?.name ?? '',
        email: auth.user?.email ?? '',
        message: '',
    });
    const address = clubAddress(club);

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        post(route('contact.store'), { preserveScroll: true, onSuccess: () => reset('message') });
    };

    return (
        <LegalLayout title={t('Écrire au club')} wide>
            {!club.email ? (
                <p className="mt-6">{t('Le formulaire n’est pas disponible pour le moment. Adressez-vous à l’accueil du club.')}</p>
            ) : (
                <div className="mt-8 grid gap-6 md:grid-cols-[minmax(0,1fr)_minmax(0,2fr)]">
                    <aside className="flex flex-col gap-5 rounded-2xl bg-[#0E1B2C] p-6 text-[#F7F6F1]">
                        <h2 className="text-xl font-bold">{club.name ?? 'Arena Padel Club'}</h2>
                        <p className="text-sm text-[#F7F6F1]/80">
                            {t('Une question sur une réservation, une facture ou vos données ? Le club vous répond par e-mail.')}
                        </p>
                        <ul className="flex flex-col gap-4 text-sm">
                            {address && (
                                <li className="flex gap-3">
                                    <MapPin className="text-primary size-5 shrink-0" aria-hidden />
                                    <span>{address}</span>
                                </li>
                            )}
                            <li className="flex gap-3">
                                <Mail className="text-primary size-5 shrink-0" aria-hidden />
                                <a href={`mailto:${club.email}`} className="break-all underline underline-offset-4 hover:text-white">
                                    {club.email}
                                </a>
                            </li>
                            <li className="flex gap-3 text-[#F7F6F1]/80">
                                <ShieldCheck className="text-primary size-5 shrink-0" aria-hidden />
                                <span>
                                    {t('Votre nom, votre e-mail et votre message partent par e-mail au club. L’application ne les garde pas.')}
                                </span>
                            </li>
                        </ul>
                    </aside>

                    <div className="bg-card rounded-2xl border p-6 shadow-sm">
                        {/* La zone reste dans la page : un lecteur d'écran annonce le message quand il apparaît. */}
                        <div role="status">
                            {sent && (
                                <p className="mb-5 flex items-center gap-2 rounded-xl bg-[#EEF4D6] px-4 py-3 font-medium text-[#2F6B3A]">
                                    <CircleCheck className="size-5 shrink-0" aria-hidden />
                                    {t('Message envoyé. Le club vous répondra par e-mail.')}
                                </p>
                            )}
                        </div>
                        <form onSubmit={submit} className="space-y-5" noValidate>
                            <div className="grid gap-5 md:grid-cols-2">
                                <div className="grid gap-2">
                                    <Label htmlFor="name">{t('Nom')}</Label>
                                    <Input
                                        id="name"
                                        required
                                        maxLength={100}
                                        autoComplete="name"
                                        value={data.name}
                                        onChange={(e) => setData('name', e.target.value)}
                                        aria-invalid={!!errors.name}
                                        aria-describedby={errors.name ? 'name-error' : undefined}
                                    />
                                    <InputError id="name-error" message={errors.name} />
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="email">{t('Adresse e-mail')}</Label>
                                    <Input
                                        id="email"
                                        type="email"
                                        required
                                        maxLength={255}
                                        autoComplete="email"
                                        value={data.email}
                                        onChange={(e) => setData('email', e.target.value)}
                                        aria-invalid={!!errors.email}
                                        aria-describedby={errors.email ? 'email-error' : undefined}
                                    />
                                    <InputError id="email-error" message={errors.email} />
                                </div>
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="message">{t('Message')}</Label>
                                <textarea
                                    id="message"
                                    required
                                    minLength={10}
                                    maxLength={MAX_MESSAGE}
                                    rows={8}
                                    value={data.message}
                                    onChange={(e) => setData('message', e.target.value)}
                                    aria-invalid={!!errors.message}
                                    aria-describedby={errors.message ? 'message-count message-error' : 'message-count'}
                                    className="border-input bg-card focus-visible:ring-ring w-full rounded-md border px-3 py-2 text-base focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:outline-hidden md:text-sm"
                                />
                                <div className="flex items-start justify-between gap-4">
                                    <InputError id="message-error" message={errors.message} />
                                    <span id="message-count" className="ml-auto text-xs text-[#5F6B78] tabular-nums">
                                        {data.message.length} / {MAX_MESSAGE}
                                    </span>
                                </div>
                            </div>
                            <div className="flex justify-end">
                                <Button type="submit" disabled={processing} className="w-full md:w-auto">
                                    {t('Envoyer')}
                                </Button>
                            </div>
                        </form>
                    </div>
                </div>
            )}
        </LegalLayout>
    );
}

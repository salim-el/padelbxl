import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import LegalLayout, { clubAddress, type Club } from '@/layouts/legal-layout';
import { useT } from '@/lib/i18n';
import { type SharedData } from '@/types';
import { useForm, usePage } from '@inertiajs/react';
import { CircleCheck, createLucideIcon, Mail, MapPin } from 'lucide-react';
import { FormEventHandler, useEffect, useState } from 'react';

const MAX_MESSAGE = 2000;
const MAP_CONSENT = 'carte-acceptee';

// lucide-react 1 n'a plus les logos de marque : mêmes tracés que la version 0.475 (licence ISC).
const Instagram = createLucideIcon('Instagram', [
    ['rect', { width: '20', height: '20', x: '2', y: '2', rx: '5', ry: '5', key: '2e1cvw' }],
    ['path', { d: 'M16 11.37A4 4 0 1 1 12.63 8 4 4 0 0 1 16 11.37z', key: '9exkf1' }],
    ['line', { x1: '17.5', x2: '17.51', y1: '6.5', y2: '6.5', key: 'r4j83e' }],
]);
const Facebook = createLucideIcon('Facebook', [['path', { d: 'M18 2h-3a5 5 0 0 0-5 5v3H7v4h3v8h4v-8h3l1-4h-4V7a1 1 0 0 1 1-1h3z', key: '1jg4f8' }]]);
const Youtube = createLucideIcon('Youtube', [
    [
        'path',
        {
            d: 'M2.5 17a24.12 24.12 0 0 1 0-10 2 2 0 0 1 1.4-1.4 49.56 49.56 0 0 1 16.2 0A2 2 0 0 1 21.5 7a24.12 24.12 0 0 1 0 10 2 2 0 0 1-1.4 1.4 49.55 49.55 0 0 1-16.2 0A2 2 0 0 1 2.5 17',
            key: '1q2vi4',
        },
    ],
    ['path', { d: 'm10 15 5-3-5-3z', key: '1jp15x' }],
]);

// Centre d'Anderlecht : le club et sa rue sont fictifs, la carte montre la commune.
const MAP = { lat: 50.8365, lon: 4.3083, bbox: '4.2960,50.8300,4.3210,50.8430' };

const SOCIALS = [
    { Icon: Instagram, name: 'Instagram', handle: '@arenabxl' },
    { Icon: Facebook, name: 'Facebook', handle: 'Arena Padel Club' },
    { Icon: Youtube, name: 'YouTube', handle: '@arenabxl' },
];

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
    // Le visiteur accepte la carte une fois : son navigateur s'en souvient, rien ne part au serveur.
    // Le stockage peut être bloqué (navigation privée) : on retombe alors sur le bouton.
    const [showMap, setShowMap] = useState(false);
    useEffect(() => {
        try {
            if (localStorage.getItem(MAP_CONSENT) === '1') setShowMap(true);
        } catch {
            // stockage indisponible
        }
    }, []);
    const acceptMap = () => {
        setShowMap(true);
        try {
            localStorage.setItem(MAP_CONSENT, '1');
        } catch {
            // stockage indisponible : la carte s'affiche pour cette visite seulement
        }
    };

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        post(route('contact.store'), { preserveScroll: true, onSuccess: () => reset('message') });
    };

    return (
        <LegalLayout title={t('Écrire au club')} wide>
            {!club.email ? (
                <p className="mt-6">{t('Le formulaire n’est pas disponible pour le moment. Adressez-vous à l’accueil du club.')}</p>
            ) : (
                <>
                    <div className="mt-8 grid gap-6 md:grid-cols-[minmax(0,1fr)_minmax(0,2fr)]">
                        <aside className="flex flex-col gap-5 overflow-hidden rounded-2xl bg-[#0E1B2C] text-[#F7F6F1]">
                            <img
                                src="/images/arena-800.webp"
                                srcSet="/images/arena-800.webp 800w, /images/arena-1600.webp 1600w"
                                sizes="(min-width: 768px) 340px, 100vw"
                                alt={t('Les terrains couverts du club')}
                                width={800}
                                height={450}
                                loading="lazy"
                                className="aspect-video w-full object-cover"
                            />
                            <div className="flex flex-col gap-5 px-6 pb-6">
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
                                        <span>
                                            {t(
                                                'Votre nom, votre e-mail et votre message partent par e-mail au club. L’application ne les garde pas.',
                                            )}
                                        </span>
                                    </li>
                                </ul>
                                {/* Comptes fictifs, comme le club : affichés sans lien pour ne renvoyer vers le compte de personne. */}
                                <div>
                                    <p className="mb-2 text-xs font-semibold tracking-wide text-[#F7F6F1]/60 uppercase">{t('Suivez le club')}</p>
                                    <ul className="flex flex-wrap gap-2 text-sm">
                                        {SOCIALS.map(({ Icon, name, handle }) => (
                                            <li key={name} className="flex items-center gap-2 rounded-full bg-white/10 px-3 py-1.5">
                                                <Icon className="text-primary size-4" aria-hidden />
                                                <span className="sr-only">{name} : </span>
                                                {handle}
                                            </li>
                                        ))}
                                    </ul>
                                </div>
                            </div>
                        </aside>

                        <div className="bg-card flex flex-col rounded-2xl border p-6 shadow-sm">
                            {/* La zone reste dans la page : un lecteur d'écran annonce le message quand il apparaît. */}
                            <div role="status">
                                {sent && (
                                    <p className="mb-5 flex items-center gap-2 rounded-xl bg-[#EEF4D6] px-4 py-3 font-medium text-[#2F6B3A]">
                                        <CircleCheck className="size-5 shrink-0" aria-hidden />
                                        {t('Message envoyé. Le club vous répondra par e-mail.')}
                                    </p>
                                )}
                            </div>
                            <form onSubmit={submit} className="flex flex-1 flex-col gap-5" noValidate>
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
                                <div className="flex flex-1 flex-col gap-2">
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
                                        className="border-input bg-card focus-visible:ring-ring min-h-40 w-full flex-1 resize-none rounded-md border px-3 py-2 text-base focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:outline-hidden md:text-sm"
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

                    <section aria-labelledby="acces" className="bg-card mt-6 overflow-hidden rounded-2xl border shadow-sm">
                        <h2 id="acces" className="flex items-center gap-2 px-6 pt-5 text-[22px] font-bold">
                            {t('Venir au club')}
                        </h2>
                        {address && <p className="px-6 pt-1 text-sm text-[#5F6B78]">{address}</p>}
                        <div className="relative mt-4 h-72 w-full bg-[#E6ECF2] md:h-96">
                            {/* La carte vient d'OpenStreetMap : rien ne part chez eux avant le clic du visiteur. */}
                            {showMap ? (
                                <>
                                    {/* Charte : carte passée en marine, repère vert balle. Elle reste fixe pour que le repère
                                        tombe toujours sur l'adresse ; le lien en dessous l'ouvre en grand. */}
                                    <iframe
                                        title={t('Carte du club')}
                                        src={`https://www.openstreetmap.org/export/embed.html?bbox=${MAP.bbox}&layer=mapnik`}
                                        className="pointer-events-none h-full w-full border-0 brightness-[0.72] contrast-[0.85] grayscale hue-rotate-180 invert"
                                        tabIndex={-1}
                                        loading="lazy"
                                        referrerPolicy="no-referrer"
                                    />
                                    <span aria-hidden className="pointer-events-none absolute inset-0 bg-[#1D5C7A] opacity-60 mix-blend-color" />
                                    <span aria-hidden className="pointer-events-none absolute top-1/2 left-1/2 -translate-x-1/2 -translate-y-full">
                                        <MapPin className="fill-primary size-10 text-[#0E1B2C]" strokeWidth={1.5} />
                                    </span>
                                </>
                            ) : (
                                <div className="flex h-full flex-col items-center justify-center gap-3 p-6 text-center">
                                    <MapPin className="size-8 text-[#1D5C7A]" aria-hidden />
                                    <p className="max-w-md text-sm text-[#5F6B78]">
                                        {t('La carte est fournie par OpenStreetMap. Elle se charge dès que vous l’acceptez, puis à chaque visite.')}
                                    </p>
                                    <Button type="button" variant="secondary" onClick={acceptMap}>
                                        {t('Afficher la carte')}
                                    </Button>
                                </div>
                            )}
                        </div>
                        <p className="flex flex-wrap items-center justify-between gap-2 px-6 py-3 text-xs text-[#5F6B78]">
                            <span>
                                ©{' '}
                                <a href="https://www.openstreetmap.org/copyright" className="underline">
                                    {t('les contributeurs d’OpenStreetMap')}
                                </a>
                            </span>
                            <a
                                href={`https://www.openstreetmap.org/?mlat=${MAP.lat}&mlon=${MAP.lon}#map=16/${MAP.lat}/${MAP.lon}`}
                                className="font-semibold text-[#1D5C7A] underline underline-offset-4"
                                target="_blank"
                                rel="noopener noreferrer"
                            >
                                {t('Ouvrir la carte en grand')}
                            </a>
                        </p>
                    </section>
                </>
            )}
        </LegalLayout>
    );
}

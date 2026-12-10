import LanguageSwitcher from '@/components/language-switcher';
import { Button } from '@/components/ui/button';
import { useT } from '@/lib/i18n';
import { Head, router, useForm } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';

// « emergency » : entrée avec un code de secours du gérant (F19), autorisée comme un QR code.
type Result = { result: 'granted' | 'emergency' | 'refused'; reason: string | null; first_name: string | null } | null;
const REASONS: Record<string, string> = {
    unknown: 'Code inconnu',
    revoked: 'Réservation annulée',
    wrong_court: 'Mauvais terrain',
    too_early: 'Trop tôt : accès 15 minutes avant le créneau',
    expired: 'QR code expiré',
    already_used: 'QR code déjà utilisé',
};

export default function Kiosk({ courts, result }: { courts: { id: number; name: string }[]; result: Result }) {
    const t = useT();
    const { data, setData, post, processing } = useForm({ court_id: courts[0]?.id ?? 0, token: '' });
    // F18 : la borne simulée lit le QR avec la caméra du téléphone ou de la tablette.
    const video = useRef<HTMLVideoElement>(null);
    const [camera, setCamera] = useState<'off' | 'on' | 'unavailable'>('off');
    useEffect(() => {
        if (camera !== 'on') return;
        type Detector = { detect: (v: HTMLVideoElement) => Promise<{ rawValue: string }[]> };
        const Ctor = (window as unknown as { BarcodeDetector?: new (o: { formats: string[] }) => Detector }).BarcodeDetector;
        if (!Ctor || !navigator.mediaDevices) {
            setCamera('unavailable');
            return;
        }
        const detector = new Ctor({ formats: ['qr_code'] });
        let stream: MediaStream | null = null;
        let timer = 0;
        navigator.mediaDevices
            .getUserMedia({ video: { facingMode: 'environment' } })
            .then((s) => {
                stream = s;
                if (video.current) {
                    video.current.srcObject = s;
                    void video.current.play();
                }
                timer = window.setInterval(async () => {
                    if (!video.current) return;
                    const [code] = await detector.detect(video.current);
                    if (code?.rawValue) {
                        window.clearInterval(timer);
                        setCamera('off');
                        router.post('/kiosk', { court_id: data.court_id, token: code.rawValue });
                    }
                }, 400);
            })
            .catch(() => setCamera('unavailable'));
        return () => {
            window.clearInterval(timer);
            stream?.getTracks().forEach((t) => t.stop());
        };
    }, [camera, data.court_id]);

    return (
        <div className="relative flex min-h-screen flex-col items-center justify-center gap-6 bg-[#0E1B2C] p-6 text-[#F7F6F1]">
            <LanguageSwitcher className="absolute top-4 right-4" />
            <Head title={t('Borne d’accès')}>
                <meta name="robots" content="noindex" />
            </Head>
            <div className="text-center">
                <img src="/images/logo-fond-sombre.webp" alt="ArenaBxl" width={1200} height={428} className="mx-auto h-12 w-auto" />
                <p className="font-mono text-xs font-bold tracking-widest text-[#F7F6F1] uppercase">{t('Arena Padel Club · Entrée')}</p>
                <h1 className="mt-2 text-[34px] font-bold uppercase">{t('Borne d’accès')}</h1>
            </div>
            {result && (
                <div
                    role="status"
                    className={`rounded-xl p-6 text-center text-2xl font-bold ${result.result !== 'refused' ? 'bg-[#C8E64A] text-[#0E1B2C]' : 'bg-[#CC3342] text-[#F7F6F1]'}`}
                >
                    {result.result !== 'refused'
                        ? t('Accès autorisé. Bon match, :name', { name: result.first_name ?? '' })
                        : t('Accès refusé : :reason', { reason: t(REASONS[result.reason ?? ''] ?? result.reason ?? '') })}
                </div>
            )}
            <div className="flex w-full max-w-md flex-col items-center gap-3">
                {camera === 'on' ? (
                    <video
                        ref={video}
                        muted
                        playsInline
                        className="w-full rounded-xl border-2 border-[#F7F6F1]/60"
                        aria-label={t('Image de la caméra')}
                    />
                ) : (
                    <Button type="button" onClick={() => setCamera('on')} className="w-full bg-[#C8E64A] font-bold text-[#0E1B2C] hover:bg-[#b5d23c]">
                        {t('Scanner un QR code avec la caméra')}
                    </Button>
                )}
                {camera === 'unavailable' && (
                    <p className="text-sm text-[#F7F6F1]/80">{t('Caméra indisponible sur cet appareil : saisissez le code ci-dessous.')}</p>
                )}
            </div>
            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    post('/kiosk', { onSuccess: () => setData('token', '') });
                }}
                className="flex w-full max-w-md flex-col gap-3"
            >
                <label htmlFor="court" className="text-sm font-semibold text-[#F7F6F1]/90">
                    {t('Terrain de cette borne')}
                </label>
                <select
                    id="court"
                    className="rounded-md border-2 border-[#F7F6F1]/60 bg-white p-2 text-[#0E1B2C] focus-visible:ring-2 focus-visible:ring-[#1D5C7A] focus-visible:ring-offset-2 focus-visible:ring-offset-[#F7F6F1] focus-visible:outline-none"
                    value={data.court_id}
                    onChange={(e) => setData('court_id', Number(e.target.value))}
                >
                    {courts.map((c) => (
                        <option key={c.id} value={c.id}>
                            {c.name}
                        </option>
                    ))}
                </select>
                <label htmlFor="token" className="text-sm font-semibold text-[#F7F6F1]/90">
                    {t('Contenu du QR code ou code de secours du gérant')}
                </label>
                <input
                    id="token"
                    className="rounded-md border-2 border-[#F7F6F1]/60 bg-white p-2 text-[#0E1B2C] focus-visible:ring-2 focus-visible:ring-[#1D5C7A] focus-visible:ring-offset-2 focus-visible:ring-offset-[#F7F6F1] focus-visible:outline-none"
                    value={data.token}
                    onChange={(e) => setData('token', e.target.value)}
                    autoComplete="off"
                />
                {/* Fond crème : le bouton marine par défaut disparaissait sur le fond marine de la borne. */}
                <Button
                    type="submit"
                    disabled={processing || !data.token}
                    className="bg-[#F7F6F1] text-[#0E1B2C] hover:bg-white focus-visible:ring-offset-[#0E1B2C]"
                >
                    {t('Valider')}
                </Button>
            </form>
        </div>
    );
}

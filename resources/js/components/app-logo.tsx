// Logo officiel sur le menu bleu nuit : 134 px de large au minimum (h-12), au-dessus du minimum de 120 px.
export default function AppLogo({ className = 'h-12' }: { className?: string }) {
    return <img src="/images/logo-fond-sombre.webp" alt="ArenaBxl" width={1200} height={428} className={`${className} w-auto`} />;
}

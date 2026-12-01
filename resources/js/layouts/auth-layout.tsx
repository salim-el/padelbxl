import { FlashMessages } from '@/components/flash-messages';
import AuthLayoutTemplate from '@/layouts/auth/auth-simple-layout';

export default function AuthLayout({ children, title, description, ...props }: { children: React.ReactNode; title: string; description: string }) {
    return (
        <AuthLayoutTemplate title={title} description={description} {...props}>
            {/* Trop d'essais de connexion ou page expirée : le message du serveur s'affiche ici. */}
            <FlashMessages />
            {children}
        </AuthLayoutTemplate>
    );
}

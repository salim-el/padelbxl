import { NavFooter } from '@/components/nav-footer';
import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import { Sidebar, SidebarContent, SidebarFooter, SidebarHeader, SidebarMenu, SidebarMenuButton, SidebarMenuItem } from '@/components/ui/sidebar';
import { type NavItem, type SharedData } from '@/types';
import { Link, usePage } from '@inertiajs/react';
import {
    CalendarDays,
    FileText,
    Gavel,
    Inbox,
    KeyRound,
    Languages,
    LayoutDashboard,
    LifeBuoy,
    Mail,
    QrCode,
    ScrollText,
    Shield,
    Store,
    Ticket,
    UserCog,
    UserRound,
    Users,
} from 'lucide-react';
import AppLogo from './app-logo';

const mainNavItems: NavItem[] = [
    { title: 'Planning', url: '/planning', icon: CalendarDays },
    { title: 'Mes réservations', url: '/bookings', icon: Ticket },
    { title: 'Parties ouvertes', url: '/open-matches', icon: Users },
    { title: 'Mes demandes', url: '/disputes', icon: LifeBuoy },
];

const staffNavItems: NavItem[] = [
    { title: 'Tableau de bord', url: '/admin', icon: LayoutDashboard },
    { title: 'Comptoir', url: '/admin/counter', icon: Store },
    { title: 'Demandes', url: '/admin/disputes', icon: Inbox },
    { title: 'Contestations', url: '/admin/appeals', icon: Gavel },
    { title: 'Clients', url: '/admin/clients', icon: Users },
    { title: 'Journal', url: '/admin/journal', icon: ScrollText },
    { title: 'Borne d’accès', url: '/kiosk', icon: QrCode },
];

// F35 : réservé à l'administrateur.
const adminNavItems: NavItem[] = [
    { title: 'Personnel', url: '/admin/staff', icon: UserCog },
    { title: 'Textes', url: '/admin/texts', icon: Languages },
    { title: 'Clés d’API', url: '/admin/api-keys', icon: KeyRound },
    { title: 'Documents légaux', url: '/admin/legal', icon: FileText },
];

// Ouvertes dans un nouvel onglet (NavFooter) : on garde l'écran en cours.
const footerNavItems: NavItem[] = [
    { title: 'Conditions générales', url: '/conditions-generales', icon: FileText },
    { title: 'Confidentialité', url: '/confidentialite', icon: Shield },
    { title: 'Contact', url: '/contact', icon: Mail },
];

export function AppSidebar() {
    const { auth } = usePage<SharedData>().props;
    const { url } = usePage();
    const isStaff = ['manager', 'admin'].includes(String(auth.user?.role));
    // Le personnel voit soit la gestion du club, soit son espace de joueur, jamais les deux mélangés.
    const managing = isStaff && /^\/(admin|kiosk)(\/|#|\?|$)/.test(url);

    return (
        <Sidebar collapsible="offcanvas" variant="inset">
            <SidebarHeader>
                <SidebarMenu>
                    <SidebarMenuItem>
                        <SidebarMenuButton size="lg" asChild className="h-auto justify-center py-2">
                            <Link href="/planning" prefetch>
                                <AppLogo className="h-16" />
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
            </SidebarHeader>

            <SidebarContent>
                {managing ? (
                    <>
                        <NavMain label="Gestion du club" items={staffNavItems} />
                        {auth.user?.role === 'admin' && <NavMain label="Administration" items={adminNavItems} />}
                        <NavMain label="Compte personnel" items={[{ title: 'Mon espace', url: '/bookings', icon: UserRound }]} />
                    </>
                ) : (
                    <>
                        <NavMain items={mainNavItems} />
                        {isStaff && <NavMain label="Espace gérant" items={[{ title: 'Gestion du club', url: '/admin', icon: LayoutDashboard }]} />}
                    </>
                )}
            </SidebarContent>

            <SidebarFooter>
                <NavFooter items={footerNavItems} className="mt-auto" />
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}

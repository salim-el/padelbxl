import { Breadcrumbs } from '@/components/breadcrumbs';
import LanguageSwitcher from '@/components/language-switcher';
import { SidebarTrigger } from '@/components/ui/sidebar';
import { type BreadcrumbItem as BreadcrumbItemType } from '@/types';

export function AppSidebarHeader({ breadcrumbs = [] }: { breadcrumbs?: BreadcrumbItemType[] }) {
    return (
        <header className="flex h-16 shrink-0 items-center gap-2 border-b border-[#17304A] bg-[#0E1B2C] px-6 text-[#F7F6F1] md:px-4">
            <div className="flex items-center gap-2 [&_[aria-current=page]]:text-[#F7F6F1] [&_a:hover]:text-[#F7F6F1] [&_ol]:text-[#F7F6F1]/80">
                <SidebarTrigger className="-ml-1 text-[#F7F6F1] hover:bg-[#17304A] hover:text-[#F7F6F1]" />
                <Breadcrumbs breadcrumbs={breadcrumbs} />
            </div>
            <LanguageSwitcher className="ml-auto" />
        </header>
    );
}

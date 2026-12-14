import { PageHeader } from '@/components/page-header';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import AppLayout from '@/layouts/app-layout';
import { useT } from '@/lib/i18n';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { MoreHorizontal, Search } from 'lucide-react';
import { useRef, useState } from 'react';

type Account = { id: number; name: string; email: string; verified: boolean; role: string; status: string; created_at: string | null };
type Page<T> = { data: T[]; current_page: number; last_page: number; total: number; prev_page_url: string | null; next_page_url: string | null };

const pill = 'inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-semibold';

// Fenêtre de pages : toujours la 1re, la dernière et les voisines de la page courante ; le reste masqué par « … ».
function pageList(current: number, last: number): (number | '…')[] {
    const out: (number | '…')[] = [];
    for (let p = 1; p <= last; p++) {
        if (p === 1 || p === last || Math.abs(p - current) <= 1) out.push(p);
        else if (out[out.length - 1] !== '…') out.push('…');
    }
    return out;
}
const ROLES: Record<string, string> = { player: 'Joueur', manager: 'Gérant', admin: 'Administrateur' };
const ACCOUNT: Record<string, [string, string]> = {
    active: ['Actif', 'bg-[#EEF4D6] text-[#4E6600]'],
    suspended: ['Suspendu', 'bg-[#FCE6E8] text-[#9E2833]'],
    revoked: ['Révoqué', 'bg-[#FCE6E8] text-[#9E2833]'],
    pending: ['En attente', 'bg-[#E6ECF2] text-[#17304A]'],
};

// Liste des comptes, sortie du tableau de bord : le gérant la consulte, il ne la surveille pas.
export default function Clients({ users, search }: { users: Page<Account>; search: string }) {
    const t = useT();
    const { errors } = usePage<{ errors: Record<string, string> }>().props;
    const [q, setQ] = useState(search);
    // Autocomplétion : en frappant, on propose les noms et e-mails des comptes qui commencent par la saisie.
    // Liste déroulante faite main : le <datalist> natif ne rouvre pas son popup quand les options arrivent après le fetch.
    const [suggestions, setSuggestions] = useState<string[]>([]);
    const [open, setOpen] = useState(false);
    const [active, setActive] = useState(-1);
    const timer = useRef<ReturnType<typeof setTimeout>>(undefined);
    const onType = (value: string) => {
        setQ(value);
        clearTimeout(timer.current);
        if (value.trim() === '') {
            setSuggestions([]);
            setOpen(false);
            return;
        }
        timer.current = setTimeout(() => {
            fetch(`/admin/clients/suggest?q=${encodeURIComponent(value)}`, { headers: { Accept: 'application/json' } })
                .then((r) => (r.ok ? r.json() : []))
                .then((list: unknown) => {
                    const items = Array.isArray(list) ? (list as string[]) : [];
                    setSuggestions(items);
                    setActive(-1);
                    setOpen(items.length > 0);
                })
                .catch(() => {
                    setSuggestions([]);
                    setOpen(false);
                });
        }, 200);
    };
    const go = (value: string) => {
        setOpen(false);
        router.get('/admin/clients', value ? { q: value } : {}, { preserveScroll: true, preserveState: true });
    };
    const pick = (s: string) => {
        setQ(s);
        go(s);
    };
    const onKey = (e: React.KeyboardEvent) => {
        if (!open || suggestions.length === 0) return;
        if (e.key === 'ArrowDown') {
            e.preventDefault();
            setActive((i) => Math.min(i + 1, suggestions.length - 1));
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            setActive((i) => Math.max(i - 1, 0));
        } else if (e.key === 'Enter' && active >= 0) {
            e.preventDefault();
            pick(suggestions[active]);
        } else if (e.key === 'Escape') {
            setOpen(false);
        }
    };
    const find = (e: React.FormEvent) => {
        e.preventDefault();
        go(q);
    };
    // Le menu d'actions, partagé par la table (desktop) et les cartes (mobile).
    const rowActions = (u: Account) =>
        u.role !== 'player' ? null : (
            <DropdownMenu>
                <DropdownMenuTrigger asChild>
                    <Button variant="outline" size="sm" aria-label={t('Actions')}>
                        <MoreHorizontal className="size-4" aria-hidden />
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end">
                    {u.status === 'suspended' && <DropdownMenuItem onSelect={() => reactivate(u)}>{t('Réactiver')}</DropdownMenuItem>}
                    {u.status === 'active' && (
                        <DropdownMenuItem onSelect={() => setTarget({ user: u, action: 'credits' })}>{t('Offrir un avoir')}</DropdownMenuItem>
                    )}
                    {u.status === 'active' && (
                        <DropdownMenuItem onSelect={() => setTarget({ user: u, action: 'suspend' })} className="text-[#CC3342] focus:text-[#CC3342]">
                            {t('Suspendre')}
                        </DropdownMenuItem>
                    )}
                    {['active', 'suspended'].includes(u.status) && (
                        <DropdownMenuItem onSelect={() => setTarget({ user: u, action: 'revoke' })} className="text-[#CC3342] focus:text-[#CC3342]">
                            {t('Révoquer')}
                        </DropdownMenuItem>
                    )}
                </DropdownMenuContent>
            </DropdownMenu>
        );

    // Dans les cartes (mobile/tablette), les actions s'affichent en ligne plutôt que dans un menu.
    const rowActionsInline = (u: Account) =>
        u.role !== 'player' ? null : (
            <div className="flex gap-2 border-t pt-2">
                {u.status === 'suspended' && (
                    <Button variant="outline" size="sm" className="flex-1 text-xs" onClick={() => reactivate(u)}>
                        {t('Réactiver')}
                    </Button>
                )}
                {u.status === 'active' && (
                    <Button variant="outline" size="sm" className="flex-1 text-xs" onClick={() => setTarget({ user: u, action: 'credits' })}>
                        {t('Offrir un avoir')}
                    </Button>
                )}
                {u.status === 'active' && (
                    <Button
                        variant="outline"
                        size="sm"
                        className="flex-1 text-xs text-[#CC3342]"
                        onClick={() => setTarget({ user: u, action: 'suspend' })}
                    >
                        {t('Suspendre')}
                    </Button>
                )}
                {['active', 'suspended'].includes(u.status) && (
                    <Button
                        variant="outline"
                        size="sm"
                        className="flex-1 text-xs text-[#CC3342]"
                        onClick={() => setTarget({ user: u, action: 'revoke' })}
                    >
                        {t('Révoquer')}
                    </Button>
                )}
            </div>
        );

    const reactivate = (u: Account) => {
        if (confirm(t('Réactiver le compte de :name ?', { name: u.name })))
            router.post(`/admin/users/${u.id}/reactivate`, {}, { preserveScroll: true });
    };
    // F28 : suspension et révocation toujours motivées ; le motif part chez le joueur.
    // F15 : un avoir offert par le club garde son motif au journal.
    const [target, setTarget] = useState<{ user: Account; action: 'suspend' | 'revoke' | 'credits' } | null>(null);
    // Le montant part en centimes (transform ci-dessous) : l'erreur du serveur revient donc sous « cents ».
    const decision = useForm<{ reason: string; days: string; euros: string; cents?: number }>({ reason: '', days: '7', euros: '' });
    const confirmDecision = (e: React.FormEvent) => {
        e.preventDefault();
        if (!target) return;
        decision.transform((d) =>
            target.action === 'suspend'
                ? { reason: d.reason, days: d.days === '' ? null : Number(d.days) }
                : target.action === 'credits'
                  ? { reason: d.reason, cents: Math.round(Number(d.euros) * 100) }
                  : { reason: d.reason },
        );
        decision.post(`/admin/users/${target.user.id}/${target.action}`, {
            preserveScroll: true,
            onSuccess: () => {
                setTarget(null);
                decision.reset();
            },
        });
    };

    return (
        <AppLayout
            breadcrumbs={[
                { title: t('Tableau de bord'), href: '/admin' },
                { title: t('Clients'), href: '/admin/clients' },
            ]}
        >
            <Head title={t('Clients')} />
            <div className="flex flex-col gap-6 p-4">
                <PageHeader eyebrow={t('Espace gérant')} title={t('Clients')} />
                <section className="flex flex-col gap-2">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <h2 className="text-[22px] font-bold">
                            {t('Comptes')} <span className="text-muted-foreground text-sm font-normal">({users.total})</span>
                        </h2>
                        <form onSubmit={find} role="search" className="flex gap-2">
                            <label htmlFor="q" className="sr-only">
                                {t('Rechercher un compte')}
                            </label>
                            <div className="relative">
                                <Search
                                    className="text-muted-foreground pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2"
                                    aria-hidden
                                />
                                <input
                                    id="q"
                                    type="search"
                                    role="combobox"
                                    aria-expanded={open}
                                    aria-controls="comptes-suggest"
                                    aria-autocomplete="list"
                                    autoComplete="off"
                                    value={q}
                                    onChange={(e) => onType(e.target.value)}
                                    onKeyDown={onKey}
                                    onFocus={() => suggestions.length > 0 && setOpen(true)}
                                    onBlur={() => setTimeout(() => setOpen(false), 120)}
                                    placeholder={t('Nom ou e-mail')}
                                    className="bg-card w-48 rounded-lg border py-1.5 pr-3 pl-9 text-sm focus-visible:ring-2 focus-visible:ring-[#1D5C7A] focus-visible:outline-none sm:w-64"
                                />
                                {open && suggestions.length > 0 && (
                                    <ul
                                        id="comptes-suggest"
                                        role="listbox"
                                        className="bg-card absolute top-full right-0 left-0 z-20 mt-1 max-h-64 overflow-auto rounded-lg border py-1 text-sm shadow-md"
                                    >
                                        {suggestions.map((s, i) => (
                                            <li
                                                key={s}
                                                role="option"
                                                aria-selected={i === active}
                                                onMouseDown={(e) => {
                                                    e.preventDefault();
                                                    pick(s);
                                                }}
                                                onMouseEnter={() => setActive(i)}
                                                className={`cursor-pointer px-3 py-1.5 ${i === active ? 'bg-[#EEF4D6] text-[#4E6600]' : 'hover:bg-[#F7F6F1]'}`}
                                            >
                                                {s}
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </div>
                            <Button type="submit" variant="outline" size="sm">
                                {t('Rechercher')}
                            </Button>
                        </form>
                    </div>
                    <div className="bg-card relative hidden overflow-x-auto rounded-xl border lg:block">
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="text-muted-foreground border-b bg-[#F7F6F1] text-left text-xs font-semibold tracking-wide uppercase">
                                    <th className="p-3">{t('Nom')}</th>
                                    <th className="p-3">{t('E-mail')}</th>
                                    <th className="p-3">{t('E-mail confirmé')}</th>
                                    <th className="p-3">{t('Rôle')}</th>
                                    <th className="p-3">{t('Statut')}</th>
                                    <th className="p-3">{t('Inscrit le')}</th>
                                    <th className="p-3">
                                        <span className="sr-only">{t('Action')}</span>
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {users.data.length === 0 && (
                                    <tr>
                                        <td colSpan={7} className="text-muted-foreground p-3 text-center">
                                            {t('Aucun compte ne correspond à « :search ».', { search })}
                                        </td>
                                    </tr>
                                )}
                                {users.data.map((u) => {
                                    const [label, style] = ACCOUNT[u.status] ?? [u.status, 'bg-muted text-muted-foreground'];
                                    return (
                                        <tr key={u.id} className="border-b transition-colors last:border-0 hover:bg-[#F7F6F1]">
                                            <td className="p-3">{u.name}</td>
                                            <td className="p-3">{u.email}</td>
                                            <td className="p-3">
                                                <span
                                                    className={`${pill} ${u.verified ? 'bg-[#EEF4D6] text-[#4E6600]' : 'bg-[#ECEAE3] text-[#5F6B78]'}`}
                                                >
                                                    {u.verified ? t('Confirmé') : t('Non confirmé')}
                                                </span>
                                            </td>
                                            <td className="p-3">{t(ROLES[u.role] ?? u.role)}</td>
                                            <td className="p-3">
                                                <span className={`${pill} ${style}`}>{t(label)}</span>
                                            </td>
                                            <td className="p-3 whitespace-nowrap">{u.created_at}</td>
                                            <td className="p-3 text-right">{rowActions(u)}</td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                    {/* Mobile : une carte par compte, la table de 7 colonnes ne tient pas sur un téléphone. */}
                    <ul className="flex flex-col gap-2 lg:hidden">
                        {users.data.length === 0 && (
                            <li className="bg-card text-muted-foreground rounded-xl border p-3 text-center text-sm">
                                {t('Aucun compte ne correspond à « :search ».', { search })}
                            </li>
                        )}
                        {users.data.map((u) => {
                            const [label, style] = ACCOUNT[u.status] ?? [u.status, 'bg-muted text-muted-foreground'];
                            return (
                                <li key={u.id} className="bg-card flex flex-col gap-2 rounded-xl border p-3 text-sm">
                                    <div className="min-w-0">
                                        <p className="font-semibold">{u.name}</p>
                                        <p className="text-muted-foreground truncate">{u.email}</p>
                                    </div>
                                    <div className="flex flex-wrap items-center gap-1">
                                        <span className={`${pill} bg-[#E6ECF2] text-[#17304A]`}>{t(ROLES[u.role] ?? u.role)}</span>
                                        <span className={`${pill} ${u.verified ? 'bg-[#EEF4D6] text-[#4E6600]' : 'bg-[#ECEAE3] text-[#5F6B78]'}`}>
                                            {u.verified ? t('Confirmé') : t('Non confirmé')}
                                        </span>
                                        <span className={`${pill} ${style}`}>{t(label)}</span>
                                    </div>
                                    <p className="text-muted-foreground text-xs">
                                        {t('Inscrit le')} : {u.created_at}
                                    </p>
                                    {rowActionsInline(u)}
                                </li>
                            );
                        })}
                    </ul>
                    {errors.account && (
                        <p role="alert" className="text-sm text-[#9E2833]">
                            {errors.account}
                        </p>
                    )}
                    {target && (
                        <form
                            onSubmit={confirmDecision}
                            className={`flex flex-col gap-3 rounded-xl border p-4 text-sm ${target.action === 'credits' ? 'bg-card' : 'border-[#CC3342]/40 bg-[#FCE6E8]'}`}
                        >
                            <p className="font-semibold">
                                {target.action === 'suspend'
                                    ? t('Suspendre le compte de :name', { name: target.user.name })
                                    : target.action === 'credits'
                                      ? t('Offrir un avoir à :name', { name: target.user.name })
                                      : t('Révoquer définitivement le compte de :name', { name: target.user.name })}
                            </p>
                            <label className="flex flex-col gap-1">
                                {target.action === 'credits' ? t('Motif (gardé dans le journal)') : t('Motif (envoyé au joueur)')}
                                <textarea
                                    required
                                    minLength={10}
                                    rows={3}
                                    value={decision.data.reason}
                                    onChange={(e) => decision.setData('reason', e.target.value)}
                                    className="rounded-lg border border-[#DAD7CC] bg-white p-2"
                                />
                            </label>
                            {target.action === 'suspend' && (
                                <label className="flex flex-col gap-1">
                                    {t('Durée')}
                                    <select
                                        value={decision.data.days}
                                        onChange={(e) => decision.setData('days', e.target.value)}
                                        className="h-9 w-56 rounded-md border border-[#DAD7CC] bg-white px-2"
                                    >
                                        {[1, 3, 7, 14, 30, 90].map((d) => (
                                            <option key={d} value={d}>
                                                {d > 1 ? t(':n jours', { n: d }) : t(':n jour', { n: d })}
                                            </option>
                                        ))}
                                        <option value="">{t('Jusqu’à nouvelle décision')}</option>
                                    </select>
                                </label>
                            )}
                            {target.action === 'credits' && (
                                <label className="flex flex-col gap-1">
                                    {t('Montant en euros')}
                                    <input
                                        required
                                        type="number"
                                        min={1}
                                        max={1000}
                                        step="0.01"
                                        value={decision.data.euros}
                                        onChange={(e) => decision.setData('euros', e.target.value)}
                                        className="h-9 w-56 rounded-md border border-[#DAD7CC] bg-white px-2"
                                    />
                                </label>
                            )}
                            {decision.errors.cents && (
                                <p role="alert" className="text-[#9E2833]">
                                    {decision.errors.cents}
                                </p>
                            )}
                            {decision.errors.reason && (
                                <p role="alert" className="text-[#9E2833]">
                                    {decision.errors.reason}
                                </p>
                            )}
                            <div className="flex gap-2">
                                <Button
                                    type="submit"
                                    disabled={decision.processing}
                                    variant={target.action === 'credits' ? 'default' : 'destructive'}
                                >
                                    {target.action === 'suspend' ? t('Suspendre') : target.action === 'credits' ? t('Offrir') : t('Révoquer')}
                                </Button>
                                <Button type="button" variant="outline" onClick={() => setTarget(null)}>
                                    {t('Annuler')}
                                </Button>
                            </div>
                        </form>
                    )}
                    {users.last_page > 1 && (
                        <nav aria-label={t('Pages des comptes')} className="flex flex-wrap items-center justify-between gap-2 text-sm">
                            <span className="text-muted-foreground">
                                {t('Page :current sur :last', { current: users.current_page, last: users.last_page })}
                            </span>
                            <div className="flex items-center gap-1">
                                {users.prev_page_url ? (
                                    <Link
                                        href={users.prev_page_url}
                                        preserveScroll
                                        aria-label={t('Précédent')}
                                        className="bg-card rounded-lg border px-2.5 py-1.5 font-semibold transition hover:border-[#C8E64A] hover:bg-[#EEF4D6]"
                                    >
                                        ‹
                                    </Link>
                                ) : (
                                    <span className="text-muted-foreground rounded-lg border px-2.5 py-1.5">‹</span>
                                )}
                                {pageList(users.current_page, users.last_page).map((p, i) =>
                                    p === '…' ? (
                                        <span key={`gap-${i}`} className="text-muted-foreground px-1">
                                            …
                                        </span>
                                    ) : p === users.current_page ? (
                                        <span
                                            key={p}
                                            aria-current="page"
                                            className="min-w-9 rounded-lg border border-[#C8E64A] bg-[#C8E64A] px-3 py-1.5 text-center font-semibold text-[#0E1B2C]"
                                        >
                                            {p}
                                        </span>
                                    ) : (
                                        <Link
                                            key={p}
                                            href={`/admin/clients?${new URLSearchParams({ ...(search ? { q: search } : {}), page: String(p) })}`}
                                            preserveScroll
                                            className="bg-card min-w-9 rounded-lg border px-3 py-1.5 text-center transition hover:border-[#C8E64A] hover:bg-[#EEF4D6]"
                                        >
                                            {p}
                                        </Link>
                                    ),
                                )}
                                {users.next_page_url ? (
                                    <Link
                                        href={users.next_page_url}
                                        preserveScroll
                                        aria-label={t('Suivant')}
                                        className="bg-card rounded-lg border px-2.5 py-1.5 font-semibold transition hover:border-[#C8E64A] hover:bg-[#EEF4D6]"
                                    >
                                        ›
                                    </Link>
                                ) : (
                                    <span className="text-muted-foreground rounded-lg border px-2.5 py-1.5">›</span>
                                )}
                            </div>
                        </nav>
                    )}
                </section>
            </div>
        </AppLayout>
    );
}

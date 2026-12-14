import { PageHeader } from '@/components/page-header';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import AppLayout from '@/layouts/app-layout';
import { useT } from '@/lib/i18n';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { MoreHorizontal } from 'lucide-react';
import { useRef, useState } from 'react';

type Account = { id: number; name: string; email: string; verified: boolean; role: string; status: string; created_at: string | null };
type Page<T> = { data: T[]; current_page: number; last_page: number; total: number; prev_page_url: string | null; next_page_url: string | null };

const pill = 'inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-semibold';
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
    const [suggestions, setSuggestions] = useState<string[]>([]);
    const timer = useRef<ReturnType<typeof setTimeout>>(undefined);
    const onType = (value: string) => {
        setQ(value);
        clearTimeout(timer.current);
        if (value.trim() === '') {
            setSuggestions([]);
            return;
        }
        timer.current = setTimeout(() => {
            fetch(`/admin/clients/suggest?q=${encodeURIComponent(value)}`, { headers: { Accept: 'application/json' } })
                .then((r) => (r.ok ? r.json() : []))
                .then((list: unknown) => setSuggestions(Array.isArray(list) ? (list as string[]) : []))
                .catch(() => setSuggestions([]));
        }, 200);
    };
    const find = (e: React.FormEvent) => {
        e.preventDefault();
        router.get('/admin/clients', q ? { q } : {}, { preserveScroll: true, preserveState: true });
    };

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
                            <input
                                id="q"
                                type="search"
                                list="comptes-suggest"
                                value={q}
                                onChange={(e) => onType(e.target.value)}
                                placeholder={t('Nom ou e-mail')}
                                className="bg-card rounded-md border px-3 py-1.5 text-sm"
                            />
                            <datalist id="comptes-suggest">
                                {suggestions.map((s) => (
                                    <option key={s} value={s} />
                                ))}
                            </datalist>
                            <Button type="submit" variant="outline" size="sm">
                                {t('Rechercher')}
                            </Button>
                        </form>
                    </div>
                    <div className="bg-card relative overflow-x-auto rounded-xl border">
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="border-b text-left">
                                    <th className="p-2">{t('Nom')}</th>
                                    <th className="p-2">{t('E-mail')}</th>
                                    <th className="p-2">{t('E-mail confirmé')}</th>
                                    <th className="p-2">{t('Rôle')}</th>
                                    <th className="p-2">{t('Statut')}</th>
                                    <th className="p-2">{t('Inscrit le')}</th>
                                    <th className="p-2">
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
                                        <tr key={u.id} className="border-b last:border-0">
                                            <td className="p-2">{u.name}</td>
                                            <td className="p-2">{u.email}</td>
                                            <td className="p-2">
                                                <span
                                                    className={`${pill} ${u.verified ? 'bg-[#EEF4D6] text-[#4E6600]' : 'bg-[#ECEAE3] text-[#5F6B78]'}`}
                                                >
                                                    {u.verified ? t('Confirmé') : t('Non confirmé')}
                                                </span>
                                            </td>
                                            <td className="p-2">{t(ROLES[u.role] ?? u.role)}</td>
                                            <td className="p-2">
                                                <span className={`${pill} ${style}`}>{t(label)}</span>
                                            </td>
                                            <td className="p-2 whitespace-nowrap">{u.created_at}</td>
                                            <td className="p-2 text-right">
                                                {u.role === 'player' && (
                                                    <DropdownMenu>
                                                        <DropdownMenuTrigger asChild>
                                                            <Button variant="outline" size="sm" aria-label={t('Actions')}>
                                                                <MoreHorizontal className="size-4" aria-hidden />
                                                            </Button>
                                                        </DropdownMenuTrigger>
                                                        <DropdownMenuContent align="end">
                                                            {u.status === 'suspended' && (
                                                                <DropdownMenuItem onSelect={() => reactivate(u)}>{t('Réactiver')}</DropdownMenuItem>
                                                            )}
                                                            {u.status === 'active' && (
                                                                <DropdownMenuItem onSelect={() => setTarget({ user: u, action: 'credits' })}>
                                                                    {t('Offrir un avoir')}
                                                                </DropdownMenuItem>
                                                            )}
                                                            {u.status === 'active' && (
                                                                <DropdownMenuItem
                                                                    onSelect={() => setTarget({ user: u, action: 'suspend' })}
                                                                    className="text-[#CC3342] focus:text-[#CC3342]"
                                                                >
                                                                    {t('Suspendre')}
                                                                </DropdownMenuItem>
                                                            )}
                                                            {['active', 'suspended'].includes(u.status) && (
                                                                <DropdownMenuItem
                                                                    onSelect={() => setTarget({ user: u, action: 'revoke' })}
                                                                    className="text-[#CC3342] focus:text-[#CC3342]"
                                                                >
                                                                    {t('Révoquer')}
                                                                </DropdownMenuItem>
                                                            )}
                                                        </DropdownMenuContent>
                                                    </DropdownMenu>
                                                )}
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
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
                        <nav aria-label={t('Pages des comptes')} className="flex items-center justify-end gap-3 text-sm">
                            {users.prev_page_url ? (
                                <Link href={users.prev_page_url} preserveScroll className="underline">
                                    ‹ {t('Précédent')}
                                </Link>
                            ) : (
                                <span className="text-muted-foreground">‹ {t('Précédent')}</span>
                            )}
                            <span>{t('Page :current sur :last', { current: users.current_page, last: users.last_page })}</span>
                            {users.next_page_url ? (
                                <Link href={users.next_page_url} preserveScroll className="underline">
                                    {t('Suivant')} ›
                                </Link>
                            ) : (
                                <span className="text-muted-foreground">{t('Suivant')} ›</span>
                            )}
                        </nav>
                    )}
                </section>
            </div>
        </AppLayout>
    );
}

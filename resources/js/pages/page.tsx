import LegalLayout from '@/layouts/legal-layout';

type Page = { slug: string; title: string; body: string; version?: string };

// F35 : page ou document légal dont l'administrateur écrit le texte. Une ligne vide sépare deux paragraphes ; le texte n'est jamais lu comme du HTML.
export default function PublicPage({ page }: { page: Page }) {
    return (
        <LegalLayout title={page.title} version={page.version}>
            <div className="mt-8 space-y-4">
                {page.body
                    .split(/\n\s*\n/)
                    .filter((p) => p.trim() !== '')
                    .map((p, i) => (
                        <p key={i} className="whitespace-pre-line">
                            {p.trim()}
                        </p>
                    ))}
            </div>
        </LegalLayout>
    );
}

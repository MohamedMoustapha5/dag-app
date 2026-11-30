import { Link, usePage } from '@inertiajs/react';
import { ArrowRight, CalendarDays } from 'lucide-react';
import type { ReactNode } from 'react';
import type { Auth } from '@/types';

export type ActionAttendue = { libelle: string; href: string };

type Props = {
    image: string;
    espace?: string;
    /** The company or organisation, when it is not the person's own name. */
    structure?: string;
    message?: string;
    actions?: ActionAttendue[];
    children?: ReactNode;
};

function dateDuJour(maintenant: Date): string {
    const date = new Intl.DateTimeFormat('fr-FR', {
        weekday: 'long',
        day: 'numeric',
        month: 'long',
        year: 'numeric',
    }).format(maintenant);

    return date.charAt(0).toUpperCase() + date.slice(1);
}

/**
 * Welcomes the signed-in person at the top of their dashboard with the date,
 * optional context and relevant actions.
 */
export default function AccueilEspace({
    image,
    espace,
    structure,
    message,
    actions = [],
    children,
}: Props) {
    const { auth } = usePage<{ auth: Auth }>().props;
    const maintenant = new Date();

    return (
        <div
            className="espace-hero espace-accueil"
            style={{ backgroundImage: `url('${image}')` }}
        >
            <div className="espace-hero-overlay" />
            <div className="espace-hero-content">
                <p className="espace-accueil-surtitre">
                    {espace && (
                        <span className="espace-accueil-espace">{espace}</span>
                    )}
                    <span className="espace-accueil-date">
                        <CalendarDays size={13} aria-hidden="true" />
                        {dateDuJour(maintenant)}
                    </span>
                </p>
                <h1 className="espace-accueil-titre">
                    <span>Bienvenue dans votre espace,</span>
                    <span translate="no">{auth.user.name}</span>
                </h1>
                {structure && structure !== auth.user.name && (
                    <p className="espace-accueil-structure" translate="no">
                        {structure}
                    </p>
                )}
                {message && <p className="espace-accueil-message">{message}</p>}
                {actions.length > 0 && (
                    <div className="espace-accueil-actions">
                        {actions.map((action) => (
                            <Link key={action.libelle} href={action.href}>
                                <span>{action.libelle}</span>
                                <ArrowRight size={14} aria-hidden="true" />
                            </Link>
                        ))}
                    </div>
                )}
                {children}
            </div>
        </div>
    );
}

import { Head, Link, useForm } from '@inertiajs/react';
import {
    AlertCircle,
    ArrowLeft,
    CalendarDays,
    Loader2,
    MapPin,
    MonitorSmartphone,
    ShieldCheck,
    UserRound,
    Users,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { libelleFraisInscription } from '@/lib/frais-inscription';
import espaceApprenant from '@/routes/espace-apprenant';
import inscriptions from '@/routes/espace-apprenant/inscriptions';

type Session = {
    id: string;
    formation: string;
    categorie: string;
    nomComplet: string;
    telephone: string | null;
    dateNaissance: string | null;
    ville: string | null;
    lieu: string | null;
    mode: string | null;
    formateur: string | null;
    dateDebut: string | null;
    dateFin: string | null;
    placesRestantes: number;
    prix: string | null;
    ouverte: boolean;
};

type Props = {
    session: Session;
};

const MODE_LABEL: Record<string, string> = {
    PRESENTIEL: 'Présentiel',
    EN_LIGNE: 'En ligne',
    LES_DEUX: 'Présentiel et en ligne',
};

const ETAPES = [
    {
        titre: 'Je renseigne mes informations',
        texte: 'Nom complet, téléphone et date de naissance.',
    },
    {
        titre: "Je règle les frais d'inscription",
        texte: 'Le paiement est disponible immédiatement après mon inscription.',
    },
    {
        titre: 'Ma place est confirmée',
        texte: 'Dès que mon paiement est confirmé.',
    },
];

const MOYENS = ['Orange Money', 'MTN MoMo', 'Carte bancaire'];

function formaterDate(iso: string | null): string | null {
    if (iso === null) {
        return null;
    }

    return new Intl.DateTimeFormat('fr-FR', {
        day: 'numeric',
        month: 'long',
        year: 'numeric',
    }).format(new Date(`${iso}T00:00:00`));
}

function dureeEnJours(debut: string | null, fin: string | null): number | null {
    if (debut === null || fin === null) {
        return null;
    }

    const jours =
        (new Date(`${fin}T00:00:00`).getTime() -
            new Date(`${debut}T00:00:00`).getTime()) /
            86_400_000 +
        1;

    return jours > 0 ? Math.round(jours) : null;
}

export default function InscriptionCreate({ session }: Props) {
    const form = useForm<{
        nom: string;
        telephone: string;
        date_naissance: string;
    }>({
        nom: session.nomComplet,
        telephone: session.telephone ?? '',
        date_naissance: session.dateNaissance ?? '',
    });
    const disponible =
        session.ouverte && session.placesRestantes > 0 && session.prix !== null;
    const informationsCompletes =
        form.data.nom.trim() !== '' &&
        form.data.telephone.trim() !== '' &&
        form.data.date_naissance !== '';

    const envoyer = () => {
        form.post(inscriptions.store(session.id).url, {
            preserveScroll: true,
        });
    };

    const debut = formaterDate(session.dateDebut);
    const fin = formaterDate(session.dateFin);
    const duree = dureeEnJours(session.dateDebut, session.dateFin);

    const details: {
        icone: LucideIcon;
        libelle: string;
        valeur: string | null;
    }[] = [
        {
            icone: CalendarDays,
            libelle: 'Dates',
            valeur:
                debut && fin
                    ? `Du ${debut} au ${fin}${duree ? ` · ${duree} jours` : ''}`
                    : (debut ?? 'À préciser'),
        },
        {
            icone: MapPin,
            libelle: 'Lieu',
            valeur:
                [session.ville, session.lieu]
                    .filter(Boolean)
                    .filter(
                        (valeur, index, liste) =>
                            liste.indexOf(valeur) === index,
                    )
                    .join(' — ') || null,
        },
        {
            icone: MonitorSmartphone,
            libelle: 'Format',
            valeur: session.mode
                ? (MODE_LABEL[session.mode] ?? session.mode)
                : null,
        },
        {
            icone: UserRound,
            libelle: 'Formateur',
            valeur: session.formateur,
        },
        {
            icone: Users,
            libelle: 'Places restantes',
            valeur:
                session.placesRestantes > 0
                    ? `${session.placesRestantes} place${session.placesRestantes > 1 ? 's' : ''}`
                    : 'Complet',
        },
    ];

    const raisonIndisponible = !session.ouverte
        ? 'Les inscriptions à cette session ne sont pas ouvertes.'
        : session.prix === null
          ? "Les frais d'inscription de cette session ne sont pas encore publiés."
          : 'Cette session est complète.';

    return (
        <>
            <Head title="Mon inscription" />

            <Link
                href={espaceApprenant.formations()}
                className="link-action inscription-retour"
            >
                <ArrowLeft size={15} />
                Retour aux formations
            </Link>

            <div
                className="espace-hero"
                style={{
                    backgroundImage:
                        "url('/images/photos/formation-digital-marketing.jpg')",
                }}
            >
                <div className="espace-hero-overlay" />
                <div className="espace-hero-content">
                    <span className="inscription-hero-tag">
                        {session.categorie}
                    </span>
                    <h1>{session.formation}</h1>
                    <p>
                        Confirmez vos coordonnées, indiquez votre date de
                        naissance et accédez directement au paiement.
                    </p>
                </div>
            </div>

            <div className="inscription-layout">
                <div>
                    <section className="card inscription-details">
                        <h2>Détails de la session</h2>
                        <ul>
                            {details
                                .filter((detail) => detail.valeur)
                                .map((detail) => (
                                    <li key={detail.libelle}>
                                        <span className="inscription-detail-icone">
                                            <detail.icone size={18} />
                                        </span>
                                        <span>
                                            <span className="inscription-detail-libelle">
                                                {detail.libelle}
                                            </span>
                                            <span className="inscription-detail-valeur">
                                                {detail.valeur}
                                            </span>
                                        </span>
                                    </li>
                                ))}
                        </ul>
                    </section>

                    <section className="card inscription-dossier">
                        <h2>Vos informations</h2>
                        <p>
                            Ces coordonnées seront utilisées pour votre
                            inscription et votre suivi.
                        </p>
                        <div className="form-row-2">
                            <div>
                                <label htmlFor="nom">Nom complet</label>
                                <input
                                    id="nom"
                                    type="text"
                                    autoComplete="name"
                                    maxLength={191}
                                    required
                                    value={form.data.nom}
                                    aria-invalid={Boolean(form.errors.nom)}
                                    onChange={(event) =>
                                        form.setData('nom', event.target.value)
                                    }
                                />
                                {form.errors.nom && (
                                    <p
                                        role="alert"
                                        className="pieces-dossier-erreur"
                                    >
                                        {form.errors.nom}
                                    </p>
                                )}
                            </div>
                            <div>
                                <label htmlFor="telephone">Téléphone</label>
                                <input
                                    id="telephone"
                                    type="tel"
                                    autoComplete="tel"
                                    inputMode="tel"
                                    maxLength={30}
                                    required
                                    placeholder="+237 6 90 00 00 00"
                                    value={form.data.telephone}
                                    aria-invalid={Boolean(
                                        form.errors.telephone,
                                    )}
                                    onChange={(event) =>
                                        form.setData(
                                            'telephone',
                                            event.target.value,
                                        )
                                    }
                                />
                                {form.errors.telephone && (
                                    <p
                                        role="alert"
                                        className="pieces-dossier-erreur"
                                    >
                                        {form.errors.telephone}
                                    </p>
                                )}
                            </div>
                        </div>
                    </section>

                    <section className="card inscription-dossier">
                        <h2>Date de naissance</h2>
                        <p>
                            Indiquez votre date de naissance. Aucun document
                            n'est à téléverser.
                        </p>
                        <label htmlFor="date_naissance">
                            Votre date de naissance
                        </label>
                        <input
                            id="date_naissance"
                            type="date"
                            autoComplete="bday"
                            required
                            value={form.data.date_naissance}
                            aria-invalid={Boolean(
                                form.errors.date_naissance,
                            )}
                            onChange={(event) =>
                                form.setData(
                                    'date_naissance',
                                    event.target.value,
                                )
                            }
                        />
                        {form.errors.date_naissance && (
                            <p role="alert" className="pieces-dossier-erreur">
                                {form.errors.date_naissance}
                            </p>
                        )}
                    </section>
                </div>

                <aside className="card inscription-recap">
                    <p className="inscription-recap-libelle">
                        Frais d'inscription
                    </p>
                    <p className="inscription-recap-montant">
                        {libelleFraisInscription(session.prix)}
                    </p>
                    <div className="inscription-moyens">
                        {MOYENS.map((moyen) => (
                            <span key={moyen}>{moyen}</span>
                        ))}
                    </div>

                    {!disponible && (
                        <p role="alert" className="inscription-alerte">
                            <AlertCircle size={16} />
                            {raisonIndisponible}
                        </p>
                    )}

                    {disponible && !informationsCompletes && (
                        <p className="muted" style={{ fontSize: 12.5 }}>
                            Renseignez votre nom complet, votre numéro de
                            téléphone et votre date de naissance pour
                            continuer.
                        </p>
                    )}

                    <button
                        type="button"
                        className="btn-primary btn-block"
                        disabled={
                            !disponible ||
                            !informationsCompletes ||
                            form.processing
                        }
                        onClick={envoyer}
                    >
                        {form.processing ? (
                            <>
                                <Loader2 size={16} className="animate-spin" />
                                Préparation de la facture…
                            </>
                        ) : (
                            'Enregistrer et accéder au paiement'
                        )}
                    </button>
                    <p className="inscription-securite">
                        <ShieldCheck size={14} />
                        Le paiement est ouvert immédiatement, sans validation
                        préalable. Votre place sera confirmée dès réception du
                        règlement. Aucun document n'est à fournir.
                    </p>

                    <ol className="inscription-etapes">
                        {ETAPES.map((etape, index) => (
                            <li key={etape.titre}>
                                <span className="inscription-etape-numero">
                                    {index + 1}
                                </span>
                                <span>
                                    <strong>{etape.titre}</strong>
                                    <span>{etape.texte}</span>
                                </span>
                            </li>
                        ))}
                    </ol>

                    <Link
                        href={espaceApprenant.inscriptions()}
                        className="link-action"
                        style={{ fontSize: 13 }}
                    >
                        Voir mes inscriptions →
                    </Link>
                </aside>
            </div>
        </>
    );
}

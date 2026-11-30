import type { ActionAttendue } from '@/components/espaces/accueil-espace';
import espaceClient from '@/routes/espace-client';
import demandes from '@/routes/espace-client/demandes';

export type AFaire = {
    devisAValider: number;
    contratsASigner: number;
    facturesARegler: number;
};

const ESPACES: Record<string, string> = {
    ENTREPRISE: 'Espace entreprise',
    ORGANISATION: 'Espace organisation',
};

export function nomEspace(typeClient: string): string {
    return ESPACES[typeClient] ?? 'Espace client';
}

/** What the client has to do, each with the page where it is done. */
export function actionsAttendues(aFaire: AFaire): ActionAttendue[] {
    const pluriel = (nombre: number) => (nombre > 1 ? 's' : '');

    return [
        {
            nombre: aFaire.devisAValider,
            libelle: `${aFaire.devisAValider} devis à valider`,
            href: demandes.index().url,
        },
        {
            nombre: aFaire.contratsASigner,
            libelle: `${aFaire.contratsASigner} contrat${pluriel(aFaire.contratsASigner)} à signer`,
            href: espaceClient.contrats().url,
        },
        {
            nombre: aFaire.facturesARegler,
            libelle: `${aFaire.facturesARegler} facture${pluriel(aFaire.facturesARegler)} à régler`,
            href: espaceClient.factures().url,
        },
    ].filter(({ nombre }) => nombre > 0);
}

export function messageAccueil(actions: ActionAttendue[]): string {
    return actions.length > 0
        ? 'Nous sommes ravis de vous retrouver. Voici ce qui attend votre attention :'
        : "Nous sommes ravis de vous retrouver. Aucun devis, contrat ni facture n'attend votre action.";
}

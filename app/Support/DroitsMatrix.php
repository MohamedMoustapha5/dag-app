<?php

namespace App\Support;

use App\Enums\Donnee;
use App\Enums\MembreEquipeRole;
use App\Enums\NiveauDroit;
use App\Models\DroitRole;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

/**
 * The DAG team access matrix. The defaults are transcribed verbatim from
 * section 3.2 of the cahier des charges; the Promotrice can override any
 * role/domain pair from the admin (stored in `droits_roles`), so the rights
 * of a role evolve without a code change. This is the single source of
 * truth: every policy or middleware that gates a `membre_equipe` action
 * reads it from here instead of re-declaring the rule.
 */
class DroitsMatrix
{
    /**
     * @var array<string, array<string, NiveauDroit>>
     */
    private static array $defauts = [
        MembreEquipeRole::Promotrice->value => [
            Donnee::Catalogue->value => NiveauDroit::Total,
            Donnee::Formations->value => NiveauDroit::Total,
            Donnee::DemandesClients->value => NiveauDroit::Total,
            Donnee::Support->value => NiveauDroit::Total,
            Donnee::Abonnements->value => NiveauDroit::Total,
            Donnee::FacturesPaiements->value => NiveauDroit::Total,
            Donnee::ContratsClauses->value => NiveauDroit::Total,
            Donnee::DossiersApprenants->value => NiveauDroit::Total,
            Donnee::EntreprisesOffres->value => NiveauDroit::Total,
            Donnee::Partenariats->value => NiveauDroit::Total,
            Donnee::LogosPartenaires->value => NiveauDroit::Total,
            Donnee::AbonnementsRecrutement->value => NiveauDroit::Total,
            Donnee::Statistiques->value => NiveauDroit::Total,
        ],
        MembreEquipeRole::Juriste->value => [
            Donnee::Catalogue->value => NiveauDroit::Lecture,
            Donnee::Formations->value => NiveauDroit::Lecture,
            Donnee::DemandesClients->value => NiveauDroit::Lecture,
            Donnee::Support->value => NiveauDroit::Lecture,
            Donnee::Abonnements->value => NiveauDroit::Lecture,
            Donnee::FacturesPaiements->value => NiveauDroit::Aucun,
            Donnee::ContratsClauses->value => NiveauDroit::Total,
            Donnee::DossiersApprenants->value => NiveauDroit::Lecture,
            Donnee::EntreprisesOffres->value => NiveauDroit::Lecture,
            Donnee::Partenariats->value => NiveauDroit::Lecture,
            Donnee::LogosPartenaires->value => NiveauDroit::Lecture,
            Donnee::AbonnementsRecrutement->value => NiveauDroit::Lecture,
            Donnee::Statistiques->value => NiveauDroit::Lecture,
        ],
        MembreEquipeRole::CommunicationMarketing->value => [
            Donnee::Catalogue->value => NiveauDroit::Gestion,
            Donnee::Formations->value => NiveauDroit::Gestion,
            Donnee::DemandesClients->value => NiveauDroit::Gestion,
            Donnee::Support->value => NiveauDroit::Gestion,
            Donnee::Abonnements->value => NiveauDroit::Gestion,
            Donnee::FacturesPaiements->value => NiveauDroit::Aucun,
            Donnee::ContratsClauses->value => NiveauDroit::Lecture,
            Donnee::DossiersApprenants->value => NiveauDroit::Gestion,
            Donnee::EntreprisesOffres->value => NiveauDroit::Gestion,
            Donnee::Partenariats->value => NiveauDroit::Gestion,
            Donnee::LogosPartenaires->value => NiveauDroit::Gestion,
            Donnee::AbonnementsRecrutement->value => NiveauDroit::Gestion,
            Donnee::Statistiques->value => NiveauDroit::Lecture,
        ],
        MembreEquipeRole::AssistantMarketing->value => [
            Donnee::Catalogue->value => NiveauDroit::Gestion,
            Donnee::Formations->value => NiveauDroit::Gestion,
            Donnee::DemandesClients->value => NiveauDroit::Gestion,
            Donnee::Support->value => NiveauDroit::Gestion,
            Donnee::Abonnements->value => NiveauDroit::Gestion,
            Donnee::FacturesPaiements->value => NiveauDroit::Aucun,
            Donnee::ContratsClauses->value => NiveauDroit::Lecture,
            Donnee::DossiersApprenants->value => NiveauDroit::Gestion,
            Donnee::EntreprisesOffres->value => NiveauDroit::Gestion,
            Donnee::Partenariats->value => NiveauDroit::Gestion,
            Donnee::LogosPartenaires->value => NiveauDroit::Gestion,
            Donnee::AbonnementsRecrutement->value => NiveauDroit::Gestion,
            Donnee::Statistiques->value => NiveauDroit::Lecture,
        ],
        MembreEquipeRole::ControleGestion->value => [
            Donnee::Catalogue->value => NiveauDroit::Lecture,
            Donnee::Formations->value => NiveauDroit::Lecture,
            Donnee::DemandesClients->value => NiveauDroit::Lecture,
            Donnee::Support->value => NiveauDroit::Lecture,
            Donnee::Abonnements->value => NiveauDroit::Gestion,
            Donnee::FacturesPaiements->value => NiveauDroit::Total,
            Donnee::ContratsClauses->value => NiveauDroit::Lecture,
            Donnee::DossiersApprenants->value => NiveauDroit::Aucun,
            Donnee::EntreprisesOffres->value => NiveauDroit::Aucun,
            Donnee::Partenariats->value => NiveauDroit::Aucun,
            Donnee::LogosPartenaires->value => NiveauDroit::Aucun,
            Donnee::AbonnementsRecrutement->value => NiveauDroit::Aucun,
            Donnee::Statistiques->value => NiveauDroit::Total,
        ],
        MembreEquipeRole::CreationContenu->value => [
            Donnee::Catalogue->value => NiveauDroit::Gestion,
            Donnee::Formations->value => NiveauDroit::Gestion,
            Donnee::DemandesClients->value => NiveauDroit::Aucun,
            Donnee::Support->value => NiveauDroit::Aucun,
            Donnee::Abonnements->value => NiveauDroit::Aucun,
            Donnee::FacturesPaiements->value => NiveauDroit::Aucun,
            Donnee::ContratsClauses->value => NiveauDroit::Aucun,
            Donnee::DossiersApprenants->value => NiveauDroit::Aucun,
            Donnee::EntreprisesOffres->value => NiveauDroit::Aucun,
            Donnee::Partenariats->value => NiveauDroit::Aucun,
            Donnee::LogosPartenaires->value => NiveauDroit::Aucun,
            Donnee::AbonnementsRecrutement->value => NiveauDroit::Aucun,
            Donnee::Statistiques->value => NiveauDroit::Aucun,
        ],
        MembreEquipeRole::Developpeur->value => [
            Donnee::Catalogue->value => NiveauDroit::Lecture,
            Donnee::Formations->value => NiveauDroit::Lecture,
            Donnee::DemandesClients->value => NiveauDroit::Lecture,
            Donnee::Support->value => NiveauDroit::Lecture,
            Donnee::Abonnements->value => NiveauDroit::Lecture,
            Donnee::FacturesPaiements->value => NiveauDroit::Lecture,
            Donnee::ContratsClauses->value => NiveauDroit::Lecture,
            Donnee::DossiersApprenants->value => NiveauDroit::Lecture,
            Donnee::EntreprisesOffres->value => NiveauDroit::Lecture,
            Donnee::Partenariats->value => NiveauDroit::Lecture,
            Donnee::LogosPartenaires->value => NiveauDroit::Lecture,
            Donnee::AbonnementsRecrutement->value => NiveauDroit::Lecture,
            Donnee::Statistiques->value => NiveauDroit::Lecture,
        ],
        // Audits the platform: reads everything, including the activity
        // journal (Statistiques), but not the financial records by default.
        MembreEquipeRole::Cybersecurite->value => [
            Donnee::Catalogue->value => NiveauDroit::Lecture,
            Donnee::Formations->value => NiveauDroit::Lecture,
            Donnee::DemandesClients->value => NiveauDroit::Lecture,
            Donnee::Support->value => NiveauDroit::Lecture,
            Donnee::Abonnements->value => NiveauDroit::Lecture,
            Donnee::FacturesPaiements->value => NiveauDroit::Aucun,
            Donnee::ContratsClauses->value => NiveauDroit::Lecture,
            Donnee::DossiersApprenants->value => NiveauDroit::Lecture,
            Donnee::EntreprisesOffres->value => NiveauDroit::Lecture,
            Donnee::Partenariats->value => NiveauDroit::Lecture,
            Donnee::LogosPartenaires->value => NiveauDroit::Lecture,
            Donnee::AbonnementsRecrutement->value => NiveauDroit::Lecture,
            Donnee::Statistiques->value => NiveauDroit::Lecture,
        ],
    ];

    private const CACHE_KEY = 'droits_roles';

    public static function niveau(MembreEquipeRole $role, Donnee $donnee): NiveauDroit
    {
        $surcharge = self::surcharges()[$role->value][$donnee->value] ?? null;

        return $surcharge !== null
            ? NiveauDroit::from($surcharge)
            : self::defaut($role, $donnee);
    }

    public static function defaut(MembreEquipeRole $role, Donnee $donnee): NiveauDroit
    {
        return self::$defauts[$role->value][$donnee->value];
    }

    /**
     * @return array<string, NiveauDroit>
     */
    public static function pourRole(MembreEquipeRole $role): array
    {
        $niveaux = [];

        foreach (Donnee::cases() as $donnee) {
            $niveaux[$donnee->value] = self::niveau($role, $donnee);
        }

        return $niveaux;
    }

    public static function estPersonnalise(MembreEquipeRole $role, Donnee $donnee): bool
    {
        return self::niveau($role, $donnee) !== self::defaut($role, $donnee);
    }

    public static function definir(MembreEquipeRole $role, Donnee $donnee, NiveauDroit $niveau): void
    {
        if ($role === MembreEquipeRole::Promotrice) {
            throw new InvalidArgumentException('Les droits de la CEO ne sont pas modifiables.');
        }

        if ($niveau === self::defaut($role, $donnee)) {
            DroitRole::where('role', $role->value)->where('donnee', $donnee->value)->delete();
        } else {
            DroitRole::updateOrCreate(
                ['role' => $role->value, 'donnee' => $donnee->value],
                ['niveau' => $niveau->value],
            );
        }

        Cache::memo()->forget(self::CACHE_KEY);
    }

    public static function reinitialiser(MembreEquipeRole $role): void
    {
        DroitRole::where('role', $role->value)->delete();

        Cache::memo()->forget(self::CACHE_KEY);
    }

    /**
     * Memoized for the request: a page checks many rights, and with the
     * database cache store each plain cache read is an SQL query.
     *
     * @return array<string, array<string, string>>
     */
    private static function surcharges(): array
    {
        return Cache::memo()->remember(self::CACHE_KEY, 3600, function (): array {
            $surcharges = [];

            foreach (DroitRole::all() as $droit) {
                $surcharges[$droit->role][$droit->donnee] = $droit->niveau;
            }

            return $surcharges;
        });
    }

    /**
     * A one-line French summary of who can see/manage this domain and at
     * what level, e.g. "Visible par : CEO (total), Responsable
     * Marketing & Création de contenu (gestion), Juriste & Secrétaire
     * (lecture)." — used as a transparent droits reminder on the admin
     * pages gated by that domain, grouping roles by access level in
     * Total > Gestion > Validation > Lecture order and skipping Aucun.
     */
    public static function resume(Donnee $donnee): string
    {
        $rolesParNiveau = [];

        foreach (MembreEquipeRole::cases() as $role) {
            $niveau = self::niveau($role, $donnee);

            if ($niveau === NiveauDroit::Aucun) {
                continue;
            }

            $rolesParNiveau[$niveau->value][] = $role->label();
        }

        $segments = [];

        foreach ([NiveauDroit::Total, NiveauDroit::Gestion, NiveauDroit::Validation, NiveauDroit::Lecture] as $niveau) {
            $roles = $rolesParNiveau[$niveau->value] ?? [];

            if ($roles === []) {
                continue;
            }

            $dernier = array_pop($roles);
            $libelles = $roles === [] ? $dernier : implode(', ', $roles).' & '.$dernier;

            $segments[] = "{$libelles} (".mb_strtolower($niveau->label()).')';
        }

        return 'Visible par : '.implode(', ', $segments).'.';
    }
}

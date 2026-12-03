<?php

use App\Enums\Action;
use App\Enums\Donnee;
use App\Enums\MembreEquipeRole;
use App\Enums\NiveauDroit;
use App\Models\DroitRole;
use App\Models\MembreEquipe;
use App\Models\Partenariat;
use App\Support\DroitsMatrix;

test('the promotrice has total access to every data domain', function () {
    foreach (Donnee::cases() as $donnee) {
        expect(DroitsMatrix::niveau(MembreEquipeRole::Promotrice, $donnee))->toBe(NiveauDroit::Total);
    }
});

test('the access matrix matches section 3.2 of the cahier des charges', function (MembreEquipeRole $role, Donnee $donnee, NiveauDroit $attendu) {
    expect(DroitsMatrix::niveau($role, $donnee))->toBe($attendu);
})->with([
    'juriste — contrats & clauses' => [MembreEquipeRole::Juriste, Donnee::ContratsClauses, NiveauDroit::Total],
    'juriste — factures & paiements' => [MembreEquipeRole::Juriste, Donnee::FacturesPaiements, NiveauDroit::Aucun],
    'communication — catalogue' => [MembreEquipeRole::CommunicationMarketing, Donnee::Catalogue, NiveauDroit::Gestion],
    'communication — factures & paiements' => [MembreEquipeRole::CommunicationMarketing, Donnee::FacturesPaiements, NiveauDroit::Aucun],
    'assistant marketing — catalogue' => [MembreEquipeRole::AssistantMarketing, Donnee::Catalogue, NiveauDroit::Gestion],
    'assistant marketing — factures & paiements' => [MembreEquipeRole::AssistantMarketing, Donnee::FacturesPaiements, NiveauDroit::Aucun],
    'controle de gestion — factures & paiements' => [MembreEquipeRole::ControleGestion, Donnee::FacturesPaiements, NiveauDroit::Total],
    'controle de gestion — abonnements' => [MembreEquipeRole::ControleGestion, Donnee::Abonnements, NiveauDroit::Gestion],
    'controle de gestion — dossiers apprenants' => [MembreEquipeRole::ControleGestion, Donnee::DossiersApprenants, NiveauDroit::Aucun],
    'controle de gestion — statistiques' => [MembreEquipeRole::ControleGestion, Donnee::Statistiques, NiveauDroit::Total],
    'creation de contenu — formations' => [MembreEquipeRole::CreationContenu, Donnee::Formations, NiveauDroit::Gestion],
    'creation de contenu — demandes clients' => [MembreEquipeRole::CreationContenu, Donnee::DemandesClients, NiveauDroit::Aucun],
    'creation de contenu — entreprises & offres' => [MembreEquipeRole::CreationContenu, Donnee::EntreprisesOffres, NiveauDroit::Aucun],
]);

test('each access level only authorises its own set of actions', function (NiveauDroit $niveau, array $actionsAutorisees) {
    foreach (Action::cases() as $action) {
        expect($niveau->autorise($action))->toBe(in_array($action, $actionsAutorisees, true));
    }
})->with([
    'total' => [NiveauDroit::Total, Action::cases()],
    'gestion' => [NiveauDroit::Gestion, [Action::Voir, Action::Creer, Action::Modifier]],
    'validation' => [NiveauDroit::Validation, [Action::Voir, Action::Valider]],
    'lecture' => [NiveauDroit::Lecture, [Action::Voir, Action::Telecharger]],
    'aucun' => [NiveauDroit::Aucun, []],
]);

test('a membre equipe inherits the rights of its role', function () {
    $juriste = MembreEquipe::factory()->juriste()->create();

    expect($juriste->peut(Donnee::ContratsClauses, Action::Supprimer))->toBeTrue();
    expect($juriste->peut(Donnee::FacturesPaiements, Action::Voir))->toBeFalse();
});

test('a deactivated membre equipe has no rights regardless of role', function () {
    $promotrice = MembreEquipe::factory()->promotrice()->inactif()->create();

    expect($promotrice->peut(Donnee::Catalogue, Action::Voir))->toBeFalse();
});

test('resume groups roles by access level, highest first, and skips roles with no access', function () {
    expect(DroitsMatrix::resume(Donnee::Catalogue))
        ->toBe('Visible par : CEO (total), Responsable Marketing, Assistant Marketing & Création de contenu (gestion), Juriste, Secrétaire, Développeur & Cybersécurité (lecture).');

    expect(DroitsMatrix::resume(Donnee::DossiersApprenants))
        ->toBe('Visible par : CEO (total), Responsable Marketing & Assistant Marketing (gestion), Juriste, Développeur & Cybersécurité (lecture).');
});

test('an override replaces the default level, and resetting restores it', function () {
    expect(DroitsMatrix::niveau(MembreEquipeRole::Juriste, Donnee::FacturesPaiements))->toBe(NiveauDroit::Aucun);

    DroitsMatrix::definir(MembreEquipeRole::Juriste, Donnee::FacturesPaiements, NiveauDroit::Lecture);

    expect(DroitsMatrix::niveau(MembreEquipeRole::Juriste, Donnee::FacturesPaiements))->toBe(NiveauDroit::Lecture);
    expect(DroitsMatrix::estPersonnalise(MembreEquipeRole::Juriste, Donnee::FacturesPaiements))->toBeTrue();

    DroitsMatrix::reinitialiser(MembreEquipeRole::Juriste);

    expect(DroitsMatrix::niveau(MembreEquipeRole::Juriste, Donnee::FacturesPaiements))->toBe(NiveauDroit::Aucun);
});

test('setting a level back to its default removes the override and the directrice cannot be edited', function () {
    DroitsMatrix::definir(MembreEquipeRole::Juriste, Donnee::Catalogue, NiveauDroit::Gestion);
    DroitsMatrix::definir(MembreEquipeRole::Juriste, Donnee::Catalogue, NiveauDroit::Lecture);

    expect(DroitRole::count())->toBe(0);
    expect(fn () => DroitsMatrix::definir(MembreEquipeRole::Promotrice, Donnee::Catalogue, NiveauDroit::Aucun))
        ->toThrow(InvalidArgumentException::class);
});

test('the partnerships, partner logos and recruitment subscriptions start with the level of the entreprises line', function (MembreEquipeRole $role) {
    $niveauEntreprises = DroitsMatrix::defaut($role, Donnee::EntreprisesOffres);

    foreach ([Donnee::Partenariats, Donnee::LogosPartenaires, Donnee::AbonnementsRecrutement] as $donnee) {
        expect(DroitsMatrix::defaut($role, $donnee))->toBe($niveauEntreprises);
    }
})->with(MembreEquipeRole::cases());

test('each of these pages follows its own rights line', function () {
    $promotrice = MembreEquipe::factory()->promotrice()->create();
    $marketing = MembreEquipe::factory()->create(['role' => MembreEquipeRole::CommunicationMarketing]);
    $partenariat = Partenariat::factory()->create();

    // Marketing manages the logos but may not handle partnerships until given the right.
    $this->actingAs($marketing, 'admin')
        ->post(route('espace-admin.partenariats.accepter', $partenariat), ['duree_mois' => 12])
        ->assertForbidden();

    $this->actingAs($promotrice, 'admin')->put(route('espace-admin.equipe.droits.update'), [
        'role' => 'COMMUNICATION_MARKETING',
        'donnee' => 'PARTENARIATS',
        'niveau' => 'TOTAL',
    ])->assertRedirect();
    $this->actingAs($promotrice, 'admin')->put(route('espace-admin.equipe.droits.update'), [
        'role' => 'COMMUNICATION_MARKETING',
        'donnee' => 'LOGOS_PARTENAIRES',
        'niveau' => 'AUCUN',
    ])->assertRedirect();

    $marketing = $marketing->fresh();
    $this->actingAs($marketing, 'admin')
        ->post(route('espace-admin.partenariats.accepter', $partenariat), ['duree_mois' => 12])
        ->assertRedirect();
    $this->actingAs($marketing, 'admin')
        ->get(route('espace-admin.logos-partenaires.index'))
        ->assertForbidden();
    $this->actingAs($marketing, 'admin')
        ->get(route('espace-admin.recrutement.index'))
        ->assertOk();
    expect($marketing->peut(Donnee::EntreprisesOffres, Action::Valider))->toBeFalse();
});

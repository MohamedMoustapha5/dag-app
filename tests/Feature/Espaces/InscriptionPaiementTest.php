<?php

use App\Enums\MembreEquipeRole;
use App\Models\Apprenant;
use App\Models\Facture;
use App\Models\Formation;
use App\Models\FormationSession;
use App\Models\Inscription;
use App\Models\MembreEquipe;
use App\Models\Paiement;
use App\Models\PieceInscription;
use App\Notifications\AlerteEquipeNotification;
use App\Notifications\DossierInscriptionNotification;
use App\Notifications\InscriptionDecisionNotification;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
});

/**
 * Enrols the apprenant through the espace and returns the enrolment.
 */
function inscrire(Apprenant $apprenant, FormationSession $session): Inscription
{
    $response = test()->actingAs($apprenant->user)
        ->post(route('espace-apprenant.inscriptions.store', $session), [
            'nom' => 'Moustapha Apprenant',
            'telephone' => '699000000',
            'date_naissance' => '1999-01-01',
        ]);

    $inscription = Inscription::where('apprenant_id', $apprenant->id)->sole();
    $response->assertRedirect(route('espace-apprenant.factures', ['payer' => $inscription->facture->id]));

    return $inscription;
}

test('enrolling opens the fee immediately and records the birth date without a document', function () {
    Notification::fake();
    $promotrice = MembreEquipe::factory()->promotrice()->create();
    $apprenant = Apprenant::factory()->create();
    $formation = Formation::factory()->create([
        'pieces_requises' => ['Copie de la CNI', 'Diplôme le plus élevé'],
    ]);
    $session = FormationSession::factory()->for($formation)->create(['prix' => 120000]);

    $inscription = inscrire($apprenant, $session);

    expect($inscription->statut)->toBe('EN_ATTENTE_PAIEMENT');
    expect((float) $inscription->montant_negocie)->toBe(120000.0);
    expect($apprenant->user->fresh()->name)->toBe('Moustapha Apprenant');
    expect($apprenant->fresh()->telephone)->toBe('699000000');
    expect($apprenant->fresh()->date_naissance->toDateString())->toBe('1999-01-01');

    $facture = Facture::sole();
    expect($facture->type)->toBe('FORMATION');
    expect($facture->apprenant_id)->toBe($apprenant->id);
    expect($facture->inscription_id)->toBe($inscription->id);
    expect((float) $facture->montant)->toBe(120000.0);
    expect($facture->statut)->toBe('EN_ATTENTE');

    $this->actingAs($promotrice, 'admin')
        ->getJson(route('espace-admin.sessions.inscrits', $session))
        ->assertJsonPath('inscriptions.0.piecesRequises', [])
        ->assertJsonPath('inscriptions.0.dateNaissance', '1999-01-01')
        ->assertJsonPath('inscriptions.0.dossierComplet', true);
    expect(PieceInscription::count())->toBe(0);
    Notification::assertSentTo(
        $promotrice,
        AlerteEquipeNotification::class,
        fn (AlerteEquipeNotification $alerte) => $alerte->evenement() === 'inscription.nouvelle',
    );

    $this->actingAs($apprenant->user)
        ->get(route('espace-apprenant.factures'))
        ->assertInertia(fn ($page) => $page->where('factures.0.id', $facture->id));
});

test('enrolment requires a full name, phone number and a valid birth date', function () {
    $apprenant = Apprenant::factory()->create();
    $formation = Formation::factory()->create(['pieces_requises' => ['Copie de la CNI', 'Diplôme le plus élevé']]);
    $session = FormationSession::factory()->for($formation)->create();

    $this->actingAs($apprenant->user)
        ->get(route('espace-apprenant.inscriptions.create', $session))
        ->assertInertia(fn ($page) => $page
            ->where('session.nomComplet', $apprenant->user->name)
            ->where('session.telephone', $apprenant->telephone)
            ->where('session.dateNaissance', null));

    $this->actingAs($apprenant->user)
        ->post(route('espace-apprenant.inscriptions.store', $session), [
            'nom' => '',
            'telephone' => '',
        ])
        ->assertSessionHasErrors([
            'nom',
            'telephone',
            'date_naissance' => 'Indiquez votre date de naissance.',
        ]);

    $this->actingAs($apprenant->user)
        ->post(route('espace-apprenant.inscriptions.store', $session), [
            'nom' => 'Awa Test',
            'telephone' => 'pas-un-numero',
            'date_naissance' => '1999-01-01',
        ])
        ->assertSessionHasErrors('telephone');

    $this->actingAs($apprenant->user)
        ->post(route('espace-apprenant.inscriptions.store', $session), [
            'nom' => 'Awa Test',
            'telephone' => '++++++++',
            'date_naissance' => '1999-01-01',
        ])
        ->assertSessionHasErrors('telephone');

    $this->actingAs($apprenant->user)
        ->post(route('espace-apprenant.inscriptions.store', $session), [
            'nom' => 'Awa Test',
            'telephone' => '690000000',
            'date_naissance' => '2999-01-01',
        ])
        ->assertSessionHasErrors([
            'date_naissance' => 'La date de naissance doit être antérieure à aujourd’hui.',
        ]);

    expect(Inscription::count())->toBe(0);
    expect(Facture::count())->toBe(0);
});

test('a free session confirms the place without creating a facture', function () {
    $apprenant = Apprenant::factory()->create();
    $session = FormationSession::factory()->create(['prix' => 0]);

    $this->actingAs($apprenant->user)
        ->post(route('espace-apprenant.inscriptions.store', $session), [
            'nom' => 'Awa Test',
            'telephone' => '690000000',
            'date_naissance' => '1999-01-01',
        ])
        ->assertRedirect(route('espace-apprenant.inscriptions'));

    expect(Inscription::sole()->statut)->toBe('VALIDEE');
    expect(Facture::count())->toBe(0);
    expect($session->fresh()->placesRestantes())->toBe($session->places - 1);
});

test('a session whose fee is not published yet takes no enrolment', function () {
    $apprenant = Apprenant::factory()->create();
    $session = FormationSession::factory()->create(['prix' => null]);

    $this->actingAs($apprenant->user)
        ->get(route('espace-apprenant.inscriptions.create', $session))
        ->assertInertia(fn ($page) => $page->where('session.prix', null));

    $this->actingAs($apprenant->user)
        ->post(route('espace-apprenant.inscriptions.store', $session))
        ->assertStatus(409);

    expect(Inscription::count())->toBe(0);
    expect(Facture::count())->toBe(0);
});

test('the espace catalogue shows each session fee and lets the apprenant enrol from there', function () {
    $apprenant = Apprenant::factory()->create();
    $avecPrix = FormationSession::factory()->create(['prix' => 90000]);
    FormationSession::factory()->create(['prix' => null]);

    $this->actingAs($apprenant->user)
        ->get(route('espace-apprenant.formations'))
        ->assertInertia(function ($page) use ($avecPrix) {
            $sessions = collect($page->toArray()['props']['sessions'])->keyBy('sessionId');

            expect($sessions[$avecPrix->id]['prix'])->toBe('90000.00');
            expect($sessions[$avecPrix->id]['peutSInscrire'])->toBeTrue();
            expect($sessions[$avecPrix->id]['inscriptionUrl'])->toBe(route('espace-apprenant.inscriptions.create', $avecPrix));
            expect($sessions->where('prix', null)->first()['peutSInscrire'])->toBeFalse();
        });
});

test('a session cannot be opened to enrolments without a registration fee', function () {
    $promotrice = MembreEquipe::factory()->promotrice()->create();
    $session = FormationSession::factory()->create(['statut' => 'BROUILLON', 'prix' => null]);

    $this->actingAs($promotrice, 'admin')
        ->patch(route('espace-admin.sessions.update', $session), [
            'ville' => $session->ville,
            'mode' => $session->mode,
            'places' => $session->places,
            'statut' => 'OUVERTE',
        ])
        ->assertSessionHasErrors(['prix' => "Indiquez les frais d'inscription avant d'ouvrir la session aux inscriptions."]);

    expect($session->fresh()->statut)->toBe('BROUILLON');

    $this->actingAs($promotrice, 'admin')
        ->patch(route('espace-admin.sessions.update', $session), [
            'ville' => $session->ville,
            'mode' => $session->mode,
            'places' => $session->places,
            'prix' => 85000,
            'statut' => 'OUVERTE',
        ])
        ->assertSessionHasNoErrors();

    expect($session->fresh()->statut)->toBe('OUVERTE');
    expect((float) $session->fresh()->prix)->toBe(85000.0);
});

test('the apprenant can pay immediately after enrolment and payment confirms the seat', function () {
    Notification::fake();
    $apprenant = Apprenant::factory()->create();
    $session = FormationSession::factory()->create(['prix' => 50000, 'date_debut' => '2026-12-01']);
    $inscription = inscrire($apprenant, $session);
    $facture = Facture::sole();

    $this->actingAs(MembreEquipe::factory()->promotrice()->create(), 'admin')
        ->getJson(route('espace-admin.sessions.inscrits', $session))
        ->assertJsonPath('inscriptions.0.statut', 'EN_ATTENTE_PAIEMENT')
        ->assertJsonPath('inscriptions.0.dossierComplet', true)
        ->assertJsonPath('inscriptions.0.paiement.statut', 'EN_ATTENTE')
        ->assertJsonPath('inscriptions.0.dateNaissance', '1999-01-01')
        ->assertJsonCount(0, 'inscriptions.0.pieces');

    $this->actingAs($apprenant->user)
        ->get(route('espace-apprenant.factures', ['payer' => $facture->id]))
        ->assertInertia(fn ($page) => $page
            ->where('factures.0.id', $facture->id)
            ->where('factures.0.solde', '50000')
            ->where('factureARegler', $facture->id));

    $this->actingAs($apprenant->user)
        ->post(route('paiements.initier', $facture), ['moyen' => 'OM', 'telephone' => '699000000'])
        ->assertRedirect();

    $paiement = Paiement::sole();
    $this->actingAs($apprenant->user)
        ->post(route('paiements.simulation.decision', $paiement), ['resultat' => 'succes'])
        ->assertRedirect(route('espace-apprenant.factures'));

    expect($facture->fresh()->statut)->toBe('PAYEE');
    expect($inscription->fresh()->statut)->toBe('VALIDEE');
    Notification::assertSentTo($apprenant->user, InscriptionDecisionNotification::class);
});

test('an administrator cannot bypass the immediate registration fee', function () {
    $promotrice = MembreEquipe::factory()->promotrice()->create();
    $inscription = inscrire(Apprenant::factory()->create(), FormationSession::factory()->create(['prix' => 40000]));

    $this->actingAs($promotrice, 'admin')
        ->patchJson(route('espace-admin.inscriptions.valider', $inscription))
        ->assertStatus(409);

    expect(Facture::count())->toBe(1);
});

test('DAG can ask for a completion, and the corrected pieces send the dossier back to review', function () {
    Notification::fake();
    $promotrice = MembreEquipe::factory()->promotrice()->create();
    $apprenant = Apprenant::factory()->create();
    $inscription = inscrire($apprenant, FormationSession::factory()->create());
    $inscription->update(['statut' => 'DOSSIER_EN_ETUDE']);

    foreach (Formation::PIECES_PAR_DEFAUT as $libelle) {
        if ($inscription->pieces()->where('libelle', $libelle)->exists()) {
            continue;
        }

        $fichier = UploadedFile::fake()->create('piece.pdf', 100, 'application/pdf');
        $chemin = $fichier->store(PieceInscription::DOSSIER.'/'.$inscription->id);
        $inscription->pieces()->create([
            'libelle' => $libelle,
            'chemin' => $chemin,
            'nom_original' => $fichier->getClientOriginalName(),
        ]);
    }

    $ancienChemin = $inscription->pieces()->where('libelle', Formation::PIECES_PAR_DEFAUT[0])->value('chemin');

    $this->actingAs($promotrice, 'admin')
        ->patchJson(route('espace-admin.inscriptions.completer', $inscription), ['motif' => ''])
        ->assertJsonValidationErrors('motif');

    $this->actingAs($promotrice, 'admin')
        ->patchJson(route('espace-admin.inscriptions.completer', $inscription), ['motif' => 'La CNI est illisible.'])
        ->assertOk();

    expect($inscription->fresh()->statut)->toBe('DOSSIER_A_COMPLETER');
    expect($inscription->fresh()->motif_decision)->toBe('La CNI est illisible.');
    Notification::assertSentTo($apprenant->user, DossierInscriptionNotification::class);

    $this->actingAs($apprenant->user)
        ->get(route('espace-apprenant.inscriptions'))
        ->assertInertia(fn ($page) => $page
            ->where('inscriptions.0.statut', 'DOSSIER_A_COMPLETER')
            ->where('inscriptions.0.motif', 'La CNI est illisible.'));

    $this->actingAs($apprenant->user)
        ->post(route('espace-apprenant.inscriptions.completer', $inscription), [
            'pieces' => [0 => UploadedFile::fake()->create('cni-nette.pdf', 150, 'application/pdf')],
        ])
        ->assertRedirect(route('espace-apprenant.inscriptions'));

    $inscription->refresh();
    $piece = $inscription->pieces()->where('libelle', Formation::PIECES_PAR_DEFAUT[0])->sole();
    expect($inscription->statut)->toBe('DOSSIER_EN_ETUDE');
    expect($inscription->motif_decision)->toBeNull();
    expect($piece->nom_original)->toBe('cni-nette.pdf');
    expect($inscription->pieces()->count())->toBe(3);
    Storage::disk('local')->assertMissing($ancienChemin);
    Storage::disk('local')->assertExists($piece->chemin);
});

test('an apprenant cannot complete a dossier that is not theirs or not sent back', function () {
    $inscription = inscrire(Apprenant::factory()->create(), FormationSession::factory()->create());
    $autre = Apprenant::factory()->create();
    $piece = ['pieces' => [0 => UploadedFile::fake()->create('cni.pdf', 100, 'application/pdf')]];

    $this->actingAs($autre->user)
        ->post(route('espace-apprenant.inscriptions.completer', $inscription), $piece)
        ->assertNotFound();

    $this->actingAs($inscription->apprenant->user)
        ->post(route('espace-apprenant.inscriptions.completer', $inscription), $piece)
        ->assertStatus(409);
});

test('the pieces of a dossier are only served to the members who decide on it', function () {
    $promotrice = MembreEquipe::factory()->promotrice()->create();
    $inscription = inscrire(Apprenant::factory()->create(), FormationSession::factory()->create());
    $inscription->update(['statut' => 'DOSSIER_EN_ETUDE']);
    $fichier = UploadedFile::fake()->create('cni.pdf', 100, 'application/pdf');
    $chemin = $fichier->store(PieceInscription::DOSSIER.'/'.$inscription->id);
    $piece = $inscription->pieces()->create([
        'libelle' => Formation::PIECES_PAR_DEFAUT[0],
        'chemin' => $chemin,
        'nom_original' => $fichier->getClientOriginalName(),
    ]);

    $this->actingAs($promotrice, 'admin')
        ->get(route('espace-admin.pieces-inscription.show', $piece))
        ->assertOk()
        ->assertDownload();

    $sansDroit = MembreEquipe::factory()->create(['role' => MembreEquipeRole::CommunicationMarketing]);

    $this->actingAs($sansDroit, 'admin')
        ->get(route('espace-admin.pieces-inscription.show', $piece))
        ->assertForbidden();
});

test('refusing a dossier frees the seat and tells the apprenant why', function () {
    Notification::fake();
    $promotrice = MembreEquipe::factory()->promotrice()->create();
    $session = FormationSession::factory()->create(['places' => 1]);
    $inscription = inscrire(Apprenant::factory()->create(), $session);

    expect($session->fresh()->placesRestantes())->toBe(0);

    $this->actingAs($promotrice, 'admin')
        ->patchJson(route('espace-admin.inscriptions.refuser', $inscription), ['motif' => 'Prérequis non remplis.'])
        ->assertOk();

    expect($inscription->fresh()->statut)->toBe('ABANDONNEE');
    expect($inscription->fresh()->motif_decision)->toBe('Prérequis non remplis.');
    expect($session->fresh()->placesRestantes())->toBe(1);
    Notification::assertSentTo($inscription->apprenant->user, InscriptionDecisionNotification::class);
});

test('refusing an unpaid enrolment cancels its fee, which can no longer be paid', function () {
    $promotrice = MembreEquipe::factory()->promotrice()->create();
    $apprenant = Apprenant::factory()->create();
    $inscription = inscrire($apprenant, FormationSession::factory()->create());
    $facture = Facture::sole();

    $this->actingAs($promotrice, 'admin')
        ->patchJson(route('espace-admin.inscriptions.refuser', $inscription))
        ->assertOk();

    expect($inscription->fresh()->statut)->toBe('ABANDONNEE');
    expect($facture->fresh()->statut)->toBe('EN_ECHEC');

    $this->actingAs($apprenant->user)
        ->post(route('paiements.initier', $facture), ['moyen' => 'CARTE'])
        ->assertSessionHasErrors('moyen');
});

test('an enrolment whose fee was partly paid cannot be refused before a refund', function () {
    $promotrice = MembreEquipe::factory()->promotrice()->create();
    $apprenant = Apprenant::factory()->create();
    $inscription = inscrire($apprenant, FormationSession::factory()->create(['prix' => 60000]));
    Facture::sole()->update(['montant_paye' => 20000, 'statut' => 'PARTIELLEMENT_PAYEE']);

    $this->actingAs($promotrice, 'admin')
        ->patchJson(route('espace-admin.inscriptions.refuser', $inscription))
        ->assertStatus(409);

    expect($inscription->fresh()->statut)->toBe('EN_ATTENTE_PAIEMENT');
});

test('a formation lists the pieces its dossier requires, with a default list', function () {
    $promotrice = MembreEquipe::factory()->promotrice()->create();
    $formation = Formation::factory()->create();

    expect($formation->piecesRequises())->toBe(Formation::PIECES_PAR_DEFAUT);

    $this->actingAs($promotrice, 'admin')
        ->patch(route('espace-admin.formations.update', $formation), [
            'nom' => $formation->nom,
            'description' => $formation->description,
            'statut' => $formation->statut,
            'pieces_requises' => ['  Copie de la CNI ', '', 'Copie du dernier diplôme'],
        ])
        ->assertSessionHasNoErrors();

    expect($formation->fresh()->piecesRequises())->toBe(['Copie de la CNI', 'Copie du dernier diplôme']);
});

test('the public pages show the registration fee of each session', function () {
    $formation = Formation::factory()->create(['statut' => 'PUBLIEE']);
    FormationSession::factory()->for($formation)->create(['prix' => 45000]);

    $this->get(route('formations'))->assertInertia(fn ($page) => $page->where('sessions.0.prix', '45000.00'));
    $this->get(route('formations.show', $formation))->assertInertia(fn ($page) => $page->where('sessions.0.prix', '45000.00'));
});

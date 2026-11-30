<?php

use App\Models\Abonnement;
use App\Models\Client;
use App\Models\Contrat;
use App\Models\Demande;
use App\Models\Facture;
use App\Models\Formule;

test('the client dashboard exposes stats computed from the authenticated client own records', function () {
    $client = Client::factory()->create();

    Demande::factory()->for($client)->create(['statut' => 'EN_COURS']);
    Demande::factory()->for($client)->create(['statut' => 'TERMINEE']);
    Demande::factory()->for($client)->create(['statut' => 'TERMINEE']);
    Facture::factory()->for($client)->create(['montant' => 75000]);

    Abonnement::query()->create([
        'client_id' => $client->id,
        'formule_id' => Formule::factory()->create()->id,
        'montant_negocie' => 50000,
        'date_souscription' => now(),
        'statut' => 'ACTIF',
    ]);

    $response = $this->actingAs($client->user)->get(route('espace-client.dashboard'));

    $response->assertOk();
    $response->assertInertia(fn ($page) => $page
        ->component('espaces/client-dashboard')
        ->where('stats.demandesEnCours', 1)
        ->where('stats.facturesEnAttenteNombre', 1)
        ->where('stats.contratsASigner', 0)
        ->where('formule.nom', fn ($nom) => $nom !== null)
        ->has('activiteRecente', 3));
});

test('the welcome only announces what the client can do now', function () {
    $client = Client::factory()->entreprise()->create();
    $facturer = fn (array $demande): Facture => Facture::factory()->for($client)->create([
        'demande_id' => Demande::factory()->for($client)->create(['montant_negocie' => 75000, ...$demande])->id,
    ]);

    // A devis to validate, one declined, one whose contract is still to sign,
    // and a facture without any demande, open to payment.
    $facturer(['statut' => 'DEVIS_ENVOYE']);
    $facturer(['statut' => 'DEVIS_ENVOYE', 'devis_refuse_le' => now()]);
    $aSigner = $facturer(['statut' => 'DEVIS_ENVOYE', 'devis_valide_le' => now()]);
    Contrat::factory()->for($client)->create(['demande_id' => $aSigner->demande_id, 'statut' => 'ENVOYE']);
    Facture::factory()->for($client)->create();

    // Nothing of another client is announced.
    Facture::factory()->create();

    $this->actingAs($client->user)->get(route('espace-client.dashboard'))
        ->assertInertia(fn ($page) => $page->where('aFaire', [
            'devisAValider' => 1,
            'contratsASigner' => 1,
            'facturesARegler' => 1,
        ]));
});

test('the welcome announces nothing to a client with nothing pending', function () {
    $client = Client::factory()->create();
    Facture::factory()->for($client)->payee()->create();

    $this->actingAs($client->user)->get(route('espace-client.dashboard'))
        ->assertInertia(fn ($page) => $page->where('aFaire', [
            'devisAValider' => 0,
            'contratsASigner' => 0,
            'facturesARegler' => 0,
        ]));
});

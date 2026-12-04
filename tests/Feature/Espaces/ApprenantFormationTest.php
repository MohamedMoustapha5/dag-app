<?php

use App\Models\Apprenant;
use App\Models\Client;
use App\Models\Formation;
use App\Models\FormationSession;

test('the apprenant formations page lists open sessions without leaving the espace', function () {
    $apprenant = Apprenant::factory()->create();
    $formation = Formation::factory()->create(['statut' => 'PUBLIEE']);
    $openSession = FormationSession::factory()->for($formation)->create(['statut' => 'OUVERTE']);
    FormationSession::factory()->for($formation)->create(['statut' => 'BROUILLON']);

    $response = $this->actingAs($apprenant->user)->get(route('espace-apprenant.formations'));

    $response->assertOk();
    $response->assertInertia(fn ($page) => $page
        ->component('espaces/apprenant/formations-index')
        ->where('apprenant.nom', $apprenant->user->name)
        ->has('sessions', 1)
        ->where('sessions.0.sessionId', $openSession->id));
});

test('the apprenant and public formations pages show the same sessions and images', function () {
    $apprenant = Apprenant::factory()->create();
    $formation = Formation::factory()->create([
        'statut' => 'PUBLIEE',
        'image' => '/storage/formations/formation.jpg',
    ]);
    $sessionAvecImage = FormationSession::factory()->for($formation)->create([
        'statut' => 'OUVERTE',
        'image' => '/storage/formations/session.jpg',
        'date_debut' => '2026-12-10',
    ]);
    $sessionSansImage = FormationSession::factory()->for($formation)->create([
        'statut' => 'COMPLETE',
        'image' => null,
        'date_debut' => '2026-12-20',
    ]);
    FormationSession::factory()->for($formation)->create([
        'statut' => 'BROUILLON',
        'image' => '/storage/formations/brouillon.jpg',
    ]);

    $publicSessions = [];
    $this->get(route('formations'))
        ->assertOk()
        ->assertInertia(function ($page) use (&$publicSessions) {
            $publicSessions = $page->toArray()['props']['sessions'];
        });

    $apprenantSessions = [];
    $this->actingAs($apprenant->user)
        ->get(route('espace-apprenant.formations'))
        ->assertOk()
        ->assertInertia(function ($page) use (&$apprenantSessions) {
            $apprenantSessions = $page->toArray()['props']['sessions'];
        });

    $expectedCards = [
        ['sessionId' => $sessionAvecImage->id, 'image' => '/storage/formations/session.jpg'],
        ['sessionId' => $sessionSansImage->id, 'image' => '/storage/formations/formation.jpg'],
    ];
    $cards = fn (array $sessions): array => array_map(
        fn (array $session): array => [
            'sessionId' => $session['sessionId'],
            'image' => $session['image'],
        ],
        $sessions,
    );

    expect($cards($publicSessions))->toBe($expectedCards)
        ->and($cards($apprenantSessions))->toBe($expectedCards);
});

test('a client cannot reach the apprenant formations page', function () {
    $client = Client::factory()->create();

    $this->actingAs($client->user)->get(route('espace-apprenant.formations'))->assertForbidden();
});

test('a guest is redirected to the login page for the apprenant formations route', function () {
    $this->get(route('espace-apprenant.formations'))->assertRedirect(route('login'));
});

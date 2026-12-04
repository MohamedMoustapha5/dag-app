<?php

namespace App\Http\Controllers\Espaces;

use App\Http\Controllers\Controller;
use App\Models\Facture;
use App\Support\FacturePdf;
use App\Support\Paiements\PaiementService;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;

class ApprenantFactureController extends Controller
{
    public function __invoke(Request $request, PaiementService $paiements): Response
    {
        $apprenant = $request->user('web')->apprenant;

        $factures = $apprenant->factures()
            ->with(['inscription.formation'])
            ->latest()
            ->get();

        $regleCetteAnnee = $factures
            ->where('statut', 'PAYEE')
            ->filter(fn (Facture $facture) => $facture->updated_at->year === now()->year)
            ->sum('montant_paye');

        $enAttente = $factures
            ->whereIn('statut', ['EN_ATTENTE', 'PARTIELLEMENT_PAYEE'])
            ->sum(fn (Facture $facture) => $facture->montant - $facture->montant_paye);

        $moyenPlusUtilise = $factures->whereNotNull('moyen_paiement')->countBy('moyen_paiement')->sortDesc()->keys()->first();

        return Inertia::render('espaces/apprenant/factures-index', [
            'apprenant' => $apprenant->espaceHeaderProps(),
            'stats' => [
                'regleCetteAnnee' => (string) $regleCetteAnnee,
                'enAttente' => (string) $enAttente,
                'moyenPlusUtilise' => $moyenPlusUtilise,
            ],
            'factures' => $factures->map(fn (Facture $facture) => [
                'id' => $facture->id,
                'reference' => $facture->reference,
                'objet' => $facture->libelleObjet(),
                'montant' => (string) $facture->montant,
                'moyenPaiement' => $facture->moyen_paiement,
                'statut' => $facture->statut,
                'solde' => (string) $paiements->soldeRestant($facture),
                'paiementEnAttente' => $paiements->paiementEnAttente($facture),
            ]),
            'factureARegler' => $factures->first(fn (Facture $facture) => $facture->id === $request->query('payer')
                && in_array($facture->statut, ['EN_ATTENTE', 'PARTIELLEMENT_PAYEE'], true)
                && ! $paiements->paiementEnAttente($facture))?->id,
            'moyensPaiement' => $paiements->moyens(),
        ]);
    }

    /**
     * Only a paid facture of this apprenant can be downloaded.
     */
    public function pdf(Request $request, Facture $facture): HttpResponse
    {
        abort_unless($facture->apprenant_id === $request->user('web')->apprenant->id, 404);

        return FacturePdf::telecharger($facture);
    }
}

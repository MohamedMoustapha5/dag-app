<?php

namespace App\Support\Paiements;

use App\Enums\Action;
use App\Enums\Donnee;
use App\Enums\IssueTransaction;
use App\Models\ActivityLog;
use App\Models\Demande;
use App\Models\Facture;
use App\Models\MembreEquipe;
use App\Models\Paiement;
use App\Models\User;
use App\Notifications\InscriptionDecisionNotification;
use App\Notifications\PaiementConfirmeNotification;
use App\Support\Notifications\Notifier;
use App\Support\Recrutement\AbonnementRecrutement;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Single place where money is applied to a facture: manual payments
 * recorded by DAG staff, and online payments confirmed by the provider
 * (or by staff) all go through confirmer()/enregistrerManuel().
 */
class PaiementService
{
    public function passerelle(): PasserellePaiement
    {
        $classe = config('paiements.passerelles.'.config('paiements.passerelle'));

        abort_if($classe === null, 503, 'Passerelle de paiement non configurée.');

        return app($classe);
    }

    /**
     * Issues the facture a client pays for a demande once its devis is
     * sent. Idempotent: an existing unpaid facture only has its amount
     * adjusted, and a facture that already received money is left alone.
     */
    public function emettreFacturePourDevis(Demande $demande, float $montant): Facture
    {
        $facture = $demande->facture;

        if ($facture === null) {
            return Facture::create([
                'type' => 'SERVICE',
                'client_id' => $demande->client_id,
                'entreprise_id' => $demande->entreprise_id,
                'demande_id' => $demande->id,
                'montant' => $montant,
                'montant_paye' => 0,
                'statut' => 'EN_ATTENTE',
            ]);
        }

        if ((float) $facture->montant_paye <= 0) {
            $facture->update(['montant' => $montant]);
        }

        return $facture;
    }

    /**
     * Whether the facture still waits for the client to sign the contract of
     * its demande, sent once the devis is validated (entreprises and
     * organisations only: a particulier has no contract).
     */
    public function attendSignatureContrat(Facture $facture): bool
    {
        return $facture->demande_id !== null
            && $facture->demande->exigeContrat()
            && $facture->demande->devisAccepte()
            && ! $facture->demande->contratEstSigne();
    }

    /**
     * Whether the client signed the contract of the facture's demande but DAG
     * has not validated it yet.
     */
    public function attendValidationContrat(Facture $facture): bool
    {
        return $facture->demande_id !== null
            && $facture->demande->contratEstSigne()
            && ! $facture->demande->contratEstValide()
            && ! $facture->demande->paiementEstOuvert();
    }

    /**
     * Whether the facture of a demande still waits for the client to
     * validate the devis (proforma), the first step for every client.
     */
    public function attendValidationDevis(Facture $facture): bool
    {
        return $facture->demande_id !== null
            && ! $facture->demande->devisAccepte()
            && ! $facture->demande->paiementEstOuvert();
    }

    /**
     * A service or a formule is only paid once its devis is validated by a
     * particulier, or its contract signed by the client then validated by
     * DAG for an entreprise or an organisation.
     *
     * @throws ValidationException
     */
    private function exigerContratValide(Facture $facture, string $champ): void
    {
        if ($this->attendValidationDevis($facture)) {
            throw ValidationException::withMessages([
                $champ => 'Validez d\'abord le devis depuis votre demande : le paiement s\'ouvre aussitôt.',
            ]);
        }

        if ($this->attendSignatureContrat($facture)) {
            throw ValidationException::withMessages([
                $champ => 'Le contrat doit être signé puis validé par DAG avant le paiement : signez-le depuis votre espace.',
            ]);
        }

        if ($this->attendValidationContrat($facture)) {
            throw ValidationException::withMessages([
                $champ => 'Le contrat est signé et en cours de validation par DAG : le paiement s\'ouvre dès sa validation.',
            ]);
        }
    }

    public function soldeRestant(Facture $facture): float
    {
        return max(0.0, (float) $facture->montant - (float) $facture->montant_paye);
    }

    /**
     * Whether an online payment was started recently and is still waiting
     * for its confirmation.
     */
    public function paiementEnAttente(Facture $facture): bool
    {
        return $facture->paiements()
            ->where('statut', 'EN_ATTENTE')
            ->where('created_at', '>', now()->subMinutes((int) config('paiements.delai_attente_minutes')))
            ->exists();
    }

    /**
     * The payment methods offered to payers, in display order.
     *
     * @return list<array{value: string, label: string, mobile: bool, telephone: bool}>
     */
    public function moyens(): array
    {
        $moyens = [];
        $acceptes = config('paiements.moyens_acceptes.'.config('paiements.passerelle'));
        $demandeTelephone = $this->passerelle()->demandeTelephone();

        foreach (config('paiements.moyens') as $valeur => $moyen) {
            // The active provider may not take every method (Fapshi: no card).
            if (is_array($acceptes) && ! in_array($valeur, $acceptes, true)) {
                continue;
            }

            $moyens[] = [
                'value' => $valeur,
                'label' => $moyen['label'],
                'mobile' => $moyen['mobile'],
                // Whether DAG asks the number, or the provider's page does.
                'telephone' => $moyen['mobile'] && $demandeTelephone,
            ];
        }

        return $moyens;
    }

    /**
     * Starts an online payment of the whole remaining balance. The facture is
     * locked while checking it so two concurrent clicks cannot open two
     * payments for the same balance, and an older attempt left pending past
     * the waiting delay is closed as failed: it can no longer be confirmed
     * and credited on top of the new one.
     *
     * @throws ValidationException
     * @throws PasserelleIndisponible
     */
    public function initier(Facture $facture, string $moyen, ?string $telephone, User $payeur): PaiementInitie
    {
        $paiement = DB::transaction(function () use ($facture, $moyen): Paiement {
            $verrouillee = Facture::where('id', $facture->id)->lockForUpdate()->firstOrFail();

            if (! in_array($verrouillee->statut, ['EN_ATTENTE', 'PARTIELLEMENT_PAYEE'], true) || $this->soldeRestant($verrouillee) <= 0) {
                throw ValidationException::withMessages(['moyen' => 'Cette facture est déjà réglée.']);
            }

            $this->exigerContratValide($verrouillee, 'moyen');

            if ($this->paiementEnAttente($verrouillee)) {
                throw ValidationException::withMessages([
                    'moyen' => 'Un paiement est déjà en attente de confirmation pour cette facture.',
                ]);
            }

            $verrouillee->paiements()->where('statut', 'EN_ATTENTE')->update(['statut' => 'ECHEC']);

            return Paiement::create([
                'facture_id' => $verrouillee->id,
                'montant' => $this->soldeRestant($verrouillee),
                'moyen' => $moyen,
                'statut' => 'EN_ATTENTE',
            ]);
        });

        // A provider that refuses the payment must not leave it pending, or it
        // would block any new attempt until the waiting delay runs out.
        try {
            $initiation = $this->passerelle()->initier($paiement, $payeur, $telephone);
        } catch (Throwable $erreur) {
            $paiement->update(['statut' => 'ECHEC']);

            throw $erreur;
        }

        $paiement->update([
            'reference_transaction' => $initiation->reference,
            'lien_paiement' => $initiation->urlPaiement,
        ]);

        return new PaiementInitie($paiement, $initiation->urlPaiement);
    }

    /**
     * The online attempt still waiting on the facture, if any.
     */
    public function tentativeEnAttente(Facture $facture): ?Paiement
    {
        return $facture->paiements()
            ->where('statut', 'EN_ATTENTE')
            ->where('created_at', '>', now()->subMinutes((int) config('paiements.delai_attente_minutes')))
            ->latest()
            ->first();
    }

    /**
     * A payer comes back to an attempt they left unfinished (closed the
     * provider's page, came back too early). The provider is asked where it
     * stands first, so nothing is paid twice:
     * - paid: it is credited ('confirme');
     * - failed or expired: it is closed and a new payment can start ('cloture');
     * - still open: the payer goes back to the same payment page ('page'),
     *   or validates the request already sent to their phone ('telephone').
     *
     * @return array{etat: 'aucune'|'confirme'|'cloture'|'page'|'telephone', paiement: Paiement|null, url: string|null}
     */
    public function reprendre(Facture $facture): array
    {
        $paiement = $this->tentativeEnAttente($facture);

        if ($paiement === null) {
            return ['etat' => 'aucune', 'paiement' => null, 'url' => null];
        }

        if ($paiement->reference_transaction !== null && ! $this->passerelle()->ecranLocal()) {
            try {
                $resultat = $this->passerelle()->verifier($paiement->reference_transaction);

                if ($resultat->issue === IssueTransaction::Reussi) {
                    $this->appliquerResultat($paiement, $resultat);

                    return ['etat' => 'confirme', 'paiement' => $paiement, 'url' => null];
                }

                if ($resultat->issue === IssueTransaction::Echoue) {
                    $this->echouer($paiement);

                    return ['etat' => 'cloture', 'paiement' => $paiement, 'url' => null];
                }
            } catch (PasserelleIndisponible) {
                // Provider unreachable: the payer can still go back to the page.
            }
        }

        $url = $this->passerelle()->ecranLocal()
            ? route('paiements.simulation', $paiement)
            : $paiement->lien_paiement;

        return $url !== null
            ? ['etat' => 'page', 'paiement' => $paiement, 'url' => $url]
            : ['etat' => 'telephone', 'paiement' => $paiement, 'url' => null];
    }

    /**
     * Applies what the provider says about a payment (webhook, or payer
     * back from the provider's page). A success for another amount or
     * currency than the one requested is never credited, since the
     * provider-side figures are the money actually paid: false is returned
     * and the discrepancy is logged for the team.
     */
    public function appliquerResultat(Paiement $paiement, ResultatTransaction $resultat): bool
    {
        if ($resultat->issue === IssueTransaction::Echoue) {
            $this->echouer($paiement);

            return true;
        }

        if ($resultat->issue === IssueTransaction::EnAttente) {
            return true;
        }

        $montantConforme = $resultat->montant !== null && round($resultat->montant, 2) === round((float) $paiement->montant, 2);
        $deviseConforme = $resultat->devise === null || strtoupper($resultat->devise) === strtoupper((string) config('paiements.devise'));

        if (! $montantConforme || ! $deviseConforme) {
            $facture = $paiement->facture;
            $attendu = number_format((float) $paiement->montant, 0, ',', ' ');

            ActivityLog::record(null, 'paiement en ligne non conforme', $facture, "{$facture->reference} : {$resultat->montant} {$resultat->devise} annoncés pour {$attendu} FCFA attendus ({$resultat->reference}), non crédité.");

            return false;
        }

        $this->confirmer($paiement);

        return true;
    }

    /**
     * Idempotent: only a paiement still EN_ATTENTE can be confirmed. The
     * facture is locked too, so two payments settled at the same moment
     * both count instead of one overwriting the other's amount.
     *
     * A provider confirming a payment already closed as failed (it expired
     * while a newer attempt was opened) is not credited: the team is alerted
     * to reconcile or refund it by hand.
     */
    public function confirmer(Paiement $paiement, ?MembreEquipe $par = null): void
    {
        DB::transaction(function () use ($paiement, $par): void {
            $verrouille = Paiement::where('id', $paiement->id)->lockForUpdate()->firstOrFail();

            if ($verrouille->statut === 'ECHEC' && $par === null) {
                $this->signalerPaiementTardif($verrouille);

                return;
            }

            if ($verrouille->statut !== 'EN_ATTENTE') {
                return;
            }

            $facture = Facture::where('id', $verrouille->facture_id)->lockForUpdate()->firstOrFail();

            $verrouille->update([
                'statut' => 'CONFIRME',
                'date_paiement' => now(),
                'valide_par_id' => $par?->id,
            ]);

            $this->appliquerAFacture($facture, (float) $verrouille->montant, $verrouille->moyen);
            $this->notifierPaiement($facture, (float) $verrouille->montant);

            ActivityLog::record(
                $par,
                $par === null ? 'paiement en ligne confirmé' : 'a confirmé un paiement',
                $facture,
                $facture->reference.' : '.number_format((float) $verrouille->montant, 0, ',', ' ').' FCFA ('.$verrouille->moyen.').'
            );
        });
    }

    private function signalerPaiementTardif(Paiement $paiement): void
    {
        $facture = $paiement->facture;
        $montant = number_format((float) $paiement->montant, 0, ',', ' ');

        ActivityLog::record(null, 'paiement en ligne reçu après expiration', $facture, "{$facture->reference} : {$montant} FCFA ({$paiement->reference_transaction}), non crédité.");

        Notifier::alerterEquipe(
            Donnee::FacturesPaiements,
            Action::Modifier,
            'paiement.tardif',
            "Paiement à rapprocher — {$facture->reference}",
            "Le prestataire confirme {$montant} FCFA ({$paiement->reference_transaction}) sur une tentative déjà expirée : vérifiez et remboursez ou enregistrez-le à la main.",
            route('espace-admin.factures.show', $facture),
        );
    }

    public function echouer(Paiement $paiement): void
    {
        $modifies = Paiement::where('id', $paiement->id)
            ->where('statut', 'EN_ATTENTE')
            ->update(['statut' => 'ECHEC']);

        if ($modifies > 0) {
            ActivityLog::record(null, 'paiement en ligne échoué', $paiement->facture, $paiement->facture->reference.' : '.number_format((float) $paiement->montant, 0, ',', ' ').' FCFA.');
        }
    }

    /**
     * A payment received outside the platform (cash, transfer, mobile
     * money received directly) recorded by DAG staff. It can never exceed
     * what is still owed on the facture.
     *
     * @throws ValidationException
     */
    public function enregistrerManuel(Facture $facture, float $montant, string $moyen, ?string $reference, MembreEquipe $par): Paiement
    {
        return DB::transaction(function () use ($facture, $montant, $moyen, $reference, $par): Paiement {
            $facture = Facture::where('id', $facture->id)->lockForUpdate()->firstOrFail();
            $solde = $this->soldeRestant($facture);

            if ($solde <= 0) {
                throw ValidationException::withMessages(['montant' => 'Cette facture est déjà réglée.']);
            }

            $this->exigerContratValide($facture, 'montant');

            if ($montant > $solde) {
                throw ValidationException::withMessages([
                    'montant' => 'Le montant dépasse le solde restant ('.number_format($solde, 0, ',', ' ').' FCFA).',
                ]);
            }

            $paiement = Paiement::create([
                'facture_id' => $facture->id,
                'montant' => $montant,
                'moyen' => $moyen,
                'reference_transaction' => $reference,
                'statut' => 'CONFIRME',
                'valide_par_id' => $par->id,
                'date_paiement' => now(),
            ]);

            $this->appliquerAFacture($facture, $montant, $moyen);
            $this->notifierPaiement($facture, $montant);

            ActivityLog::record($par, 'a enregistré un paiement', $facture, $facture->reference.' : '.number_format($montant, 0, ',', ' ').' FCFA ('.$moyen.').');

            return $paiement;
        });
    }

    /**
     * Tells the payer their payment was received, and the team that money came in.
     */
    private function notifierPaiement(Facture $facture, float $montant): void
    {
        $facture->refresh();

        Notifier::envoyer(Notifier::utilisateurDe($facture), new PaiementConfirmeNotification($facture, $montant));

        Notifier::alerterEquipe(
            Donnee::FacturesPaiements,
            Action::Voir,
            'paiement.recu',
            "Paiement reçu — {$facture->reference}",
            number_format($montant, 0, ',', ' ')." FCFA reçus pour {$facture->libelleObjet()}.",
            route('espace-admin.factures.show', $facture),
        );
    }

    private function appliquerAFacture(Facture $facture, float $montant, string $moyen): void
    {
        $montantPaye = (float) $facture->montant_paye + $montant;
        $soldee = $montantPaye >= (float) $facture->montant;

        $facture->update([
            'montant_paye' => $montantPaye,
            'statut' => $soldee ? 'PAYEE' : 'PARTIELLEMENT_PAYEE',
            'moyen_paiement' => $moyen,
        ]);

        // A recruitment subscription opens its period once fully paid.
        if ($soldee && $facture->acces_recrutement_id !== null) {
            app(AbonnementRecrutement::class)->activer($facture->accesRecrutement);
        }

        // Registration fees are available immediately after enrolment; paying
        // the invoice confirms the seat without a prior dossier approval.
        if ($soldee && $facture->inscription_id !== null && $facture->inscription?->statut === 'EN_ATTENTE_PAIEMENT') {
            $inscription = $facture->inscription;
            $inscription->update(['statut' => 'VALIDEE']);

            Notifier::envoyer($inscription->apprenant->user, new InscriptionDecisionNotification($inscription, true));

            Notifier::alerterEquipe(
                Donnee::Formations,
                Action::Voir,
                'inscription.payee',
                "Inscription confirmée — {$inscription->formation->nom}",
                "{$inscription->apprenant->user->name} a réglé ses frais d'inscription ({$facture->reference}) : sa place est confirmée.",
                $inscription->formation_session_id !== null ? route('espace-admin.sessions.show', $inscription->formation_session_id) : null,
            );
        }

        // The contract was signed and validated before this payment (exigerContratValide), so
        // the prestation can start as soon as the facture is settled.
        if ($soldee && $facture->demande_id !== null) {
            $demande = $facture->demande;

            if (! $demande->aAtteint('PAYEE') && $demande->statut !== 'REFUSEE') {
                $demande->update(['statut' => 'PAYEE']);
            }
        }
    }
}

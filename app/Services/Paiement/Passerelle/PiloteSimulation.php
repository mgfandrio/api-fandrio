<?php

namespace App\Services\Paiement\Passerelle;

use App\Models\Paiements\ReversementCompagnie;
use App\Models\Paiements\TransactionPaiement;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Faux opérateur pour tester tout le parcours sans argent réel.
 * Le « client » valide 8 secondes après la demande, sauf numéros spéciaux :
 *  - se termine par 0000 : paiement refusé (solde insuffisant) ;
 *  - se termine par 1111 : le client ne valide jamais (la demande expire) ;
 *  - numéro de compagnie se terminant par 9999 : le reversement échoue.
 */
class PiloteSimulation implements PiloteMobileMoney
{
    public const DELAI_VALIDATION_SECONDES = 8;

    public function estPret(): bool
    {
        return true;
    }

    public function demanderPaiement(TransactionPaiement $transaction): ResultatOperateur
    {
        return ResultatOperateur::enAttente('SIM-' . strtoupper(Str::random(10)), 'Demande envoyée au téléphone (simulation).');
    }

    public function statutPaiement(TransactionPaiement $transaction): ResultatOperateur
    {
        $numero = (string) $transaction->tp_numero_client;
        if (str_ends_with($numero, '0000')) {
            return ResultatOperateur::echouee('Solde insuffisant (simulation).', $transaction->tp_reference_operateur);
        }
        if (str_ends_with($numero, '1111') || $transaction->created_at?->diffInSeconds(now()) < self::DELAI_VALIDATION_SECONDES) {
            return ResultatOperateur::enAttente($transaction->tp_reference_operateur);
        }
        return ResultatOperateur::reussie($transaction->tp_reference_operateur, 'Paiement validé (simulation).');
    }

    public function envoyerArgent(ReversementCompagnie $reversement): ResultatOperateur
    {
        if (str_ends_with((string) $reversement->rv_numero, '9999')) {
            return ResultatOperateur::echouee('Numéro du bénéficiaire refusé (simulation).');
        }
        return ResultatOperateur::reussie('SIMV-' . strtoupper(Str::random(10)), 'Envoi effectué (simulation).');
    }

    public function titulaire(string $numero): ?string
    {
        return null; // la simulation ne connaît pas les titulaires : celui saisi par la compagnie est gardé
    }

    public function lireNotification(Request $requete): ?array
    {
        return null; // pas de notification en simulation : l'état est demandé au pilote
    }
}

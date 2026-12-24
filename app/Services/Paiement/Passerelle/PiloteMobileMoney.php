<?php

namespace App\Services\Paiement\Passerelle;

use App\Models\Paiements\ReversementCompagnie;
use App\Models\Paiements\TransactionPaiement;
use Illuminate\Http\Request;

/**
 * Ce que chaque opérateur (MVola, Orange Money, Airtel Money) doit savoir faire.
 * Un pilote parle à UN opérateur ; la logique (réservation, commission, reversement)
 * reste dans PasserelleService, identique pour tous.
 */
interface PiloteMobileMoney
{
    /** Le pilote a ses identifiants et peut être utilisé. */
    public function estPret(): bool;

    /** Envoie au téléphone du client la demande « Payer X Ar à FANDRIO ». */
    public function demanderPaiement(TransactionPaiement $transaction): ResultatOperateur;

    /** Demande à l'opérateur où en est le paiement (si la notification n'est pas arrivée). */
    public function statutPaiement(TransactionPaiement $transaction): ResultatOperateur;

    /** Envoie l'argent du compte marchand FANDRIO vers le numéro de la compagnie. */
    public function envoyerArgent(ReversementCompagnie $reversement): ResultatOperateur;

    /** Nom du titulaire d'un numéro (pour vérifier le numéro d'une compagnie), null si inconnu. */
    public function titulaire(string $numero): ?string;

    /**
     * Lit une notification envoyée par l'opérateur (webhook) : vérifie sa signature et renvoie
     * ['reference' => notre tp_reference, 'resultat' => ResultatOperateur], ou null si invalide.
     */
    public function lireNotification(Request $requete): ?array;
}

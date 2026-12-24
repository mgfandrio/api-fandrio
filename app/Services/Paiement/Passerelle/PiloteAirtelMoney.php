<?php

namespace App\Services\Paiement\Passerelle;

/**
 * Pilote Airtel Money : demande de paiement au client, état du paiement, envoi vers la compagnie.
 * À BRANCHER quand le contrat marchand est signé : écrire les appels à partir de la
 * documentation officielle de l'opérateur, puis faire renvoyer true à estBranche().
 * Identifiants : variables PASSERELLE_AIRTEL_* du .env (config/services.php).
 */
class PiloteAirtelMoney extends PiloteOperateur
{
    protected function cle(): string
    {
        return 'airtel';
    }

    public function nom(): string
    {
        return 'Airtel Money';
    }
}

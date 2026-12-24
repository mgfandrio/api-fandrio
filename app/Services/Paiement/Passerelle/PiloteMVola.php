<?php

namespace App\Services\Paiement\Passerelle;

/**
 * Pilote MVola : demande de paiement au client, état du paiement, envoi vers la compagnie.
 * À BRANCHER quand le contrat marchand est signé : écrire les appels à partir de la
 * documentation officielle de l'opérateur, puis faire renvoyer true à estBranche().
 * Identifiants : variables PASSERELLE_MVOLA_* du .env (config/services.php).
 */
class PiloteMVola extends PiloteOperateur
{
    protected function cle(): string
    {
        return 'mvola';
    }

    public function nom(): string
    {
        return 'MVola';
    }
}

<?php

namespace App\Services\Paiement\Passerelle;

use App\Models\Paiements\ReversementCompagnie;
use App\Models\Paiements\TransactionPaiement;
use Illuminate\Http\Request;

/**
 * Base des pilotes d'API réelles (MVola, Orange Money, Airtel Money).
 *
 * EN ATTENTE DES CONTRATS : tant que l'opérateur n'a pas fourni ses accès et sa
 * documentation, chaque appel répond « non disponible » et rien n'est envoyé.
 * Pour brancher un opérateur : renseigner ses variables dans le .env du serveur
 * (voir config/services.php, clé passerelles) puis écrire les quatre appels
 * marqués À BRANCHER dans sa classe, à partir de sa documentation officielle.
 */
abstract class PiloteOperateur implements PiloteMobileMoney
{
    /** Clé de l'opérateur dans config('services.passerelles') : mvola, orange, airtel. */
    abstract protected function cle(): string;

    abstract public function nom(): string;

    protected function config(string $champ, mixed $defaut = null): mixed
    {
        return config("services.passerelles.{$this->cle()}.{$champ}", $defaut);
    }

    /** Prêt seulement si les identifiants obligatoires sont présents ET si l'appel est écrit. */
    public function estPret(): bool
    {
        return $this->estBranche()
            && filled($this->config('url'))
            && filled($this->config('cle_client'))
            && filled($this->config('secret_client'));
    }

    /** Passe à true dans la classe de l'opérateur quand ses appels sont écrits et testés. */
    protected function estBranche(): bool
    {
        return false;
    }

    protected function indisponible(): ResultatOperateur
    {
        return ResultatOperateur::echouee("Le paiement {$this->nom()} automatique n'est pas encore disponible.");
    }

    // À BRANCHER (documentation de l'opérateur) ------------------------------------

    public function demanderPaiement(TransactionPaiement $transaction): ResultatOperateur
    {
        return $this->indisponible();
    }

    public function statutPaiement(TransactionPaiement $transaction): ResultatOperateur
    {
        return $this->indisponible();
    }

    public function envoyerArgent(ReversementCompagnie $reversement): ResultatOperateur
    {
        return $this->indisponible();
    }

    public function titulaire(string $numero): ?string
    {
        return null;
    }

    public function lireNotification(Request $requete): ?array
    {
        return null;
    }
}

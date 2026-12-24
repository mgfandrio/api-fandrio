<?php

namespace App\Services\Paiement\Passerelle;

/** Réponse d'un opérateur à une demande de paiement, d'état ou d'envoi. */
final class ResultatOperateur
{
    public const EN_ATTENTE = 'en_attente';
    public const REUSSIE = 'reussie';
    public const ECHOUEE = 'echouee';

    public function __construct(
        public readonly string $statut,
        public readonly ?string $referenceOperateur = null,
        public readonly ?string $message = null,
        /** Réponse brute utile au suivi (jamais de secret). */
        public readonly array $donnees = [],
    ) {}

    public static function enAttente(?string $ref = null, ?string $message = null, array $donnees = []): self
    {
        return new self(self::EN_ATTENTE, $ref, $message, $donnees);
    }

    public static function reussie(?string $ref = null, ?string $message = null, array $donnees = []): self
    {
        return new self(self::REUSSIE, $ref, $message, $donnees);
    }

    public static function echouee(?string $message = null, ?string $ref = null, array $donnees = []): self
    {
        return new self(self::ECHOUEE, $ref, $message, $donnees);
    }
}

<?php

namespace App\Models\Reservation;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Models\Utilisateurs\Utilisateur;
use App\Models\Voyageur\Voyageur;
use App\Models\Voyages\Voyage;
use Illuminate\Database\Eloquent\Model;

class Reservation extends Model
{
    use HasFactory;

    protected $table = 'fandrio_app.reservations';
    protected $primaryKey = 'res_id';

    protected $fillable = [
        'res_numero',
        'util_id',
        'voyage_id',
        'res_statut',
        'nb_voyageurs',
        'montant_total',
        'montant_avance',
        'montant_restant',
        'type_paie_id',
        'numero_paiement',
        'date_limite_paiement',
        'date_annulation_possible',
        'res_remb_statut',
        'res_remb_montant',
        'res_remb_date',
        'res_remb_reference',
        'res_remb_note',
        'res_remb_motif',
        'res_commission',
        'res_commission_taux',
        'coll_id',
        'res_canal',
        'res_part_payee',
        'res_paiement_soumis_le',
        'res_paiement_verifie_le',
        'res_paiement_verifie_par',
        'res_paiement_refus_motif',
        'res_paiement_relances',
        'res_paiement_relance_le',
        'res_reste_regle_le',
        'res_reste_regle_par',
        'res_remb_par',
        'res_remb_confirme_le',
        'res_remb_contestations',
        'res_remb_relance_le',
        'res_commission_prelevee',
    ];

    /** Statuts (res_statut) */
    public const EN_ATTENTE = 1;          // réservée, paiement à envoyer (2 min)
    public const CONFIRMEE = 2;           // paiement vérifié par la compagnie : billet valable
    public const PAIEMENT_A_VERIFIER = 3; // référence envoyée, la compagnie vérifie (sièges gardés)
    public const ANNULEE = 4;
    public const ABANDONNEE = 5;
    public const ANNULEE_CLIENT = 6;
    public const PAIEMENT_REFUSE = 7;     // paiement introuvable : sièges libérés

    /** Statuts du remboursement (res_remb_statut) */
    public const REMB_A_FAIRE = 1;
    public const REMB_FAIT = 2;       // la compagnie a remboursé, le client doit confirmer
    public const REMB_REFUSE = 3;     // ancien : la compagnie ne peut plus refuser
    public const REMB_RECU = 4;       // le client a confirmé la réception

    /** La compagnie doit vérifier un paiement dans ce délai (minutes), sinon il est « en retard ». */
    public const MINUTES_RELANCE_VERIFICATION = 5;
    public const MINUTES_RETARD_VERIFICATION = 10;

    /** Réservation en ligne fermée ce nombre d'heures avant le départ (le guichet reste ouvert). */
    public const HEURES_FERMETURE_EN_LIGNE = 2;

    /**
     * Ce que la compagnie doit rembourser si ELLE annule le voyage : ce que le client a payé
     * (avance vérifiée, ou paiement envoyé encore en vérification). 0 = rien à rembourser.
     */
    public function montantARembourser(): float
    {
        return match ((int) $this->res_statut) {
            self::CONFIRMEE => (float) $this->montant_avance,
            self::PAIEMENT_A_VERIFIER => self::montantAPayer((float) $this->montant_total, (int) $this->res_part_payee),
            default => 0.0,
        };
    }

    /** Valeurs à écrire quand la compagnie annule le voyage (remboursement obligatoire). */
    public function valeursAnnulationCompagnie(): array
    {
        $montant = $this->montantARembourser();
        return [
            'res_statut' => self::ANNULEE,
            'res_remb_statut' => $montant > 0 ? self::REMB_A_FAIRE : 0,
            'res_remb_montant' => $montant > 0 ? $montant : null,
            'res_remb_motif' => $montant > 0 ? self::REMB_VOYAGE_ANNULE : null,
            'date_limite_paiement' => null,
        ];
    }

    /** Montant à payer à la réservation (tout, ou la moitié arrondie à l'ariary supérieur). */
    public static function montantAPayer(float $total, int $part): float
    {
        return $part === 50 ? (float) ceil($total / 2) : round($total, 2);
    }

    /** Canal de vente (res_canal) */
    public const CANAL_EN_LIGNE = 1;
    public const CANAL_GUICHET = 2;

    /** Motif du remboursement (res_remb_motif) */
    public const REMB_VOYAGE_ANNULE = 1;
    public const REMB_PAIEMENT_TARDIF = 2;

    /**
     * Signature du QR code du billet (HMAC avec la clé de l'application) :
     * empêche de fabriquer un faux QR avec le numéro d'un autre billet.
     */
    public function signatureQr(): string
    {
        return substr(hash_hmac('sha256', $this->res_id . '|' . $this->res_numero, (string) config('app.key')), 0, 20);
    }

    /**
     * Convertir les types de données pour les colonnes.
     */
    protected $casts = [
        'res_date' => 'datetime',
        'date_limite_paiement' => 'datetime',
        'date_annulation_possible' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'res_statut' => 'integer',
        'nb_voyageurs' => 'integer',
        'res_remb_statut' => 'integer',
        'res_remb_motif' => 'integer',
        'res_remb_montant' => 'decimal:2',
        'res_remb_date' => 'datetime',
        'res_commission' => 'decimal:2',
        'res_commission_taux' => 'decimal:2',
        'coll_id' => 'integer',
        'res_canal' => 'integer',
        'res_part_payee' => 'integer',
        'montant_total' => 'decimal:2',
        'montant_avance' => 'decimal:2',
        'montant_restant' => 'decimal:2',
        'res_paiement_soumis_le' => 'datetime',
        'res_paiement_verifie_le' => 'datetime',
        'res_paiement_relances' => 'integer',
        'res_paiement_relance_le' => 'datetime',
        'res_reste_regle_le' => 'datetime',
        'res_remb_confirme_le' => 'datetime',
        'res_remb_contestations' => 'integer',
        'res_remb_relance_le' => 'datetime',
        'res_commission_prelevee' => 'boolean',
    ];

    /**
     * Relation avec l'utilisateur
     */
    public function utilisateur()
    {
        return $this->belongsTo(Utilisateur::class, 'util_id', 'util_id');
    }

    /**
     * Relation avec le voyage
     */
    public function voyage()
    {
        return $this->belongsTo(Voyage::class, 'voyage_id', 'voyage_id');
    }

    /**
     * Relation avec la collecte qui a facturé cette réservation
     */
    public function collecte()
    {
        return $this->belongsTo(\App\Models\Commissions\Collecte::class, 'coll_id', 'coll_id');
    }

    /**
     * Relation avec les entrées de reservation_voyageurs
     */
    public function reservationVoyageurs()
    {
        return $this->hasMany(ReservationVoyageur::class, 'res_id', 'res_id');
    }

    /**
     * Relation avec les voyageurs via la table pivot
     */
    public function voyageurs()
    {
        return $this->belongsToMany(
            Voyageur::class,
            'fandrio_app.reservation_voyageurs',
            'res_id',
            'voya_id',
            'res_id',
            'voya_id'
        )->withPivot('place_numero', 'res_voya_statut');
    }
}
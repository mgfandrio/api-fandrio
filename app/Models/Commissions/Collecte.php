<?php

namespace App\Models\Commissions;

use App\Models\Compagnies\Compagnie;
use App\Models\Utilisateurs\Utilisateur;
use Illuminate\Database\Eloquent\Model;

class Collecte extends Model
{
    protected $table = 'fandrio_app.collectes';
    protected $primaryKey = 'coll_id';

    protected $fillable = [
        'comp_id',
        'coll_periode_debut',
        'coll_periode_fin',
        'coll_montant_brut',
        'coll_montant_commission',
        'coll_taux',
        'coll_nb_reservations',
        'coll_nb_billets',
        'coll_statut',
        'coll_date_prevue',
        'coll_date_confirmation',
        'coll_confirme_par',
        'coll_paye_le',
        'coll_mode',
        'coll_nb_voyages',
        'coll_motif',
        'coll_derniere_relance',
        'coll_avertie_le',
        'coll_initie_par',
        'coll_reference',
        'coll_type_paie_id',
        'coll_declaree_le',
        'coll_refus_motif',
    ];

    protected $casts = [
        'coll_periode_debut'     => 'date',
        'coll_periode_fin'       => 'date',
        'coll_date_prevue'       => 'date',
        'coll_date_confirmation' => 'datetime',
        'coll_montant_brut'      => 'decimal:2',
        'coll_montant_commission' => 'decimal:2',
        'coll_taux'              => 'decimal:2',
        'coll_nb_reservations'   => 'integer',
        'coll_nb_billets'        => 'integer',
        'coll_statut'            => 'integer',
        'coll_paye_le'           => 'datetime',
        'coll_nb_voyages'        => 'integer',
        'coll_derniere_relance'  => 'date',
        'coll_avertie_le'        => 'datetime',
        'coll_declaree_le'       => 'datetime',
        'coll_type_paie_id'      => 'integer',
    ];

    // Statuts
    const EN_ATTENTE = 1; // à verser
    const CONFIRMEE  = 2; // versée (confirmée par FANDRIO)
    const DECLAREE   = 3; // versement déclaré par la compagnie, à vérifier

    // Modes de règlement
    const MODE_MANUEL       = 'manuel';       // confirmé directement par FANDRIO
    const MODE_MOBILE_MONEY = 'mobile_money'; // déclaré par la compagnie (référence) puis vérifié

    // Motif de la tranche
    const MOTIF_SEUIL = 'seuil'; // N voyages atteints
    const MOTIF_DELAI = 'delai'; // 30 jours écoulés avant d'atteindre N voyages

    /** Voyages comptés dans cette tranche. */
    public function voyages()
    {
        return $this->hasMany(\App\Models\Voyages\Voyage::class, 'coll_id', 'coll_id');
    }

    public function journal()
    {
        return $this->hasMany(CollecteJournal::class, 'coll_id', 'coll_id');
    }

    public function initiePar()
    {
        return $this->belongsTo(Utilisateur::class, 'coll_initie_par', 'util_id');
    }

    public function compagnie()
    {
        return $this->belongsTo(Compagnie::class, 'comp_id', 'comp_id');
    }

    /**
     * Réservations facturées par cette collecte (composition figée via coll_id)
     */
    public function reservations()
    {
        return $this->hasMany(\App\Models\Reservation\Reservation::class, 'coll_id', 'coll_id');
    }

    /**
     * Collecte en retard : échéance dépassée et toujours en attente
     */
    public function scopeEnRetard($query)
    {
        return $query->where('coll_statut', self::EN_ATTENTE)
                     ->where('coll_date_prevue', '<', today());
    }

    public function confirmePar()
    {
        return $this->belongsTo(Utilisateur::class, 'coll_confirme_par', 'util_id');
    }

    public function scopeEnAttente($query)
    {
        return $query->where('coll_statut', self::EN_ATTENTE);
    }

    public function scopeConfirmee($query)
    {
        return $query->where('coll_statut', self::CONFIRMEE);
    }

    public function scopeDueAujourdhui($query)
    {
        return $query->where('coll_date_prevue', '<=', today())
                     ->where('coll_statut', self::EN_ATTENTE);
    }
}

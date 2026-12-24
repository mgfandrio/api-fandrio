<?php

namespace App\Models\Paiements;

use App\Models\Reservation\Reservation;
use Illuminate\Database\Eloquent\Model;

/** Paiement d'un client encaissé par FANDRIO chez un opérateur mobile money. */
class TransactionPaiement extends Model
{
    protected $table = 'fandrio_app.transactions_paiement';
    protected $primaryKey = 'tp_id';

    public const EN_ATTENTE = 'en_attente';
    public const REUSSIE = 'reussie';
    public const ECHOUEE = 'echouee';
    public const EXPIREE = 'expiree';
    public const A_REMBOURSER = 'a_rembourser';
    public const REMBOURSEE = 'remboursee';

    protected $fillable = [
        'tp_reference', 'res_id', 'comp_id', 'util_id', 'type_paie_id', 'tp_pilote', 'tp_environnement',
        'tp_numero_client', 'tp_montant', 'tp_commission', 'tp_montant_compagnie', 'tp_part_payee',
        'tp_statut', 'tp_reference_operateur', 'tp_message', 'tp_donnees', 'tp_expire_le', 'tp_confirme_le',
    ];

    protected $casts = [
        'res_id' => 'integer',
        'comp_id' => 'integer',
        'type_paie_id' => 'integer',
        'tp_part_payee' => 'integer',
        'tp_montant' => 'decimal:2',
        'tp_commission' => 'decimal:2',
        'tp_montant_compagnie' => 'decimal:2',
        'tp_donnees' => 'array',
        'tp_expire_le' => 'datetime',
        'tp_confirme_le' => 'datetime',
    ];

    public function reservation()
    {
        return $this->belongsTo(Reservation::class, 'res_id', 'res_id');
    }

    /** Part de la compagnie, envoyée au paiement. */
    public function reversement()
    {
        return $this->hasOne(ReversementCompagnie::class, 'tp_id', 'tp_id')->where('rv_type', ReversementCompagnie::TYPE_PART);
    }

    /** Commission rendue à la compagnie (voyage annulé par elle). */
    public function restitution()
    {
        return $this->hasOne(ReversementCompagnie::class, 'tp_id', 'tp_id')->where('rv_type', ReversementCompagnie::TYPE_COMMISSION);
    }

    public function typePaiement()
    {
        return $this->belongsTo(TypePaiement::class, 'type_paie_id', 'type_paie_id');
    }
}

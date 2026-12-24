<?php

namespace App\Models\Paiements;

use Illuminate\Database\Eloquent\Model;

/** Envoi de FANDRIO vers la compagnie (payé moins commission), chez le même opérateur. */
class ReversementCompagnie extends Model
{
    protected $table = 'fandrio_app.reversements_compagnie';
    protected $primaryKey = 'rv_id';

    public const A_ENVOYER = 'a_envoyer';
    public const ENVOYE = 'envoye';
    public const ECHOUE = 'echoue';
    public const BLOQUE = 'bloque';

    /** Part de la compagnie sur le billet (envoyée au paiement). */
    public const TYPE_PART = 'part';
    /** Commission rendue par FANDRIO (voyage annulé par la compagnie). */
    public const TYPE_COMMISSION = 'commission';

    protected $fillable = [
        'tp_id', 'rv_type', 'comp_id', 'type_paie_id', 'rv_numero', 'rv_titulaire', 'rv_montant', 'rv_statut',
        'rv_tentatives', 'rv_prochaine_tentative', 'rv_reference_operateur', 'rv_message', 'rv_envoye_le',
    ];

    protected $casts = [
        'tp_id' => 'integer',
        'comp_id' => 'integer',
        'type_paie_id' => 'integer',
        'rv_montant' => 'decimal:2',
        'rv_tentatives' => 'integer',
        'rv_prochaine_tentative' => 'datetime',
        'rv_envoye_le' => 'datetime',
    ];

    public function transaction()
    {
        return $this->belongsTo(TransactionPaiement::class, 'tp_id', 'tp_id');
    }
}

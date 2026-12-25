<?php

namespace App\Models\Paiements;

use Illuminate\Database\Eloquent\Model;

/**
 * Réglage du paiement pour un opérateur mobile money (MVola, Orange Money, Airtel Money).
 * pilote : simulation (essais sans argent) ou api (API réelle de l'opérateur).
 * Un opérateur désactivé (pp_actif = false) n'est pas proposé aux clients.
 */
class PasserellePaiement extends Model
{
    protected $table = 'fandrio_app.passerelles_paiement';
    protected $primaryKey = 'pp_id';

    public const SIMULATION = 'simulation';
    public const API = 'api';

    protected $fillable = [
        'type_paie_id', 'pp_pilote', 'pp_environnement', 'pp_actif',
        'pp_marchand_numero', 'pp_marchand_nom', 'pp_delai_minutes', 'pp_modifie_par',
    ];

    protected $casts = [
        'type_paie_id' => 'integer',
        'pp_actif' => 'boolean',
        'pp_delai_minutes' => 'integer',
    ];

    /** L'opérateur est activé : le client peut payer par lui dans l'application. */
    public function estAutomatique(): bool
    {
        return $this->pp_actif && in_array($this->pp_pilote, [self::SIMULATION, self::API], true);
    }

    public function typePaiement()
    {
        return $this->belongsTo(TypePaiement::class, 'type_paie_id', 'type_paie_id');
    }
}

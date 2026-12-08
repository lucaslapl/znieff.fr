<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * Pivot ZNIEFF × commune : une ligne = une commune rattachée à la zone
 * par le référentiel officiel INPN (REF_COM.csv) — identique à
 * l'Observatoire des ABC. Aucune surface ni part calculée : pas de
 * croisement géométrique.
 *
 * @property string $zonage_id
 * @property string $insee
 */
class ZonageCommune extends Pivot
{
    protected $table = 'zonage_communes';

    protected $primaryKey = null;

    public $incrementing = false;

    protected $fillable = ['zonage_id', 'insee'];
}

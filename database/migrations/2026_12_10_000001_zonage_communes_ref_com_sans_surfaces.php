<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Le pivot ZNIEFF × commune n'est plus un croisement géométrique
     * (ST_Intersects) mais le référentiel officiel INPN (REF_COM.csv),
     * exactement comme l'Observatoire des ABC : une ligne = une commune
     * rattachée à la zone par l'INPN, sans surface d'intersection ni part
     * calculée. Les colonnes surface_ha / part_zonage / part_commune
     * (héritées du croisement PostGIS) sont supprimées.
     */
    public function up(): void
    {
        Schema::table('zonage_communes', function (Blueprint $table) {
            $table->dropIndex(['part_zonage']);
            $table->dropColumn(['surface_ha', 'part_zonage', 'part_commune']);
        });
    }

    public function down(): void
    {
        Schema::table('zonage_communes', function (Blueprint $table) {
            $table->decimal('surface_ha', 12, 4)->nullable();
            $table->decimal('part_zonage', 6, 3)->nullable();
            $table->decimal('part_commune', 6, 3)->nullable();
            $table->index('part_zonage');
        });
    }
};

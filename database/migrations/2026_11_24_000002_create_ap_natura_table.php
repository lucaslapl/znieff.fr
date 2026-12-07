<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Croisement précalculé aires protégées × sites Natura 2000 : alimente
     * la liste des habitats d'intérêt communautaire (FSD) recensés sur les
     * sites Natura 2000 recoupant l'aire, section de la fiche AP.
     */
    public function up(): void
    {
        Schema::create('ap_natura', function (Blueprint $table) {
            $table->string('ap_id', 20);
            $table->string('site_code', 12);
            $table->decimal('surface_ha', 12, 4);
            $table->decimal('part_ap', 6, 3);      // % de l'aire protégée couverte
            $table->decimal('part_zonage', 6, 3);  // % du site inclus dans l'aire
            $table->timestamps();

            $table->primary(['ap_id', 'site_code']);
            $table->foreign('ap_id')->references('id')->on('aires_protegees')->cascadeOnDelete();
            $table->foreign('site_code')->references('code')->on('natura_sites')->cascadeOnDelete();
            $table->index('site_code');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ap_natura');
    }
};

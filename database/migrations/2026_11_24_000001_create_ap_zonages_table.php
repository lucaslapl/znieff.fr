<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Croisement précalculé aires protégées × zonages ZNIEFF (géométrie
     * INPN × géométrie ZNIEFF en Lambert-93, local uniquement) : alimente
     * la section « zonages recoupant l'aire » de la fiche AP. Aucune
     * géométrie en base.
     */
    public function up(): void
    {
        Schema::create('ap_zonages', function (Blueprint $table) {
            $table->string('ap_id', 20);
            $table->string('zonage_id', 12);
            $table->decimal('surface_ha', 12, 4);
            $table->decimal('part_ap', 6, 3);      // % de l'aire protégée couverte
            $table->decimal('part_zonage', 6, 3);  // % du zonage inclus dans l'aire
            $table->timestamps();

            $table->primary(['ap_id', 'zonage_id']);
            $table->foreign('ap_id')->references('id')->on('aires_protegees')->cascadeOnDelete();
            $table->foreign('zonage_id')->references('id')->on('zonages')->cascadeOnDelete();
            $table->index('zonage_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ap_zonages');
    }
};

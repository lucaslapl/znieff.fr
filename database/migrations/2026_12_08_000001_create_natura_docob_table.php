<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Documents d'objectifs (DOCOB) des sites Natura 2000 : un PDF par
     * site, nommé {code}.pdf (ex. FR2300128.pdf), copié depuis les fichiers
     * de l'Observatoire des ABC. Les fichiers eux-mêmes sont stockés HORS
     * de public/ (storage/app/portail/docob/natura/) et servis UNIQUEMENT
     * via la route filtrée /natura/{code}/docob.pdf : un DOCOB de site à
     * espèces sensibles ne doit jamais être accessible directement (URL
     * devinable) — les DOCOB peuvent contenir des localisations précises.
     *
     * RÈGLE ABSOLUE : la route vérifie côté requête (App\Support\Especes::
     * siteNaturaSensible, référentiel SINP v18 national + départements du
     * site) qu'aucun taxon sensible n'est cité pour le site avant de
     * servir le PDF — sinon 404, comme si le DOCOB n'existait pas.
     */
    public function up(): void
    {
        Schema::create('natura_docob', function (Blueprint $table) {
            $table->string('site_code', 12)->primary(); // natura_sites.code
            $table->foreign('site_code')->references('code')->on('natura_sites')->cascadeOnDelete();
            $table->unsignedBigInteger('taille_octets')->default(0);
            $table->string('nom_fichier', 16); // ex. FR2300128.pdf
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('natura_docob');
    }
};

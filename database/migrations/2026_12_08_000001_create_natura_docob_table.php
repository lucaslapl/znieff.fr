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
     * via la route /natura/{code}/docob.pdf (jamais d'URL statique).
     *
     * DÉCISION ÉDITORIALE (déc. 2026) : les DOCOB sont des documents
     * administratifs publics déjà diffusés par l'INPN — ils sont servis
     * dès que le fichier existe localement, sans volet sensibilité (même
     * posture que l'Observatoire des ABC) ; retrait au cas par cas sur
     * demande. Seules les données de présence d'espèces sensibles restent
     * filtrées côté requête (App\Support\Especes).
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

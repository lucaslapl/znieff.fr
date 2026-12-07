<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Description française de l'unité HABREF, lue dans
     * HABREF_DESCRIPTION_70.csv (champ DESCRIPTIF_FR_2012, repli
     * DESCRIPTIF_CB97_FR) : le LB_DESCRIPTION de HABREF_70.csv est en
     * anglais (référentiel européen), le descriptif FR est la source
     * française MNHN.
     */
    public function up(): void
    {
        Schema::table('habref_habitats', function (Blueprint $table) {
            $table->text('description_fr')->nullable()->after('description');
        });
    }

    public function down(): void
    {
        Schema::table('habref_habitats', function (Blueprint $table) {
            $table->dropColumn('description_fr');
        });
    }
};

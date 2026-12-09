<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Personas que figuran como argentinas sin haber pasado por ningún club
 * argentino y que alguien ya revisó y confirmó que SÍ son argentinas
 * (p. ej. Nicolas Delpino en el TSG Neustrelitz). Sin esto volverían a
 * aparecer en la pestaña "Argentina dudosa" para siempre.
 *
 * Mismo criterio que `persona_sin_fecha`: queda anotado quién y cuándo, y se
 * puede deshacer.
 */
class CreatePersonaNacionalidadRevisadaTable extends Migration
{
    public function up()
    {
        if (Schema::hasTable('persona_nacionalidad_revisada')) {
            return;
        }

        Schema::create('persona_nacionalidad_revisada', function (Blueprint $table) {
            $table->unsignedBigInteger('persona_id')->primary();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down()
    {
        Schema::dropIfExists('persona_nacionalidad_revisada');
    }
}

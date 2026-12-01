<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marca las fichas cuyo puesto ya se revisó en Controles → «Puestos de LF».
 *
 * Las fichas que creó el importador de livefutbol sin demarcación quedaron
 * como 'Arquero' (el primer valor del enum, ver `App\Jugador::booted()`). La
 * pantalla las corrige y les pone esta marca para no volver a mostrarlas,
 * sobre todo a las que SÍ son arqueros y siguen diciendo 'Arquero'.
 */
return new class extends Migration
{
    public function up()
    {
        Schema::table('jugadors', function (Blueprint $table) {
            $table->timestamp('puesto_revisado_at')->nullable();
        });
    }

    public function down()
    {
        Schema::table('jugadors', function (Blueprint $table) {
            $table->dropColumn('puesto_revisado_at');
        });
    }
};

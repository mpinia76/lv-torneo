<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fichas creadas SIN puesto (el importador no lo traía): quedan como
 * 'Delantero' (ver `App\Jugador::booted()`) y con esta marca, para que
 * aparezcan en Controles → «Puestos de LF» hasta que alguien confirme el
 * puesto (`puesto_revisado_at`). Las de antes de esta migración no la tienen:
 * ésas ya se revisaron con la limpieza del 2026-12-01/02.
 */
return new class extends Migration
{
    public function up()
    {
        Schema::table('jugadors', function (Blueprint $table) {
            $table->timestamp('puesto_sin_confirmar_at')->nullable();
        });
    }

    public function down()
    {
        Schema::table('jugadors', function (Blueprint $table) {
            $table->dropColumn('puesto_sin_confirmar_at');
        });
    }
};

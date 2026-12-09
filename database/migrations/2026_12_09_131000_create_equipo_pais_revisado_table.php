<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Clubes que figuran como argentinos sin haber jugado nunca contra un club
 * argentino, y que alguien ya revisó y confirmó que SÍ son argentinos (la
 * Selección, que solo juega contra selecciones de otros países, es el caso
 * típico). Sin esto volverían a aparecer en /admin/equipos-pais-dudoso.
 */
class CreateEquipoPaisRevisadoTable extends Migration
{
    public function up()
    {
        if (Schema::hasTable('equipo_pais_revisado')) {
            return;
        }

        Schema::create('equipo_pais_revisado', function (Blueprint $table) {
            $table->unsignedBigInteger('equipo_id')->primary();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down()
    {
        Schema::dropIfExists('equipo_pais_revisado');
    }
}

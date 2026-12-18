<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Criterio de desempate de la tabla, por torneo (ver App\Services\DesempateDirecto).
 * NULL = diferencia de gol y goles a favor, como hasta ahora.
 *
 * En producción se corre a mano en la consola de MariaDB (el guard evita el
 * choque si después corre la migración):
 *
 *   ALTER TABLE torneos ADD COLUMN desempate VARCHAR(20) NULL AFTER sin_titulo;
 *   UPDATE torneos SET desempate = 'directo_completo'
 *    WHERE nombre = 'LaLiga' AND pais = 'España';
 *   UPDATE torneos SET desempate = 'directo'
 *    WHERE nombre = 'Serie A' AND pais = 'Italia' AND CAST(LEFT(year, 4) AS UNSIGNED) >= 2005;
 *   UPDATE torneos SET desempate = 'dg_directo'
 *    WHERE nombre = 'Ligue 1' AND pais = 'Francia' AND CAST(LEFT(year, 4) AS UNSIGNED) >= 2020;
 */
class AddDesempateToTorneosTable extends Migration
{
    public function up()
    {
        if (!Schema::hasColumn('torneos', 'desempate')) {
            Schema::table('torneos', function (Blueprint $table) {
                $table->string('desempate', 20)->nullable()->after('sin_titulo');
            });

            DB::table('torneos')->where('nombre', 'LaLiga')->where('pais', 'España')
                ->update(['desempate' => 'directo_completo']);
            DB::table('torneos')->where('nombre', 'Serie A')->where('pais', 'Italia')
                ->whereRaw('CAST(LEFT(year, 4) AS UNSIGNED) >= 2005')
                ->update(['desempate' => 'directo']);
            DB::table('torneos')->where('nombre', 'Ligue 1')->where('pais', 'Francia')
                ->whereRaw('CAST(LEFT(year, 4) AS UNSIGNED) >= 2020')
                ->update(['desempate' => 'dg_directo']);
        }
    }

    public function down()
    {
        if (Schema::hasColumn('torneos', 'desempate')) {
            Schema::table('torneos', function (Blueprint $table) {
                $table->dropColumn('desempate');
            });
        }
    }
}

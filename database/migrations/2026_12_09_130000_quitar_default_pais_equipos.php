<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `equipos.pais` nació como `string('pais')->default('Argentina')` (migración
 * 2024_05_18_180254), NOT NULL. Mismo problema que `personas.nacionalidad`:
 * un club que entra sin país queda argentino, y no se distingue de uno que lo
 * es. «Crear desde TM» ya manda NULL cuando no sabe el país; con la columna
 * NOT NULL eso o reventaba o terminaba en 'Argentina'.
 *
 * Pasa a NULL DEFAULT NULL. No toca datos: los mal estampados se revisan en
 * /admin/equipos-pais-dudoso.
 *
 * SQL crudo leyendo el tipo de information_schema, igual que
 * 2026_09_15_120000_equipos_datos_nullable (`->change()` necesita doctrine/dbal).
 */
class QuitarDefaultPaisEquipos extends Migration
{
    public function up()
    {
        $col = $this->columna();
        if (!$col) {
            return;
        }

        DB::statement(
            'ALTER TABLE `equipos` MODIFY `pais` ' . $col->COLUMN_TYPE . $this->colacion($col) . ' NULL DEFAULT NULL'
        );
    }

    /** Vuelve el default pero sigue aceptando NULL: no se inventan valores. */
    public function down()
    {
        $col = $this->columna();
        if (!$col) {
            return;
        }

        DB::statement(
            'ALTER TABLE `equipos` MODIFY `pais` ' . $col->COLUMN_TYPE . $this->colacion($col) . " NULL DEFAULT 'Argentina'"
        );
    }

    private function columna()
    {
        return DB::selectOne(
            "SELECT COLUMN_TYPE, COLLATION_NAME, CHARACTER_SET_NAME
               FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME = 'equipos'
                AND COLUMN_NAME = 'pais'"
        );
    }

    private function colacion($col): string
    {
        if (empty($col->CHARACTER_SET_NAME) || empty($col->COLLATION_NAME)) {
            return '';
        }

        return ' CHARACTER SET ' . $col->CHARACTER_SET_NAME . ' COLLATE ' . $col->COLLATION_NAME;
    }
}

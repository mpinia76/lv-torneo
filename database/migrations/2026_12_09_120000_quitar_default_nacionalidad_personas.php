<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `personas.nacionalidad` tenía DEFAULT 'Argentina' (puesto a mano en la base:
 * no sale de ninguna migración). Cada persona que entraba sin nacionalidad
 * —un amateur alemán de la Copa, un árbitro de la Conference— quedaba
 * estampada como argentina, y eso no se distingue de un dato real.
 *
 * Los importadores ya hacen lo correcto (si no saben la nacionalidad, no la
 * mandan); el que la inventaba era el DEFAULT. Desde acá lo que no se sabe
 * queda NULL y aparece en "Problema en nacionalidad", que es donde se ve.
 *
 * No toca ningún dato: las que ya quedaron mal se revisan desde la pestaña
 * "Argentina dudosa" de Verificar personas.
 *
 * Se lee el tipo y la colación reales de information_schema para que el
 * MODIFY no cambie el largo ni la colación de la columna de paso.
 */
class QuitarDefaultNacionalidadPersonas extends Migration
{
    public function up()
    {
        $col = $this->columna();
        if (!$col) {
            return;
        }

        DB::statement(
            'ALTER TABLE personas MODIFY nacionalidad ' . $col->COLUMN_TYPE
            . $this->colacion($col) . ' NULL DEFAULT NULL'
        );
    }

    public function down()
    {
        $col = $this->columna();
        if (!$col) {
            return;
        }

        // Vuelve el default, pero la columna sigue aceptando NULL: las filas
        // que hayan quedado vacías mientras tanto no pueden romper el rollback.
        DB::statement(
            'ALTER TABLE personas MODIFY nacionalidad ' . $col->COLUMN_TYPE
            . $this->colacion($col) . " NULL DEFAULT 'Argentina'"
        );
    }

    private function columna()
    {
        return DB::selectOne(
            "SELECT COLUMN_TYPE, COLLATION_NAME, CHARACTER_SET_NAME
               FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME = 'personas'
                AND COLUMN_NAME = 'nacionalidad'"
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

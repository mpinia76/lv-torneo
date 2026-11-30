<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Borra una fecha entera, o partidos sueltos, CON todo lo que les cuelga.
 *
 * Antes del 30/11/2026 la única forma era vaciar la fecha en «Editar» (la X de
 * cada renglón + Guardar), y eso hacía `Partido::delete()` sin tocar a los
 * hijos: alineación, goles, tarjetas, cambios, técnicos, árbitros, penales,
 * incidencias... Con las FK de las migraciones el borrado revienta; sin ellas
 * quedan filas huérfanas que después aparecen en los controles y en las
 * estadísticas de las personas. Y `destroy()` borraba la fecha sola, dejando
 * los partidos apuntando a una fecha que ya no existe.
 *
 * Caso que lo motivó: Copa del Rey 2011/12 (#305) se carga desde la 4ª Ronda,
 * pero tenía una fecha «1ª Ronda» con un partido traído por DT (Lugo-Oviedo),
 * que sumaba un equipo de más al control de torneos.
 *
 * Las tablas hijas NO están en una lista fija: se buscan en information_schema
 * todas las que tienen columna `partido_id`. Así una tabla nueva (las de
 * livefutbol, penals, lo que venga) entra sola y no queda un hueco como el de
 * arriba. La única que no se borra es el staging del importador
 * (`import_partidos`): ahí solo se suelta el `partido_id`, para que el fixture
 * o el DT puedan volver a crear el partido si algún día se quiere.
 */
class BorrarFecha
{
    /** Tablas en las que el partido se suelta (partido_id = NULL) en vez de borrar la fila. */
    const SOLTAR = ['import_partidos'];

    /** Tablas con columna `partido_id` (sin `partidos`), como base tables. */
    public function tablasHijas(): array
    {
        static $tablas = null;
        if ($tablas === null) {
            $tablas = collect(DB::select(
                "SELECT c.TABLE_NAME AS t
                   FROM information_schema.COLUMNS c
                   INNER JOIN information_schema.TABLES tb
                           ON tb.TABLE_SCHEMA = c.TABLE_SCHEMA AND tb.TABLE_NAME = c.TABLE_NAME
                  WHERE c.TABLE_SCHEMA = DATABASE()
                    AND c.COLUMN_NAME = 'partido_id'
                    AND tb.TABLE_TYPE = 'BASE TABLE'
                    AND c.TABLE_NAME <> 'partidos'
                  ORDER BY c.TABLE_NAME"
            ))->pluck('t')->all();
        }
        return $tablas;
    }

    public function idsDeFecha(int $fechaId): array
    {
        return DB::table('partidos')->where('fecha_id', $fechaId)->pluck('id')->map(function ($i) {
            return (int) $i;
        })->all();
    }

    /**
     * Qué se va a llevar puesto: [tabla => filas], solo las que tienen algo.
     */
    public function resumen(array $partidoIds): array
    {
        $out = [];
        if (!$partidoIds) {
            return $out;
        }
        foreach ($this->tablasHijas() as $tabla) {
            $n = DB::table($tabla)->whereIn('partido_id', $partidoIds)->count();
            if ($n > 0) {
                $out[$tabla] = $n;
            }
        }
        return $out;
    }

    /**
     * Borra los partidos y todo lo que les cuelga. Va en su propia transacción
     * (si el que llama ya abrió una, Laravel usa un savepoint).
     *
     * @return array [tabla => filas tocadas], incluida `partidos`
     */
    public function borrarPartidos(array $partidoIds): array
    {
        $partidoIds = array_values(array_unique(array_map('intval', array_filter($partidoIds))));
        $hecho = [];
        if (!$partidoIds) {
            return $hecho;
        }

        DB::transaction(function () use ($partidoIds, &$hecho) {
            foreach ($this->tablasHijas() as $tabla) {
                $q = DB::table($tabla)->whereIn('partido_id', $partidoIds);
                $n = in_array($tabla, self::SOLTAR, true)
                    ? $q->update(['partido_id' => null])
                    : $q->delete();
                if ($n > 0) {
                    $hecho[$tabla] = $n;
                }
            }
            $hecho['partidos'] = DB::table('partidos')->whereIn('id', $partidoIds)->delete();
        });

        return $hecho;
    }

    /**
     * La fecha entera: sus partidos (con todo) y la fecha.
     *
     * @return array [tabla => filas tocadas], incluida `fechas`
     */
    public function borrarFecha(int $fechaId): array
    {
        $hecho = [];
        DB::transaction(function () use ($fechaId, &$hecho) {
            $hecho = $this->borrarPartidos($this->idsDeFecha($fechaId));
            $hecho['fechas'] = DB::table('fechas')->where('id', $fechaId)->delete();
        });

        try {
            (new Controles())->invalidarConteos();
        } catch (\Throwable $e) {
            // los totales cacheados se vencen solos; no vale la pena frenar el borrado
        }

        return $hecho;
    }
}

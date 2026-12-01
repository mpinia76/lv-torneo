<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fichas de livefutbol que quedaron como 'Arquero' sin serlo.
 *
 * EL BUG (2026-12-01). `LivefutbolDetalle` creaba la ficha sin `tipoJugador`
 * cuando la ficha de LF no traía demarcación. La columna es un enum NOT NULL
 * sin default, así que MariaDB guardaba el primer valor: 'Arquero'. Quedaron
 * planteles enteros de arqueros (Vendée Fontenay: 9 titulares) y el control de
 * penales elegía cualquiera como el arquero del partido. El alta ya está
 * arreglada en `App\Jugador::booted()`; esto corrige lo que quedó.
 *
 * DE DÓNDE SALE EL PUESTO. LF no da la posición y TM no tiene a estos
 * jugadores (por eso se cargaron de LF). Lo que sí queda es el ORDEN: LF lista
 * primero al arquero, y `alineacions.id` conserva el orden en que se cargó
 * (`orden` no sirve: guarda el puesto).
 *
 * Cómo se verificó (2026-12-01). No hay arqueros confiables (fichas 'Arquero'
 * que no vengan de LF) en ninguna alineación escrita por LF, así que no se
 * pudo comparar contra ellos. Se usó el dorsal: en las alineaciones de LF
 * (`partido_livefutbol`, escritas desde `DESDE`) hay 153 titulares con el 1, y
 * 149 de ellos son el primer titular de su equipo (los otros 5.226 titulares
 * tienen el 1 sólo 4 veces). O sea: cuando se ve quién es el arquero, LF lo
 * pone primero ~97% de las veces. No es 100%: lo automático puede errar en
 * unos pocos. TM no siempre lo pone primero (10 de 53 alineaciones viejas
 * escritas por TM/Excel fallaban), por eso sólo se miran las desde `DESDE`.
 *
 * Clases:
 *   arquero     — fue titular en alineaciones de LF y siempre el primero.
 *   no_arquero  — fue titular y nunca el primero.
 *   mixto       — a veces sí, a veces no (típico: partido rehecho después por TM).
 *   sin_titular — sólo fue suplente (el orden del banco no es confiable: 75%).
 * Las dos primeras se aplican solas; las otras dos se revisan por equipo.
 */
class PuestosLivefutbol
{
    /** Día en que se creó `livefutbol_personas` (primer import de LF). */
    const DESDE = '2026-11-20';

    /** Lo que se pone cuando no es arquero y no hay de dónde sacar el puesto:
     *  lo mismo que hace `alineacions.orden` con lo desconocido (3). */
    const SIN_PUESTO = 'Delantero';

    public static function disponible(): bool
    {
        return Schema::hasTable('livefutbol_personas') && Schema::hasColumn('jugadors', 'puesto_revisado_at');
    }

    /**
     * Las sospechosas todavía sin revisar, con sus números y su clase.
     *
     * @param  array|null $ids  limitar a estas fichas (para validar un POST)
     * @return array  id => ['id','nombre','apellido','tit','prim_tit','sup','prim_sup','clase','sugerido','equipo_id']
     */
    public function sospechosas(array $ids = null): array
    {
        $filtroIds = '';
        $bind = [self::DESDE, self::DESDE];
        if ($ids !== null) {
            $ids = array_values(array_filter(array_map('intval', $ids)));
            if (!$ids) return [];
            $filtroIds = ' AND j.id IN (' . implode(',', $ids) . ')';
        }

        $filas = DB::select("
            WITH lf AS (SELECT DISTINCT ref_id FROM livefutbol_personas WHERE rol = 'jugador'),
            sos AS (SELECT j.id FROM jugadors j JOIN lf ON lf.ref_id = j.id
                    WHERE j.tipoJugador = 'Arquero' AND j.puesto_revisado_at IS NULL{$filtroIds}),
            pt AS (SELECT a.partido_id, a.equipo_id, a.tipo, MIN(a.id) AS id FROM alineacions a
                   WHERE a.created_at >= ? GROUP BY a.partido_id, a.equipo_id, a.tipo)
            SELECT s.id, pe.nombre, pe.apellido,
                   COALESCE(SUM(a.tipo = 'Titular'), 0)                  AS tit,
                   COALESCE(SUM(a.tipo = 'Titular' AND a.id = p.id), 0)  AS prim_tit,
                   COALESCE(SUM(a.tipo = 'Suplente'), 0)                 AS sup,
                   COALESCE(SUM(a.tipo = 'Suplente' AND a.id = p.id), 0) AS prim_sup
            FROM sos s
            JOIN jugadors j ON j.id = s.id
            JOIN personas pe ON pe.id = j.persona_id
            LEFT JOIN alineacions a ON a.jugador_id = s.id AND a.created_at >= ?
            LEFT JOIN pt p ON p.partido_id = a.partido_id AND p.equipo_id = a.equipo_id AND p.tipo = a.tipo
            GROUP BY s.id, pe.nombre, pe.apellido
        ", $bind);

        $out = [];
        foreach ($filas as $f) {
            $tit = (int) $f->tit; $pt = (int) $f->prim_tit;
            $sup = (int) $f->sup; $ps = (int) $f->prim_sup;

            if ($tit === 0)        $clase = 'sin_titular';
            elseif ($pt === $tit)  $clase = 'arquero';
            elseif ($pt === 0)     $clase = 'no_arquero';
            else                   $clase = 'mixto';

            // Sugerencia para las que se revisan a mano. No se aplica sola.
            $sugerido = $clase === 'mixto' ? ($pt * 2 > $tit)
                : ($clase === 'sin_titular' ? ($sup > 0 && $ps === $sup) : ($clase === 'arquero'));

            $out[(int) $f->id] = [
                'id' => (int) $f->id, 'nombre' => (string) $f->nombre, 'apellido' => (string) $f->apellido,
                'tit' => $tit, 'prim_tit' => $pt, 'sup' => $sup, 'prim_sup' => $ps,
                'clase' => $clase, 'sugerido' => $sugerido, 'equipo_id' => null,
            ];
        }

        // El equipo de cada ficha: donde más veces está en una alineación.
        if ($out) {
            foreach (array_chunk(array_keys($out), 1000) as $tanda) {
                $porEquipo = DB::table('alineacions')->whereIn('jugador_id', $tanda)
                    ->groupBy('jugador_id', 'equipo_id')
                    ->select('jugador_id', 'equipo_id', DB::raw('COUNT(*) AS n'))->get();
                $mejor = [];
                foreach ($porEquipo as $r) {
                    $jid = (int) $r->jugador_id;
                    if (!isset($mejor[$jid]) || (int) $r->n > $mejor[$jid]) {
                        $mejor[$jid] = (int) $r->n;
                        $out[$jid]['equipo_id'] = (int) $r->equipo_id;
                    }
                }
            }
        }

        return $out;
    }

    /**
     * Aplica las dos clases automáticas. Devuelve cuántas tocó de cada una.
     */
    public function aplicarAutomaticos(): array
    {
        $arq = []; $no = [];
        foreach ($this->sospechosas() as $f) {
            if ($f['clase'] === 'arquero') $arq[] = $f['id'];
            elseif ($f['clase'] === 'no_arquero') $no[] = $f['id'];
        }
        $this->confirmarArqueros($arq);
        $this->sacarDeArquero($no);
        return ['arqueros' => count($arq), 'no_arqueros' => count($no)];
    }

    /**
     * Revisión manual de un equipo: las tildadas quedan 'Arquero', el resto
     * pasa a `SIN_PUESTO`. Sólo toca ids que siguen siendo sospechosas.
     */
    public function aplicarEquipo(array $ids, array $arqueros): array
    {
        $vigentes = array_keys($this->sospechosas($ids));
        $arqueros = array_values(array_intersect($vigentes, array_map('intval', $arqueros)));
        $resto    = array_values(array_diff($vigentes, $arqueros));
        $this->confirmarArqueros($arqueros);
        $this->sacarDeArquero($resto);
        return ['arqueros' => count($arqueros), 'no_arqueros' => count($resto)];
    }

    // Sin transacción a propósito: son updates cortos por tanda, y una
    // transacción larga sobre `alineacions` traba las importaciones (el
    // «Lock wait timeout» del fixture del 2026-12-01).
    private function confirmarArqueros(array $ids): void
    {
        foreach (array_chunk($ids, 500) as $tanda) {
            DB::table('jugadors')->whereIn('id', $tanda)
                ->update(['puesto_revisado_at' => now()]);
        }
    }

    private function sacarDeArquero(array $ids): void
    {
        foreach (array_chunk($ids, 500) as $tanda) {
            DB::table('jugadors')->whereIn('id', $tanda)->where('tipoJugador', 'Arquero')
                ->update(['tipoJugador' => self::SIN_PUESTO, 'puesto_revisado_at' => now(), 'updated_at' => now()]);
            // `alineacions.orden` guarda el puesto (arquero 0, desconocido 3):
            // si queda en 0 la ficha se sigue ordenando como arquero.
            DB::table('alineacions')->whereIn('jugador_id', $tanda)->where('orden', 0)
                ->update(['orden' => 3]);
        }
    }
}

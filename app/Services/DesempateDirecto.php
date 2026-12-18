<?php

namespace App\Services;

use App\Torneo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * CRITERIO DE DESEMPATE DE LA TABLA, por torneo (`torneos.desempate`).
 *
 * La tabla sale de SQL ordenada por puntos, diferencia de gol y goles a favor,
 * que es el criterio de casi todas las ligas: ese es el valor por defecto
 * (NULL). Cada liga que desempata distinto lo dice en su torneo, porque la
 * regla es de cada competición y puede cambiar de una temporada a otra
 * (la Ligue 1 pasó a usar el directo en 2020/21). Se elige en Editar torneo;
 * al crear un torneo se hereda de la edición anterior de la misma competición.
 *
 *   directo_completo  Enfrentamiento directo primero (puntos y diferencia de
 *                     gol entre los empatados, mini-liga si son más de dos),
 *                     después diferencia de gol y goles generales. Sólo con
 *                     todos los cruces entre los empatados jugados; mientras
 *                     tanto, por diferencia de gol. LaLiga.
 *   directo           Igual, pero el directo cuenta siempre, aunque falten
 *                     cruces (classifica avulsa). Serie A desde 2005/06.
 *   dg_directo        Diferencia de gol general, después el directo (con los
 *                     cruces jugados), después goles a favor. Ligue 1 desde
 *                     2020/21 (art. 518 del reglamento LFP).
 *   ganados           Partidos ganados, después diferencia de gol y goles a
 *                     favor. Brasileirão.
 *
 * Los descuentos de puntos (incidencias con `puntos`) ya vienen sumados en
 * `puntaje`: el desempate se mira sobre los puntos finales.
 */
class DesempateDirecto
{
    /** Opciones para el formulario: valor => etiqueta. '' = general. */
    const OPCIONES = [
        ''                 => 'Diferencia de gol y goles a favor (lo general)',
        'directo_completo' => 'Enfrentamiento directo primero, con todos los cruces jugados (LaLiga)',
        'directo'          => 'Enfrentamiento directo primero, siempre (Serie A)',
        'dg_directo'       => 'Diferencia de gol, después enfrentamiento directo (Ligue 1 desde 2020/21)',
        'ganados'          => 'Partidos ganados, después diferencia de gol (Brasileirão)',
    ];

    /** ¿Ya existe la columna? (antes de la migración, todo queda como siempre) */
    public static function hayColumna()
    {
        static $hay = null;
        if ($hay === null) {
            try {
                $hay = Schema::hasColumn('torneos', 'desempate');
            } catch (\Throwable $e) {
                $hay = false;
            }
        }
        return $hay;
    }

    /** El criterio del torneo, o null si es el general. */
    public static function criterio(Torneo $torneo)
    {
        if (!self::hayColumna()) {
            return null;
        }
        $c = trim((string) $torneo->desempate);
        return ($c !== '' && isset(self::OPCIONES[$c])) ? $c : null;
    }

    /**
     * Reordena los equipos empatados según el criterio del torneo.
     *
     * @param Torneo $torneo
     * @param array  $filas       filas de la tabla (objetos con equipo_id,
     *                            puntaje, ganados, diferencia, golesl, equipo),
     *                            ya ordenadas por puntaje DESC y diferencia DESC
     * @param array  $grupoIds    grupos cuyos partidos cuentan (los de la tabla)
     * @param string $campoPuntos nombre del campo de puntos en las filas
     * @return array las mismas filas, en el orden final
     */
    public static function ordenar(Torneo $torneo, array $filas, array $grupoIds, $campoPuntos = 'puntaje')
    {
        $criterio = self::criterio($torneo);
        if ($criterio === null || count($filas) < 2 || !$grupoIds) {
            return $filas;
        }

        // Bloques: mismos puntos (y misma diferencia de gol en dg_directo).
        $despuesDg = ($criterio === 'dg_directo');
        $clave = function ($fila) use ($campoPuntos, $despuesDg) {
            return (int) $fila->$campoPuntos . ($despuesDg ? '|' . (int) $fila->diferencia : '');
        };

        $hayEmpate = false;
        for ($i = 1; $i < count($filas); $i++) {
            if ($clave($filas[$i]) === $clave($filas[$i - 1])) {
                $hayEmpate = true;
                break;
            }
        }
        if (!$hayEmpate) {
            return $filas;
        }

        $partidos = array();
        if ($criterio !== 'ganados') {
            $ids = implode(',', array_map('intval', $grupoIds));
            $partidos = DB::select(
                'SELECT p.equipol_id AS l, p.equipov_id AS v, p.golesl AS gl, p.golesv AS gv
                   FROM partidos p
                   INNER JOIN fechas f ON p.fecha_id = f.id
                  WHERE f.grupo_id IN (' . $ids . ')
                    AND p.golesl IS NOT NULL AND p.golesv IS NOT NULL'
            );
        }

        $res = array();
        $n = count($filas);
        $i = 0;
        while ($i < $n) {
            $j = $i;
            while ($j + 1 < $n && $clave($filas[$j + 1]) === $clave($filas[$i])) {
                $j++;
            }
            $bloque = array_slice($filas, $i, $j - $i + 1);
            if (count($bloque) > 1) {
                $bloque = ($criterio === 'ganados')
                    ? self::porGanados($bloque)
                    : self::porDirecto($bloque, $partidos, $criterio !== 'directo');
            }
            foreach ($bloque as $fila) {
                $res[] = $fila;
            }
            $i = $j + 1;
        }
        return $res;
    }

    /** Ganados, diferencia de gol, goles a favor. */
    private static function porGanados(array $bloque)
    {
        usort($bloque, function ($x, $y) {
            if ((int) $x->ganados !== (int) $y->ganados) return (int) $y->ganados - (int) $x->ganados;
            if ((int) $x->diferencia !== (int) $y->diferencia) return (int) $y->diferencia - (int) $x->diferencia;
            if ((int) $x->golesl !== (int) $y->golesl) return (int) $y->golesl - (int) $x->golesl;
            return strcmp((string) $x->equipo, (string) $y->equipo);
        });
        return $bloque;
    }

    /** Mini-liga entre los empatados, después diferencia de gol y goles generales. */
    private static function porDirecto(array $bloque, array $partidos, $exigeCompleto)
    {
        $set = array();
        foreach ($bloque as $fila) {
            $set[(int) $fila->equipo_id] = true;
        }

        $mini = array();
        $cruces = array();
        foreach ($set as $id => $x) {
            $mini[$id] = array('pts' => 0, 'dg' => 0);
        }
        foreach ($partidos as $p) {
            $l = (int) $p->l;
            $v = (int) $p->v;
            if (!isset($set[$l]) || !isset($set[$v])) continue;
            $gl = (int) $p->gl;
            $gv = (int) $p->gv;
            $mini[$l]['dg'] += $gl - $gv;
            $mini[$v]['dg'] += $gv - $gl;
            if ($gl > $gv) {
                $mini[$l]['pts'] += 3;
            } elseif ($gv > $gl) {
                $mini[$v]['pts'] += 3;
            } else {
                $mini[$l]['pts'] += 1;
                $mini[$v]['pts'] += 1;
            }
            $par = min($l, $v) . '-' . max($l, $v);
            $cruces[$par] = (isset($cruces[$par]) ? $cruces[$par] : 0) + 1;
        }

        if ($exigeCompleto) {
            // Ida y vuelta entre todos los pares del bloque.
            $ids = array_keys($set);
            for ($a = 0; $a < count($ids); $a++) {
                for ($b = $a + 1; $b < count($ids); $b++) {
                    $par = min($ids[$a], $ids[$b]) . '-' . max($ids[$a], $ids[$b]);
                    if (!isset($cruces[$par]) || $cruces[$par] < 2) {
                        return $bloque;   // todavía no: queda como venía
                    }
                }
            }
        }

        usort($bloque, function ($x, $y) use ($mini) {
            $a = $mini[(int) $x->equipo_id];
            $b = $mini[(int) $y->equipo_id];
            if ($a['pts'] !== $b['pts']) return $b['pts'] - $a['pts'];
            if ($a['dg'] !== $b['dg']) return $b['dg'] - $a['dg'];
            if ((int) $x->diferencia !== (int) $y->diferencia) return (int) $y->diferencia - (int) $x->diferencia;
            if ((int) $x->golesl !== (int) $y->golesl) return (int) $y->golesl - (int) $x->golesl;
            return strcmp((string) $x->equipo, (string) $y->equipo);
        });
        return $bloque;
    }

    /**
     * Para el alta: el criterio de la última edición de la misma competición
     * (mismo nombre y país), o null.
     */
    public static function heredado(Torneo $torneo)
    {
        if (!self::hayColumna()) {
            return null;
        }
        $previo = Torneo::where('id', '!=', $torneo->id)
            ->where('nombre', $torneo->nombre)
            ->where(function ($q) use ($torneo) {
                if ($torneo->pais === null || $torneo->pais === '') {
                    $q->whereNull('pais')->orWhere('pais', '');
                } else {
                    $q->where('pais', $torneo->pais);
                }
            })
            ->orderBy('year', 'desc')
            ->value('desempate');
        return ($previo !== null && $previo !== '') ? $previo : null;
    }
}

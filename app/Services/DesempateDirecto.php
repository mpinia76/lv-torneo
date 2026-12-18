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
 *                     cruces jugados): puntos, diferencia de gol, goles y
 *                     goles de visitante entre los empatados; después goles
 *                     a favor generales. Ligue 1 desde 2020/21 (art. 518 del
 *                     reglamento LFP). Metz/Lorient 2023/24: empatados en
 *                     todo el directo salvo los goles de visitante (3 a 2).
 *   ganados           Partidos ganados, después diferencia de gol y goles a
 *                     favor. Brasileirão.
 *
 * Los descuentos de puntos (incidencias con `puntos`) ya vienen sumados en
 * `puntaje`: el desempate se mira sobre los puntos finales.
 *
 * PARTIDO DESEMPATE. Si el empate se definió en cancha (spareggio de la Serie
 * A 2022/23: Spezia 1-3 Verona), el partido se carga en un grupo del mismo
 * torneo que se llame «Desempate» (algo que contenga la palabra), sin
 * Posiciones tildado para que no sume en la tabla. El ganador (por goles y,
 * si hubo, por penales) queda arriba del perdedor cuando los dos están
 * igualados en puntos, sea cual sea el criterio del torneo.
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
        if (count($filas) < 2) {
            return $filas;
        }
        $criterio = self::criterio($torneo);
        if ($criterio !== null && $grupoIds) {
            $filas = self::porCriterio($criterio, $filas, $grupoIds, $campoPuntos);
        }
        $desempates = self::partidosDesempate($torneo);
        if ($desempates) {
            $filas = self::aplicarDesempates($filas, $desempates, $campoPuntos);
        }
        return $filas;
    }

    /** Ordena los bloques empatados con el criterio del torneo. */
    private static function porCriterio($criterio, array $filas, array $grupoIds, $campoPuntos)
    {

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
                    : self::porDirecto($bloque, $partidos, $criterio !== 'directo', $criterio === 'dg_directo');
            }
            foreach ($bloque as $fila) {
                $res[] = $fila;
            }
            $i = $j + 1;
        }
        return $res;
    }

    /**
     * Partidos de los grupos «Desempate» del torneo: [[ganador, perdedor], ...].
     * Sin ganador (empate sin penales cargados) no cuenta.
     */
    private static function partidosDesempate(Torneo $torneo)
    {
        if (empty($torneo->id)) {
            return array();
        }
        $filas = DB::select(
            "SELECT p.equipol_id AS l, p.equipov_id AS v, p.golesl AS gl, p.golesv AS gv,
                    p.penalesl AS pl, p.penalesv AS pv
               FROM partidos p
               INNER JOIN fechas f ON p.fecha_id = f.id
               INNER JOIN grupos g ON f.grupo_id = g.id
              WHERE g.torneo_id = ? AND g.nombre LIKE '%desempate%'
                AND p.golesl IS NOT NULL AND p.golesv IS NOT NULL
              ORDER BY p.dia, p.id",
            array((int) $torneo->id)
        );
        $res = array();
        foreach ($filas as $p) {
            $l = (int) $p->l;
            $v = (int) $p->v;
            if ((int) $p->gl !== (int) $p->gv) {
                $res[] = ((int) $p->gl > (int) $p->gv) ? array($l, $v) : array($v, $l);
            } elseif ($p->pl !== null && $p->pv !== null && (int) $p->pl !== (int) $p->pv) {
                $res[] = ((int) $p->pl > (int) $p->pv) ? array($l, $v) : array($v, $l);
            }
        }
        return $res;
    }

    /** Pone a cada ganador de un desempate arriba del perdedor, si están igualados en puntos. */
    private static function aplicarDesempates(array $filas, array $desempates, $campoPuntos)
    {
        foreach ($desempates as $d) {
            list($ganador, $perdedor) = $d;
            $ig = $ip = null;
            foreach ($filas as $i => $f) {
                if ((int) $f->equipo_id === $ganador) $ig = $i;
                if ((int) $f->equipo_id === $perdedor) $ip = $i;
            }
            if ($ig === null || $ip === null || $ig < $ip) continue;
            if ((int) $filas[$ig]->$campoPuntos !== (int) $filas[$ip]->$campoPuntos) continue;
            $fila = $filas[$ig];
            array_splice($filas, $ig, 1);
            array_splice($filas, $ip, 0, array($fila));
        }
        return array_values($filas);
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

    /**
     * Mini-liga entre los empatados (puntos y diferencia de gol; con
     * $golesDirecto, además goles y goles de visitante entre ellos), después
     * diferencia de gol y goles generales.
     */
    private static function porDirecto(array $bloque, array $partidos, $exigeCompleto, $golesDirecto = false)
    {
        $set = array();
        foreach ($bloque as $fila) {
            $set[(int) $fila->equipo_id] = true;
        }

        $mini = array();
        $cruces = array();
        foreach ($set as $id => $x) {
            $mini[$id] = array('pts' => 0, 'dg' => 0, 'gf' => 0, 'gfv' => 0);
        }
        foreach ($partidos as $p) {
            $l = (int) $p->l;
            $v = (int) $p->v;
            if (!isset($set[$l]) || !isset($set[$v])) continue;
            $gl = (int) $p->gl;
            $gv = (int) $p->gv;
            $mini[$l]['dg'] += $gl - $gv;
            $mini[$v]['dg'] += $gv - $gl;
            $mini[$l]['gf'] += $gl;
            $mini[$v]['gf'] += $gv;
            $mini[$v]['gfv'] += $gv;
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

        usort($bloque, function ($x, $y) use ($mini, $golesDirecto) {
            $a = $mini[(int) $x->equipo_id];
            $b = $mini[(int) $y->equipo_id];
            if ($a['pts'] !== $b['pts']) return $b['pts'] - $a['pts'];
            if ($a['dg'] !== $b['dg']) return $b['dg'] - $a['dg'];
            if ($golesDirecto) {
                if ($a['gf'] !== $b['gf']) return $b['gf'] - $a['gf'];
                if ($a['gfv'] !== $b['gfv']) return $b['gfv'] - $a['gfv'];
            }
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

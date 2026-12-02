<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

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
 * DESDE EL 2026-12-02 TAMBIÉN LAS NUEVAS. Una ficha que se crea sin puesto
 * (cualquier importador) queda 'Delantero' con `puesto_sin_confirmar_at`, y
 * aparece acá hasta que se confirma. Las mismas clases valen para ellas:
 * «arquero» la pasa a 'Arquero', «no_arquero» la deja en 'Delantero'.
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
 *   suplente_campo — sólo fue suplente y entró únicamente por jugadores de
 *                 campo (nunca por el primer titular, que es el arquero).
 *   sin_titular — sólo fue suplente y el cambio no dice nada: nunca entró, o
 *                 entró por el arquero (eso queda como sugerencia, no se aplica:
 *                 dos cambios en el mismo minuto pueden cruzarse).
 * arquero, no_arquero y suplente_campo se aplican solas; mixto y sin_titular
 * se revisan por equipo. El orden del banco no sirve (sin verificar en LF).
 */
class PuestosLivefutbol
{
    /** Día en que se creó `livefutbol_personas` (primer import de LF). */
    const DESDE = '2026-11-20';

    /** Lo que se pone cuando no es arquero y no hay de dónde sacar el puesto:
     *  lo mismo que hace `alineacions.orden` con lo desconocido (3). */
    const SIN_PUESTO = 'Delantero';

    /** Versión de la lectura de TM con que se guardó cada búsqueda. 1 = antes
     *  de controlar que la página sea la búsqueda (pudo guardar «no está»
     *  falsos); 2 = con `esBusquedaDe()`; 3 = sin cortar los candidatos en 5
     *  (el bueno podía quedar afuera). «Volver a buscar» repite las < 3. */
    const VERSION_TM = 3;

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

        // Las creadas sin puesto desde que existe la marca (cualquier importador).
        $pendientes = Schema::hasColumn('jugadors', 'puesto_sin_confirmar_at')
            ? ' OR j.puesto_sin_confirmar_at IS NOT NULL' : '';

        $filas = DB::select("
            WITH lf AS (SELECT DISTINCT ref_id FROM livefutbol_personas WHERE rol = 'jugador'),
            sos AS (SELECT j.id FROM jugadors j
                    WHERE j.puesto_revisado_at IS NULL{$filtroIds}
                      AND ((j.tipoJugador = 'Arquero' AND j.id IN (SELECT ref_id FROM lf)){$pendientes})),
            pt AS (SELECT a.partido_id, a.equipo_id, a.tipo, MIN(a.id) AS id FROM alineacions a
                   WHERE a.created_at >= ? GROUP BY a.partido_id, a.equipo_id, a.tipo)
            SELECT s.id, pe.nombre, pe.apellido, pe.nacimiento,
                   COALESCE(SUM(a.tipo = 'Titular'), 0)                  AS tit,
                   COALESCE(SUM(a.tipo = 'Titular' AND a.id = p.id), 0)  AS prim_tit,
                   COALESCE(SUM(a.tipo = 'Suplente'), 0)                 AS sup,
                   COALESCE(SUM(a.tipo = 'Suplente' AND a.id = p.id), 0) AS prim_sup,
                   GROUP_CONCAT(DISTINCT a.dorsal ORDER BY a.dorsal SEPARATOR ', ') AS dorsales
            FROM sos s
            JOIN jugadors j ON j.id = s.id
            JOIN personas pe ON pe.id = j.persona_id
            LEFT JOIN alineacions a ON a.jugador_id = s.id AND a.created_at >= ?
            LEFT JOIN pt p ON p.partido_id = a.partido_id AND p.equipo_id = a.equipo_id AND p.tipo = a.tipo
            GROUP BY s.id, pe.nombre, pe.apellido, pe.nacimiento
        ", $bind);

        $entradas = $this->entradas(array_map(function ($f) { return (int) $f->id; }, $filas));

        $out = [];
        foreach ($filas as $f) {
            $tit = (int) $f->tit; $pt = (int) $f->prim_tit;
            $sup = (int) $f->sup; $ps = (int) $f->prim_sup;

            // null = nunca entró; true = entró alguna vez por el arquero;
            // false = entró, pero sólo por jugadores de campo.
            $porArquero = $entradas[(int) $f->id] ?? null;

            if ($tit === 0)        $clase = ($porArquero === false) ? 'suplente_campo' : 'sin_titular';
            elseif ($pt === $tit)  $clase = 'arquero';
            elseif ($pt === 0)     $clase = 'no_arquero';
            else                   $clase = 'mixto';

            // Sugerencia para las que se revisan a mano. No se aplica sola.
            if ($clase === 'mixto')            $sugerido = $pt * 2 > $tit;
            elseif ($clase === 'sin_titular')  $sugerido = $porArquero === true;
            else                               $sugerido = $clase === 'arquero';

            $out[(int) $f->id] = [
                'id' => (int) $f->id, 'nombre' => (string) $f->nombre, 'apellido' => (string) $f->apellido,
                'tit' => $tit, 'prim_tit' => $pt, 'sup' => $sup, 'prim_sup' => $ps,
                'dorsales' => (string) $f->dorsales,
                'nacimiento' => $f->nacimiento ? substr((string) $f->nacimiento, 0, 10) : null,
                'clase' => $clase, 'sugerido' => $sugerido, 'entro_por_arquero' => $porArquero,
                'equipo_id' => null,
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
     * BÚSQUEDA EN TM POR NOMBRE, para las que quedan a mano.
     *
     * TM no tiene la alineación de esos partidos (por eso se cargaron de LF),
     * pero muchas veces sí el perfil del jugador. La búsqueda rápida del sitio
     * trae el puesto en la misma lista de resultados: 1 llamada por ficha.
     *
     * Se aplica sola sólo si hay UN resultado de jugador y su nombre coincide
     * con el de la ficha (mismas palabras, sin tildes). Con 0 o varios queda
     * para revisar, con los candidatos a la vista. No se toca `jugador_tm` ni
     * `transfermarkt_url`: un atado por nombre solo, sin fecha de nacimiento,
     * podría pegar alineaciones futuras a un homónimo.
     *
     * Lo buscado queda en cache (forever) por ficha: volver a apretar el botón
     * sigue con las que faltan, no repite llamadas.
     */
    public function buscarEnTm(int $cuantas, bool $repetir = false): array
    {
        // `$repetir`: también las ya buscadas que quedaron sin aplicar (se
        // usa después de cambiar cómo se lee la página de TM).
        // Con `$repetir` sólo vuelven las guardadas ANTES del control de
        // `esBusquedaDe()` (sin la marca `v`): las de después ya son buenas, y
        // sin esto cada tanda repetía siempre las mismas 25 primeras.
        $pend = array_filter($this->sospechosas(), function ($f) use ($repetir) {
            if ($f['clase'] !== 'mixto' && $f['clase'] !== 'sin_titular') return false;
            $c = Cache::get(self::claveTm($f['id']));
            return $c === null || ($repetir && (int) ($c['v'] ?? 0) < self::VERSION_TM);
        });
        // En el orden de la pantalla (equipo por nombre), así la tanda llena
        // lo que se ve arriba.
        $nombres = \App\Equipo::whereIn('id', array_filter(array_unique(array_column($pend, 'equipo_id'))))
            ->pluck('nombre', 'id')->all();
        usort($pend, function ($a, $b) use ($nombres) {
            return strcmp(($nombres[$a['equipo_id']] ?? '') . '|' . $a['apellido'],
                ($nombres[$b['equipo_id']] ?? '') . '|' . $b['apellido']);
        });
        $pend = array_slice($pend, 0, max(1, $cuantas));

        $r = ['buscadas' => 0, 'aplicadas' => 0, 'sin_resultado' => 0, 'dudosas' => 0, 'errores' => 0];

        // 1) Las búsquedas. 2) El puesto de los apareados sale del perfil en la
        // API (`positionGroup`, de a 50 por llamada), no de la celda de la
        // página: hay jugadores con la celda de posición vacía (Pontdemé).
        $apareados = [];   // ficha id => ['f' => fila, 'hit' => hit]
        foreach ($pend as $f) {
            $query = trim($f['nombre'] . ' ' . $f['apellido']);
            $html = HttpHelper::getHtmlTm('https://www.transfermarkt.com/schnellsuche/ergebnis/schnellsuche?query='
                . urlencode($query));
            $r['buscadas']++;
            // ¿Es de verdad la página de resultados? TM repite lo buscado en la
            // caja de búsqueda. Por ScraperAPI a veces vuelve otra cosa (muro
            // de cookies, bloqueo) y eso se guardaba como «no está»: Dumont
            // (AS Marck) dio «sin resultado» y en la tanda siguiente apareció.
            // Lo que no es la búsqueda cuenta como error: no se cachea y se
            // reintenta en la próxima tanda.
            if (!is_string($html) || $html === '' || !self::esBusquedaDe($html, $query)) {
                // Con `$repetir` puede haber un resultado viejo (de antes de este
                // control, quizá un «no está» falso): se borra, vuelve a «sin buscar».
                Cache::forget(self::claveTm($f['id']));
                $r['errores']++;
                continue;
            }

            $hits = self::leerBusquedaTm($html);
            $buenos = array_values(array_filter($hits, function ($h) use ($f) {
                return self::mismoNombre($h['nombre'], $f['nombre'] . ' ' . $f['apellido']);
            }));

            // Un solo candidato CON EL MISMO NOMBRE, aunque TM traiga otros
            // parecidos (busca por aproximación: «Kévin Dumont» también trae
            // a «Kevin Dumontant»).
            if (count($buenos) === 1) {
                $apareados[$f['id']] = ['f' => $f, 'hits' => $hits];
                continue;
            }
            $estado = $hits ? 'dudosa' : 'sin_resultado';
            Cache::forever(self::claveTm($f['id']), ['estado' => $estado, 'hits' => array_slice($hits, 0, 25), 'v' => self::VERSION_TM]);
            $r[$hits ? 'dudosas' : 'sin_resultado']++;
        }

        $grupos = $this->gruposTm(array_map(function ($x) {
            return self::primeroElBueno($x['hits'], $x['f'])[0]['tm_id'];
        }, array_values($apareados)));

        foreach ($apareados as $id => $x) {
            $x['hits'] = self::primeroElBueno($x['hits'], $x['f']);
            $hit = $x['hits'][0];
            $tipo = $grupos[(string) $hit['tm_id']] ?? $hit['tipo'];   // la API manda; la celda, de respaldo
            if ($tipo !== null) $x['hits'][0]['tipo'] = $tipo;
            if ($tipo !== null && $hit['puesto_tm'] === '') $x['hits'][0]['puesto_tm'] = $tipo . ' (API)';

            $estado = $tipo !== null ? 'aplicada' : 'dudosa';
            Cache::forever(self::claveTm($id), ['estado' => $estado, 'hits' => $x['hits'], 'v' => self::VERSION_TM]);

            if ($estado === 'aplicada') {
                $this->ponerTipo($id, $tipo);
                $r['aplicadas']++;
            } else {
                $r['dudosas']++;
            }
        }
        $r['quedan'] = 0; $r['viejas'] = 0;
        foreach ($this->sospechosas() as $f) {
            if ($f['clase'] !== 'mixto' && $f['clase'] !== 'sin_titular') continue;
            $c = Cache::get(self::claveTm($f['id']));
            if ($c === null) $r['quedan']++;
            elseif ((int) ($c['v'] ?? 0) < self::VERSION_TM) $r['viejas']++;
        }
        return $r;
    }

    /**
     * `positionGroup` de cada jugador de TM, por la API (de a 50 por llamada,
     * igual que `TmDetallePartido::traerPerfiles()`), ya pasado al enum.
     *
     * @return array  tm_id => 'Arquero'|'Defensor'|'Medio'|'Delantero'
     */
    private function gruposTm(array $tmIds): array
    {
        $out = [];
        foreach ($this->perfilesTm($tmIds) as $id => $p) {
            if ($p['tipo'] !== null) $out[$id] = $p['tipo'];
        }
        return $out;
    }

    /**
     * Puesto y fecha de nacimiento de cada jugador de TM, por la API.
     *
     * @return array  tm_id => ['tipo' => enum|null, 'nac' => 'Y-m-d'|null]
     */
    private function perfilesTm(array $tmIds): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_filter($tmIds))), 50) as $tanda) {
            $qs = implode('&', array_map(function ($id) { return 'ids[]=' . urlencode($id); }, $tanda));
            $json = HttpHelper::getJson('https://tmapi.transfermarkt.technology/players?' . $qs);
            if (!is_array($json) || empty($json)) continue;
            $data = isset($json['data']) ? $json['data'] : $json;
            if (isset($data['players']) && is_array($data['players'])) $data = $data['players'];
            foreach ($data as $clave => $p) {
                if (!is_array($p)) continue;
                $id = $p['id'] ?? ($p['playerId'] ?? (!is_int($clave) ? $clave : null));
                $g = strtoupper((string) ($p['attributes']['positionGroup'] ?? ''));
                $tipo = null;
                if ($g === 'GOALKEEPER') $tipo = 'Arquero';
                elseif ($g === 'DEFENDER') $tipo = 'Defensor';
                elseif ($g === 'MIDFIELD' || $g === 'MIDFIELDER') $tipo = 'Medio';
                elseif ($g === 'FORWARD' || $g === 'STRIKER' || $g === 'ATTACK') $tipo = 'Delantero';
                $nacRaw = $p['lifeDates']['dateOfBirth'] ?? ($p['dateOfBirth'] ?? null);
                $nac = null;
                if ($nacRaw) { try { $nac = \Carbon\Carbon::parse($nacRaw)->format('Y-m-d'); } catch (\Exception $e) {} }
                if ($id !== null) $out[(string) $id] = ['tipo' => $tipo, 'nac' => $nac];
            }
        }
        return $out;
    }

    /** Los hits con el candidato del mismo nombre primero. */
    private static function primeroElBueno(array $hits, array $f): array
    {
        usort($hits, function ($a, $b) use ($f) {
            $n = $f['nombre'] . ' ' . $f['apellido'];
            return (int) self::mismoNombre($b['nombre'], $n) - (int) self::mismoNombre($a['nombre'], $n);
        });
        return $hits;
    }

    /**
     * Las ya buscadas que quedaron «dudosas» con la regla vieja (exigía un solo
     * resultado) pero tienen un único candidato con el mismo nombre. Se
     * resuelven con lo guardado: no se vuelve a buscar, sólo se pide el puesto
     * a la API (de a 50).
     */
    public function unicosEnCache(): array
    {
        $out = [];
        foreach ($this->sospechosas() as $f) {
            if ($f['clase'] !== 'mixto' && $f['clase'] !== 'sin_titular') continue;
            $c = Cache::get(self::claveTm($f['id']));
            if (($c['estado'] ?? null) !== 'dudosa') continue;
            $buenos = array_filter($c['hits'] ?? [], function ($h) use ($f) {
                return self::mismoNombre($h['nombre'], $f['nombre'] . ' ' . $f['apellido']);
            });
            if (count($buenos) === 1) $out[$f['id']] = ['f' => $f, 'hit' => reset($buenos), 'c' => $c];
        }
        return $out;
    }

    public function aplicarUnicosEnCache(): array
    {
        $lista = $this->unicosEnCache();
        $grupos = $this->gruposTm(array_map(function ($x) { return $x['hit']['tm_id']; }, array_values($lista)));
        $r = ['aplicadas' => 0, 'sin_puesto' => 0];
        foreach ($lista as $id => $x) {
            $tipo = $grupos[(string) $x['hit']['tm_id']] ?? $x['hit']['tipo'];
            if ($tipo === null) { $r['sin_puesto']++; continue; }
            $this->ponerTipo($id, $tipo);
            Cache::forever(self::claveTm($id), array_merge($x['c'], ['estado' => 'aplicada', 'elegido' => $x['hit']['tm_id']]));
            $r['aplicadas']++;
        }
        return $r;
    }

    /**
     * Completa por la API el puesto y la fecha de nacimiento de TODOS los
     * candidatos guardados (la página de búsqueda casi nunca trae el puesto).
     * De a 50 ids por llamada. De paso, si la ficha tiene fecha de nacimiento
     * y UN SOLO candidato nació ese día, le carga el puesto de ése: misma
     * fecha + nombre parecido es la misma persona (Santiago Muñoz: 5 homónimos).
     */
    public function completarCandidatos(): array
    {
        $fichas = []; $ids = [];
        foreach ($this->sospechosas() as $f) {
            if ($f['clase'] !== 'mixto' && $f['clase'] !== 'sin_titular') continue;
            $c = Cache::get(self::claveTm($f['id']));
            if (empty($c['hits'])) continue;
            $fichas[$f['id']] = ['f' => $f, 'c' => $c];
            foreach ($c['hits'] as $h) if (empty($h['api'])) $ids[] = (string) $h['tm_id'];
        }
        $perfiles = $ids ? $this->perfilesTm($ids) : [];

        $r = ['candidatos' => count(array_unique($ids)), 'por_fecha' => 0];
        foreach ($fichas as $id => $x) {
            $c = $x['c'];
            foreach ($c['hits'] as &$h) {
                $p = $perfiles[(string) $h['tm_id']] ?? null;
                if (!$p) continue;
                if ($p['tipo'] !== null) { $h['tipo'] = $p['tipo']; $h['puesto_tm'] = $p['tipo']; }
                $h['nac'] = $p['nac'];
                $h['api'] = true;
            }
            unset($h);
            Cache::forever(self::claveTm($id), $c);

            $nac = $x['f']['nacimiento'];
            if (!$nac) continue;
            $mismoDia = array_values(array_filter($c['hits'], function ($h) use ($nac) {
                return !empty($h['nac']) && $h['nac'] === $nac;
            }));
            if (count($mismoDia) === 1 && $mismoDia[0]['tipo'] !== null) {
                $this->ponerTipo($id, $mismoDia[0]['tipo']);
                Cache::forever(self::claveTm($id), array_merge($c, ['estado' => 'aplicada', 'elegido' => $mismoDia[0]['tm_id']]));
                $r['por_fecha']++;
            }
        }
        return $r;
    }

    /** ¿Quedan candidatos sin completar por la API? */
    public function candidatosSinApi(): int
    {
        $n = 0;
        foreach ($this->sospechosas() as $f) {
            if ($f['clase'] !== 'mixto' && $f['clase'] !== 'sin_titular') continue;
            foreach ((Cache::get(self::claveTm($f['id']))['hits'] ?? []) as $h) if (empty($h['api'])) $n++;
        }
        return $n;
    }

    /** Dorsales que suelen ser de arquero. Una ficha con uno de estos no entra
     *  en el pase en bloque de `pasarSinPistas()`: se mira a mano. */
    const DORSALES_ARQUERO = [1, 12, 13, 16, 23, 25, 30, 33, 40, 99];

    /**
     * «Usar este»: le carga a la ficha el puesto del candidato de TM elegido.
     * El candidato tiene que estar entre los que se guardaron en la búsqueda.
     * Si la celda de puesto venía vacía, se lo pide a la API (1 llamada).
     *
     * @return string|null  el puesto cargado, o null si no se pudo
     */
    public function usarCandidato(int $id, string $tmId)
    {
        if (!$this->sospechosas([$id])) return null;
        $c = Cache::get(self::claveTm($id));
        $hit = null;
        foreach (($c['hits'] ?? []) as $h) {
            if ((string) $h['tm_id'] === $tmId) { $hit = $h; break; }
        }
        if (!$hit) return null;

        $tipo = $this->gruposTm([$tmId])[$tmId] ?? $hit['tipo'];
        if ($tipo === null) return null;

        $this->ponerTipo($id, $tipo);
        Cache::forever(self::claveTm($id), array_merge($c, ['estado' => 'aplicada', 'elegido' => $tmId]));
        return $tipo;
    }

    /**
     * Las que no tienen nada que mirar: sólo suplentes, que TM no tiene
     * (búsqueda sin resultados), que no entraron nunca por el arquero y sin
     * dorsal de arquero. Revisarlas una por una no da más información.
     */
    public function sinPistas(): array
    {
        $out = [];
        foreach ($this->sospechosas() as $f) {
            if ($f['clase'] !== 'sin_titular' || $f['entro_por_arquero'] === true) continue;
            $c = Cache::get(self::claveTm($f['id']));
            if (($c['estado'] ?? null) !== 'sin_resultado') continue;
            $dors = array_filter(array_map('intval', explode(',', (string) $f['dorsales'])));
            if (array_intersect($dors, self::DORSALES_ARQUERO)) continue;
            $out[] = $f;
        }
        return $out;
    }

    public function pasarSinPistas(): int
    {
        $ids = array_column($this->sinPistas(), 'id');
        $this->sacarDeArquero($ids);
        return count($ids);
    }

    private function ponerTipo(int $id, string $tipo): void
    {
        DB::table('jugadors')->where('id', $id)->whereNull('puesto_revisado_at')
            ->update(['tipoJugador' => $tipo, 'puesto_revisado_at' => now(), 'updated_at' => now()]);
        // `orden` guarda el puesto: se acomoda al que quedó (arquero 0 … delantero 3).
        DB::table('alineacions')->where('jugador_id', $id)->update(['orden' => self::ordenDe($tipo)]);
    }

    /** Lo que encontró la búsqueda en TM para una ficha, o null si no se buscó. */
    public static function resultadoTm(int $id)
    {
        return Cache::get(self::claveTm($id));
    }

    private static function claveTm(int $id): string
    {
        return 'puestos_lf.tm.' . $id;
    }

    /**
     * Los jugadores de la página de búsqueda rápida: id, nombre, puesto (texto
     * de TM y mapeado). Los técnicos y agentes no tienen link `/profil/spieler/`.
     */
    public static function leerBusquedaTm(string $html): array
    {
        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        $xp = new \DOMXPath($dom);

        $out = [];
        // Sólo la tabla de resultados (`table.items`): la página trae además
        // recuadros con jugadores «en tendencia» y noticias, con links a
        // perfiles que no tienen nada que ver con lo buscado. Los técnicos y
        // agentes están en otras tablas, sin `/profil/spieler/`.
        foreach ($xp->query('//table[contains(concat(" ", normalize-space(@class), " "), " items ")]'
                . '//a[contains(@href, "/profil/spieler/")]') as $a) {
            if (!preg_match('#/profil/spieler/(\d+)#', $a->getAttribute('href'), $m)) continue;
            $id = $m[1];
            $nombre = trim(preg_replace('/\s+/u', ' ', $a->textContent));
            if (isset($out[$id]) || $nombre === '') continue;

            // La fila de afuera de la tabla de resultados (adentro hay una
            // tablita con foto, nombre y club).
            $filas = $xp->query('ancestor::tr', $a);
            $fila = $filas->length ? $filas->item(0) : null;
            $puestoTm = '';
            if ($fila) {
                foreach ($xp->query('./td', $fila) as $td) {
                    $t = trim(preg_replace('/\s+/u', ' ', $td->textContent));
                    if (self::tipoDesdeTm($t) !== null && mb_strlen($t) < 30) { $puestoTm = $t; break; }
                }
            }
            $out[$id] = ['tm_id' => $id, 'nombre' => $nombre, 'puesto_tm' => $puestoTm,
                'tipo' => self::tipoDesdeTm($puestoTm),
                'url' => 'https://www.transfermarkt.com/-/profil/spieler/' . $id];
        }
        return array_values($out);
    }

    /** «Goalkeeper», «Defender», «Centre-Back», «Midfield», «Attack»… → enum. */
    public static function tipoDesdeTm(string $t)
    {
        $t = mb_strtolower(trim($t));
        if ($t === '') return null;
        if (preg_match('/goalkeeper|keeper|torwart/u', $t)) return 'Arquero';
        if (preg_match('/defen|back\b|-back|sweeper|abwehr/u', $t)) return 'Defensor';
        if (preg_match('/midfield|mittelfeld/u', $t)) return 'Medio';
        if (preg_match('/attack|forward|striker|winger|sturm/u', $t)) return 'Delantero';
        return null;
    }

    /**
     * La página trae lo buscado en la caja de búsqueda (`<input name="query">`).
     * No alcanza con que el nombre aparezca en cualquier lado: un muro de
     * cookies puede llevarlo en la URL de vuelta.
     */
    public static function esBusquedaDe(string $html, string $query): bool
    {
        $plano = function ($x) {
            return trim(preg_replace('/[^a-z0-9]+/', ' ',
                mb_strtolower(Str::ascii(html_entity_decode($x, ENT_QUOTES | ENT_HTML5, 'UTF-8')))));
        };
        $q = $plano($query);
        if ($q === '' || !preg_match_all('/<input\b[^>]*>/i', $html, $m)) return false;
        foreach ($m[0] as $input) {
            if (!preg_match('/\bname\s*=\s*["\']query["\']/i', $input)) continue;
            if (preg_match('/\bvalue\s*=\s*"([^"]*)"/i', $input, $v) || preg_match("/\\bvalue\\s*=\\s*'([^']*)'/i", $input, $v)) {
                if ($plano($v[1]) === $q) return true;
            }
        }
        return false;
    }

    /** Mismas palabras sin tildes ni mayúsculas, en cualquier orden. */
    public static function mismoNombre(string $a, string $b): bool
    {
        $pal = function ($x) {
            $x = mb_strtolower(Str::ascii($x));
            $w = preg_split('/[^a-z]+/', $x, -1, PREG_SPLIT_NO_EMPTY);
            sort($w);
            return $w;
        };
        $pa = $pal($a); $pb = $pal($b);
        return $pa && $pa === $pb;
    }

    private static function ordenDe(string $tipo): int
    {
        return ['Arquero' => 0, 'Defensor' => 1, 'Medio' => 2, 'Delantero' => 3][$tipo] ?? 3;
    }

    /**
     * Por quién entró cada ficha, en alineaciones de LF: el «Sale» del mismo
     * equipo en el mismo minuto. Si alguna vez salió el primer titular (el
     * arquero), true; si sólo salieron otros, false. Las que nunca entraron no
     * figuran.
     *
     * @return array  jugador_id => bool
     */
    private function entradas(array $ids): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_filter($ids)), 1000) as $tanda) {
            $lista = implode(',', array_map('intval', $tanda));
            $filas = DB::select("
                WITH pt AS (SELECT a.partido_id, a.equipo_id, MIN(a.id) AS id FROM alineacions a
                            WHERE a.tipo = 'Titular' AND a.created_at >= ? GROUP BY a.partido_id, a.equipo_id),
                arq AS (SELECT pt.partido_id, pt.equipo_id, a.jugador_id FROM pt JOIN alineacions a ON a.id = pt.id),
                en AS (SELECT c.jugador_id, c.partido_id, c.minuto, c.adicionado, a.equipo_id FROM cambios c
                       JOIN alineacions a ON a.partido_id = c.partido_id AND a.jugador_id = c.jugador_id
                       WHERE c.tipo = 'Entra' AND a.created_at >= ? AND c.jugador_id IN ({$lista}))
                SELECT en.jugador_id, MAX(arq.jugador_id IS NOT NULL) AS por_arquero
                FROM en
                LEFT JOIN cambios s ON s.partido_id = en.partido_id AND s.tipo = 'Sale'
                                   AND s.minuto = en.minuto AND s.adicionado <=> en.adicionado
                LEFT JOIN arq ON arq.partido_id = s.partido_id AND arq.jugador_id = s.jugador_id
                             AND arq.equipo_id = en.equipo_id
                GROUP BY en.jugador_id
            ", [self::DESDE, self::DESDE]);
            foreach ($filas as $f) $out[(int) $f->jugador_id] = (int) $f->por_arquero === 1;
        }
        return $out;
    }

    /**
     * Aplica las clases automáticas. Devuelve cuántas tocó de cada una.
     */
    public function aplicarAutomaticos(): array
    {
        $arq = []; $no = [];
        foreach ($this->sospechosas() as $f) {
            if ($f['clase'] === 'arquero') $arq[] = $f['id'];
            elseif ($f['clase'] === 'no_arquero' || $f['clase'] === 'suplente_campo') $no[] = $f['id'];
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
            DB::table('jugadors')->whereIn('id', $tanda)->whereNull('puesto_revisado_at')
                ->update(['tipoJugador' => 'Arquero', 'puesto_revisado_at' => now(), 'updated_at' => now()]);
            DB::table('alineacions')->whereIn('jugador_id', $tanda)->update(['orden' => 0]);
        }
    }

    private function sacarDeArquero(array $ids): void
    {
        foreach (array_chunk($ids, 500) as $tanda) {
            DB::table('jugadors')->whereIn('id', $tanda)->whereNull('puesto_revisado_at')
                ->update(['tipoJugador' => self::SIN_PUESTO, 'puesto_revisado_at' => now(), 'updated_at' => now()]);
            // `alineacions.orden` guarda el puesto (arquero 0, desconocido 3):
            // si queda en 0 la ficha se sigue ordenando como arquero.
            DB::table('alineacions')->whereIn('jugador_id', $tanda)->where('orden', 0)
                ->update(['orden' => 3]);
        }
    }
}

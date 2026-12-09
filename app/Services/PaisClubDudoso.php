<?php

namespace App\Services;

use App\Http\Controllers\JugadorController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Clubes que dicen "Argentina" pero probablemente no lo son.
 *
 * `equipos.pais` tuvo DEFAULT 'Argentina' (hasta 2026-12-09), así que un club
 * que entró sin país quedó argentino. Además de verse mal, eso rompe otros
 * controles: la pestaña "Argentina dudosa" de Verificar personas decide por el
 * país del club, y un amateur alemán en un club estampado como argentino no
 * aparece ahí.
 *
 * Criterio: país 'Argentina', tiene partidos, y NUNCA jugó contra un club
 * argentino. Un club argentino de verdad juega su liga; uno de la DFB-Pokal o
 * la Coupe de France solo enfrenta rivales de su país. Lo que cae y es
 * argentino de verdad (la Selección, que solo enfrenta selecciones de afuera)
 * se saca con "Es argentino".
 */
class PaisClubDudoso
{
    const PAIS  = 'Argentina';
    const TABLA = 'equipo_pais_revisado';
    const TMAPI = 'https://tmapi.transfermarkt.technology';

    /** Ids de los clubes dudosos, por nombre. */
    public static function ids(): array
    {
        $q = DB::table('equipos as e')->where('e.pais', self::PAIS);

        if (Schema::hasTable(self::TABLA)) {
            $q->whereNotExists(function ($s) {
                $s->select(DB::raw(1))->from(self::TABLA . ' as r')->whereColumn('r.equipo_id', 'e.id');
            });
        }

        // Jugó algo…
        $q->whereExists(function ($s) {
            $s->select(DB::raw(1))->from('partidos as pa')
              ->where(function ($w) {
                  $w->whereColumn('pa.equipol_id', 'e.id')->orWhereColumn('pa.equipov_id', 'e.id');
              });
        });

        // …pero nunca contra un argentino, ni de local ni de visitante.
        $q->whereNotExists(function ($s) {
            $s->select(DB::raw(1))->from('partidos as pa')
              ->join('equipos as r', 'r.id', '=', 'pa.equipov_id')
              ->whereColumn('pa.equipol_id', 'e.id')
              ->where('r.pais', self::PAIS);
        });
        $q->whereNotExists(function ($s) {
            $s->select(DB::raw(1))->from('partidos as pa')
              ->join('equipos as r', 'r.id', '=', 'pa.equipol_id')
              ->whereColumn('pa.equipov_id', 'e.id')
              ->where('r.pais', self::PAIS);
        });

        return $q->orderBy('e.nombre')->pluck('e.id')->map('intval')->all();
    }

    /** De una lista cacheada, los que todavía dicen 'Argentina' y no fueron confirmados. */
    public static function siguenDudosos(array $ids): array
    {
        $q = DB::table('equipos as e')->whereIn('e.id', $ids)->where('e.pais', self::PAIS);
        if (Schema::hasTable(self::TABLA)) {
            $q->whereNotExists(function ($s) {
                $s->select(DB::raw(1))->from(self::TABLA . ' as r')->whereColumn('r.equipo_id', 'e.id');
            });
        }
        $vigentes = array_flip($q->pluck('e.id')->map('intval')->all());

        return array_values(array_filter($ids, function ($id) use ($vigentes) {
            return isset($vigentes[(int) $id]);
        }));
    }

    /**
     * Lo que se muestra de cada club de la página, en pocas consultas:
     * partidos, torneos, el país de los rivales (la pista más clara de dónde es)
     * y el id de TM si está mapeado.
     *
     * @return array [equipo_id => ['partidos'=>int,'torneos'=>string[],'rivales'=>[pais=>n],'tm'=>?string]]
     */
    public static function detalle(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $out = [];
        foreach ($ids as $id) {
            $out[$id] = ['partidos' => 0, 'torneos' => [], 'rivales' => [], 'tm' => null];
        }
        if (!$ids) {
            return $out;
        }

        foreach ([['equipol_id', 'equipov_id'], ['equipov_id', 'equipol_id']] as [$propio, $rival]) {
            $filas = DB::table('partidos as pa')
                ->join('equipos as r', 'r.id', '=', 'pa.' . $rival)
                ->join('fechas as fe', 'fe.id', '=', 'pa.fecha_id')
                ->join('grupos as g', 'g.id', '=', 'fe.grupo_id')
                ->join('torneos as t', 't.id', '=', 'g.torneo_id')
                ->whereIn('pa.' . $propio, $ids)
                ->select('pa.' . $propio . ' as equipo_id', 'r.pais', 't.nombre', 't.year')
                ->get();

            foreach ($filas as $f) {
                $id = (int) $f->equipo_id;
                $out[$id]['partidos']++;
                $pais = trim((string) $f->pais) !== '' ? $f->pais : '(sin país)';
                $out[$id]['rivales'][$pais] = ($out[$id]['rivales'][$pais] ?? 0) + 1;
                $out[$id]['torneos'][trim($f->nombre . ' ' . $f->year)] = true;
            }
        }

        foreach ($out as $id => $d) {
            arsort($out[$id]['rivales']);
            $out[$id]['torneos'] = array_keys($d['torneos']);
        }

        if (Schema::hasTable('equipo_tm')) {
            $tm = DB::table('equipo_tm')->whereIn('equipo_id', $ids)->pluck('tm_club_id', 'equipo_id');
            foreach ($tm as $equipoId => $tmId) {
                $out[(int) $equipoId]['tm'] = (string) $tmId;
            }
        }

        return $out;
    }

    /**
     * Completa el país desde la API de Transfermarkt, para los que tienen id de
     * TM. Solo pisa los que siguen diciendo 'Argentina'. Si TM dice que es
     * argentino de verdad, se lo da por revisado.
     *
     * @return array ['consultados','corregidos','argentinos','sin_dato','sin_tm']
     */
    public static function completarDesdeTm(array $ids, $userId = null): array
    {
        $r = ['consultados' => 0, 'corregidos' => 0, 'argentinos' => 0, 'sin_dato' => 0, 'sin_tm' => 0];
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (!$ids || !Schema::hasTable('equipo_tm')) {
            $r['sin_tm'] = count($ids);
            return $r;
        }

        $tmDe = DB::table('equipo_tm')->whereIn('equipo_id', $ids)->pluck('tm_club_id', 'equipo_id')->all();
        $r['sin_tm'] = count($ids) - count($tmDe);
        $paises = JugadorController::paisesTM();
        $porTm = [];
        foreach ($tmDe as $equipoId => $tmId) {
            $porTm[(string) $tmId][] = (int) $equipoId;
        }

        foreach (array_chunk(array_keys($porTm), 50) as $tanda) {
            $url = self::TMAPI . '/clubs?' . implode('&', array_map(function ($id) {
                return 'ids[]=' . urlencode($id);
            }, $tanda));
            $json = HttpHelper::getJson($url);
            $clubes = self::clubesDelJson($json);
            $r['consultados'] += count($tanda);

            foreach ($tanda as $tmId) {
                $club = $clubes[(string) $tmId] ?? null;
                $paisId = (int) ($club['baseDetails']['countryId'] ?? 0);
                $pais = $paisId && isset($paises[$paisId]) ? $paises[$paisId] : null;

                if ($pais === null) {
                    $r['sin_dato'] += count($porTm[$tmId]);
                    continue;
                }
                if ($pais === self::PAIS) {
                    $r['argentinos'] += self::confirmar($porTm[$tmId], $userId);
                    continue;
                }
                $r['corregidos'] += DB::table('equipos')
                    ->whereIn('id', $porTm[$tmId])
                    ->where('pais', self::PAIS)
                    ->update(['pais' => $pais]);
            }
        }

        return $r;
    }

    /** Deja el país en NULL (solo a los que siguen diciendo 'Argentina'). */
    public static function vaciar(array $ids): int
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (!$ids) {
            return 0;
        }

        return DB::table('equipos')->whereIn('id', $ids)->where('pais', self::PAIS)->update(['pais' => null]);
    }

    /** "Es argentino": sale de la lista y no vuelve. */
    public static function confirmar(array $ids, $userId = null): int
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (!$ids || !Schema::hasTable(self::TABLA)) {
            return 0;
        }

        $filas = [];
        foreach ($ids as $id) {
            $filas[] = ['equipo_id' => $id, 'user_id' => $userId, 'created_at' => now()];
        }

        return DB::table(self::TABLA)->insertOrIgnore($filas);
    }

    /** [tm_club_id => club] a partir de la respuesta de /clubs, venga como venga. */
    private static function clubesDelJson($json): array
    {
        if (!is_array($json)) {
            return [];
        }
        $data = $json['data'] ?? $json;
        if (isset($data['clubs']) && is_array($data['clubs'])) {
            $data = $data['clubs'];
        }
        if (isset($data['id'])) {
            $data = [$data];
        }

        $out = [];
        foreach ((array) $data as $item) {
            if (is_array($item) && isset($item['id'])) {
                $out[(string) $item['id']] = $item;
            }
        }

        return $out;
    }
}

<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Personas que dicen "Argentina" pero probablemente no lo son.
 *
 * Por qué existe: `personas.nacionalidad` tuvo DEFAULT 'Argentina', así que
 * todo el que entró sin nacionalidad (amateurs de la DFB-Pokal o la Coupe de
 * France, árbitros de copas europeas) quedó estampado como argentino. Desde el
 * 2026-12-09 la columna no tiene default; esto es para limpiar lo que ya quedó.
 *
 * Criterio: figura como argentina, tiene registros, y NINGUNO es en un contexto
 * argentino:
 *  - jugador / DT: nunca estuvo en un club con `equipos.pais = 'Argentina'`
 *    (ni en plantel ni en partido);
 *  - árbitro: nunca dirigió un partido donde jugara un club argentino.
 *
 * Se usa el país del CLUB y no el del torneo a propósito: `torneos.pais` se
 * llenó en bloque con 'Argentina' para todos los de ámbito Nacional cuando se
 * creó la columna, así que una DFB-Pokal cargada antes puede decir Argentina.
 * El país del club, en cambio, lo carga «Crear desde TM» con el dato real.
 *
 * Lo que NO detecta: un extranjero que jugó en un club argentino y quedó con el
 * default (para eso no hay señal en la base), ni el que jugó en un club
 * extranjero que a su vez quedó con `equipos.pais` = 'Argentina' por el mismo
 * default de la tabla `equipos`.
 *
 * Es una lista para revisar a mano, no una corrección automática: un argentino
 * de verdad que juega afuera (Delpino en Neustrelitz) también cae acá, y se
 * saca con "Es argentino".
 */
class NacionalidadPorDefecto
{
    const PAIS = 'Argentina';

    const TABLA_REVISADAS = 'persona_nacionalidad_revisada';

    /** Ids de las personas dudosas, ordenadas por apellido y nombre. */
    public static function ids(): array
    {
        if (!Schema::hasColumn('equipos', 'pais') || !self::fuentes()) {
            return [];
        }

        $q = DB::table('personas as p')->where('p.nacionalidad', self::PAIS);

        // Las ya confirmadas a mano como argentinas, afuera.
        if (Schema::hasTable(self::TABLA_REVISADAS)) {
            $q->whereNotExists(function ($s) {
                $s->select(DB::raw(1))
                  ->from(self::TABLA_REVISADAS . ' as r')
                  ->whereColumn('r.persona_id', 'p.id');
            });
        }

        // Ningún registro en contexto argentino.
        foreach (self::fuentes() as $f) {
            $q->whereNotExists(function ($s) use ($f) {
                self::registros($s, $f, true);
            });
        }

        // Pero sí algún registro: las que no tienen ninguno ya están en
        // "Sin registros", y lo que corresponde ahí es borrarlas.
        $q->where(function ($w) {
            foreach (self::fuentes() as $f) {
                $w->orWhereExists(function ($s) use ($f) {
                    self::registros($s, $f, false);
                });
            }
        });

        return $q->orderBy('p.apellido')->orderBy('p.nombre')->pluck('p.id')->map('intval')->all();
    }

    /**
     * De una lista ya calculada (cacheada), las que TODAVÍA dicen 'Argentina'
     * y no fueron confirmadas. Mantiene el orden de entrada.
     */
    public static function siguenDudosas(array $ids): array
    {
        $vigentes = [];
        foreach (array_chunk($ids, 1000) as $tramo) {
            $q = DB::table('personas as p')->whereIn('p.id', $tramo)->where('p.nacionalidad', self::PAIS);
            if (Schema::hasTable(self::TABLA_REVISADAS)) {
                $q->whereNotExists(function ($s) {
                    $s->select(DB::raw(1))->from(self::TABLA_REVISADAS . ' as r')->whereColumn('r.persona_id', 'p.id');
                });
            }
            foreach ($q->pluck('p.id') as $id) {
                $vigentes[(int) $id] = true;
            }
        }

        return array_values(array_filter($ids, function ($id) use ($vigentes) {
            return isset($vigentes[(int) $id]);
        }));
    }

    /**
     * Deja vacía la nacionalidad de las tildadas. Solo toca las que siguen
     * diciendo 'Argentina' (si alguien ya la corrigió a mano, se respeta).
     * Con DB::table y no con el modelo: el saved() de Persona reindexa
     * duplicados y acá no cambia ni nombre ni apellido.
     */
    public static function vaciar(array $ids): int
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (!$ids) {
            return 0;
        }

        $set = ['nacionalidad' => null];
        if (Schema::hasColumn('personas', 'updated_at')) {
            $set['updated_at'] = now();
        }

        return DB::table('personas')
            ->whereIn('id', $ids)
            ->where('nacionalidad', self::PAIS)
            ->update($set);
    }

    /**
     * Le pregunta la nacionalidad a la API de Transfermarkt (gratis, de a 50)
     * a los que tienen id de TM:
     *  - TM dice Argentina  → se confirma (sale de la lista);
     *  - TM dice otro país  → se corrige (solo si sigue diciendo 'Argentina');
     *  - TM no la sabe      → queda para revisar a mano.
     *
     * Es la señal buena: "nunca jugó en un club argentino" atrapa a muchos
     * argentinos de verdad que hicieron carrera afuera (Feuillassier, Ábalos);
     * TM los distingue.
     *
     * @return array ['consultadas','argentinas','corregidas','sin_dato','sin_tm','llamadas']
     */
    public static function completarDesdeTm(array $ids, $userId = null): array
    {
        $r = ['consultadas' => 0, 'argentinas' => 0, 'corregidas' => 0, 'sin_dato' => 0, 'sin_tm' => 0, 'llamadas' => 0];
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (!$ids) {
            return $r;
        }

        $paises = \App\Http\Controllers\JugadorController::paisesTM();

        foreach (array_chunk($ids, 500) as $tramo) {
            // [persona_id => ['tipo','rol_id','tm',...]] — una ficha por persona.
            $fichas = TmFechas::fichas($tramo, false);

            $porTipo = [];
            foreach ($tramo as $pid) {
                $f = $fichas[$pid] ?? null;
                if (!$f || empty($f['tm'])) {
                    $r['sin_tm']++;
                    continue;
                }
                $porTipo[$f['tipo']][(string) $f['tm']][] = $pid;
            }

            foreach ($porTipo as $tipo => $porTm) {
                foreach (array_chunk(array_keys($porTm), 50) as $tanda) {
                    $perfiles = TmFechas::traerPerfiles($tipo, $tanda, $r);

                    foreach ($tanda as $tm) {
                        $personas = $porTm[$tm];
                        $r['consultadas'] += count($personas);
                        $pais = isset($perfiles[$tm]) ? self::nacionalidadDePerfil($perfiles[$tm], $paises) : null;

                        if ($pais === null) {
                            $r['sin_dato'] += count($personas);
                        } elseif ($pais === self::PAIS) {
                            $r['argentinas'] += self::confirmar($personas, $userId);
                        } else {
                            $r['corregidas'] += DB::table('personas')
                                ->whereIn('id', $personas)
                                ->where('nacionalidad', self::PAIS)
                                ->update(['nacionalidad' => $pais]);
                        }
                    }
                }
            }
        }

        return $r;
    }

    /**
     * Misma lectura que TmFechas::datosDePerfil(): jugadores y DTs traen la
     * nacionalidad anidada, los árbitros plana.
     */
    private static function nacionalidadDePerfil(array $p, array $paises)
    {
        $candidatos = [
            $p['nationalityDetails']['nationalities']['nationalityId'] ?? null,
            $p['nationalityDetails']['nationalities'][0]['nationalityId'] ?? null,
            $p['nationalities']['nationalityId'] ?? null,
            $p['nationalities'][0]['nationalityId'] ?? null,
            $p['nationalityId'] ?? null,
        ];
        foreach ($candidatos as $c) {
            if ((int) $c > 0) {
                return $paises[(int) $c] ?? null;
            }
        }

        return null;
    }

    /** "Es argentino": sale de la lista y no vuelve. */
    public static function confirmar(array $ids, $userId = null): int
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (!$ids || !Schema::hasTable(self::TABLA_REVISADAS)) {
            return 0;
        }

        $filas = [];
        foreach ($ids as $id) {
            $filas[] = ['persona_id' => $id, 'user_id' => $userId, 'created_at' => now()];
        }

        return DB::table(self::TABLA_REVISADAS)->insertOrIgnore($filas);
    }

    /**
     * Las cuatro formas de "estuvo en un club": plantel o partido, como
     * jugador o como DT. Más la del árbitro, que no tiene club.
     */
    private static function fuentes(): array
    {
        static $validas = null;
        if ($validas !== null) {
            return $validas;
        }

        $todas = [
            ['tabla' => 'jugadors', 'pivote' => 'plantilla_jugadors', 'fk' => 'jugador_id', 'via' => 'plantilla', 'campo' => 'plantilla_id'],
            ['tabla' => 'jugadors', 'pivote' => 'alineacions',        'fk' => 'jugador_id', 'via' => 'partido',   'campo' => 'equipo_id'],
            ['tabla' => 'tecnicos', 'pivote' => 'plantilla_tecnicos', 'fk' => 'tecnico_id', 'via' => 'plantilla', 'campo' => 'plantilla_id'],
            ['tabla' => 'tecnicos', 'pivote' => 'partido_tecnicos',   'fk' => 'tecnico_id', 'via' => 'partido',   'campo' => 'equipo_id'],
            ['tabla' => 'arbitros', 'pivote' => 'partido_arbitros',   'fk' => 'arbitro_id', 'via' => 'arbitro',   'campo' => 'partido_id'],
        ];

        // No todas existen en producción (plantilla_tecnicos no está, 2026-12-09):
        // una tabla que falta hacía caer la pantalla entera con un 500. Mismo
        // criterio que RegistrosPersonas::traer(): lo que no está, no se consulta.
        $validas = [];
        foreach ($todas as $f) {
            if (Schema::hasTable($f['tabla']) && Schema::hasColumn($f['tabla'], 'persona_id')
                && Schema::hasTable($f['pivote']) && Schema::hasColumn($f['pivote'], $f['fk'])
                && Schema::hasColumn($f['pivote'], $f['campo'])) {
                $validas[] = $f;
            }
        }

        return $validas;
    }

    /**
     * Subconsulta correlacionada con `p` (personas). Con $soloArgentina, además
     * exige que el club (o, para el árbitro, alguno de los dos clubes del
     * partido) sea argentino.
     */
    private static function registros($s, array $f, bool $soloArgentina): void
    {
        $s->select(DB::raw(1))
          ->from($f['tabla'] . ' as rol')
          ->join($f['pivote'] . ' as pv', 'pv.' . $f['fk'], '=', 'rol.id')
          ->whereColumn('rol.persona_id', 'p.id');

        if (!$soloArgentina) {
            return;
        }

        if ($f['via'] === 'plantilla') {
            $s->join('plantillas as pl', 'pl.id', '=', 'pv.plantilla_id')
              ->join('equipos as e', 'e.id', '=', 'pl.equipo_id')
              ->where('e.pais', self::PAIS);
        } elseif ($f['via'] === 'partido') {
            $s->join('equipos as e', 'e.id', '=', 'pv.equipo_id')
              ->where('e.pais', self::PAIS);
        } else { // árbitro
            $s->join('partidos as pa', 'pa.id', '=', 'pv.partido_id')
              ->where(function ($w) {
                  $w->whereExists(function ($e) {
                      $e->select(DB::raw(1))->from('equipos as el')
                        ->whereColumn('el.id', 'pa.equipol_id')->where('el.pais', self::PAIS);
                  })->orWhereExists(function ($e) {
                      $e->select(DB::raw(1))->from('equipos as ev')
                        ->whereColumn('ev.id', 'pa.equipov_id')->where('ev.pais', self::PAIS);
                  });
              });
        }
    }
}

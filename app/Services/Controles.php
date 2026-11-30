<?php

namespace App\Services;

use App\Incidencia;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Controles de carga de partidos.
 *
 * Antes había siete pantallas (alineaciones, goles, tarjetas, cambios,
 * árbitros, técnicos, penales) y cada una repetía el mismo SELECT con los
 * mismos cinco JOIN, entre dos y cuatro veces. Al abrir una pantalla se
 * ejecutaban TODAS las consultas de sus pestañas aunque solo se mirara una, y
 * como los paginadores compartían el parámetro `page`, pasar a la página 2 de
 * una pestaña movía también a las otras.
 *
 * Acá está todo eso en un solo lugar:
 *
 *   - `base()` arma el FROM + JOIN + filtros una sola vez;
 *   - cada chequeo es un método que solo agrega su condición;
 *   - la pantalla ejecuta ÚNICAMENTE la consulta del chequeo que se está
 *     mirando (el resto son links);
 *   - los totales de cada chequeo se calculan aparte, por AJAX, y quedan
 *     cacheados 15 minutos.
 *
 * Para agregar un control nuevo alcanza con sumar una entrada en
 * `definiciones()` y el método que arma su condición.
 */
class Controles
{
    /** Filas por página en todas las pantallas de control. */
    public const POR_PAGINA = 25;

    /** Cuánto vive el total cacheado de un chequeo, en segundos. */
    private const TTL_CONTEO = 900;

    /**
     * Cuántos días se le perdonan a un partido antes de marcarlo "sin
     * resultado". El de anoche no es un error todavía: TM tarda en publicar y
     * el importador se corre cuando se corre.
     */
    private const DIAS_GRACIA = 1;

    /**
     * Los totales se invalidan subiendo este número, no borrando clave por
     * clave: el driver de cache es `file` y no soporta tags.
     */
    private const CLAVE_VERSION = 'controles.version';

    /**
     * Los controles caros (de 5 a 45 segundos cada uno medidos el 26/09/2026,
     * y crecen con cada partido cargado). Su total NO se calcula solo al
     * abrir el panel: se muestra el que está en cache y, si no hay, un
     * "calcular" que lo pide a mano. Antes el menú los esperaba en fila y el
     * costado tardaba minuto y medio en completarse.
     */
    public const PESADOS = [
        'partidos.sin_resultado',
        'partidos.penales_sumados',
        'penales.faltantes',
        'penales.mal_cargados',
    ];

    /** La ficha del partido en Transfermarkt, para pegarle el gameId atrás. */
    public const TM_PARTIDO = 'https://www.transfermarkt.com/spielbericht/index/spielbericht/';

    /**
     * El fixture de un club en una temporada: TM_CLUB_TEMPORADA . id . '/saison_id/' . temporada
     *
     * Lista los partidos de esa temporada agrupados por competencia, y de los
     * links de esa página salen los dos datos que la API necesita y no se
     * pueden adivinar: el id de competencia (`wettbewerb/<ID>`) y el seasonId
     * (`saison_id=<N>`). El primer segmento de la ruta es el nombre del club y
     * TM lo ignora: con un guion alcanza (verificado sep-2026).
     */
    public const TM_CLUB_TEMPORADA = 'https://www.transfermarkt.com/-/spielplandatum/verein/';

    /** Los tres roles que tiene que tener sí o sí una terna arbitral. */
    public const ROLES_TERNA = [
        'Principal' => 'Principal',
        'Linea 1'   => 'Línea 1',
        'Linea 2'   => 'Línea 2',
    ];

    /**
     * El catálogo de chequeos, agrupado como se muestra en el panel.
     *
     * Cada chequeo declara:
     *   titulo   - el nombre corto que va en el menú;
     *   ayuda    - qué detecta, en una línea, para no tener que leer el SQL;
     *   jugador  - si la fila es un jugador dentro del partido o el partido solo;
     *   detalle  - partial opcional de `controles/detalles/` con datos extra;
     *   acciones - botones de la fila (las claves las resuelve `_acciones`);
     *   metodo   - el método de esta clase que arma la consulta.
     */
    public function definiciones(): array
    {
        return [
            'Alineaciones' => [
                'alineaciones.faltan' => [
                    'titulo'   => 'Once incompleto',
                    'ayuda'    => 'Los dos equipos tienen alineación cargada pero alguno no llega a los 11 titulares.',
                    'jugador'  => false,
                    'detalle'  => 'titulares',
                    'acciones' => ['alineaciones', 'incidencia'],
                    'sin_datos' => true, // el error puede venir del origen: ver motivoSinDatos()
                    'metodo'   => 'alineacionesFaltan',
                ],
                'alineaciones.sin_jugadores' => [
                    'titulo'   => 'Sin jugadores',
                    'ayuda'    => 'A alguno de los dos equipos no se le cargó ningún titular. Incluye el partido con media alineación.',
                    'jugador'  => false,
                    'detalle'  => 'titulares',
                    'acciones' => ['alineaciones', 'incidencia'],
                    'sin_datos' => true, // el error puede venir del origen: ver motivoSinDatos()
                    'metodo'   => 'alineacionesSinJugadores',
                ],
            ],

            'Goles' => [
                'goles.sin_jugar' => [
                    'titulo'   => 'Goleador que no jugó',
                    'ayuda'    => 'El goleador no figura como titular ni entró desde el banco en ese partido.',
                    'jugador'  => true,
                    'acciones' => ['alineaciones', 'goles', 'cambios', 'incidencia'],
                    'sin_datos' => true, // el error puede venir del origen: ver motivoSinDatos()
                    'metodo'   => 'golesSinJugar',
                ],
                'goles.repetidos' => [
                    'titulo'   => 'Goles repetidos',
                    'ayuda'    => 'El mismo jugador con más de un gol en el mismo minuto: casi siempre es carga duplicada. Los goles sin minuto no se comparan (un duplicado ahí lo marca «No coinciden con el resultado»).',
                    'jugador'  => true,
                    'detalle'  => 'cantidad',
                    'acciones' => ['goles', 'incidencia'],
                    'metodo'   => 'golesRepetidos',
                ],
                'goles.diferencia' => [
                    'titulo'   => 'No coinciden con el resultado',
                    'ayuda'    => 'La cantidad de goles cargados no da el resultado del partido. Solo mira partidos con alineación cargada.',
                    'jugador'  => false,
                    'detalle'  => 'goles',
                    'acciones' => ['goles', 'incidencia'],
                    'sin_datos' => true, // el error puede venir del origen: ver motivoSinDatos()
                    'metodo'   => 'golesDiferencia',
                ],
                'goles.por_equipo' => [
                    'titulo'   => 'Reparto por equipo',
                    'ayuda'    => 'El total de goles da bien pero el reparto entre los dos equipos no: el gol quedó cargado del lado equivocado.',
                    'jugador'  => false,
                    'detalle'  => 'goles_equipo',
                    'acciones' => ['goles', 'alineaciones', 'incidencia'],
                    'sin_datos' => true, // el error puede venir del origen: ver motivoSinDatos()
                    'metodo'   => 'golesPorEquipo',
                ],
            ],

            'Tarjetas' => [
                'tarjetas.sin_jugar' => [
                    'titulo'   => 'Amonestado que no jugó',
                    'ayuda'    => 'La tarjeta es de un jugador que no figura en la alineación de ese partido.',
                    'jugador'  => true,
                    'acciones' => ['alineaciones', 'tarjetas', 'incidencia'],
                    'sin_datos' => true, // el error puede venir del origen: ver motivoSinDatos()
                    'metodo'   => 'tarjetasSinJugar',
                ],
                'tarjetas.repetidas' => [
                    'titulo'   => 'Tarjetas repetidas',
                    'ayuda'    => 'El mismo jugador con la misma tarjeta más de una vez en el partido.',
                    'jugador'  => true,
                    'detalle'  => 'cantidad',
                    'acciones' => ['tarjetas', 'incidencia'],
                    'metodo'   => 'tarjetasRepetidas',
                ],
            ],

            'Cambios' => [
                'cambios.sin_jugar' => [
                    'titulo'   => 'Cambio de alguien que no jugó',
                    'ayuda'    => 'El cambio es de un jugador que no figura en la alineación de ese partido.',
                    'jugador'  => true,
                    'acciones' => ['alineaciones', 'cambios', 'incidencia'],
                    'sin_datos' => true, // el error puede venir del origen: ver motivoSinDatos()
                    'metodo'   => 'cambiosSinJugar',
                ],
                'cambios.repetidos' => [
                    'titulo'   => 'Cambios repetidos',
                    'ayuda'    => 'El mismo jugador entra (o sale) más de una vez en el mismo partido.',
                    'jugador'  => true,
                    'detalle'  => 'cantidad',
                    'acciones' => ['cambios', 'incidencia'],
                    'metodo'   => 'cambiosRepetidos',
                ],
                // Los dos controles de abajo eran UNO solo hasta el 17/09/2026
                // ('<>' en el HAVING). Ver cambiosDescalzados(): una dirección
                // es error seguro y la otra casi siempre es dato bueno, así que
                // mezclados los legítimos tapaban a los que hay que arreglar.
                'cambios.impares' => [
                    'titulo'   => 'Entra sin salir',
                    'ayuda'    => 'Minutos donde entran más de los que salen: falta la fila del que salió. Nadie entra solo, así que acá siempre hay algo para arreglar.',
                    'jugador'  => false,
                    'detalle'  => 'minutos',
                    'acciones' => ['cambios', 'incidencia'],
                    'sin_datos' => true, // el error puede venir del origen: ver motivoSinDatos()
                    'metodo'   => 'cambiosImpares',
                    // Botón de la pasada gratis: une las parejas que se parten
                    // por el descuento (90+4 contra 94, 90 contra 90+2) sin
                    // gastar una llamada. Ver App\Services\CambiosPareja.
                    'unir_cambios' => true,
                ],
                'cambios.sale_solo' => [
                    'titulo'   => 'Sale sin entrar',
                    'ayuda'    => 'Minutos donde sale alguien y no entra nadie. Suele ser dato bueno: una salida sin reemplazo con los cambios agotados. Mirarlo en TM antes de tocar nada. Sólo partidos con los dos equipos completos (11 titulares cada uno).',
                    'jugador'  => false,
                    'detalle'  => 'minutos',
                    'acciones' => ['cambios', 'incidencia'],
                    'sin_datos' => true, // acá el botón dice "Salida sin reemplazo": ver motivoSinDatos()
                    'metodo'   => 'cambiosSaleSolo',
                    // Una pareja partida por el descuento deja un minuto de cada
                    // lado, así que el partido aparece en los dos controles y el
                    // botón tiene que estar en los dos.
                    'unir_cambios' => true,
                ],
                'cambios.titulares_entran' => [
                    'titulo'   => 'Titular que entra',
                    'ayuda'    => 'Un jugador figura como titular y además tiene un "Entra" en los cambios. Si salió antes y vuelve a entrar, suele ser una reanudación: se marca con la incidencia "Reanudación".',
                    'jugador'  => true,
                    'acciones' => ['alineaciones', 'cambios', 'incidencia'],
                    'metodo'   => 'cambiosTitularesQueEntran',
                ],
            ],

            'Árbitros' => [
                'arbitros.terna' => [
                    'titulo'   => 'Terna incompleta',
                    'ayuda'    => 'Falta el principal, el línea 1 o el línea 2. La columna "Falta" dice cuál.',
                    'jugador'  => false,
                    'detalle'  => 'terna',
                    'acciones' => ['jueces', 'incidencia'],
                    'sin_datos' => true, // el error puede venir del origen: ver motivoSinDatos()
                    'metodo'   => 'arbitrosTerna',
                    'roles'    => true, // habilita el filtro por rol faltante
                ],
                'arbitros.repetidos' => [
                    'titulo'   => 'Rol repetido',
                    'ayuda'    => 'El mismo rol cargado dos veces en el partido (dos principales, dos línea 1, etc.).',
                    'jugador'  => false,
                    'detalle'  => 'roles',
                    'acciones' => ['jueces', 'incidencia'],
                    'metodo'   => 'arbitrosRepetidos',
                ],
            ],

            'Técnicos' => [
                'tecnicos.faltan' => [
                    'titulo'   => 'Sin técnico',
                    'ayuda'    => 'Falta el DT de alguno de los dos equipos en un partido que sí tiene alineación.',
                    'jugador'  => false,
                    'detalle'  => 'tecnicos',
                    'acciones' => ['alineaciones', 'incidencia'],
                    'sin_datos' => true, // el error puede venir del origen: ver motivoSinDatos()
                    'metodo'   => 'tecnicosFaltan',
                ],
            ],

            'Partidos' => [
                'partidos.sin_equipo' => [
                    'titulo'   => 'Sin uno de los equipos',
                    'ayuda'    => 'El partido quedó cargado con un equipo vacío, o apuntando a un equipo que se borró. Es el «Base: #0 vs #429» de la tanda de detalles, y mientras esté así el partido no aparece en ningún otro control.',
                    'jugador'  => false,
                    'detalle'  => 'equipo_vacio',
                    'acciones' => ['incidencia'],
                    'metodo'   => 'partidosSinEquipo',
                ],
                'partidos.sin_resultado' => [
                    'titulo'   => 'Sin resultado',
                    'ayuda'    => 'El día del partido ya pasó y sigue sin marcador cargado. Es el agujero '
                        . 'típico del fixture: la fecha entró entera con sus días y el resultado nunca se '
                        . 'cargó. Ojo con el postergado: si el partido se movió y el día quedó viejo, lo que '
                        . 'hay que corregir es la fecha, no el resultado.',
                    'jugador'  => false,
                    'detalle'  => 'sin_resultado',
                    'acciones' => ['resultado', 'marcador_vacio', 'incidencia'],
                    'sin_datos' => true, // acá el botón dice "No se jugó": ver motivoSinDatos()
                    'metodo'   => 'partidosSinResultado',
                    // Muestra el link a la pasada gratis del importador, que
                    // completa marcadores desde el fixture ya guardado.
                    'marcadores_staging' => true,
                ],
            ],

            'Penales' => [
                'partidos.penales_sumados' => [
                    'titulo'   => 'Marcador con la tanda sumada',
                    'ayuda'    => 'Partidos que entraron por el motor DT y cuyo payload de Transfermarkt dice '
                        . '«gameState: penalty_shootout». En esos, el goalsTotal de TM viene con los penales '
                        . 'SUMADOS: la final de la Champions 2015/16 quedó cargada 6:4 en vez de 1:1 con tanda 5-3. '
                        . 'Sólo aparecen los de grupos marcados como definición por penales. Se arreglan de a uno '
                        . 'con «Marcador»: baja el detalle del partido, que sí trae la tanda, y la separa.',
                    'jugador'  => false,
                    'detalle'  => 'penales_sumados',
                    'acciones' => ['marcador', 'goles', 'penales', 'incidencia'],
                    'metodo'   => 'partidosPenalesSumados',
                ],
                'penales.faltantes' => [
                    'titulo'    => 'Penales sin cargar',
                    'ayuda'     => 'Goles de penal que todavía no tienen su registro de penal convertido con el arquero que lo recibió.',
                    'jugador'   => true,
                    'columna_jugador' => 'Ejecutor',
                    'detalle'   => 'penal_faltante',
                    'acciones'  => ['penales', 'goles', 'incidencia'],
                    'sin_datos' => true, // el arquero falta en el origen: ver motivoSinDatos()
                    'metodo'    => 'penalesFaltantes',
                    'aplicar'   => true,
                ],
                'penales.mal_cargados' => [
                    'titulo'    => 'Arquero equivocado',
                    'ayuda'     => 'Penales convertidos donde el arquero cargado no es el que estaba en cancha en ese minuto.',
                    'jugador'   => false,
                    'detalle'   => 'penal_mal',
                    'acciones'  => ['penales', 'incidencia'],
                    'metodo'    => 'penalesMalCargados',
                ],
                'penales.sin_confirmar' => [
                    'titulo'    => 'Penales sin confirmar',
                    'ayuda'     => 'Penales fallados que Transfermarkt no dijo si fueron atajados o afuera: entraron '
                        . 'como «Errado» por defecto. Pasa sobre todo con los partidos recién jugados (TM completa '
                        . 'el motivo días después). «Penales TM» vuelve a preguntar y reescribe SÓLO los penales '
                        . 'fallados del partido; si TM ya lo sabe, el partido sale de la lista. Si lo corregís a '
                        . 'mano en «Penales», al guardar también sale.',
                    'jugador'   => true,
                    'columna_jugador' => 'Ejecutor',
                    'detalle'   => 'penal_revisar',
                    'acciones'  => ['penales_tm', 'penales', 'incidencia'],
                    'metodo'    => 'penalesSinConfirmar',
                ],
            ],
        ];
    }

    /** Todos los chequeos en un solo nivel, clave => definición (con 'grupo'). */
    public function catalogo(): array
    {
        $plano = [];
        foreach ($this->definiciones() as $grupo => $chequeos) {
            foreach ($chequeos as $clave => $def) {
                $def['grupo'] = $grupo;
                $def['clave'] = $clave;
                $plano[$clave] = $def;
            }
        }

        return $plano;
    }

    public function definicion(string $clave): ?array
    {
        return $this->catalogo()[$clave] ?? null;
    }

    /** El chequeo que se abre si la URL no pide ninguno. */
    public function primeraClave(): string
    {
        return array_key_first($this->catalogo());
    }

    /**
     * Devuelve el query builder del chequeo, ya ordenado y listo para paginar.
     * Los chequeos de penales no pasan por acá: los resuelve ControlPenales.
     */
    public function consulta(string $clave, array $filtros = [])
    {
        $def = $this->definicion($clave);

        if (!$def || !method_exists($this, $def['metodo'])) {
            return null;
        }

        return $this->{$def['metodo']}($filtros);
    }

    /**
     * Total de un chequeo. Es lo caro de la pantalla, así que va cacheado y se
     * pide por AJAX: la tabla se ve enseguida y los números van llegando.
     */
    public function contar(string $clave, array $filtros = []): int
    {
        return (int) Cache::remember($this->llaveConteo($clave, $filtros), self::TTL_CONTEO, function () use ($clave, $filtros) {
            if ($clave === 'penales.faltantes') {
                return app(ControlPenales::class)->contarFaltantes($filtros);
            }
            if ($clave === 'penales.mal_cargados') {
                return app(ControlPenales::class)->malCargados($filtros)->count();
            }

            $consulta = $this->consulta($clave, $filtros);
            if (!$consulta) {
                return 0;
            }

            // Contar con el ORDER BY puesto obliga a MySQL a ordenar de gusto.
            $consulta->orders = null;

            return $consulta->count();
        });
    }

    /** El total si ya está en cache; null si habría que calcularlo. */
    public function conteoCacheado(string $clave, array $filtros = []): ?int
    {
        $total = Cache::get($this->llaveConteo($clave, $filtros));

        return $total === null ? null : (int) $total;
    }

    /**
     * Versión de los datos de UN chequeo: la global (que sube con
     * "Recalcular totales") más la propia (que sube cuando se toca algo desde
     * ese control). ControlPenales la usa también para su lista cacheada.
     */
    public function versionDe(string $clave): string
    {
        return (int) Cache::get(self::CLAVE_VERSION, 1).'-'.(int) Cache::get(self::CLAVE_VERSION.'.'.$clave, 1);
    }

    private function llaveConteo(string $clave, array $filtros): string
    {
        return 'controles.'.$this->versionDe($clave).'.'.$clave.'.'.md5(json_encode($filtros));
    }

    /** Tira a la basura todos los totales cacheados. */
    public function invalidarConteos(): void
    {
        Cache::forever(self::CLAVE_VERSION, ((int) Cache::get(self::CLAVE_VERSION, 1)) + 1);
    }

    /**
     * Tira sólo el total del chequeo desde el que se tocó algo.
     *
     * Una incidencia o un rehacer también pueden mover los totales de otros
     * controles, pero esos se ponen al día solos cuando vence su cache
     * (TTL_CONTEO) o con "Recalcular totales". Tirar los 25 por cada clic
     * obligaba a recalcularlos todos, pesados incluidos.
     */
    public function invalidarConteo(?string $clave): void
    {
        if (!$clave || !$this->definicion($clave)) {
            $this->invalidarConteos();
            return;
        }

        $llave = self::CLAVE_VERSION.'.'.$clave;
        Cache::forever($llave, ((int) Cache::get($llave, 1)) + 1);
    }

    /** Años disponibles para el filtro. */
    public function anios(): array
    {
        return DB::table('torneos')->select('year')->distinct()->orderByDesc('year')->pluck('year')->all();
    }

    /** Torneos para el filtro, opcionalmente los de un año. */
    public function torneos($year = null): array
    {
        return DB::table('torneos')
            ->when($year, function ($q) use ($year) {
                return $q->where('year', $year);
            })
            ->orderByDesc('year')
            ->orderBy('nombre')
            ->get(['id', 'nombre', 'year'])
            ->mapWithKeys(function ($t) {
                return [$t->id => $t->nombre.' '.$t->year];
            })
            ->all();
    }

    /**
     * Normaliza los filtros de la pantalla.
     *
     * Va por `input()` y no por `query()` a proposito: los mismos filtros
     * viajan por querystring cuando se navega y por POST cuando se aprieta
     * "Crear los penales faltantes" o "Recalcular totales".
     */
    public function filtrosDesde($request): array
    {
        return [
            'year'   => $request->input('year') ?: null,
            'torneo' => $request->input('torneo') ?: null,
            'q'      => trim((string) $request->input('q')) ?: null,
            'rol'    => in_array($request->input('rol'), array_keys(self::ROLES_TERNA), true)
                ? $request->input('rol')
                : null,
        ];
    }

    /**
     * Le pega a cada fila el gameId de Transfermarkt del partido.
     *
     * Con eso la tabla puede ofrecer dos cosas que antes había que ir a buscar
     * a mano: el link a la ficha del partido en TM, y rehacerle el detalle
     * (alineación, goles, tarjetas, cambios, árbitros) desde el importador.
     *
     * Va una sola consulta por página, no una por fila: `import_partidos` no
     * tiene índice por `partido_id`, así que una subconsulta correlacionada en
     * el SELECT saldría carísima.
     */
    public function agregarTransfermarkt($filas)
    {
        $filas = collect($filas);

        // El id de livefutbol, si ya se buscó alguna vez (botón "LF").
        $lf = LivefutbolPartido::guardados($filas->pluck('id')->unique()->values()->all());
        foreach ($filas as $fila) {
            $fila->tm_game_id  = null;
            $fila->lf_match_id = $lf[$fila->id] ?? null;
        }

        if ($filas->isEmpty() || !$this->hayStagingDeImport()) {
            return $filas;
        }

        $mapa = DB::table('import_partidos')
            ->whereIn('partido_id', $filas->pluck('id')->unique()->values()->all())
            ->whereNotNull('external_id')
            ->where('external_id', '!=', '')
            ->orderBy('id') // si hay varias filas del mismo partido, gana la última
            ->pluck('external_id', 'partido_id')
            ->all();

        foreach ($filas as $fila) {
            $fila->tm_game_id = $mapa[$fila->id] ?? null;
        }

        return $filas;
    }

    /**
     * ¿Existe el staging del importador? En una base que todavía no corrió esa
     * migración, los controles tienen que seguir andando igual.
     */
    private function hayStagingDeImport(): bool
    {
        static $existe = null;

        if ($existe === null) {
            $existe = Schema::hasTable('import_partidos');
        }

        return $existe;
    }

    /**
     * Qué dice el botón "no se puede arreglar" y qué texto deja en la
     * incidencia, según el control desde el que se apretó.
     *
     * El agujero casi nunca es "el partido entero": es una parte, y cuál es
     * depende del control que estás mirando. En "Terna incompleta" lo que
     * falta es algún asistente —la ficha de TM no trae la terna entera— y
     * escribir "no publica el detalle completo" ahí es mentira a medias, que
     * dentro de dos años no le va a explicar nada a nadie.
     *
     * La clave llega por POST desde la fila, así que se valida contra este
     * mapa: cualquier cosa que no esté acá cae en el texto genérico.
     *
     * REGLA: el 'texto' se ve en el sitio público (pestaña Incidencias del
     * detalle del partido). **Nunca nombrar a Transfermarkt ni a TM ahí.**
     * El 'boton' sí puede decir TM: sólo lo ve el admin.
     * 'texto_en' es la misma observación en inglés: se guarda en
     * `incidencias.observaciones_en` y es la que ve el sitio en /en.
     */
    public function motivoSinDatos($clave): array
    {
        $motivos = [
            'arbitros.terna' => [
                'boton' => 'Terna incompleta en TM',
                'texto' => 'Terna incompleta: no hay registro de la terna arbitral completa de este partido (falta algún asistente).',
                'texto_en' => 'Incomplete refereeing team: there is no record of the full refereeing team for this match (an assistant is missing).',
            ],
            'alineaciones.sin_jugadores' => [
                'boton' => 'Sin datos en TM',
                'texto' => 'No hay registro de la alineación de alguno de los dos equipos.',
                'texto_en' => 'There is no record of the line-up of one of the two teams.',
            ],
            'alineaciones.faltan' => [
                'boton' => 'Sin datos en TM',
                'texto' => 'La alineación registrada para este partido está incompleta.',
                'texto_en' => 'The line-up recorded for this match is incomplete.',
            ],
            'tecnicos.faltan' => [
                'boton' => 'Sin técnico en TM',
                'texto' => 'No hay registro del técnico de alguno de los dos equipos en este partido.',
                'texto_en' => 'There is no record of the manager of one of the two teams in this match.',
            ],
            'goles.diferencia' => [
                'boton' => 'Sin datos en TM',
                'texto' => 'No hay registro de todos los goles del partido: el detalle no da el resultado.',
                'texto_en' => 'Not all goals of this match are recorded: the details do not add up to the final score.',
            ],
            'goles.por_equipo' => [
                'boton' => 'Sin datos en TM',
                'texto' => 'No hay registro de qué equipo convirtió cada gol de este partido.',
                'texto_en' => 'There is no record of which team scored each goal in this match.',
            ],
            'goles.sin_jugar' => [
                'boton' => 'Sin datos en TM',
                'texto' => 'El goleador no figura en la alineación registrada para este partido.',
                'texto_en' => 'The goalscorer does not appear in the line-up recorded for this match.',
            ],
            'tarjetas.sin_jugar' => [
                'boton' => 'Sin datos en TM',
                'texto' => 'El amonestado no figura en la alineación registrada para este partido.',
                'texto_en' => 'The booked player does not appear in the line-up recorded for this match.',
            ],
            'cambios.sin_jugar' => [
                'boton' => 'Sin datos en TM',
                'texto' => 'El jugador del cambio no figura en la alineación registrada para este partido.',
                'texto_en' => 'The substituted player does not appear in the line-up recorded for this match.',
            ],
            'cambios.impares' => [
                'boton' => 'Sin datos en TM',
                'texto' => 'No hay registro de quién salió en ese cambio: figura el que entra y no su contraparte.',
                'texto_en' => 'There is no record of who went off in that substitution: the player coming on is listed, but not the one replaced.',
            ],
            // Acá el dato NO falta: TM lo publica bien y nosotros lo guardamos
            // bien. El que se equivoca es el control, que cuenta cuántos entran
            // contra cuántos salen. Por eso el botón no dice "sin datos" —
            // dentro de dos años esa observación mentiría.
            'cambios.sale_solo' => [
                'boton' => 'Salida sin reemplazo',
                'texto' => 'Salida sin reemplazo: el jugador sale y no entra nadie (con los cambios agotados). El dato está bien cargado; el control lo marca porque compara cuántos entran contra cuántos salen.',
                'texto_en' => 'Departure without replacement: the player goes off and nobody comes on (with all substitutions used). The data is correct; the check flags it because it compares how many players come on against how many go off.',
            ],
            // Tampoco es "sin datos": lo más probable es que el partido no se
            // haya jugado (postergado, suspendido, anulado). Escribir "TM no
            // publica el detalle" sería mentira, y dentro de dos años esa
            // observación no le iba a explicar nada a nadie.
            // El gol de penal está, pero en la alineación del rival falta el
            // arquero (Gimnástica Segoviana-Sevilla 2006/07: TM no publica
            // ningún arquero de la Segoviana), así que no hay a quién
            // cargarle el penal recibido.
            'penales.faltantes' => [
                'boton' => 'Sin arquero en TM',
                'texto' => 'No hay registro del arquero que recibió el penal: la alineación registrada de su equipo está incompleta.',
                'texto_en' => 'There is no record of the goalkeeper who faced the penalty: the line-up recorded for his team is incomplete.',
            ],
            'partidos.sin_resultado' => [
                'boton' => 'No se jugó',
                'texto' => 'Sin resultado a propósito: el partido no se disputó (postergado, suspendido o '
                    . 'anulado) o no hay ninguna fuente que publique el marcador.',
                'texto_en' => 'No result on purpose: the match was not played (postponed, suspended or annulled) or no source publishes the score.',
            ],
        ];

        // El tipo de la incidencia es la clave del control: así la incidencia
        // tapa ESE control y no todos (ver `sinIncidencia()`). Dos excepciones:
        // "No se jugó" es un hecho del partido, no un dato que falta, y el
        // genérico es el partido entero sin detalle.
        if (isset($motivos[$clave])) {
            $m = $motivos[$clave];
            $m['tipo'] = $clave === 'partidos.sin_resultado' ? 'no_jugado' : $clave;
            $m['control'] = $clave;
            return $m;
        }

        return [
            'boton' => 'Sin datos en TM',
            'texto' => 'No hay registro del detalle completo de este partido.',
            'texto_en' => 'There is no record of the full details of this match.',
            'tipo' => 'sin_detalle',
            'control' => (string) $clave,
        ];
    }

    /** Cuántos árbitros hay cargados de cada rol; sirve para leer la terna. */
    public function resumenRoles(): array
    {
        return DB::table('partido_arbitros')
            ->select('tipo', DB::raw('COUNT(*) as total'))
            ->groupBy('tipo')
            ->orderByDesc('total')
            ->pluck('total', 'tipo')
            ->all();
    }

    // ------------------------------------------------------------------
    // Armado de la consulta base
    // ------------------------------------------------------------------

    /**
     * El FROM + los cinco JOIN + los filtros de la barra superior.
     *
     * $origen permite arrancar desde otra tabla (gols, tarjetas, cambios) o
     * desde una derivada, en vez de arrancar desde partidos:
     *   ['tabla' => 'gols', 'partido' => 'gols.partido_id']
     *   ['raw' => 'SELECT ...', 'alias' => 't1', 'partido' => 't1.partido_id']
     *
     * Los dos últimos parámetros son para el grupo "Partidos", que mira lo que
     * al partido le falta antes de tener detalle:
     *   $equiposOpcionales - LEFT JOIN de equipos, para ver al que quedó sin uno;
     *   $soloJugados       - en false, entran también los que no tienen marcador.
     */
    public function base(array $filtros, array $origen = null, bool $equiposOpcionales = false, bool $soloJugados = true)
    {
        if ($origen === null) {
            $q = DB::table('partidos');
        } elseif (isset($origen['raw'])) {
            $alias = $origen['alias'];
            $q = DB::table(DB::raw('('.$origen['raw'].') as '.$alias))
                ->join('partidos', $origen['partido'], '=', 'partidos.id');
        } else {
            $q = DB::table($origen['tabla'])
                ->join('partidos', $origen['partido'], '=', 'partidos.id');
        }

        // Los equipos van por INNER JOIN, y eso tiene una consecuencia que no
        // se ve: un partido cargado SIN uno de los dos equipos —`equipol_id`
        // en 0, o apuntando a un equipo que se borró— no aparece en NINGÚN
        // control. Es invisible para todo el panel, justo el partido que más
        // roto está. Por eso el chequeo `partidos.sin_equipo` pide
        // `$equiposOpcionales` y mira con LEFT JOIN.
        if ($equiposOpcionales) {
            $q->leftJoin('equipos as el', 'partidos.equipol_id', '=', 'el.id')
                ->leftJoin('equipos as ev', 'partidos.equipov_id', '=', 'ev.id');
        } else {
            $q->join('equipos as el', 'partidos.equipol_id', '=', 'el.id')
                ->join('equipos as ev', 'partidos.equipov_id', '=', 'ev.id');
        }

        $q->join('fechas as fecha', 'partidos.fecha_id', '=', 'fecha.id')
            ->join('grupos as grupo', 'fecha.grupo_id', '=', 'grupo.id')
            ->join('torneos as torneo', 'grupo.torneo_id', '=', 'torneo.id');

        // Todos los controles miran partidos JUGADOS: sin resultado no hay con
        // qué comparar lo cargado, y los partidos futuros del fixture
        // inundarían cualquier lista. Los dos chequeos del grupo "Partidos" son
        // la excepción y lo piden explícito con `$soloJugados = false`: uno
        // busca al que le falta un equipo (puede no haberse jugado todavía) y
        // el otro busca justamente a los que NO tienen marcador.
        //
        // Hasta el 20/09/2026 este filtro colgaba de `$equiposOpcionales`, que
        // es otra cosa: el primero que necesitó las dos por separado —INNER
        // JOIN de equipos y sin filtro de jugado— se encontró con que no se
        // podían pedir sueltas.
        if ($soloJugados) {
            $q->whereNotNull('partidos.golesl')->whereNotNull('partidos.golesv');
        }

        // Filtrar por un partido puntual no lo usa la pantalla: lo usa el
        // importador de detalle, que después de rehacer un partido crea los
        // penales que le faltan a ESE partido y nada más.
        if (!empty($filtros['partido'])) {
            $q->where('partidos.id', (int) $filtros['partido']);
        }

        if (!empty($filtros['year'])) {
            $q->where('torneo.year', $filtros['year']);
        }

        if (!empty($filtros['torneo'])) {
            $q->where('torneo.id', $filtros['torneo']);
        }

        if (!empty($filtros['q'])) {
            $texto = '%'.$filtros['q'].'%';
            $q->where(function ($w) use ($texto) {
                $w->where('el.nombre', 'like', $texto)
                    ->orWhere('ev.nombre', 'like', $texto)
                    ->orWhere('torneo.nombre', 'like', $texto);
            });
        }

        return $q;
    }

    /** Las columnas que muestra la tabla, iguales para todos los chequeos. */
    public function columnas(): array
    {
        return [
            'partidos.id',
            'partidos.dia',
            'partidos.golesl',
            'partidos.golesv',
            'partidos.penalesl',
            'partidos.penalesv',
            'partidos.equipol_id',
            'partidos.equipov_id',
            'fecha.id as fecha_id',
            'fecha.numero as fecha',
            'torneo.id as torneo_id',
            'torneo.nombre as torneo',
            'torneo.year as year',
            'el.nombre as equipo_local_nombre',
            'ev.nombre as equipo_visitante_nombre',
            'el.escudo as equipo_local_escudo',
            'ev.escudo as equipo_visitante_escudo',
        ];
    }

    /** Agrega el jugador de la fila a partir de la tabla que la origina. */
    public function conJugador($q, string $columnaJugador)
    {
        return $q->join('jugadors', $columnaJugador, '=', 'jugadors.id')
            ->join('personas', 'jugadors.persona_id', '=', 'personas.id')
            ->addSelect([
                'personas.nombre as jugador_nombre',
                'personas.apellido as jugador_apellido',
                'personas.foto as jugador_foto',
            ]);
    }

    /** Orden común: lo más nuevo primero. */
    public function ordenar($q)
    {
        return $q->orderByDesc('torneo.year')
            ->orderBy('torneo.nombre')
            ->orderBy('fecha.numero')
            ->orderBy('partidos.dia');
    }

    /**
     * Una incidencia es la forma de marcar "este partido es una excepción".
     *
     * Hasta el 24/10/2026 CUALQUIER incidencia sacaba al partido de TODOS los
     * controles, y como el botón "no se puede arreglar" no agregaba una
     * segunda, marcar la terna incompleta escondía también los goles que
     * faltaban (Arsenal-Gimnasia 2009: 1-0 sin goleador, nunca apareció en
     * "Goles"). Más de la mitad de los partidos tenía alguna incidencia, casi
     * todas de terna, así que la mitad de la base no la miraba ningún control.
     *
     * Ahora sólo la tapan las incidencias cuyo tipo explica ESTE control (ver
     * `Incidencia::TAPA`). Las incidencias viejas sin tipo (NULL) siguen
     * tapando todo, hasta que se las clasifique.
     *
     * @param string|array $claves la clave del control (o varias: lo tapa la
     *                             incidencia que explique cualquiera)
     */
    public function sinIncidencia($q, $claves)
    {
        $tipos = Incidencia::tiposQueTapan((array) $claves);

        return $q->whereNotExists(function ($s) use ($tipos) {
            $s->select(DB::raw(1))
                ->from('incidencias')
                ->whereColumn('incidencias.partido_id', 'partidos.id')
                ->where(function ($w) use ($tipos) {
                    $w->whereNull('incidencias.tipo')->orWhereIn('incidencias.tipo', $tipos);
                });
        });
    }

    /**
     * "El partido tiene el detalle cargado": hay alineación de alguno de los
     * dos equipos. Sin esto, los controles marcarían como error los miles de
     * partidos viejos que solo tienen resultado.
     */
    private function conAlineacion($q)
    {
        return $q->whereExists(function ($s) {
            $s->select(DB::raw(1))
                ->from('alineacions')
                ->whereColumn('alineacions.partido_id', 'partidos.id')
                ->whereRaw('(alineacions.equipo_id = partidos.equipol_id OR alineacions.equipo_id = partidos.equipov_id)');
        });
    }

    // ------------------------------------------------------------------
    // Alineaciones
    // ------------------------------------------------------------------

    /**
     * Devuelve un closure que arma el COUNT de titulares de uno de los dos
     * equipos del partido.
     *
     * La gracia es que va correlacionada contra `partidos`: cuando al equipo
     * no se le cargo ni un jugador devuelve 0, no "ninguna fila".
     */
    private function titularesDe()
    {
        return function (string $columnaEquipo) {
            return "(SELECT COUNT(*) FROM alineacions a
                     WHERE a.partido_id = partidos.id
                       AND a.equipo_id = partidos.".$columnaEquipo."
                       AND a.tipo = 'Titular')";
        };
    }

    /**
     * Once incompleto: los dos equipos tienen alineación pero alguno no da 11.
     *
     * La versión anterior salía de un `GROUP BY partido_id, equipo_id HAVING
     * COUNT(*) != 11` sobre `alineacions`. Ese GROUP BY solo ve equipos que
     * TIENEN filas: si a un equipo no se le cargó ningún jugador no arma
     * grupo, nunca da 0, y el partido no aparecía en ningún lado.
     *
     * Es el mismo error que tenía "Goles · No coinciden con el resultado" con
     * su `COUNT(...) GROUP BY partido_id`: hay que contar DESDE el partido,
     * no desde la tabla de detalle.
     *
     * El equipo vacío no es asunto de este control sino de "Sin jugadores":
     * acá se pide que los dos lados tengan algo cargado, así cada partido
     * aparece en uno solo de los dos.
     */
    private function alineacionesFaltan(array $filtros)
    {
        $titulares = $this->titularesDe();
        $local     = $titulares('equipol_id');
        $visitante = $titulares('equipov_id');

        $q = $this->base($filtros)
            ->select($this->columnas())
            ->addSelect([
                DB::raw($local.' as titulares_local'),
                DB::raw($visitante.' as titulares_visitante'),
            ])
            ->whereRaw($local.' > 0')
            ->whereRaw($visitante.' > 0')
            ->whereRaw('('.$local.' != 11 OR '.$visitante.' != 11)');

        return $this->ordenar($this->sinIncidencia($q, 'alineaciones.faltan'));
    }

    /**
     * Sin jugadores: a algún equipo no se le cargó ningún titular.
     *
     * Antes preguntaba si el PARTIDO tenía algún titular, y con eso el caso
     * más común de media carga se le escapaba: alcanzaba con que estuviera
     * cargado el rival para que el partido no apareciera.
     *
     * Caso testigo: Copa AUF Uruguay 2023 fecha 5, CA Universitario 1-3
     * Boston River (partido 25142) — Boston River con sus 11 titulares, sus
     * suplentes y su DT, Universitario sin una sola fila. Los dos controles
     * de alineaciones marcaban 0 y el único que lo agarraba era "Sin técnico".
     *
     * Los titulares se cuentan por equipo del partido y no "cualquier fila de
     * alineación": si la alineación quedó cargada contra un equipo que no
     * juega ese partido, para el sitio el equipo no tiene jugadores.
     */
    private function alineacionesSinJugadores(array $filtros)
    {
        $titulares = $this->titularesDe();
        $local     = $titulares('equipol_id');
        $visitante = $titulares('equipov_id');

        $q = $this->base($filtros)
            ->select($this->columnas())
            ->addSelect([
                DB::raw($local.' as titulares_local'),
                DB::raw($visitante.' as titulares_visitante'),
            ])
            ->whereRaw('('.$local.' = 0 OR '.$visitante.' = 0)');

        return $this->ordenar($this->sinIncidencia($q, 'alineaciones.sin_jugadores'));
    }

    // ------------------------------------------------------------------
    // Goles
    // ------------------------------------------------------------------

    /**
     * Goleadores que no figuran en la cancha.
     *
     * La versión anterior cruzaba dos subconsultas independientes (partidos con
     * algún gol huérfano X jugadores con algún gol huérfano), así que mostraba
     * combinaciones que no existían: un jugador que estaba bien cargado en ese
     * partido aparecía igual si tenía un problema en OTRO partido. Acá la fila
     * es directamente el gol que no cierra.
     */
    private function golesSinJugar(array $filtros)
    {
        $q = $this->base($filtros, ['tabla' => 'gols', 'partido' => 'gols.partido_id'])
            ->select($this->columnas())
            ->addSelect(['gols.minuto as minuto', 'gols.adicionado as adicionado'])
            ->whereNotExists(function ($s) {
                $s->select(DB::raw(1))
                    ->from('alineacions as a')
                    ->leftJoin('cambios as c', function ($j) {
                        $j->on('a.partido_id', '=', 'c.partido_id')
                            ->on('a.jugador_id', '=', 'c.jugador_id')
                            ->where('c.tipo', '=', 'Entra');
                    })
                    ->whereColumn('a.partido_id', 'gols.partido_id')
                    ->whereColumn('a.jugador_id', 'gols.jugador_id')
                    ->where(function ($w) {
                        $w->where('a.tipo', 'Titular')->orWhereNotNull('c.id');
                    });
            });

        return $this->ordenar($this->conJugador($this->sinIncidencia($q, 'goles.sin_jugar'), 'gols.jugador_id'));
    }

    private function golesRepetidos(array $filtros)
    {
        // El descuento es parte de la clave: dos goles del mismo jugador a los
        // 90+6 y a los 90+9 son dos goles, no una carga duplicada. Agrupar sólo
        // por el minuto del reloj los daba por repetidos, que es exactamente lo
        // que pasaba cuando el importador tiraba el `addedTime` de Transfermarkt.
        //
        // Sin minuto no hay nada que comparar: cualquiera que hizo dos goles
        // en un partido sin minutos (las copas viejas: AZ 10-1 Meerssen,
        // KNVB Beker 2006/07) salía como repetido. En la base "sin minuto"
        // está guardado como 0 —no NULL— en esos partidos; ningún gol se hace
        // en el minuto 0, así que se excluyen los dos. Si un gol sin minuto
        // está cargado dos veces, sobra un gol y lo agarra «No coinciden con
        // el resultado».
        $derivada = 'SELECT partido_id, jugador_id, minuto, adicionado, COUNT(*) AS cantidad
                     FROM gols
                     WHERE minuto IS NOT NULL AND minuto > 0
                     GROUP BY partido_id, jugador_id, minuto, adicionado
                     HAVING COUNT(*) > 1';

        $q = $this->base($filtros, ['raw' => $derivada, 'alias' => 't1', 'partido' => 't1.partido_id'])
            ->select($this->columnas())
            ->addSelect(['t1.cantidad as cantidad', 't1.minuto as minuto', 't1.adicionado as adicionado']);

        // Un partido con una incidencia que explica este control no aparece.
        return $this->ordenar($this->conJugador($this->sinIncidencia($q, 'goles.repetidos'), 't1.jugador_id'));
    }

    /**
     * El resultado del partido no coincide con los goles cargados.
     *
     * La consulta vieja comparaba contra un `COUNT(...) GROUP BY partido_id`:
     * cuando un partido no tenía NINGÚN gol cargado la subconsulta devolvía
     * NULL, la comparación daba NULL y el partido no aparecía. O sea que el
     * caso más grave (2-0 sin ningún gol) era justo el que se escapaba.
     * Acá el COUNT sin GROUP BY devuelve 0 y el partido cae en la lista, pero
     * se exige alineación cargada para no arrastrar los partidos viejos que
     * solo tienen resultado.
     */
    private function golesDiferencia(array $filtros)
    {
        $q = $this->base($filtros)
            ->select($this->columnas())
            ->addSelect([
                DB::raw('(SELECT COUNT(*) FROM gols WHERE gols.partido_id = partidos.id) as goles_cargados'),
            ])
            ->whereRaw('(partidos.golesl + partidos.golesv) != (SELECT COUNT(*) FROM gols WHERE gols.partido_id = partidos.id)');

        return $this->ordenar($this->conAlineacion($this->sinIncidencia($q, 'goles.diferencia')));
    }

    /**
     * Devuelve un closure que arma el COUNT de goles de uno de los dos lados.
     *
     * `gols` no guarda el equipo: el equipo del gol sale de la alineacion del
     * goleador en ese partido, y los "En Contra" cuentan para el rival. El
     * COUNT va con DISTINCT g.id por si el jugador quedo con mas de una fila
     * de alineacion en el mismo partido, para no contarle el gol dos veces.
     */
    private function golesDe()
    {
        return function (string $propio, string $rival) {
            return "(SELECT COUNT(DISTINCT g.id)
                     FROM gols g
                     JOIN alineacions a
                       ON a.partido_id = g.partido_id AND a.jugador_id = g.jugador_id
                     WHERE g.partido_id = partidos.id
                       AND ((a.equipo_id = partidos.".$propio." AND g.tipo <> 'En Contra')
                         OR (a.equipo_id = partidos.".$rival."  AND g.tipo =  'En Contra')))";
        };
    }

    /**
     * El reparto de goles no coincide con el resultado.
     *
     * `golesDiferencia` compara el TOTAL, asi que un 2-1 con los tres goles
     * cargados al mismo equipo le pasa por al lado: tres goles, tres cargados,
     * todo bien. Este mira cada lado por separado y agarra el gol cargado del
     * equipo equivocado (o el goleador que quedo en la alineacion del rival).
     *
     * Se pide que el total SI de bien, para no repetir en dos controles el
     * mismo partido: si el total tampoco da, el caso es de "No coinciden con
     * el resultado".
     */
    private function golesPorEquipo(array $filtros)
    {
        $goles = $this->golesDe();
        $local = $goles('equipol_id', 'equipov_id');
        $visit = $goles('equipov_id', 'equipol_id');

        $q = $this->base($filtros)
            ->select($this->columnas())
            ->addSelect([
                DB::raw($local.' as goles_local_cargados'),
                DB::raw($visit.' as goles_visitante_cargados'),
            ])
            ->whereRaw('(partidos.golesl + partidos.golesv) = (SELECT COUNT(*) FROM gols WHERE gols.partido_id = partidos.id)')
            ->whereRaw('('.$local.' != partidos.golesl OR '.$visit.' != partidos.golesv)');

        return $this->ordenar($this->conAlineacion($this->sinIncidencia($q, 'goles.por_equipo')));
    }

    // ------------------------------------------------------------------
    // Tarjetas
    // ------------------------------------------------------------------

    private function tarjetasSinJugar(array $filtros)
    {
        $q = $this->base($filtros, ['tabla' => 'tarjetas', 'partido' => 'tarjetas.partido_id'])
            ->select($this->columnas())
            ->addSelect(['tarjetas.minuto as minuto', 'tarjetas.adicionado as adicionado', 'tarjetas.tipo as tipo'])
            ->whereNotExists(function ($s) {
                $s->select(DB::raw(1))
                    ->from('alineacions')
                    ->whereColumn('alineacions.partido_id', 'tarjetas.partido_id')
                    ->whereColumn('alineacions.jugador_id', 'tarjetas.jugador_id');
            });

        return $this->ordenar($this->conJugador($this->sinIncidencia($q, 'tarjetas.sin_jugar'), 'tarjetas.jugador_id'));
    }

    private function tarjetasRepetidas(array $filtros)
    {
        $derivada = 'SELECT partido_id, jugador_id, tipo, COUNT(*) AS cantidad
                     FROM tarjetas
                     GROUP BY partido_id, jugador_id, tipo
                     HAVING COUNT(*) > 1';

        $q = $this->base($filtros, ['raw' => $derivada, 'alias' => 't1', 'partido' => 't1.partido_id'])
            ->select($this->columnas())
            ->addSelect(['t1.cantidad as cantidad', 't1.tipo as tipo']);

        // Un partido con una incidencia que explica este control no aparece.
        return $this->ordenar($this->conJugador($this->sinIncidencia($q, 'tarjetas.repetidas'), 't1.jugador_id'));
    }

    // ------------------------------------------------------------------
    // Cambios
    // ------------------------------------------------------------------

    private function cambiosSinJugar(array $filtros)
    {
        $q = $this->base($filtros, ['tabla' => 'cambios', 'partido' => 'cambios.partido_id'])
            ->select($this->columnas())
            ->addSelect(['cambios.minuto as minuto', 'cambios.adicionado as adicionado', 'cambios.tipo as tipo'])
            ->whereNotExists(function ($s) {
                $s->select(DB::raw(1))
                    ->from('alineacions')
                    ->whereColumn('alineacions.partido_id', 'cambios.partido_id')
                    ->whereColumn('alineacions.jugador_id', 'cambios.jugador_id');
            });

        return $this->ordenar($this->conJugador($this->sinIncidencia($q, 'cambios.sin_jugar'), 'cambios.jugador_id'));
    }

    private function cambiosRepetidos(array $filtros)
    {
        $derivada = 'SELECT partido_id, jugador_id, tipo, COUNT(*) AS cantidad
                     FROM cambios
                     GROUP BY partido_id, jugador_id, tipo
                     HAVING COUNT(*) > 1';

        $q = $this->base($filtros, ['raw' => $derivada, 'alias' => 't1', 'partido' => 't1.partido_id'])
            ->select($this->columnas())
            ->addSelect(['t1.cantidad as cantidad', 't1.tipo as tipo']);

        // Un partido con una incidencia que explica este control no aparece.
        return $this->ordenar($this->conJugador($this->sinIncidencia($q, 'cambios.repetidos'), 't1.jugador_id'));
    }

    /**
     * Minutos donde no coincide la cantidad de "Entra" con la de "Sale".
     *
     * Se agrupa por partido (antes el mismo partido aparecía una vez por cada
     * minuto descalzado) y se listan los minutos en una columna.
     *
     * Hasta el 17/09/2026 esto era UN solo control, con `<>` en el HAVING, y
     * por eso comparaba en las dos direcciones. Pero sólo una es un error:
     *
     *  - **Entra > Sale** → falta la fila del que salió. Nadie entra solo.
     *  - **Sale > Entra** → casi siempre es dato bueno: TM lo publica como
     *    *Substitution without replacement* (alguien sale lesionado cuando el
     *    equipo ya agotó los cambios) y el importador lo escribe así a
     *    propósito — `direccionCambio()` con un solo jugador informado
     *    devuelve `entra => null`. Caso testigo: Manchester City 3-0 Arsenal,
     *    Premier League 2019/20 fecha 28, Eric García al 89' con los cinco
     *    cambios ya hechos (`spielbericht/3219130`).
     *
     * Mezclados, los legítimos tapaban a los que sí hay que arreglar y la
     * única salida era la incidencia de a uno. Separados, "Entra sin salir"
     * es una lista de errores y "Sale sin entrar" una lista para mirar.
     *
     * Ojo: una pareja partida por el descuento (90+4 contra 94) deja un minuto
     * de cada lado, así que ese partido sale en los DOS controles hasta que se
     * aprieta "Juntar las parejas del descuento" (que por eso está en los dos).
     */
    private function cambiosDescalzados(array $filtros, string $comparador)
    {
        // Va interpolado en el SQL, así que no se confía en el que llega:
        // los dos únicos valores posibles son '>' y '<'.
        $comparador = $comparador === '<' ? '<' : '>';

        // Los cambios sin minuto (livefutbol viejo publica sólo la flecha)
        // caen todos en el grupo NULL: si entran tantos como salen no salen
        // acá; si no, se muestran como «sin minuto».
        //
        // Se agrupa por minuto Y descuento, y se muestra «90+3»: el que entra y
        // el que sale de un mismo cambio comparten los dos números. Agrupando
        // sólo por el reloj, un cambio del 90+3 y otro del 90 se compensaban
        // entre ellos y el descalce no salía.
        $derivada = "SELECT partido_id, GROUP_CONCAT(etiqueta ORDER BY orden SEPARATOR ', ') AS minutos
                     FROM (
                         SELECT partido_id,
                                IF(minuto IS NULL, 'sin minuto',
                                   CONCAT(minuto, IF(COALESCE(adicionado,0) > 0, CONCAT('+', adicionado), ''))) AS etiqueta,
                                (minuto * 100 + COALESCE(adicionado, 0)) AS orden
                         FROM cambios
                         GROUP BY partido_id, minuto, adicionado
                         HAVING SUM(CASE WHEN tipo = 'Entra' THEN 1 ELSE 0 END)
                              {$comparador} SUM(CASE WHEN tipo = 'Sale'  THEN 1 ELSE 0 END)
                     ) AS x
                     GROUP BY partido_id";

        $q = $this->base($filtros, ['raw' => $derivada, 'alias' => 't1', 'partido' => 't1.partido_id'])
            ->select($this->columnas())
            ->addSelect(['t1.minutos as minutos']);

        // "Sale sin entrar" sólo tiene sentido con los dos equipos completos.
        // Si a uno le faltan titulares (copas viejas donde la fuente publica
        // media alineación: Díter Zafra–Mallorca, Copa del Rey 2001/02), el
        // que entró puede ser justo uno de los que no están, y el descalce no
        // dice nada. Esa falta ya la marca «Once incompleto».
        if ($comparador === '<') {
            $q->whereNotExists(function ($s) {
                $s->select(DB::raw(1))
                    ->from('partidos as pc')
                    ->whereColumn('pc.id', 't1.partido_id')
                    ->where(function ($w) {
                        foreach (['pc.equipol_id', 'pc.equipov_id'] as $col) {
                            $w->orWhereRaw("(SELECT COUNT(*) FROM alineacions ac
                                              WHERE ac.partido_id = pc.id
                                                AND ac.equipo_id = {$col}
                                                AND ac.tipo = 'Titular') < 11");
                        }
                    });
            });
        }

        return $this->ordenar($this->sinIncidencia($q, ($comparador === '>' ? 'cambios.impares' : 'cambios.sale_solo')));
    }

    /** "Entra sin salir": entran más de los que salen. Falta una fila nuestra. */
    private function cambiosImpares(array $filtros)
    {
        return $this->cambiosDescalzados($filtros, '>');
    }

    /** "Sale sin entrar": salen más de los que entran. Suele ser legítimo. */
    private function cambiosSaleSolo(array $filtros)
    {
        return $this->cambiosDescalzados($filtros, '<');
    }

    private function cambiosTitularesQueEntran(array $filtros)
    {
        $q = $this->base($filtros, ['tabla' => 'alineacions', 'partido' => 'alineacions.partido_id'])
            ->join('cambios', function ($j) {
                $j->on('alineacions.partido_id', '=', 'cambios.partido_id')
                    ->on('alineacions.jugador_id', '=', 'cambios.jugador_id')
                    ->where('cambios.tipo', '=', 'Entra');
            })
            ->select($this->columnas())
            ->addSelect(['cambios.minuto as minuto', 'cambios.adicionado as adicionado'])
            ->where('alineacions.tipo', 'Titular');

        return $this->ordenar($this->conJugador($this->sinIncidencia($q, 'cambios.titulares_entran'), 'alineacions.jugador_id'));
    }

    // ------------------------------------------------------------------
    // Árbitros
    // ------------------------------------------------------------------

    /**
     * Terna incompleta.
     *
     * Reemplaza a los dos chequeos viejos ("sin árbitro" y "distinto de 3").
     * El de "distinto de 3" solo contaba filas: un partido con principal y dos
     * cuartos árbitros daba 3 y pasaba, y un partido con principal, dos líneas
     * y un VAR daba 4 y aparecía como error. Lo que importa es qué roles hay,
     * no cuántas filas: tiene que existir Principal, Linea 1 y Linea 2.
     */
    private function arbitrosTerna(array $filtros)
    {
        $existe = function (string $rol) {
            return "EXISTS (SELECT 1 FROM partido_arbitros pa
                            WHERE pa.partido_id = partidos.id AND pa.tipo = '".$rol."')";
        };

        $q = $this->base($filtros)
            ->select($this->columnas())
            ->addSelect([
                DB::raw($existe('Principal').' as tiene_principal'),
                DB::raw($existe('Linea 1').' as tiene_linea1'),
                DB::raw($existe('Linea 2').' as tiene_linea2'),
            ]);

        if (!empty($filtros['rol'])) {
            // Filtrado por un rol puntual: solo los partidos a los que les falta ESE.
            $q->whereRaw('NOT '.$existe($filtros['rol']));
        } else {
            $q->where(function ($w) use ($existe) {
                foreach (array_keys(self::ROLES_TERNA) as $rol) {
                    $w->orWhereRaw('NOT '.$existe($rol));
                }
            });
        }

        return $this->ordenar($this->conAlineacion($this->sinIncidencia($q, 'arbitros.terna')));
    }

    private function arbitrosRepetidos(array $filtros)
    {
        $derivada = "SELECT partido_id, GROUP_CONCAT(CONCAT(tipo, ' x', c) ORDER BY tipo SEPARATOR ', ') AS roles
                     FROM (
                         SELECT partido_id, tipo, COUNT(*) AS c
                         FROM partido_arbitros
                         GROUP BY partido_id, tipo
                         HAVING COUNT(*) > 1
                     ) AS x
                     GROUP BY partido_id";

        $q = $this->base($filtros, ['raw' => $derivada, 'alias' => 't1', 'partido' => 't1.partido_id'])
            ->select($this->columnas())
            ->addSelect(['t1.roles as roles']);

        return $this->ordenar($this->sinIncidencia($q, 'arbitros.repetidos'));
    }

    // ------------------------------------------------------------------
    // Técnicos
    // ------------------------------------------------------------------

    private function tecnicosFaltan(array $filtros)
    {
        $existe = function (string $columnaEquipo) {
            return "EXISTS (SELECT 1 FROM partido_tecnicos pt
                            WHERE pt.partido_id = partidos.id AND pt.equipo_id = partidos.".$columnaEquipo.")";
        };

        $q = $this->base($filtros)
            ->select($this->columnas())
            ->addSelect([
                DB::raw($existe('equipol_id').' as tiene_dt_local'),
                DB::raw($existe('equipov_id').' as tiene_dt_visitante'),
            ])
            ->whereRaw('(NOT '.$existe('equipol_id').' OR NOT '.$existe('equipov_id').')');

        return $this->ordenar($this->conAlineacion($this->sinIncidencia($q, 'tecnicos.faltan')));
    }

    // ------------------------------------------------------------------
    // Penales (los arma ControlPenales, que necesita resolver el arquero)
    // ------------------------------------------------------------------

    /**
     * Partidos con un lado sin equipo: `equipol_id`/`equipov_id` en 0, en null
     * o apuntando a un id que ya no está en `equipos`.
     *
     * No pregunta por «0» sino por «no está en equipos», así entra también el
     * id que quedó colgando de un equipo borrado. Se arregla desde
     * `/admin/import-detalles/equipos-vacios`, que propone el equipo con lo que
     * ya está guardado del fixture.
     */
    private function partidosSinEquipo(array $filtros)
    {
        $q = $this->base($filtros, null, true, false)
            ->where(function ($w) {
                $w->whereNull('el.id')->orWhereNull('ev.id');
            })
            ->select($this->columnas());

        return $this->ordenar($this->sinIncidencia($q, 'partidos.sin_equipo'));
    }

    /**
     * Partidos cuyo día ya pasó y siguen sin marcador cargado.
     *
     * Es el único control que mira lo que NO está en vez de lo que está mal, y
     * el único que no puede pasar por el filtro de "partido jugado" de
     * `base()`: justamente busca a los que no lo tienen (de ahí el
     * `$soloJugados = false`).
     *
     * Tres decisiones:
     *
     * - **Sin `conAlineacion()`.** Un partido sin resultado casi nunca tiene
     *   detalle: pedirlo dejaría afuera el caso más común, la fecha del fixture
     *   que entró con sus días y a la que nunca le cargaron los resultados.
     * - **Sólo con `dia` cargado.** Sin día no se puede saber si ya pasó, y
     *   meter a los partidos viejos sin fecha taparía todo lo demás. Ese hueco
     *   queda: un partido sin día y sin resultado no lo ve nadie.
     * - **Un día de gracia.** El partido de anoche todavía no es un error: TM
     *   tarda en publicar y el importador se corre cuando se corre. Por eso se
     *   pide `dia` anterior a ayer y no a hoy. **Salvo que ya tenga
     *   alineación** (30/11/2026): si el detalle entró, el partido se jugó y
     *   el marcador que falta ya es un error, sin esperar al día siguiente
     *   (Rosario Central-Barracas, cuartos del Clausura 2026, por penales:
     *   detalle cargado el mismo día y no aparecía hasta pasado mañana). El
     *   partido futuro con alineación no entra: se sigue pidiendo `dia <= hoy`.
     *
     * Las columnas de más son para leer la fila de un vistazo: cuánto hace que
     * pasó, y si el partido tiene algo cargado. Con goles cargados y sin
     * marcador el resultado ya está en la base —lo que falta es escribirlo en
     * el partido— y eso es bien distinto de un partido vacío, que puede no
     * haberse jugado nunca.
     */
    private function partidosSinResultado(array $filtros)
    {
        $q = $this->base($filtros, null, false, false)
            ->whereNotNull('partidos.dia')
            ->where(function ($w) {
                $w->whereRaw('partidos.dia < DATE_SUB(CURDATE(), INTERVAL '.self::DIAS_GRACIA.' DAY)')
                    ->orWhere(function ($w2) {
                        $w2->whereRaw('partidos.dia <= CURDATE()')
                            ->whereRaw('EXISTS (SELECT 1 FROM alineacions a2 WHERE a2.partido_id = partidos.id)');
                    });
            })
            ->where(function ($w) {
                $w->whereNull('partidos.golesl')->orWhereNull('partidos.golesv');
            })
            ->select($this->columnas())
            ->addSelect([
                DB::raw('DATEDIFF(CURDATE(), partidos.dia) as dias_pasados'),
                DB::raw('(SELECT COUNT(*) FROM alineacions a WHERE a.partido_id = partidos.id) as filas_alineacion'),
                DB::raw('(SELECT COUNT(*) FROM gols g WHERE g.partido_id = partidos.id) as filas_goles'),
            ]);

        return $this->ordenar($this->sinIncidencia($q, 'partidos.sin_resultado'));
    }

    /**
     * Partidos por penales cuyo marcador entró con la tanda sumada.
     *
     * El motor DT lee `goalsTotal` del payload de coach/performance-game, y con
     * `gameState = penalty_shootout` ese número es goles + penales convertidos
     * (Real Madrid-Atlético 2016: 1:1 y tanda 5-3, TM lo publica 6:4). Desde
     * ese payload no se puede separar, así que los ya cargados quedan mal y hay
     * que rehacerles el marcador de a uno desde el detalle.
     *
     * Dos partidos por penales NO son lo mismo: el que tiene `penalesl` cargado
     * ya está bien (marcador de los 90' + tanda aparte) y no entra acá.
     *
     * El filtro va por LIKE sobre el payload y no por JSON_EXTRACT a propósito:
     * la columna es texto y esto anda igual en cualquier MySQL. El JSON se
     * guarda con `json_encode`, sin espacios, así que la cadena es estable.
     *
     * Dos recortes, pedidos: SÓLO lo que entró DT por DT (`tecnico_id` cargado)
     * y SÓLO grupos con la definición por penales tildada (`grupos.penales`).
     * `base()` ya exige que el partido tenga marcador: uno sin resultado no
     * tiene nada mal cargado.
     */
    private function partidosPenalesSumados(array $filtros)
    {
        $q = $this->base($filtros)
            ->join('import_partidos as ip', 'ip.partido_id', '=', 'partidos.id')
            ->where('ip.fuente', 'transfermarkt')
            ->whereNotNull('ip.tecnico_id')
            ->where('grupo.penales', 1)
            ->where('ip.payload', 'like', '%"gameState":"penalty_shootout"%')
            // Y SIN la tanda cargada. Que el partido se haya definido por
            // penales no lo hace un error: si `penalesl/penalesv` tienen algo,
            // el marcador ya está separado —lo escribió el detalle, o lo
            // arreglaste a mano— y el 2:2 (4-3) es correcto. Sin esto el
            // control listaba todos los partidos por penales de la base.
            //
            // El caso que se escapa —tanda cargada y marcador igual mal, que
            // sólo pasa cargando la tanda a mano sin tocar los goles— lo agarra
            // `goles.diferencia`, que compara los goles contra el resultado.
            ->where(function ($w) {
                $w->whereNull('partidos.penalesl')->orWhereNull('partidos.penalesv');
            })
            ->select($this->columnas())
            ->distinct();

        return $this->ordenar($this->sinIncidencia($q, 'partidos.penales_sumados'));
    }

    private function penalesFaltantes(array $filtros)
    {
        return app(ControlPenales::class)->consultaFaltantes($filtros);
    }

    private function penalesMalCargados(array $filtros)
    {
        return null; // no es SQL: se resuelve en memoria, ver ControlPenales
    }

    /**
     * Penales fallados con el tipo sin confirmar (`penals.revisar = 1`): TM no
     * dijo si fue atajado o afuera y entró como «Errado». Ver la migración
     * 2026_11_29_120000_add_revisar_a_penals.
     */
    private function penalesSinConfirmar(array $filtros)
    {
        $q = $this->base($filtros, ['tabla' => 'penals', 'partido' => 'penals.partido_id'])
            ->select($this->columnas())
            ->addSelect(['penals.minuto as minuto', 'penals.adicionado as adicionado', 'penals.tipo as tipo']);

        if (\App\Penal::tieneRevisar()) {
            $q->where('penals.revisar', 1);
        } else {
            $q->whereRaw('1 = 0'); // sin la migración no hay nada marcado
        }

        return $this->ordenar($this->conJugador($this->sinIncidencia($q, 'penales.sin_confirmar'), 'penals.jugador_id'));
    }
}

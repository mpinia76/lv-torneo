<?php

namespace App\Http\Controllers;

use App\Persona;
use App\PersonaDuplicado;
use App\Services\DuplicadosPersonas;
use App\Services\FotosPersonas;
use App\Services\FusionPersonas;
use App\Services\MoverRegistros;
use App\Services\NacionalidadPorDefecto;
use App\Services\RegistrosPersonas;
use App\Services\TmFechas;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pantalla "Verificar personas".
 *
 * Antes: por cada una de las 1000 personas de la página se disparaba un SELECT
 * con LIKE '%...%' sobre un CONCAT (imposible de indexar) más un NOT EXISTS
 * correlacionado, y la vista además cargaba jugador/técnico/árbitro fila por fila.
 *
 * Ahora: los candidatos están precalculados en `persona_duplicados` y la pantalla
 * resuelve todo con un puñado de consultas indexadas, siempre acotadas a la página.
 */
class PersonaDuplicadoController extends Controller
{
    /** Cuántos pares por página. */
    private const POR_PAGINA = 50;

    /** Clave de caché de la lista de personas sin registros. */
    private const CACHE_SIN_REGISTROS = 'personas.sin_registros_ids';

    /** Clave de caché de las personas sin fecha de nacimiento (con su id de TM). */
    private const CACHE_SIN_FECHA = 'personas.sin_fecha';

    /** Clave de caché de las personas "Argentina" sin ningún club argentino. */
    private const CACHE_ARGENTINA = 'personas.argentina_dudosa';

    /** Clave de caché de las fotos rotas (la lista y el id de TM de cada una). */
    private const CACHE_FOTOS = 'personas.fotos_problema';

    /** Memoria por request de TmFechas::descartadas(). */
    private $descartadasSinFecha = null;

    /** Memoria por request de la pestaña de fotos. */
    private $fotosProblema = null;

    /**
     * El grupo `admin` de routes/web.php no tiene middleware: la autenticación
     * la pone cada controller en su constructor (igual que JugadorController).
     * Sin esto, fusionar() y lote() —que BORRAN personas— quedarían públicos.
     */
    public function __construct()
    {
        $this->middleware('auth');
    }

    public function index(Request $request)
    {
        $tab    = $request->query('tab', 'repetidos');
        $estado = $request->query('estado', PersonaDuplicado::PENDIENTE);
        $umbral = max(0, min(100, (int) $request->query('umbral', DuplicadosPersonas::UMBRAL)));
        $buscar = trim((string) $request->query('q', ''));

        $datos = [
            'tab'          => $tab,
            'estado'       => $estado,
            'umbral'       => $umbral,
            'buscar'       => $buscar,
            'conteos'      => $this->conteos($umbral),
            'pares'        => null,
            'personas'     => collect(),
            'peso'         => [],
            'clubes'       => [],
            'sinNombre'    => null,
            'sinBandera'   => null,
            'argentina'    => null,
            'sinRegistros' => null,
            'sinFecha'     => null,
            'fotos'        => null,
            'fotoDe'       => [],
            'tmDe'         => [],
            'indexado'     => DB::table('personas')->whereNull('clave_orden')->count() === 0,
        ];

        if ($tab === 'sin-nombre') {
            $datos['sinNombre'] = $this->sinNombreApellido($request);
            list($datos['peso'], $datos['clubes']) = $this->pesoYClubes($datos['sinNombre']);
        } elseif ($tab === 'nacionalidad') {
            $datos['sinBandera'] = $this->sinBandera($request);
            list($datos['peso'], $datos['clubes']) = $this->pesoYClubes($datos['sinBandera']);
        } elseif ($tab === 'argentina') {
            $datos['argentina'] = $this->argentina($request);
            list($datos['peso'], $datos['clubes']) = $this->pesoYClubes($datos['argentina']);
        } elseif ($tab === 'sin-registros') {
            $datos['sinRegistros'] = $this->sinRegistros($request);
        } elseif ($tab === 'sin-fecha') {
            list($datos['sinFecha'], $datos['tmDe']) = $this->sinFecha($request);
            list($datos['peso'], $datos['clubes']) = $this->pesoYClubes($datos['sinFecha']);
        } elseif ($tab === 'foto') {
            list($datos['fotos'], $datos['fotoDe'], $datos['tmDe']) = $this->fotosRotas($request);
        } else {
            list($pares, $personas, $peso, $clubes) = $this->repetidos($request, $estado, $umbral, $buscar);
            $datos['pares']    = $pares;
            $datos['personas'] = $personas;
            $datos['peso']     = $peso;
            $datos['clubes']   = $clubes;
        }

        return view('jugadores.verificarPersona', $datos);
    }

    // ------------------------------------------------------------------
    // Pestaña 1: pares repetidos
    // ------------------------------------------------------------------

    private function repetidos(Request $request, string $estado, int $umbral, string $buscar): array
    {
        $query = DB::table('persona_duplicados as d')
            ->join('personas as p1', 'p1.id', '=', 'd.persona_id')
            ->join('personas as p2', 'p2.id', '=', 'd.simil_id')
            ->select('d.id', 'd.persona_id', 'd.simil_id', 'd.puntaje', 'd.motivo', 'd.estado')
            ->where('d.puntaje', '>=', $umbral);

        if ($estado !== 'todos') {
            $query->where('d.estado', $estado);
        }

        if ($buscar !== '') {
            $termino = '%' . DuplicadosPersonas::normalizar($buscar) . '%';
            $query->where(function ($q) use ($termino) {
                $q->where('p1.clave_norm', 'like', $termino)
                  ->orWhere('p2.clave_norm', 'like', $termino);
            });
        }

        $pares = $query
            ->orderByDesc('d.puntaje')
            ->orderBy('p1.apellido')
            ->orderBy('d.id')
            ->paginate(self::POR_PAGINA)
            ->appends($request->query());

        // Una sola consulta para las personas de la página, con los roles cargados
        // de una (esto es lo que mataba a la vista vieja: un SELECT por fila).
        $ids = [];
        foreach ($pares->items() as $par) {
            $ids[] = (int) $par->persona_id;
            $ids[] = (int) $par->simil_id;
        }
        $ids = array_values(array_unique($ids));

        $personas = $ids
            ? Persona::with(['jugador', 'tecnico', 'arbitro'])->whereIn('id', $ids)->get()->keyBy('id')
            : collect();

        $peso = $ids ? FusionPersonas::peso($ids) : [];

        // Los clubes de las dos fichas son lo que realmente resuelve el par: si
        // comparten club y temporada es la misma persona, si no, son homónimos.
        // Sale en unas pocas consultas para toda la página, igual que el peso.
        $clubes = $ids ? RegistrosPersonas::clubes($ids) : [];

        return [$pares, $personas, $peso, $clubes];
    }

    private function conteos(int $umbral): array
    {
        $porEstado = DB::table('persona_duplicados')
            ->select('estado', DB::raw('COUNT(*) as n'))
            ->where('puntaje', '>=', $umbral)
            ->groupBy('estado')
            ->pluck('n', 'estado')
            ->all();

        return [
            'pendiente'    => (int) ($porEstado[PersonaDuplicado::PENDIENTE] ?? 0),
            'descartado'   => (int) ($porEstado[PersonaDuplicado::DESCARTADO] ?? 0),
            'sinNombre'    => (int) Persona::where(function ($q) {
                $q->whereNull('nombre')->orWhere('nombre', '')
                  ->orWhereNull('apellido')->orWhere('apellido', '');
            })->count(),
            'sinBandera'   => (int) $this->contarSinBandera(),
            'argentina'    => count($this->idsArgentina()),
            'sinRegistros' => (int) $this->contarSinRegistros(),
            'sinFecha'     => count($this->pendientesSinFecha()),
            'sinFechaTm'   => $this->contarSinFechaConTm(),
            'sinFechaDesc' => count($this->todasSinFecha()) - count($this->pendientesSinFecha()),
            'sinFechaDet'  => TmFechas::detalle($this->todasSinFecha()),
            'fotos'        => count($this->fotos()['problemas']),
            'fotosDet'     => $this->detalleFotos(),
            'fusiones'     => (int) DB::table('persona_fusiones')->count(),
        ];
    }

    // ------------------------------------------------------------------
    // Pestaña 5: personas sin fecha de nacimiento
    // ------------------------------------------------------------------

    /**
     * Todas las personas sin fecha, con el id de Transfermarkt de cada una.
     *
     * Se cachea igual que la lista de huérfanas: el conteo lo pide TODA carga
     * de la pantalla (esté en la pestaña que esté), y son tres joins sobre
     * `personas` enteras.
     *
     * Se cachea la lista COMPLETA, con las descartadas adentro. Es a propósito:
     * marcar o desmarcar una persona no invalida esta caché (la marca se aplica
     * afuera, en PHP), y la pestaña puede listar las descartadas sin repetir
     * los joins.
     */
    private function todasSinFecha(): array
    {
        return Cache::remember(self::CACHE_SIN_FECHA, 600, function () {
            return TmFechas::pendientes(true);
        });
    }

    /**
     * Las marcadas a mano como "sin fecha conocida", [persona_id => motivo].
     * Se resuelve una sola vez por request: la piden los conteos y la lista.
     */
    private function descartadasSinFecha(): array
    {
        if ($this->descartadasSinFecha === null) {
            $this->descartadasSinFecha = TmFechas::descartadas();
        }

        return $this->descartadasSinFecha;
    }

    /** Trabajo pendiente de verdad: las que todavía vale la pena buscar. */
    private function pendientesSinFecha(): array
    {
        return array_diff_key($this->todasSinFecha(), $this->descartadasSinFecha());
    }

    /** Cuántas de esas se pueden resolver solas (tienen id de TM). */
    private function contarSinFechaConTm(): int
    {
        $n = 0;
        foreach ($this->pendientesSinFecha() as $d) {
            if (!empty($d['tm'])) $n++;
        }
        return $n;
    }

    /**
     * Se pagina sobre la lista cacheada, igual que "sin registros".
     *
     * `?ver=desconocidas` muestra las descartadas en vez de la cola, para
     * poder revisar la decisión y deshacerla.
     */
    private function sinFecha(Request $request): array
    {
        $verDescartadas = $request->query('ver') === 'desconocidas';
        $descartadas    = $this->descartadasSinFecha();

        $pendientes = $verDescartadas
            ? array_intersect_key($this->todasSinFecha(), $descartadas)
            : $this->pendientesSinFecha();

        $ids = array_keys($pendientes);
        $pagina     = max(1, (int) $request->query('page', 1));
        $tramo      = array_slice($ids, ($pagina - 1) * self::POR_PAGINA, self::POR_PAGINA);

        $personas = collect();
        if ($tramo) {
            $orden = array_flip($tramo);
            $personas = Persona::with(['jugador', 'tecnico', 'arbitro'])
                ->whereIn('id', $tramo)
                ->get()
                ->sortBy(function ($p) use ($orden) {
                    return $orden[$p->id] ?? PHP_INT_MAX;
                })
                ->values();
        }

        $tmDe = [];
        foreach ($tramo as $id) {
            $tmDe[$id] = $pendientes[$id];
            $tmDe[$id]['descartada'] = array_key_exists((int) $id, $descartadas);
            $tmDe[$id]['motivo']     = $descartadas[(int) $id] ?? '';
        }

        $paginador = new LengthAwarePaginator(
            $personas,
            count($ids),
            self::POR_PAGINA,
            $pagina,
            ['path' => $request->url(), 'query' => $request->query()]
        );

        return [$paginador, $tmDe];
    }

    // ------------------------------------------------------------------
    // Pestaña 4: personas sin ningún registro
    // ------------------------------------------------------------------

    /**
     * Los ids de las personas sin registros, cacheados.
     *
     * La consulta recorre toda la tabla `personas` con un NOT EXISTS por tabla
     * hija. Para una persona CON registros MySQL corta en el primer NOT EXISTS,
     * pero para las huérfanas —que son justo las que se listan— tiene que
     * evaluarlos todos. Por eso se resuelve una sola vez: el conteo de la
     * pestaña y cada página salen de la misma lista cacheada, y no de repetir
     * la consulta cara en cada carga.
     */
    private function idsSinRegistros(): array
    {
        return Cache::remember(self::CACHE_SIN_REGISTROS, 600, function () {
            return RegistrosPersonas::queryHuerfanas()
                ->orderBy('apellido')
                ->orderBy('nombre')
                ->pluck('id')
                ->all();
        });
    }

    private function contarSinRegistros(): int
    {
        return count($this->idsSinRegistros());
    }

    /** Se pagina sobre la lista cacheada y se traen solo las 50 filas visibles. */
    private function sinRegistros(Request $request)
    {
        $ids    = $this->idsSinRegistros();
        $pagina = max(1, (int) $request->query('page', 1));
        $tramo  = array_slice($ids, ($pagina - 1) * self::POR_PAGINA, self::POR_PAGINA);

        $personas = collect();
        if ($tramo) {
            $orden = array_flip($tramo);
            $personas = Persona::with(['jugador', 'tecnico', 'arbitro'])
                ->whereIn('id', $tramo)
                ->get()
                ->sortBy(function ($p) use ($orden) {
                    return $orden[$p->id] ?? PHP_INT_MAX;
                })
                ->values();
        }

        return new LengthAwarePaginator(
            $personas,
            count($ids),
            self::POR_PAGINA,
            $pagina,
            ['path' => $request->url(), 'query' => $request->query()]
        );
    }

    // ------------------------------------------------------------------
    // Pestaña 2: sin nombre / apellido
    // ------------------------------------------------------------------

    /**
     * Registros y clubes de las personas de la página, para el "ver N reg." y
     * la lista de clubes de `_personaFila` (lo mismo que muestra la pestaña de
     * repetidos). Pocas consultas para toda la página, no una por fila.
     */
    private function pesoYClubes($pagina): array
    {
        $ids = collect($pagina->items())->pluck('id')->map('intval')->all();

        return $ids
            ? [FusionPersonas::peso($ids), RegistrosPersonas::clubes($ids)]
            : [[], []];
    }

    private function sinNombreApellido(Request $request)
    {
        return Persona::with(['jugador', 'tecnico', 'arbitro'])
            ->where(function ($q) {
                $q->whereNull('nombre')->orWhere('nombre', '')
                  ->orWhereNull('apellido')->orWhere('apellido', '');
            })
            ->orderBy('apellido', 'ASC')
            ->paginate(self::POR_PAGINA)
            ->appends($request->query());
    }

    // ------------------------------------------------------------------
    // Pestaña 3: nacionalidad sin bandera
    // ------------------------------------------------------------------

    /**
     * La versión vieja hacía un file_exists() por persona. Acá se resuelve una
     * sola vez por nacionalidad distinta (son unas decenas) y se cachea.
     */
    private function nacionalidadesSinBandera(): array
    {
        return Cache::remember('personas.nacionalidades_sin_bandera', 600, function () {
            $malas   = [];
            $hayNull = false;

            $filas = DB::table('personas')
                ->select('nacionalidad')
                ->groupBy('nacionalidad')
                ->get();

            foreach ($filas as $f) {
                if ($f->nacionalidad === null || trim($f->nacionalidad) === '') {
                    $hayNull = true;
                    continue;
                }
                if (!$this->tieneBandera($f->nacionalidad)) {
                    $malas[] = $f->nacionalidad;
                }
            }

            return ['valores' => $malas, 'vacias' => $hayNull];
        });
    }

    private function tieneBandera($nacionalidad): bool
    {
        $sinAcentos = str_replace(
            ['á', 'é', 'í', 'ó', 'ú', 'ñ', 'Á', 'É', 'Í', 'Ó', 'Ú', 'Ñ'],
            ['a', 'e', 'i', 'o', 'u', 'n', 'A', 'E', 'I', 'O', 'U', 'N'],
            $nacionalidad
        );

        return file_exists(public_path('images/' . $sinAcentos . '.gif'));
    }

    private function querySinBandera()
    {
        $malas = $this->nacionalidadesSinBandera();

        return Persona::where(function ($q) use ($malas) {
            if ($malas['valores']) {
                $q->whereIn('nacionalidad', $malas['valores']);
            }
            if ($malas['vacias']) {
                $q->orWhereNull('nacionalidad')->orWhere('nacionalidad', '');
            }
            if (!$malas['valores'] && !$malas['vacias']) {
                $q->whereRaw('1 = 0');
            }
        });
    }

    private function contarSinBandera(): int
    {
        return (int) $this->querySinBandera()->count();
    }

    private function sinBandera(Request $request)
    {
        return $this->querySinBandera()
            ->with(['jugador', 'tecnico', 'arbitro'])
            ->orderBy('nacionalidad')
            ->orderBy('apellido')
            ->paginate(self::POR_PAGINA)
            ->appends($request->query());
    }

    // ------------------------------------------------------------------
    // Pestaña: "Argentina" puesta por el viejo DEFAULT de la columna
    // ------------------------------------------------------------------

    /**
     * Cacheada como las otras: el contador de la solapa lo pide toda carga de
     * la pantalla, y detrás hay varios NOT EXISTS sobre todas las argentinas.
     */
    private function idsArgentina(): array
    {
        $ids = Cache::remember(self::CACHE_ARGENTINA, 600, function () {
            return NacionalidadPorDefecto::ids();
        });

        // La caché no se entera cuando alguien corrige una ficha desde Editar
        // (eso pasa por JugadorController/ArbitroController, no por acá). Se
        // vuelve a mirar el estado actual de la lista cacheada —una consulta
        // por id, barata— para que lo corregido desaparezca en el momento.
        return $ids ? NacionalidadPorDefecto::siguenDudosas($ids) : [];
    }

    private function argentina(Request $request)
    {
        $ids    = $this->idsArgentina();
        $pagina = max(1, (int) $request->query('page', 1));
        $tramo  = array_slice($ids, ($pagina - 1) * self::POR_PAGINA, self::POR_PAGINA);

        $personas = collect();
        if ($tramo) {
            $orden = array_flip($tramo);
            $personas = Persona::with(['jugador', 'tecnico', 'arbitro'])
                ->whereIn('id', $tramo)
                ->get()
                ->sortBy(function ($p) use ($orden) {
                    return $orden[$p->id] ?? PHP_INT_MAX;
                })
                ->values();
        }

        return new LengthAwarePaginator(
            $personas,
            count($ids),
            self::POR_PAGINA,
            $pagina,
            ['path' => $request->url(), 'query' => $request->query()]
        );
    }

    /**
     * Acción en lote de la pestaña: "vaciar" deja la nacionalidad en NULL (la
     * persona pasa a "Problema en nacionalidad", que es donde se ve que falta);
     * "confirmar" anota que sí es argentina y la saca de la lista para siempre.
     */
    public function argentinaDudosa(Request $request)
    {
        $ids    = (array) $request->input('personas', []);
        $accion = $request->input('accion');

        // "Revisar toda la lista con TM" no necesita tildes: va sobre todas.
        if ($accion === 'tm_todos') {
            $ids    = $this->idsArgentina();
            $accion = 'tm';
        }

        if (!$ids) {
            return redirect()->back()->withErrors(['error' => 'No tildaste ninguna persona.']);
        }

        if ($accion === 'tm') {
            set_time_limit(0);
            $r = NacionalidadPorDefecto::completarDesdeTm($ids, auth()->id());
            $mensaje = "Se consultaron {$r['consultadas']} personas en Transfermarkt ({$r['llamadas']} llamadas):"
                . " {$r['argentinas']} son argentinas (salen de la lista), {$r['corregidas']} con la nacionalidad corregida";
            if ($r['sin_dato']) $mensaje .= ", {$r['sin_dato']} sin nacionalidad en TM";
            $mensaje .= '.';
            if ($r['sin_tm'])   $mensaje .= " {$r['sin_tm']} no tienen id de TM: esas van a mano.";
        } elseif ($accion === 'vaciar') {
            $n = NacionalidadPorDefecto::vaciar($ids);
            $mensaje = ($n === 1 ? '1 persona quedó' : "{$n} personas quedaron") . ' sin nacionalidad.'
                . ' Aparecen en "Problema en nacionalidad" hasta que se cargue la real.';
        } elseif ($accion === 'confirmar') {
            $n = NacionalidadPorDefecto::confirmar($ids, auth()->id());
            $mensaje = ($n === 1 ? '1 persona confirmada' : "{$n} personas confirmadas") . ' como argentina'
                . ($n === 1 ? '' : 's') . '. No vuelven a aparecer en esta lista.';
        } else {
            return redirect()->back()->withErrors(['error' => 'Acción desconocida.']);
        }

        Cache::forget(self::CACHE_ARGENTINA);
        Cache::forget('personas.nacionalidades_sin_bandera');

        return redirect()->back()->with('success', $mensaje);
    }

    // ------------------------------------------------------------------
    // Pestaña 6: fotos rotas
    // ------------------------------------------------------------------

    /**
     * La lista de fotos rotas y el id de TM de cada una, cacheada.
     *
     * Se cachea por lo mismo que las otras: el CONTADOR de la solapa lo pide
     * toda carga de la pantalla, esté en la pestaña que esté, y detrás hay una
     * pasada por public/images entero más la resolución de los ids de TM.
     *
     * Devuelve ['problemas' => [persona_id => diagnóstico], 'fichas' => [persona_id => rol+tm]].
     */
    private function fotos(): array
    {
        if ($this->fotosProblema !== null) return $this->fotosProblema;

        $this->fotosProblema = Cache::remember(self::CACHE_FOTOS, 600, function () {
            $problemas = FotosPersonas::problemas();

            $fichas = [];
            foreach (array_chunk(array_keys($problemas), 800) as $tanda) {
                $fichas += TmFechas::fichas($tanda, false);
            }

            return ['problemas' => $problemas, 'fichas' => $fichas];
        });

        // La lista viene de cache (10 minutos) y en ese rato el importador de
        // detalle sigue bajando fotos: una ficha marcada "no está el archivo"
        // puede tener el archivo ya en disco, y en la tabla se ve la foto al
        // lado del cartel que dice que no está. Las marcadas así son pocas, así
        // que se vuelve a preguntar al disco por cada una antes de mostrarlas.
        foreach ($this->fotosProblema['problemas'] as $id => $d) {
            if ($d['motivo'] !== FotosPersonas::FALTA) continue;
            if (FotosPersonas::revisarDirecto($d['foto']) === null) {
                unset($this->fotosProblema['problemas'][$id], $this->fotosProblema['fichas'][$id]);
            }
        }

        return $this->fotosProblema;
    }

    /**
     * Cómo está repartido el problema: por rol, por motivo y por si se puede
     * arreglar solo. Es lo que decide si apretar el botón sirve de algo.
     *
     * "Sin rol" son fichas sueltas —sin jugador, técnico ni árbitro— que además
     * tienen la foto rota: esas van a la pestaña "Sin registros", no acá.
     */
    private function detalleFotos(): array
    {
        $datos = $this->fotos();

        $vacio = ['total' => 0, 'con_tm' => 0, 'sin_tm' => 0];
        foreach (FotosPersonas::MOTIVOS as $motivo) $vacio[$motivo] = 0;

        $out = ['jugador' => $vacio, 'tecnico' => $vacio, 'arbitro' => $vacio,
                'sin_rol' => $vacio, 'total' => $vacio];

        foreach ($datos['problemas'] as $personaId => $d) {
            $ficha = $datos['fichas'][(int) $personaId] ?? null;
            $tipo  = ($ficha && isset($out[$ficha['tipo']])) ? $ficha['tipo'] : 'sin_rol';

            foreach ([$tipo, 'total'] as $k) {
                $out[$k]['total']++;
                if (isset($out[$k][$d['motivo']])) $out[$k][$d['motivo']]++;
                if ($ficha && !empty($ficha['tm'])) $out[$k]['con_tm']++; else $out[$k]['sin_tm']++;
            }
        }

        return $out;
    }

    /**
     * La página de la pestaña.
     *
     * Se pagina sobre la lista ya calculada (igual que "sin fecha" y "sin
     * registros"): el diagnóstico no se puede expresar en SQL, sale de mirar el
     * directorio.
     */
    private function fotosRotas(Request $request): array
    {
        $datos     = $this->fotos();
        $problemas = $datos['problemas'];

        $ver = $request->query('ver');
        if (in_array($ver, FotosPersonas::MOTIVOS, true)) {
            $problemas = array_filter($problemas, function ($d) use ($ver) {
                return $d['motivo'] === $ver;
            });
        }

        $ids    = array_keys($problemas);
        $pagina = max(1, (int) $request->query('page', 1));
        $tramo  = array_slice($ids, ($pagina - 1) * self::POR_PAGINA, self::POR_PAGINA);

        $personas = collect();
        if ($tramo) {
            $orden = array_flip($tramo);
            $personas = Persona::with(['jugador', 'tecnico', 'arbitro'])
                ->whereIn('id', $tramo)
                ->get()
                ->sortBy(function ($p) use ($orden) {
                    return $orden[$p->id] ?? PHP_INT_MAX;
                })
                ->values();
        }

        $fotoDe = [];
        $tmDe   = [];
        foreach ($tramo as $id) {
            $fotoDe[$id] = $problemas[$id];
            if (isset($datos['fichas'][(int) $id])) $tmDe[$id] = $datos['fichas'][(int) $id];
        }

        $paginador = new LengthAwarePaginator(
            $personas,
            count($ids),
            self::POR_PAGINA,
            $pagina,
            ['path' => $request->url(), 'query' => $request->query()]
        );

        return [$paginador, $fotoDe, $tmDe];
    }

    // ------------------------------------------------------------------
    // Acciones
    // ------------------------------------------------------------------

    /** Recalcula el índice y los candidatos. Es lo único caro, y se hace a pedido. */
    public function recalcular(Request $request)
    {
        set_time_limit(0);

        // DuplicadosPersonas::cargarPersonas() tiene a TODAS las personas en
        // memoria para puntuar sin ir a la base, y con el tamaño actual ya no
        // entra en los 256M del php.ini (FatalError "Allowed memory size",
        // 2026-12-09). Se sube solo para esta acción, igual que el tiempo.
        // Si algún día tampoco alcanza: `php artisan personas:duplicados`.
        @ini_set('memory_limit', '1024M');

        $umbral    = max(1, min(100, (int) $request->input('umbral', DuplicadosPersonas::UMBRAL)));
        $reindexar = $request->boolean('reindexar');

        try {
            if ($reindexar) {
                DuplicadosPersonas::reconstruirIndice();
            }
            $r = DuplicadosPersonas::recalcular($umbral);
        } catch (\Exception $e) {
            return redirect()->back()->withErrors([
                'error' => 'No se pudo recalcular: ' . $e->getMessage()
                    . ' — si el navegador corta por tiempo, corré "php artisan personas:duplicados" desde la consola.',
            ]);
        }

        Cache::forget('personas.nacionalidades_sin_bandera');

        // El botón es lo más parecido a un "refrescá todo" que tiene la pantalla:
        // que también vuelva a mirar public/images, así el contador de fotos rotas
        // no queda 10 minutos mostrando las que ya se arreglaron a mano.
        Cache::forget(self::CACHE_FOTOS);

        $mensaje = "Se revisaron {$r['personas']} personas y quedaron {$r['pares']} pares candidatos"
            . " (umbral {$r['umbral']}). Se dieron de baja {$r['borrados']} que ya no califican.";

        if (!empty($r['saltados'])) {
            $mensaje .= ' Apellidos demasiado comunes que no se compararon entre sí: '
                . implode(', ', array_slice($r['saltados'], 0, 10))
                . (count($r['saltados']) > 10 ? ' y ' . (count($r['saltados']) - 10) . ' más' : '')
                . '.';
        }

        return redirect()->back()->with('success', $mensaje);
    }

    /**
     * Simulación de la regla de contención cruzada del bloque D: muestra los
     * pares que la regla agregaría y NO escribe nada.
     *
     * Existe porque el hosting no tiene consola: es el equivalente en pantalla
     * de "php artisan personas:contencion". Se mira acá, y recién si el ruido
     * cierra se aprieta Recalcular.
     */
    public function contencion(Request $request)
    {
        set_time_limit(0);

        $umbral = max(1, min(100, (int) $request->input('umbral', DuplicadosPersonas::UMBRAL)));
        $todos  = $request->boolean('todos');

        try {
            $r = DuplicadosPersonas::simularContencion($umbral);
        } catch (\Exception $e) {
            return redirect()->route('jugadores.verificarPersonas')->withErrors([
                'error' => 'No se pudo simular: ' . $e->getMessage(),
            ]);
        }

        $pares = $r['pares'];
        if (!$todos) {
            $pares = array_values(array_filter($pares, function ($p) use ($umbral) {
                return $p['puntaje'] >= $umbral;
            }));
        }

        return view('jugadores.contencionCruzada', [
            'pares'       => $pares,
            'total'       => count($r['pares']),
            'sobreUmbral' => $r['sobre_umbral'],
            'umbral'      => $umbral,
            'todos'       => $todos,
        ]);
    }

    /**
     * Guarda en `persona_duplicados` únicamente los pares de la contención
     * cruzada, sin pasar por el recálculo completo.
     */
    public function contencionGuardar(Request $request)
    {
        set_time_limit(0);

        $umbral = max(1, min(100, (int) $request->input('umbral', DuplicadosPersonas::UMBRAL)));

        try {
            $r = DuplicadosPersonas::guardarSimulados($umbral);
        } catch (\Exception $e) {
            return redirect()->back()->withErrors([
                'error' => 'No se pudieron guardar los pares: ' . $e->getMessage(),
            ]);
        }

        return redirect()
            ->route('jugadores.verificarPersonas', ['umbral' => $umbral])
            ->with('success', "Se guardaron {$r['guardados']} pares de contención cruzada"
                . " (umbral {$umbral}). Los que ya estaban marcados como personas distintas"
                . ' conservan ese estado y no reaparecen.');
    }

    /** Marca un par como "no son la misma persona". No vuelve a aparecer. */
    public function descartar(Request $request)
    {
        $request->validate([
            'persona_id' => 'required|integer',
            'simil_id'   => 'required|integer|different:persona_id',
        ]);

        list($a, $b) = PersonaDuplicado::ordenado($request->input('persona_id'), $request->input('simil_id'));

        PersonaDuplicado::updateOrCreate(
            ['persona_id' => $a, 'simil_id' => $b],
            ['estado' => PersonaDuplicado::DESCARTADO]
        );

        $this->espejarVerificadas($a, $b);

        return redirect()->back()->with('success', 'Marcado como personas distintas.');
    }

    /** Vuelve a poner un par descartado en la lista de pendientes. */
    public function reabrir(Request $request)
    {
        $request->validate(['id' => 'required|integer']);

        $par = PersonaDuplicado::find($request->input('id'));
        if ($par) {
            $par->estado = PersonaDuplicado::PENDIENTE;
            $par->save();

            if (Schema::hasTable('personas_verificadas')) {
                DB::table('personas_verificadas')
                    ->where('persona_id', $par->persona_id)->where('simil_id', $par->simil_id)
                    ->delete();
                DB::table('personas_verificadas')
                    ->where('persona_id', $par->simil_id)->where('simil_id', $par->persona_id)
                    ->delete();
            }
        }

        return redirect()->back()->with('success', 'El par volvió a pendientes.');
    }

    /** Fusiona las dos personas de un par en la que elija el usuario. */
    public function fusionar(Request $request)
    {
        $request->validate([
            'ganador_id'  => 'required|integer|exists:personas,id',
            'perdedor_id' => 'required|integer|different:ganador_id',
        ]);

        set_time_limit(0);

        $r = FusionPersonas::fusionar((int) $request->input('ganador_id'), (int) $request->input('perdedor_id'));

        if (!$r['ok']) {
            return redirect()->back()->withErrors(['error' => $r['mensaje']]);
        }

        Cache::forget(self::CACHE_SIN_REGISTROS);
        Cache::forget(self::CACHE_SIN_FECHA);

        return redirect()->back()->with('success', $r['mensaje'] . ' ' . implode('; ', $r['detalle']));
    }

    /**
     * Previsualización del traspaso PARCIAL de carrera.
     *
     * Es el caso que ni la fusión ni "Reasignar" cubren: dos personas que SON
     * distintas, pero con un tramo colgado de la ficha equivocada (Iván Gómez
     * #3160 con el Platense 2021-2022 que es de #291). Acá no se borra a nadie:
     * se mueve un club con sus planteles y sus partidos.
     *
     * El GET no escribe nada. Muestra exactamente qué filas se van a mover para
     * que la confirmación no sea sobre una lista de ids.
     */
    public function moverForm(Request $request)
    {
        $origen   = (int) $request->query('origen');
        $destino  = (int) $request->query('destino');
        $rol      = (string) $request->query('rol', 'jugador');
        $etiqueta = trim((string) $request->query('etiqueta', ''));
        $equipos  = array_values(array_filter(array_map(
            'intval',
            explode(',', (string) $request->query('equipos', ''))
        )));

        $previo = MoverRegistros::previsualizar($origen, $destino, $rol, $equipos);

        if (!$previo['ok']) {
            return redirect()->route('jugadores.verificarPersonas')->withErrors(['error' => $previo['mensaje']]);
        }

        return view('jugadores.moverRegistros', [
            'previo'   => $previo,
            'origen'   => $origen,
            'destino'  => $destino,
            'rol'      => $rol,
            'equipos'  => $equipos,
            'etiqueta' => $etiqueta,
            'peso'     => FusionPersonas::peso([$origen, $destino]),
            'volver'   => self::consultaDeVuelta($request->query('volver')),
        ]);
    }

    /**
     * Ejecuta el traspaso parcial.
     *
     * Lo que llega del formulario se vuelve a validar contra la previsualización
     * dentro del servicio: de los ids que manda el navegador solo sobreviven los
     * que realmente pertenecen a ese club y a esa ficha.
     */
    public function mover(Request $request)
    {
        $request->validate([
            'origen'  => 'required|integer|exists:personas,id',
            'destino' => 'required|integer|different:origen|exists:personas,id',
            'rol'     => 'required|string',
            'equipos' => 'required|string',
        ]);

        set_time_limit(0);

        $origen  = (int) $request->input('origen');
        $destino = (int) $request->input('destino');
        $rol     = (string) $request->input('rol');
        $equipos = array_values(array_filter(array_map(
            'intval',
            explode(',', (string) $request->input('equipos'))
        )));

        $r = MoverRegistros::mover(
            $origen,
            $destino,
            $rol,
            $equipos,
            (array) $request->input('plantillas', []),
            (array) $request->input('partidos', []),
            (string) $request->input('etiqueta', '')
        );

        if (!$r['ok']) {
            return redirect()->back()->withErrors(['error' => $r['mensaje']])->withInput();
        }

        // Mover un tramo es, en sí mismo, la prueba de que son dos personas
        // distintas. Y además le saca al par la única señal que lo hacía
        // sospechoso (el club compartido), así que si quedara pendiente
        // volvería a la lista con menos información que antes.
        if ($request->boolean('descartar')) {
            list($a, $b) = PersonaDuplicado::ordenado($origen, $destino);

            PersonaDuplicado::updateOrCreate(
                ['persona_id' => $a, 'simil_id' => $b],
                ['estado' => PersonaDuplicado::DESCARTADO]
            );

            $this->espejarVerificadas($a, $b);
        }

        // La ficha de origen puede haber quedado sin un solo registro: la lista
        // de huérfanas está cacheada y hay que invalidarla, igual que al fusionar.
        Cache::forget(self::CACHE_SIN_REGISTROS);

        return redirect()->to(self::urlDeVuelta($request->input('volver')))
            ->with('success', $r['mensaje'] . ' ' . implode('; ', $r['detalle']));
    }

    /**
     * De "volver" se guarda SOLO la query string, nunca una ruta.
     *
     * Guardar la ruta entera fue un 404 en producción: `redirect()->to()` y
     * `url()` le anteponen la raíz de la app a todo lo que no sea una URL
     * absoluta, así que un path que ya venía con el prefijo del hosting
     * (/~torneospinia/public/admin/...) volvía duplicado. Y aceptar una URL
     * absoluta desde un parámetro es un open redirect. Con la query string sola
     * las dos cosas se resuelven: el destino siempre lo pone route().
     */
    private static function consultaDeVuelta($valor)
    {
        $qs = is_string($valor) ? trim($valor) : '';
        if ($qs === '') {
            return null;
        }

        // Por si llega con el signo de pregunta o con un fragmento pegado.
        $qs = ltrim($qs, '?');
        $corte = strpos($qs, '#');
        if ($corte !== false) {
            $qs = substr($qs, 0, $corte);
        }

        return $qs === '' ? null : $qs;
    }

    /** La pantalla de repetidos con los filtros que traía el que vino de ahí. */
    private static function urlDeVuelta($valor)
    {
        $url = route('jugadores.verificarPersonas');
        $qs  = self::consultaDeVuelta($valor);

        return $qs ? $url . '?' . $qs : $url;
    }

    /**
     * Borra personas que no tienen ningún registro asociado.
     *
     * No son candidatas a fusión: no le aportan nada a la ficha que queda, y
     * fusionarlas solo mete ruido en la carrera de la otra. Lo que corresponde
     * es sacarlas del medio.
     *
     * El servicio vuelve a contar con la fila bloqueada antes de borrar: si en
     * el medio alguien le colgó partidos a esa ficha, se aborta esa persona y
     * las demás siguen.
     */
    public function eliminar(Request $request)
    {
        $ids = array_filter(array_map('intval', (array) $request->input('personas', [])));

        if (!$ids) {
            return redirect()->back()->withErrors(['error' => 'No indicaste ninguna persona para borrar.']);
        }

        set_time_limit(0);

        $ok      = 0;
        $errores = [];

        foreach ($ids as $id) {
            $r = RegistrosPersonas::eliminar($id);
            if ($r['ok']) {
                $ok++;
            } else {
                $errores[] = $r['mensaje'];
            }
        }

        Cache::forget(self::CACHE_SIN_REGISTROS);
        Cache::forget(self::CACHE_SIN_FECHA);

        $mensaje = $ok === 1 ? 'Se borró 1 persona sin registros.' : "Se borraron {$ok} personas sin registros.";

        if ($errores) {
            return redirect()->back()
                ->with('success', $mensaje)
                ->withErrors(['error' => implode(' / ', array_slice($errores, 0, 5))]);
        }

        return redirect()->back()->with('success', $mensaje);
    }

    /**
     * Completa las fichas sin fecha de nacimiento con el perfil de Transfermarkt.
     *
     * Escribe solo donde el campo está vacío: TM manda fechas mal seguido y lo
     * que ya está cargado a mano vale más. Va de a tandas porque cada 50
     * personas es una llamada a la API y el navegador tiene su tiempo máximo.
     */
    public function completarFechas(Request $request)
    {
        set_time_limit(0);

        $limite = (int) $request->input('limite', 500);
        $limite = $limite < 0 ? 0 : min($limite, 5000);

        // La ficha web se pide aparte porque gasta un crédito de ScraperAPI por
        // página: es la única forma de sacarle la fecha a los árbitros, pero no
        // es gratis como la API.
        $opciones = [
            'html'        => $request->boolean('html'),
            'limite_html' => max(0, min((int) $request->input('limite_html', 25), 500)),
            'reintentar'  => $request->boolean('reintentar'),
        ];

        try {
            $r = TmFechas::completar($limite, $this->pendientesSinFecha(), $opciones);
        } catch (\Exception $e) {
            return redirect()->back()->withErrors(['error' => 'No se pudo completar: ' . $e->getMessage()]);
        }

        Cache::forget(self::CACHE_SIN_FECHA);

        $partes = [];
        foreach ($r['campos'] as $campo => $n) {
            $partes[] = $n . ' ' . $campo;
        }

        $mensaje = 'Se ' . ($r['personas'] == 1 ? 'consultó 1 persona' : "consultaron {$r['personas']} personas")
            . ' en ' . ($r['llamadas'] == 1 ? '1 llamada' : "{$r['llamadas']} llamadas") . ' a Transfermarkt.';
        $mensaje .= $partes ? ' Se completó: ' . implode(', ', $partes) . '.' : ' No se completó ningún campo.';

        if ($r['html_paginas']) {
            $mensaje .= " Se bajaron {$r['html_paginas']} fichas web (1 crédito cada una) y de ahí salieron {$r['html_fechas']} fechas.";
        }
        if ($r['sin_fecha']) {
            $mensaje .= " {$r['sin_fecha']} tienen ficha en TM pero la API no trae fecha (es lo normal en árbitros)"
                . ($r['html_paginas'] ? '.' : ': probá con el tilde de la ficha web.');
        }
        if ($r['agotadas']) {
            $mensaje .= " {$r['agotadas']} ya se habían consultado antes sin suerte y no se volvieron a pedir"
                . ' (tildá "reintentar" si querés insistir).';
        }
        if ($r['sin_perfil']) {
            $mensaje .= " {$r['sin_perfil']} no volvieron de la API.";
        }
        if ($r['sin_tm']) {
            $mensaje .= " Quedan {$r['sin_tm']} sin id de Transfermarkt: esas no se pueden resolver así.";
        }
        if ($r['quedan']) {
            $mensaje .= " Faltan {$r['quedan']} con id de TM: volvé a apretar el botón para seguir.";
        }

        if ($r['errores']) {
            return redirect()->back()
                ->with('success', $mensaje)
                ->withErrors(['error' => implode(' / ', array_slice($r['errores'], 0, 5))]);
        }

        return redirect()->back()->with('success', $mensaje);
    }

    /**
     * Vuelve a bajar de Transfermarkt las fotos que no se ven.
     *
     * La API que da la URL del retrato es gratis y va de a 50, pero CADA foto
     * que se baja sale un crédito de ScraperAPI (los hosts de imágenes de TM
     * están geo-bloqueados para el server). Por eso el tope por pasada es
     * bastante más chico que el de las fechas.
     */
    public function completarFotos(Request $request)
    {
        set_time_limit(0);

        $limite = (int) $request->input('limite', 25);
        $limite = $limite < 0 ? 0 : min($limite, 2000);

        try {
            $r = FotosPersonas::completar($limite, $this->fotos()['problemas']);
        } catch (\Exception $e) {
            return redirect()->back()->withErrors(['error' => 'No se pudieron bajar las fotos: ' . $e->getMessage()]);
        }

        Cache::forget(self::CACHE_FOTOS);
        $this->fotosProblema = null;

        $mensaje = 'Se ' . ($r['personas'] == 1 ? 'consultó 1 ficha' : "consultaron {$r['personas']} fichas")
            . ' en ' . ($r['llamadas'] == 1 ? '1 llamada' : "{$r['llamadas']} llamadas") . ' a Transfermarkt.'
            . ' Se ' . ($r['bajadas'] == 1 ? 'bajó 1 foto nueva' : "bajaron {$r['bajadas']} fotos nuevas") . '.'
            . (empty($r['directas']) ? '' : " {$r['directas']} vinieron derecho de Transfermarkt, sin proxy.")
            . (empty($r['creditos'])
                ? ' No se gastó ningún crédito de ScraperAPI.'
                : " Se gastaron {$r['creditos']} créditos de ScraperAPI (solo las que la descarga directa no pudo traer).");

        if (!empty($r['abandonado'])) {
            $mensaje .= ' CORTÉ LA PASADA: fallaron las primeras ' . $r['fallidas'] . ' seguidas sin bajar'
                . ' ninguna. Cuando falla todo desde el arranque el problema no son las fotos sino el camino'
                . ' de descarga, y cada intento gasta un crédito — mirá el detalle del error acá abajo.';
        }
        if ($r['sin_portrait']) {
            $mensaje .= " {$r['sin_portrait']} tienen ficha en TM pero TM tampoco tiene foto"
                . ' (ahí no hay nada que bajar: conviene sacarles la foto a mano para que muestren la silueta).';
        }
        if ($r['sin_perfil']) {
            $mensaje .= " {$r['sin_perfil']} no volvieron de la API.";
        }
        if ($r['fallidas']) {
            $mensaje .= " {$r['fallidas']} fallaron al bajar y quedaron como estaban.";
        }
        if ($r['sin_tm']) {
            $mensaje .= " Quedan {$r['sin_tm']} sin id de Transfermarkt: esas hay que cargarlas a mano desde Editar.";
        }
        if ($r['quedan']) {
            $mensaje .= " Faltan {$r['quedan']} con id de TM: volvé a apretar el botón para seguir.";
        }

        if ($r['errores']) {
            return redirect()->back()
                ->with('success', $mensaje)
                ->withErrors(['error' => implode(' / ', array_slice($r['errores'], 0, 5))]);
        }

        return redirect()->back()->with('success', $mensaje);
    }

    /**
     * "De estas no hay fecha en ningún lado": sacarlas de la cola, o devolverlas.
     *
     * No toca `personas.nacimiento` ni la bitácora de Transfermarkt. Es una
     * anotación aparte y reversible, para que el contador de la pestaña mida
     * trabajo pendiente y no incluya para siempre a los 196 árbitros viejos que
     * no están en ninguna base.
     */
    public function fechasDesconocidas(Request $request)
    {
        $ids    = (array) $request->input('personas', []);
        $accion = $request->input('accion');
        $motivo = trim((string) $request->input('motivo', ''));

        if (!$ids) {
            return redirect()->back()->withErrors(['error' => 'No tildaste ninguna persona.']);
        }

        if ($accion === 'reabrir') {
            $n = TmFechas::desmarcar($ids);

            return redirect()->back()->with(
                'success',
                $n === 1 ? '1 persona volvió a la cola de fechas.' : "{$n} personas volvieron a la cola de fechas."
            );
        }

        if ($accion === 'marcar') {
            $n = TmFechas::marcar($ids, $motivo !== '' ? $motivo : null, auth()->id());

            $mensaje = $n === 1
                ? '1 persona marcada como sin fecha conocida.'
                : "{$n} personas marcadas como sin fecha conocida.";
            $mensaje .= ' Salen de la cola y del contador; se pueden volver a abrir desde'
                . ' "ver las marcadas".';

            return redirect()->back()->with('success', $mensaje);
        }

        return redirect()->back()->withErrors(['error' => 'Acción desconocida.']);
    }

    /** Acciones sobre varios pares tildados a la vez. */
    public function lote(Request $request)
    {
        $ids    = (array) $request->input('pares', []);
        $accion = $request->input('accion');

        if (!$ids) {
            return redirect()->back()->withErrors(['error' => 'No tildaste ningún par.']);
        }

        set_time_limit(0);
        $pares = PersonaDuplicado::whereIn('id', $ids)->get();

        if ($accion === 'descartar') {
            foreach ($pares as $par) {
                $par->estado = PersonaDuplicado::DESCARTADO;
                $par->save();
                $this->espejarVerificadas($par->persona_id, $par->simil_id);
            }

            return redirect()->back()->with('success', $pares->count() . ' pares marcados como personas distintas.');
        }

        if ($accion === 'fusionar') {
            // Una sola llamada a peso() para todos los ids: dentro del loop sería
            // un N+1 de ~10 consultas por par.
            $todos = [];
            foreach ($pares as $par) {
                $todos[] = (int) $par->persona_id;
                $todos[] = (int) $par->simil_id;
            }
            $peso = FusionPersonas::peso($todos);

            $ok       = 0;
            $salteados = 0;
            $errores  = [];

            foreach ($pares as $par) {
                // Cada fusión borra una persona y limpia pares. Hay que releer:
                // si el usuario tildó (A,B) y (B,C), al fusionar la primera el
                // par (B,C) ya no existe y fusionarlo a ciegas sería un error.
                $vigente = PersonaDuplicado::find($par->id);
                if (!$vigente || $vigente->estado !== PersonaDuplicado::PENDIENTE) {
                    $salteados++;
                    continue;
                }

                $ganador  = $this->sugerirGanador($vigente->persona_id, $vigente->simil_id, $peso);
                $perdedor = $ganador === (int) $vigente->persona_id
                    ? (int) $vigente->simil_id
                    : (int) $vigente->persona_id;

                $r = FusionPersonas::fusionar($ganador, $perdedor);
                if ($r['ok']) {
                    $ok++;
                } else {
                    $errores[] = $r['mensaje'];
                }
            }

            Cache::forget(self::CACHE_SIN_REGISTROS);
        Cache::forget(self::CACHE_SIN_FECHA);

            $mensaje = "{$ok} pares fusionados.";
            if ($salteados) {
                $mensaje .= " {$salteados} se saltearon porque ya no estaban pendientes"
                    . " (probablemente los resolvió otra fusión de esta misma tanda).";
            }

            if ($errores) {
                return redirect()->back()
                    ->with('success', $mensaje)
                    ->withErrors(['error' => implode(' / ', array_slice($errores, 0, 5))]);
            }

            return redirect()->back()->with('success', $mensaje);
        }

        return redirect()->back()->withErrors(['error' => 'Acción desconocida.']);
    }

    /** Mantiene al día la tabla vieja `personas_verificadas`, si sigue existiendo. */
    private function espejarVerificadas($a, $b): void
    {
        if (!Schema::hasTable('personas_verificadas')) {
            return;
        }

        DB::table('personas_verificadas')->updateOrInsert(
            ['persona_id' => $a, 'simil_id' => $b],
            ['updated_at' => now()]
        );
    }

    /**
     * Con cuál conviene quedarse: la que tiene más registros asociados (así se
     * mueven menos filas) y, a igualdad, la que tiene más campos cargados.
     */
    public static function sugerirGanador($a, $b, array $peso): int
    {
        $a = (int) $a;
        $b = (int) $b;

        $pa = $peso[$a] ?? ['registros' => 0, 'campos' => 0];
        $pb = $peso[$b] ?? ['registros' => 0, 'campos' => 0];

        if ($pa['registros'] !== $pb['registros']) {
            return $pa['registros'] > $pb['registros'] ? $a : $b;
        }
        if ($pa['campos'] !== $pb['campos']) {
            return $pa['campos'] > $pb['campos'] ? $a : $b;
        }

        return min($a, $b); // el más viejo
    }
}

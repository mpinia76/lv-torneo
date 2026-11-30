<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use App\Services\CambiosPareja;
use App\Services\TmBuscarGameId;
use App\Services\TmDetallePartido;
use App\Services\FusionPersonas;

/**
 * Segunda etapa de la carga: el DETALLE de cada partido.
 *
 * `ImportPartidosController` crea el partido (torneo → grupo → fecha → partido).
 * Acá se le agrega lo que pasó adentro: alineaciones, goles, tarjetas, cambios
 * y árbitros, bajándolo de Transfermarkt.
 *
 *   index()   -> partidos ya cargados que todavía no tienen alineación
 *   ver()     -> vista previa de UN partido, sin escribir nada
 *   bajar()   -> baja y guarda UN partido
 *   tanda()   -> baja y guarda los N primeros de la lista
 *   penales() -> pase liviano: sólo los penales fallados de lo ya cargado
 *   sembrar() -> llena jugador_tm con los jugadores que ya tienen transfermarkt_url
 *   revisar() -> jugadores creados automáticamente que falta repasar
 *   mapeos()  -> puentes con TM que apuntan a fichas borradas (no gasta API)
 *
 * Cada partido cuesta 1 llamada a la API, más 1 cada 50 jugadores nuevos.
 * Los jugadores se resuelven una sola vez en la vida.
 */
class ImportDetallesController extends Controller
{
    /**
     * Los únicos estados en los que una fila de `import_partidos` AFIRMA que
     * ese gameId es ese partido.
     *
     * Una fila en `conflicto` también guarda `partido_id`, pero ahí el número
     * significa «choqué con ese partido», no «soy ese partido». Leyendo sin
     * filtrar, el gameId de un partido que NO se creó se le cuela al partido
     * que lo bloqueó: pasa a contar como «más de un gameId» y, por ser la fila
     * más nueva, pasa a ser «el que lee el sistema». Caso real: el Athletic–
     * Austria Viena (30995) mandando sobre el Athletic–Getafe #28275.
     */
    const ESTADOS_ATADOS = ['aplicado', 'duplicado'];
    // ═══════════════════════════════ LISTA ═══════════════════════════════

    public function index(Request $request)
    {
        $tecnicoId = (int) $request->get('tecnico_id', 0);
        $conDetalle = (string) $request->get('con_detalle', '0') === '1';
        $comp  = trim((string) $request->get('comp', ''));
        $ronda = trim((string) $request->get('ronda', ''));

        // `aplicado` son los que creó el importador; `duplicado` los que ya
        // tenías cargados y el fixture emparejó. A los dos se les puede bajar el
        // detalle: lo único que hace falta es el partido_id y el gameId.
        $q = DB::table('import_partidos')
            ->whereNotNull('partido_id')
            ->whereNotNull('external_id')
            ->whereIn('estado', ['aplicado', 'duplicado']);
        if ($tecnicoId) $q->where('tecnico_id', $tecnicoId);
        if ($comp !== '')  $q->where('competencia_external_id', $comp);
        if ($ronda !== '') $q->where('ronda', $ronda);

        // LOS CONTADORES Y EL «SIN DETALLE» SE RESUELVEN EN SQL, NO SOBRE LA
        // LISTA RECORTADA. Antes se traían las 2000 más nuevas y recién ahí se
        // separaban las que ya tenían alineación: con LaLiga (ES1) sin filtro
        // de fecha, las 2000 más nuevas eran todas temporadas ya cargadas, la
        // pantalla decía «2000 importados · 2000 con detalle · 0 sin detalle»
        // y la 2004/05 pendiente quedaba afuera del corte. Con NL1 no pasaba
        // porque tenía menos filas que el tope.
        $conAlin = function ($sub) {
            $sub->from('alineacions')->select('partido_id')->distinct();
        };
        $total  = (clone $q)->count();
        $listos = (clone $q)->whereIn('partido_id', $conAlin)->count();

        $sinResultado = DB::table('partidos')
            ->whereIn('id', (clone $q)->select('partido_id'))
            ->where(function ($w) { $w->whereNull('golesl')->orWhereNull('golesv'); })
            ->count();

        $lista = clone $q;
        if (!$conDetalle) $lista->whereNotIn('partido_id', $conAlin);
        $filas = $lista->orderBy('dia', 'desc')->limit(2000)->get();

        // ¿Cuáles ya tienen alineación? Una sola consulta para todos.
        $ids = [];
        foreach ($filas as $f) $ids[] = (int) $f->partido_id;
        $conAlineacion = [];
        if (!empty($ids)) {
            foreach (DB::table('alineacions')->whereIn('partido_id', $ids)
                         ->select('partido_id', DB::raw('COUNT(*) AS n'))
                         ->groupBy('partido_id')->get() as $r) {
                $conAlineacion[(int) $r->partido_id] = (int) $r->n;
            }
        }

        // El resultado y la FECHA salen de `partidos`, NO del staging: cuando se baja el
        // detalle el marcador se escribe en `partidos.golesl/golesv`, mientras
        // que la fila de `import_partidos` conserva lo que traía Transfermarkt
        // el día del fixture — vacío si el partido todavía no se había jugado.
        $marcadores = [];
        if (!empty($ids)) {
            foreach (DB::table('partidos')->whereIn('id', $ids)
                         ->select('id', 'dia', 'golesl', 'golesv')->get() as $r) {
                $marcadores[(int) $r->id] = $r;
            }
        }

        $fechas = $this->mapaFechas($ids);

        // Partidos que tienen MÁS DE UN gameId apuntándoles. Es siempre un error
        // de datos —el caso típico es la ida y la vuelta de una llave, donde en
        // la base está cargada una sola mitad— y hay que verlo en la lista, no
        // recién cuando la tanda se planta. Ver `gameIdsDelPartido()`.
        $dobles = $this->partidosConVariosGameId($ids);

        // La lista ya viene filtrada desde SQL (sin detalle, salvo que se pida
        // ver también los que lo tienen).
        $pendientes = $filas->all();

        $tecnicos = $this->tecnicosConPartidos();

        $mapeados = DB::table('jugador_tm')->count();
        $porRevisar = DB::table('jugador_tm')->where('revisar', 1)->count();

        // Jugadores que ya tenés cargados con URL de Transfermarkt y todavía no
        // están atados. Mientras queden, conviene sembrar antes de bajar nada:
        // si no, el importador los vuelve a crear como personas nuevas.
        $conUrl = DB::table('jugadors')
            ->whereNotNull('transfermarkt_url')->where('transfermarkt_url', '!=', '')
            ->where('transfermarkt_url', 'like', '%/spieler/%')->count();
        // Pendiente = la URL no tiene fila en jugador_tm. NO se cuenta por
        // origen: el mapeo lo crea también el importador (origen='api'), así que
        // restar los origen='url' dejaba el cartel rojo puesto para siempre.
        $siembra = TmDetallePartido::estadoSiembra();
        $porSembrar = $siembra['pendientes'];
        $chocan = $siembra['conflictos'];
        $sembrados = max(0, $conUrl - $porSembrar);

        // Mapeos que apuntan a una ficha que ya no existe. Mientras estén, cada
        // partido donde aparezca ese jugador escribe un id fantasma: la fila se
        // rechaza por foreign key, pero antes le saca el dorsal al que sí está.
        $nRotos = TmDetallePartido::contarMapeosRotos();

        // Partidos con detalle cargado a los que todavía no se les preguntó por
        // los penales fallados (el importador no los leía hasta el 31/08/2026).
        // Ver `penales()`. Si la migración todavía no corrió, el cartel no sale.
        $sinPenalesRevisar = 0;
        if (Schema::hasColumn('import_partidos', 'penales_revisado_at')) {
            $sinPenalesRevisar = DB::table('import_partidos')
                ->whereNotNull('partido_id')->whereNotNull('external_id')
                ->whereIn('estado', ['aplicado', 'duplicado'])
                ->whereNull('penales_revisado_at')
                ->whereIn('partido_id', function ($sub) {
                    $sub->from('alineacions')->select('partido_id')->distinct();
                })
                ->distinct()->count('partido_id');
        }

        // Lo mismo para los tipos de gol: el olímpico no existía hasta el
        // 01/09/2026 y caía en «Jugada». Ver `tiposGol()`. Sólo cuentan los
        // partidos que tienen algún gol cargado: los otros no tienen nada que
        // corregir y no vale gastarles una llamada.
        $sinTiposGolRevisar = 0;
        if (Schema::hasColumn('import_partidos', 'tipos_gol_revisado_at')) {
            $sinTiposGolRevisar = DB::table('import_partidos')
                ->whereNotNull('partido_id')->whereNotNull('external_id')
                ->whereIn('estado', ['aplicado', 'duplicado'])
                ->whereNull('tipos_gol_revisado_at')
                ->whereIn('partido_id', function ($sub) {
                    $sub->from('gols')->select('partido_id')->distinct();
                })
                ->distinct()->count('partido_id');
        }

        // Partidos con un equipo vacío: el 0 de «Los clubes no coinciden.
        // Base: #0 vs #429». No depende de los filtros: es de toda la base.
        $sinEquipo = $this->partidosSinEquipoCount();

        $cuerpo = '<p class="sub"><a href="' . e(route('import_partidos.index')) . '">← Carga de partidos</a></p>'
            . '<h1>Detalle de los partidos</h1>'
            . '<p class="sub">Alineaciones, goles, tarjetas, cambios y árbitros. Cada partido es <b>una</b> llamada a la API, '
            . 'más una cada 50 jugadores que aparezcan por primera vez.</p>'

            . ($nRotos
                ? '<div class="err-box"><b>Hay ' . $nRotos . ' mapeo(s) roto(s).</b><br>'
                . 'Apuntan a fichas que ya no existen: se las llevó una fusión de personas o el borrado de '
                . 'huérfanas, y <code>jugador_tm</code> no tiene foreign key que lo impida. El importador ya no '
                . 'los usa, pero conviene limpiarlos.<br>'
                . '<a class="boton" style="margin-top:8px" href="' . e(route('import_detalles.mapeos')) . '">Ver los mapeos rotos</a>'
                . '</div>'
                : '')

            . ($porSembrar
                ? '<div class="err-box"><b>Antes de bajar nada, sembrá el mapeo.</b><br>'
                . 'Tenés <b>' . $porSembrar . '</b> jugador(es) con URL de Transfermarkt que todavía no están atados a su id. '
                . 'Si arrancás sin esto, el importador los va a crear de nuevo como personas duplicadas.<br>'
                . '<a class="boton" style="margin-top:8px" href="' . e(route('import_detalles.sembrar')) . '">Sembrar jugador_tm ahora</a>'
                . '</div>'
                : ($conUrl === 0
                    ? '<div class="diag"><b>No hay nada que sembrar.</b> Ningún jugador de la base tiene guardada su URL de '
                    . 'Transfermarkt (<code>jugadors.transfermarkt_url</code>): esa columna se llena sola cuando usás el '
                    . 'scraper de Transfermarkt en la ficha de un jugador, y hasta ahora sólo la tienen los DTs.<br>'
                    . 'No es un problema para arrancar: al no encontrar el mapeo, el importador igual busca al jugador en '
                    . 'la base por <b>apellido + fecha de nacimiento</b> antes de crearlo, y a partir de ahí lo deja atado '
                    . 'a su id de Transfermarkt para siempre. El riesgo que queda es un jugador que ya tengas cargado '
                    . 'con el apellido escrito distinto o sin fecha de nacimiento: ese se va a duplicar, y por eso las '
                    . 'altas quedan en <a href="' . e(route('import_detalles.revisar')) . '">jugadores por revisar</a>.</div>'
                    : '<div class="ok-box">Mapeo sembrado: los ' . $sembrados . ' jugadores que ya tenías con URL de '
                    . 'Transfermarkt están atados a su id.</div>'))

            . ($chocan
                ? '<div class="err-box"><b>Hay ' . $chocan . ' URL(s) que chocan con el mapeo.</b><br>'
                . 'Ese id de Transfermarkt ya está atado a <b>otra</b> ficha que también existe. La siembra no los '
                . 'pisa —los partidos ya cargados con ese id cuelgan de la otra ficha—, casi siempre es la misma '
                . 'persona cargada dos veces.<br>'
                . '<a class="boton" style="margin-top:8px" href="' . e(route('import_detalles.sembrar')) . '">Ver cuáles son</a>'
                . '</div>'
                : '')

            . '<div class="cards">'
            . $this->card($total, 'Partidos importados')
            . $this->card($listos, 'Con detalle', 'ok')
            . $this->card($total - $listos, 'Sin detalle', ($total - $listos) ? 'warn' : '')
            . $this->card($mapeados, 'Jugadores mapeados')
            . $this->card($porRevisar, 'Por revisar', $porRevisar ? 'warn' : '')
            . $this->card($nRotos, 'Mapeos rotos', $nRotos ? 'warn' : '')
            . $this->card($sinResultado, 'Sin resultado', $sinResultado ? 'warn' : '')
            . ($sinEquipo ? $this->card($sinEquipo, 'Con un equipo vacío', 'err') : '')
            . '</div>'

            . '<form method="get" style="margin:12px 0">'
            . '<select name="tecnico_id" class="s2" data-placeholder="todos los DT"><option value="">— todos los DT —</option>';
        foreach ($tecnicos as $t) {
            $cuerpo .= '<option value="' . (int) $t->id . '"' . ($tecnicoId === (int) $t->id ? ' selected' : '') . '>'
                . e($t->nombre) . ' (' . (int) $t->n . ')</option>';
        }
        $cuerpo .= '</select> '
            . '<input name="comp" value="' . e($comp) . '" placeholder="competencia, ej ARGC" size="14"> '
            . '<input name="ronda" value="' . e($ronda) . '" placeholder="fecha nº" size="8"> '
            . '<label><input type="checkbox" name="con_detalle" value="1"' . ($conDetalle ? ' checked' : '') . '> mostrar también los que ya tienen detalle</label> '
            . '<button>Filtrar</button>'
            . (($comp !== '' || $ronda !== '' || $tecnicoId)
                ? ' <a href="' . e(route('import_detalles.index')) . '">limpiar filtros</a>' : '')
            . '</form>'
            . (($comp !== '' || $ronda !== '')
                ? '<p class="sub">Filtrando por <b>' . e($comp !== '' ? $comp : 'todas') . '</b>'
                  . ($ronda !== '' ? ' · fecha <b>' . e($ronda) . '</b>' : '') . '.</p>'
                : '')

            . '<p class="acciones">'
            . '<a class="boton-sec" href="' . e(route('import_detalles.sembrar')) . '">Sembrar jugador_tm desde las URLs</a>'
            . '<a class="boton-sec" href="' . e(route('import_detalles.revisar')) . '">Jugadores por revisar (' . $porRevisar . ')</a>'
            . '<a class="boton-sec" href="' . e(route('import_detalles.clubes_tm')) . '">Clubes de Transfermarkt</a>'
            . '<a class="boton-sec" href="' . e(route('import_detalles.equipos_repetidos'))
            . '">Equipos repetidos</a>'
            . ($sinEquipo
                ? '<a class="boton-sec" href="' . e(route('import_detalles.equipos_vacios'))
                . '">Partidos con un equipo vacío (' . $sinEquipo . ')</a>'
                : '')
            . ($nRotos
                ? '<a class="boton-sec" href="' . e(route('import_detalles.mapeos')) . '">Mapeos rotos (' . $nRotos . ')</a>'
                : '')
            . '<a class="boton-sec" href="' . e(route('import_detalles.plantillas', array_filter(['tecnico_id' => $tecnicoId ?: null])))
            . '">Completar plantillas de lo ya cargado</a>'
            . ($sinResultado
                ? '<a class="boton-sec" href="' . e(route('import_detalles.resultados', array_filter(['tecnico_id' => $tecnicoId ?: null,
                    'comp' => $comp ?: null, 'ronda' => $ronda ?: null])))
                . '">Completar resultados (' . $sinResultado . ')</a>'
                : '')
            . ($sinPenalesRevisar
                ? '<a class="boton-sec" href="' . e(route('import_detalles.penales', array_filter(['tecnico_id' => $tecnicoId ?: null,
                    'comp' => $comp ?: null, 'ronda' => $ronda ?: null])))
                . '">Penales fallados sin revisar (' . $sinPenalesRevisar . ')</a>'
                : '')
            . ($sinTiposGolRevisar
                ? '<a class="boton-sec" href="' . e(route('import_detalles.tipos_gol', array_filter(['tecnico_id' => $tecnicoId ?: null,
                    'comp' => $comp ?: null, 'ronda' => $ronda ?: null])))
                . '">Tipos de gol sin revisar (' . $sinTiposGolRevisar . ')</a>'
                : '')
            . '</p>';

        if ($listos) {
            $paraRehacer = min(10, $listos);
            $cuerpo .= '<p class="acciones"><a class="boton-sec" href="'
                . e(route('import_detalles.tanda', array_filter(['tecnico_id' => $tecnicoId ?: null,
                    'n' => $paraRehacer, 'comp' => $comp ?: null, 'ronda' => $ronda ?: null, 'rehacer' => 1])))
                . '">Rehacer el detalle de los ' . $paraRehacer . ' más nuevos</a>'
                . ' <span class="sub">vuelve a bajarlos de Transfermarkt y pisa lo que ya tenían '
                . '(' . $paraRehacer . ' llamadas)</span></p>';
        }

        if ($dobles) {
            $cuerpo .= $this->cartelDobles($dobles, $filas, $marcadores);
        }

        if (empty($pendientes)) {
            $cuerpo .= '<div class="ok-box">No queda ningún partido sin detalle' . ($tecnicoId ? ' para este DT' : '') . '.</div>';
            return $this->pagina('Detalle de partidos', $cuerpo);
        }

        $paraTanda = min(10, count($pendientes));
        $cuerpo .= '<p class="acciones">'
            . '<a class="boton" href="' . e(route('import_detalles.tanda', array_filter(['tecnico_id' => $tecnicoId ?: null,
                'n' => $paraTanda, 'comp' => $comp ?: null, 'ronda' => $ronda ?: null])))
            . '">Bajar los primeros ' . $paraTanda . '</a>'
            . ' <span class="sub">≈ ' . $paraTanda . ' llamadas + las de jugadores nuevos</span> '
            . '<a class="boton-sec" href="' . e(route('import_detalles.tanda', array_filter(['tecnico_id' => $tecnicoId ?: null,
                'n' => 10, 'comp' => $comp ?: null, 'ronda' => $ronda ?: null, 'seguir' => 1])))
            . '">Bajar todos de a 10, solo</a>'
            . ' <span class="sub">encadena tandas hasta vaciar la lista; se puede parar</span></p>';

        $cuerpo .= '<div class="scroll"><table><thead><tr>'
            . '<th>Fecha</th><th>Competencia</th><th>Local</th><th></th><th>Visitante</th><th>Res.</th>'
            . '<th>gameId</th><th>Partido</th><th>Detalle</th><th></th></tr></thead><tbody>';

        $n = 0;
        foreach ($pendientes as $f) {
            if ($n++ >= 400) break;
            $tiene = isset($conAlineacion[(int) $f->partido_id]);
            $doble = isset($dobles[(int) $f->partido_id]) ? (int) $dobles[(int) $f->partido_id] : 0;
            $inc = $this->linkIncidencias(isset($fechas[(int) $f->partido_id]) ? $fechas[(int) $f->partido_id] : null);
            $cuerpo .= '<tr>'
                . '<td class="num">' . $this->diaDelPartido($f, isset($marcadores[(int) $f->partido_id]) ? $marcadores[(int) $f->partido_id] : null) . '</td>'
                . '<td>' . e($f->competencia_nombre) . '</td>'
                . '<td>' . e($f->local ? $f->club_nombre : $f->rival_nombre) . '</td>'
                . '<td class="num">vs</td>'
                . '<td>' . e($f->local ? $f->rival_nombre : $f->club_nombre) . '</td>'
                . '<td class="num">' . $this->resultado($f, isset($marcadores[(int) $f->partido_id]) ? $marcadores[(int) $f->partido_id] : null) . '</td>'
                . '<td class="num">' . e($f->external_id) . '</td>'
                . '<td class="num"><span class="id">#' . (int) $f->partido_id . '</span>'
                . ($doble ? ' <a class="err" href="'
                    . e(route('import_detalles.gameids', ['partido_id' => (int) $f->partido_id]))
                    . '" title="Este partido tiene ' . $doble . ' gameId distintos apuntándole: uno de ellos es '
                    . 'de otro partido"><b>×' . $doble . '</b></a>' : '')
                . '</td>'
                . '<td>' . ($tiene ? '<span class="ok">' . $conAlineacion[(int) $f->partido_id] . ' jugadores</span>' : '<span class="warn">—</span>') . '</td>'
                . '<td><a href="' . e(route('import_detalles.ver', ['partido_id' => (int) $f->partido_id])) . '">Ver</a>'
                . ' · <a href="' . e(route('import_detalles.bajar', ['partido_id' => (int) $f->partido_id])) . '"><b>Bajar</b></a>'
                . ($tiene ? ' · <a href="' . e(route('import_detalles.bajar', ['partido_id' => (int) $f->partido_id, 'forzar' => 1])) . '" class="err">Rehacer</a>' : '')
                . ($inc !== '' ? ' · ' . $inc : '')
                . '</td></tr>';
        }
        $cuerpo .= '</tbody></table></div>';
        if (count($pendientes) > 400) {
            $cuerpo .= '<p class="sub">Se muestran 400 de ' . count($pendientes) . '. Filtrá por DT para ver el resto.</p>';
        }

        return $this->pagina('Detalle de partidos', $cuerpo);
    }

    /**
     * El resultado que muestra la tabla.
     *
     * Sale de `partidos`, no de la fila de staging. El staging guarda el
     * marcador que tenía Transfermarkt el día que se bajó el fixture: si el
     * partido todavía no se había jugado, ahí quedó vacío para siempre. Al
     * bajar el detalle el marcador se escribe en `partidos.golesl/golesv`, y
     * esa es la única fuente que se actualiza.
     *
     * Recién si el partido no tiene marcador se cae al staging, y ahí hay que
     * darlo vuelta cuando el DT era visitante: el staging guarda goles a favor
     * y en contra DEL DT, y estas columnas muestran local y visitante.
     */
    private function resultado($fila, $partido)
    {
        if ($partido && $partido->golesl !== null && $partido->golesv !== null) {
            return (int) $partido->golesl . ':' . (int) $partido->golesv;
        }
        if ($fila->goles_favor === null || $fila->goles_contra === null) return ':';
        return $fila->local
            ? e($fila->goles_favor) . ':' . e($fila->goles_contra)
            : e($fila->goles_contra) . ':' . e($fila->goles_favor);
    }

    /**
     * La fecha que muestra la tabla. Misma regla que el resultado: sale de
     * `partidos`, no de la fila de staging.
     *
     * `import_partidos.dia` es la fecha que tenía Transfermarkt EL DÍA QUE SE
     * BAJÓ EL FIXTURE. Si después al partido lo adelantaron o lo postergaron,
     * esa columna se quedó con la vieja, y la pantalla anunciaba un partido ya
     * jugado para un día que todavía no llegó. El staging queda sólo como
     * respaldo para las filas que no tienen partido creado.
     *
     * Cuando las dos fechas no coinciden se marca con «≠» y el título del
     * recuadro dice la del staging: es la pista de que a ese partido lo movieron.
     */
    private function diaDelPartido($fila, $partido = null)
    {
        $base = ($partido && !empty($partido->dia)) ? substr((string) $partido->dia, 0, 10) : '';
        $stg  = !empty($fila->dia) ? substr((string) $fila->dia, 0, 10) : '';

        if ($base === '') return $stg !== '' ? e($stg) : '—';
        if ($stg === '' || $stg === $base) return e($base);

        return e($base) . ' <span class="warn" title="Transfermarkt lo tenía para el ' . e($stg)
            . ' cuando se bajó el fixture">≠</span>';
    }

    /**
     * La fecha del partido según el JSON de `/game/{id}` que ya se bajó.
     *
     * Devuelve `['dia' => 'Y-m-d H:i:s', 'hora_definida' => bool]`, o `dia` en
     * blanco si el JSON no la trae. `dateTimeUTC` viene en UTC: la conversión
     * la hace `date()`, que usa el timezone de `config/app.php`. Partiendo el
     * texto a mano, los partidos nocturnos se van al día siguiente.
     */
    private function diaDesdeJson($game)
    {
        $vacio = ['dia' => '', 'hora_definida' => false];
        if (!is_array($game)) return $vacio;

        $fecha = isset($game['baseDetails']['date']) && is_array($game['baseDetails']['date'])
            ? $game['baseDetails']['date'] : [];
        $raw = isset($fecha['dateTimeUTC']) ? (string) $fecha['dateTimeUTC'] : '';
        if ($raw === '') return $vacio;

        $ts = strtotime($raw);
        if (!$ts) return $vacio;

        return ['dia' => date('Y-m-d H:i:s', $ts), 'hora_definida' => !empty($fecha['isTimeDefined'])];
    }

    // ═══════════════════════════ UN PARTIDO ═══════════════════════════

    /** Vista previa: baja el partido y muestra qué cargaría, sin tocar la base. */
    public function ver(Request $request)
    {
        return $this->correrUno($request, false);
    }

    /** Baja y guarda. */
    public function bajar(Request $request)
    {
        return $this->correrUno($request, true);
    }

    /**
     * SOLO el marcador, sin tocar nada más.
     *
     * Para los partidos que Transfermarkt definió por penales: el listado del
     * fixture publica 90' + tanda en un solo número y no trae los penales
     * pateados, así que ni «Guardar, corregir horarios y cargar resultados» ni
     * «Resultados de lo ya cargado» pueden con ellos —los saltean a propósito,
     * porque cargar ese número sería inventar un partido—. La tanda separada
     * está únicamente en el detalle.
     *
     * «Bajar» tampoco alcanza cuando el partido ya tiene alineación cargada: se
     * planta, y «Rehacer» borraría lo que cargaste a mano. Esto baja el detalle
     * y escribe nada más que `golesl/golesv` (+ `penalesl/penalesv`).
     *
     * Cuesta 1 llamada.
     */
    public function marcador(Request $request)
    {
        set_time_limit(0);

        $partidoId = (int) $request->get('partido_id', 0);
        $gameId    = trim((string) $request->get('game_id', ''));
        $comp      = trim((string) $request->get('comp', ''));
        $torneoId  = (int) $request->get('torneo_id', 0);

        // El link de vuelta lleva `cache=1`: volver al fixture no tiene por qué
        // costar otra bajada de TM.
        $volver = $comp === '' ? ''
            : '<p class="sub"><a href="' . e(route('import_partidos.fixture',
                    array_filter(['comp' => $comp, 'torneo_id' => $torneoId ?: null, 'cache' => 1])))
                . '">← Volver al fixture</a></p>';

        if (!$partidoId) {
            return $this->pagina('Solo el marcador',
                $volver . '<p class="err-box">Falta <code>?partido_id=</code>.</p>');
        }

        // `forzar=1`: reemplazar un marcador que YA esta cargado. Lo usa el
        // control "Marcador con la tanda sumada", donde el resultado guardado se
        // sabe mal (entro con los penales sumados). Sin esto `soloMarcador()` no
        // hace nada: por diseno no pisa un resultado cargado.
        //
        // Se blanquea antes de llamar y, si TM no llega a escribir, se repone lo
        // que habia: un boton que deja el partido peor que como estaba no sirve.
        $forzar  = (string) $request->get('forzar', '0') === '1';
        $previo  = null;
        if ($forzar) {
            $previo = \App\Partido::find($partidoId);
            if ($previo) {
                $guardado = ['golesl' => $previo->golesl, 'golesv' => $previo->golesv,
                    'penalesl' => $previo->penalesl, 'penalesv' => $previo->penalesv];
                $previo->forceFill(['golesl' => null, 'golesv' => null,
                    'penalesl' => null, 'penalesv' => null])->save();
            } else {
                $forzar = false;
            }
        }

        $r = (new TmDetallePartido)->soloMarcador($partidoId, $gameId);

        if ($forzar && empty($r['escrito'])) {
            $previo->forceFill($guardado)->save();
        }

        $cuerpo = $volver
            . '<h1>Solo el marcador · partido #' . $partidoId . '</h1>'
            . '<p class="sub">Una llamada a <code>/game/' . e((string) $r['game_id']) . '</code>. '
            . 'Escribe únicamente el resultado y la tanda: no toca alineación, goles, tarjetas, cambios, '
            . 'árbitros ni técnicos, y nunca pisa un resultado que ya tengas cargado.</p>';

        if (!empty($r['error'])) {
            $cuerpo .= '<p class="err-box">' . e($r['error']) . '</p>';
        } elseif (!empty($r['escrito'])) {
            $cuerpo .= '<p class="ok-box">Cargado: <b>' . e((string) $r['marcador']) . '</b>'
                . (!empty($r['tanda']) ? ' y la tanda <b>' . e((string) $r['tanda']) . '</b>' : '')
                . '.</p>';
            if ($forzar) {
                $cuerpo .= '<p class="sub">Reemplacé lo que tenías cargado: <b>'
                    . e($guardado['golesl'] . ':' . $guardado['golesv']) . '</b>'
                    . ($guardado['penalesl'] !== null
                        ? ' (tanda ' . e($guardado['penalesl'] . '-' . $guardado['penalesv']) . ')' : '')
                    . '.</p>';
            }
        } else {
            $cuerpo .= '<p class="warn-box">No le cargué el marcador. El motivo está abajo.</p>';
            if ($forzar) {
                $cuerpo .= '<p class="sub">Dejé el que tenías: <b>'
                    . e($guardado['golesl'] . ':' . $guardado['golesv']) . '</b>.</p>';
            }
        }

        foreach ((array) $r['avisos'] as $a) {
            $cuerpo .= '<p class="sub">· ' . e($a) . '</p>';
        }

        $cuerpo .= '<p class="acciones"><a href="' . e(route('import_detalles.ver',
                ['partido_id' => $partidoId])) . '">Ver el detalle completo de este partido</a> '
            . '<span class="sub">(alineación e incidencias; gasta otra llamada)</span></p>';

        return $this->pagina('Solo el marcador', $cuerpo);
    }

    private function correrUno(Request $request, $escribir)
    {
        set_time_limit(0);

        $partidoId = (int) $request->get('partido_id', 0);
        // El campo acepta la URL entera de Transfermarkt, no sólo el número:
        // copiar la barra de direcciones es lo natural.
        $pegado    = trim((string) $request->get('game_id', ''));
        $gameId    = $this->gameIdDesde($pegado);
        // Ojo con el vacío: si el campo VINO en la URL pero llegó sin nada, el
        // usuario apretó el botón sin pegar. Volver a salir a buscar ahí sería
        // gastar créditos para mostrarle exactamente la misma pantalla.
        $malPegado = $request->has('game_id') && $gameId === '';
        $forzar    = (string) $request->get('forzar', '0') === '1';

        // Si el gameId viene en la URL es porque lo eligió el usuario entre los
        // candidatos: si el partido baja bien, se anota para no volver a preguntar.
        $elegido = $gameId !== '';

        $fila = null;
        if ($partidoId) {
            $fila = DB::table('import_partidos')->where('partido_id', $partidoId)
                ->whereNotNull('external_id')->whereIn('estado', self::ESTADOS_ATADOS)->orderBy('id', 'desc')->first();
            if ($fila && $gameId === '') $gameId = (string) $fila->external_id;
        }

        // Sin gameId en el staging lo buscamos en Transfermarkt: con los dos
        // clubes y la fecha alcanza. Así "Rehacer" anda en cualquier partido y
        // no sólo en los que pasaron por el importador de DTs.
        // Si pegó algo y no se pudo sacar el gameId, NO se sale a buscar: sería
        // gastar créditos para volver a la misma pantalla. Se le dice qué pasó.
        $buscado    = null;
        $noGuardado = '';   // por qué el gameId encontrado no llegó a la base
        $desatados  = [];   // gameId que dejaron de apuntar a este partido
        if ($partidoId && $gameId === '' && !$malPegado) {
            $buscador = new TmBuscarGameId;
            $buscado  = $buscador->buscar($partidoId);

            if (!empty($buscado['game_id'])) {
                $gameId = (string) $buscado['game_id'];

                // El resultado de anotar() NO se puede ignorar. Se ignoraba, y
                // el efecto era esta pantalla mostrando «gameId 4618774» tan
                // campante mientras la fila no se escribía: el partido seguía
                // en «ya buscados y sin gameId» para siempre y no había forma
                // de saber por qué. Un guardado que falla en silencio es peor
                // que uno que falla a los gritos.
                if (!$buscador->anotar($partidoId, $gameId, 'encontrado solo por ' . $buscado['como'])) {
                    $noGuardado = $buscador->ultimoError !== ''
                        ? $buscador->ultimoError
                        : 'no sé por qué (anotar() devolvió false sin motivo)';
                }

                $desatados = array_merge($desatados, $buscador->desatados);

                $fila = DB::table('import_partidos')->where('partido_id', $partidoId)
                    ->whereNotNull('external_id')->orderBy('id', 'desc')->first();
            }
        }

        if (!$partidoId || $gameId === '') {
            $error = '';

            if ($malPegado && $pegado === '') {
                $error = 'El campo llegó <b>vacío</b>. El texto gris que ves en el recuadro es sólo un ejemplo, '
                    . 'no un valor cargado: hay que <b>escribir o pegar adentro</b> la URL y recién ahí apretar '
                    . 'el botón.';
            } elseif ($malPegado) {
                $error = 'No pude sacar un gameId de «' . e($pegado) . '». Tiene que ser la URL de la <b>ficha del '
                    . 'partido</b> en Transfermarkt (la que lleva <code>/spielbericht/</code>) o el número solo. '
                    . 'La URL del club, la del torneo o la de una fecha no alcanzan: no dicen cuál es el partido.';
            }

            return $this->pagina('Detalle', $this->sinGameId($partidoId, $buscado, $error));
        }

        // ─────────────── El gameId tiene que ser de ESTE partido ───────────────
        // Se pregunta ANTES de bajar nada. El orden era al revés —importar()
        // primero, anotar() después— y eso dejaba una trampa: con un gameId que
        // ya era de otro partido, la vista previa se dibujaba igual y el botón
        // «Rehacer y guardar» quedaba ARRIBA del cartel rojo. Ese botón vuelve a
        // entrar por este mismo camino con escribir=1, así que ESCRIBÍA la
        // alineación, los goles y las tarjetas del otro partido y recién después
        // fallaba al anotar, mostrando otra vez el mismo cartel. El único freno
        // en el medio es que los clubes apareen, y en el caso típico —el mismo
        // par de equipos una semana antes— aparean.
        //
        // Nada que escriba puede correr antes de esta pregunta.
        $ajenos = $this->duenosDelGameId($gameId, $partidoId);
        if ($ajenos) {
            return $this->pagina('Detalle', $this->gameIdAjeno($partidoId, $gameId, $ajenos, $elegido));
        }

        // ─────────────── Y este partido tiene que tener UN SOLO gameId ───────────────
        // El espejo de la pregunta de arriba, y el agujero que aquélla no ve: un
        // gameId libre puede igual estar apuntando a un partido que YA es de
        // otro gameId. Pasa con las llaves de ida y vuelta cuando en la base
        // está cargada una sola mitad —mismo par de equipos, pocos días— y el
        // apareo por cercanía le pega las dos fichas al mismo partido. El que
        // baje primero le escribe su alineación y el otro rebota con «ya tiene
        // alineación cargada», que es un cartel que no explica nada.
        $otrosIds = $this->gameIdsDelPartido($partidoId, $gameId);
        if ($otrosIds) {
            return $this->pagina('Detalle', $this->partidoDosGameIds($partidoId, $gameId, $otrosIds));
        }

        // &fotos=0 para no gastar una llamada por cada persona nueva.
        $fotos = (string) $request->get('fotos', '1') !== '0';

        // `inferir_clubes => false` cuando el gameId lo eligió el usuario y todavía
        // no está atado a este partido: ahí el apareo de clubes es lo ÚNICO que
        // dice si el gameId es el correcto, y el «2do rescate» de `orientar()`
        // —deducir el club que falta— lo daba por bueno siempre. Ver el caso
        // #4652 en `TmDetallePartido::$inferirClubes`.
        $gameIdSinAtar = $elegido && !($fila && (string) $fila->external_id === (string) $gameId);

        $r = (new TmDetallePartido)->importar($partidoId, $gameId,
            ['escribir' => $escribir, 'forzar' => $forzar, 'fotos' => $fotos,
                'inferir_clubes' => !$gameIdSinAtar]);

        // El importador aborta si los clubes no aparean, así que llegar hasta acá
        // sin error es la confirmación de que el gameId elegido era el correcto.
        //
        // Pero SÓLO al guardar. Anotar desde la vista previa era el segundo
        // agujero del caso #4652: mirar un candidato ya lo dejaba atado al
        // partido —y `desatarOtras()` le borraba el gameId bueno que ya estaba
        // guardado— sin que el usuario hubiera confirmado nada. Mirar no escribe.
        if ($elegido && $escribir && empty($r['error'])) {
            $anotador = new TmBuscarGameId;
            if (!$anotador->anotar($partidoId, $gameId, 'elegido entre los candidatos de Transfermarkt')) {
                $noGuardado = $anotador->ultimoError !== ''
                    ? $anotador->ultimoError
                    : 'no sé por qué (anotar() devolvió false sin motivo)';
            }

            $desatados = array_merge($desatados, $anotador->desatados);

            // La fila que se relee tiene que ser la de DESPUÉS de anotar: si se
            // reusa la que se leyó al principio, la pantalla sigue mostrando el
            // gameId viejo en el encabezado y parece que no se guardó nada.
            $fila = DB::table('import_partidos')->where('partido_id', $partidoId)
                ->whereNotNull('external_id')->whereIn('estado', self::ESTADOS_ATADOS)->orderBy('id', 'desc')->first();
        }

        $cuerpo = '<p class="sub"><a href="' . e(route('import_detalles.index')) . '">← Detalle de los partidos</a></p>'
            . '<h1>' . ($escribir ? 'Detalle cargado' : 'Vista previa') . ' · partido #' . $partidoId . '</h1>'
            . '<p class="sub"><a href="' . e(route('import_detalles.livefutbol', ['partido_id' => $partidoId]))
            . '">¿Transfermarkt lo trae incompleto? Cargarlo desde LiveFutbol →</a></p>';

        // LA FECHA DEL ENCABEZADO SALE DE `partidos`, NO DEL STAGING.
        // `import_partidos.dia` es la que tenía Transfermarkt el día que se bajó
        // el fixture: a un partido adelantado o postergado después de eso, esta
        // pantalla lo anunciaba para un día que no era (uno jugado el viernes
        // titulado como del domingo). Y como el JSON del detalle YA está bajado,
        // de yapa se puede comparar contra la fecha que TM tiene hoy sin gastar
        // una sola llamada.
        $partidoRow = DB::table('partidos')->where('id', $partidoId)->select('id', 'dia')->first();
        $diaBase = ($partidoRow && $partidoRow->dia) ? substr((string) $partidoRow->dia, 0, 10) : '';
        $tmFecha = $this->diaDesdeJson(isset($r['crudo']) ? $r['crudo'] : null);
        $diaTm   = $tmFecha['dia'] !== '' ? substr($tmFecha['dia'], 0, 10) : '';

        if ($fila) {
            $mapa = $this->mapaFechas([$partidoId]);
            $inc  = $this->linkIncidencias(isset($mapa[$partidoId]) ? $mapa[$partidoId] : null,
                'Incidencias del partido →');
            $cuerpo .= '<p class="sub">' . e($fila->club_nombre . ' vs ' . $fila->rival_nombre)
                . ' · ' . e($diaBase !== '' ? $diaBase : substr((string) $fila->dia, 0, 10))
                . ' · ' . e((string) $fila->competencia_nombre)
                . ' · gameId ' . e($gameId) . ' · ' . (int) $r['llamadas'] . ' llamada(s) a la API'
                . ($inc !== '' ? ' · ' . $inc : '') . '</p>';
        }

        // Las dos fechas no coinciden: se avisa y se deja que decida el usuario.
        // NO se corrige solo, y no es una formalidad: Transfermarkt guarda la
        // fecha ORIGINAL de los partidos postergados, así que cuando difieren
        // el que suele estar bien es el nuestro. Pisarla de prepo cambiaría un
        // dato bueno por uno viejo sin que nadie se entere.
        if ($diaBase !== '' && $diaTm !== '' && $diaTm !== $diaBase) {
            // Sin hora definida en TM (`isTimeDefined` en false) sólo se cambia
            // el día: la hora que ya está cargada es mejor que un 00:00 inventado.
            $nueva = $tmFecha['hora_definida']
                ? $tmFecha['dia']
                : $diaTm . ' ' . (strlen((string) $partidoRow->dia) >= 19
                    ? substr((string) $partidoRow->dia, 11, 8) : '00:00:00');

            $corridos = (int) round((strtotime($diaTm) - strtotime($diaBase)) / 86400);

            $cuerpo .= '<div class="warn-box"><b>La fecha no coincide.</b> Vos lo tenés el <b>'
                . e($diaBase) . '</b> y Transfermarkt lo da el <b>' . e($diaTm) . '</b> ('
                . ($corridos > 0 ? $corridos . ' día(s) después' : abs($corridos) . ' día(s) antes')
                . ($tmFecha['hora_definida'] ? ', ' . e(substr($tmFecha['dia'], 11, 5)) . ' hs' : ', sin hora definida')
                . ').<br>Bajar el detalle <b>no toca la fecha</b>: se guarda igual y el partido queda con el día '
                . 'que vos tenés. Ojo antes de corregir — a los partidos postergados TM les deja la fecha '
                . '<b>original</b>, y en ese caso el que está bien es el tuyo. Corregilo sólo si el que se movió '
                . 'fue el tuyo.'
                . '<p class="acciones"><a class="boton" href="'
                . e(route('import_detalles.fecha', ['partido_id' => $partidoId, 'dia' => $nueva]))
                . '">Poner el ' . e($diaTm) . '</a></p></div>';
        }

        if ($noGuardado !== '') {
            $cuerpo .= '<div class="err-box"><b>El gameId ' . e($gameId) . ' no se pudo guardar.</b> '
                . e($noGuardado) . '<br>Lo de abajo se bajó igual y es correcto, pero como la fila no '
                . 'quedó escrita, este partido va a seguir apareciendo en «ya buscados y sin gameId» '
                . 'y cada vez que entres acá se va a volver a pagar la búsqueda.</div>';
        }

        // Desatar un gameId es un cambio de datos: si no se avisa, el partido
        // dejó de apuntar a donde apuntaba y nadie se enteró.
        if ($desatados) {
            $cuerpo .= '<div class="ok-box">Este partido ahora es el gameId <b>' . e($gameId) . '</b>. '
                . 'Le saqué el gameId ' . e(implode(', ', array_unique($desatados)))
                . ' a la(s) otra(s) fila(s) del staging que también decían ser este partido, así que ya no lo '
                . 'pueden volver a ganar (el número viejo queda escrito en su <code>motivo</code>).</div>';
        }

        if ($r['error']) {
            $cuerpo .= '<div class="err-box">' . e($r['error']) . '</div>';
        } elseif ($escribir && $r['escrito']) {
            $fallidas = isset($r['fallidas']) ? (int) $r['fallidas'] : 0;
            $cuerpo .= $fallidas
                ? '<div class="err-box">Guardado, pero la base rechazó <b>' . $fallidas . '</b> fila(s). '
                . 'Mirá los avisos para saber cuáles.</div>'
                : '<div class="ok-box">Guardado.</div>';
        } elseif (!$escribir) {
            // Si el partido ya tiene detalle, el único guardado posible es
            // rehacerlo: el botón lo dice y lleva forzar=1.
            //
            // EL BOTÓN LLEVA EL `game_id` QUE ESTÁS VIENDO. No lo llevaba, y el
            // efecto era este: corregías un gameId equivocado pasándolo por la
            // URL, la vista previa mostraba el partido correcto, apretabas el
            // botón… y como el link no lo arrastraba, `bajar` volvía a sacar el
            // gameId del staging —el equivocado— y te devolvía el mismo error,
            // gastando una llamada. Es el mismo bug que el `cache=1` del
            // fixture: la acción tiene que operar sobre los datos que la
            // pantalla le mostró al usuario, no sobre otra fuente.
            //
            // `fotos` va por lo mismo: si mirás con &fotos=0 para no gastar,
            // guardar no puede ponerse a bajar fotos por su cuenta.
            $yaTiene = DB::table('alineacions')->where('partido_id', $partidoId)->exists();
            $cuerpo .= '<p class="acciones"><a class="boton" href="'
                . e(route('import_detalles.bajar', [
                    'partido_id' => $partidoId,
                    'game_id'    => $gameId !== '' ? $gameId : null,
                    'fotos'      => $fotos ? null : 0,
                    'forzar'     => ($yaTiene || $forzar) ? 1 : null,
                ]))
                . '">' . ($yaTiene ? 'Rehacer y guardar' : 'Guardar esto') . '</a>'
                . ($yaTiene ? ' <span class="sub">reemplaza alineación, goles, tarjetas, cambios, penales fallados '
                    . 'y árbitros de este partido (los penales «Convirtieron» no se tocan)</span>' : '')
                . '</p>';

            // Mirar no ata. Antes la vista previa anotaba el gameId sola, y eso
            // desataba el que el partido ya tenía: si el candidato estaba mal,
            // el bueno se perdía sin que nadie hubiera confirmado nada. Ahora se
            // ata al guardar, y hay que decirlo o parece que no se guardó.
            if ($gameIdSinAtar && empty($r['error'])) {
                $cuerpo .= '<p class="sub">El gameId <b>' . e($gameId) . '</b> todavía <b>no quedó atado</b> a '
                    . 'este partido: se ata recién cuando guardás, y ahí deja de apuntar el que tuviera antes. '
                    . 'Mirar no escribe nada.</p>';
            }
        }

        $p = $r['plan'];
        $cuerpo .= '<div class="cards">'
            . $this->card(count($p['alineacions']), 'Alineación')
            . $this->card(count($p['gols']), 'Goles')
            . $this->card(count($p['tarjetas']), 'Tarjetas')
            . $this->card(count($p['cambios']), 'Cambios')
            . $this->card(count(isset($p['penals']) ? $p['penals'] : []), 'Penales fallados')
            . $this->card(count($p['arbitros']), 'Árbitros')
            . $this->card(count(isset($p['tecnicos']) ? $p['tecnicos'] : []), 'Técnicos')
            . $this->card(count(isset($p['plantillas']) ? $p['plantillas'] : []), 'A la plantilla')
            . $this->card(count($r['creados']['jugadores']), 'Jugadores nuevos', count($r['creados']['jugadores']) ? 'warn' : '')
            . '</div>';

        // Las incidencias de `incidencias` (quitas de puntos). Van acá arriba,
        // pegadas al resumen, porque la pregunta «¿este partido tiene alguna?»
        // se contesta antes de tocar nada: hasta ahora había que salir al
        // listado del torneo y buscarlo a ojo.
        $cuerpo .= $this->bloqueIncidenciasPartido($partidoId);

        if (!empty($r['avisos'])) {
            $cuerpo .= '<h2>Avisos</h2><div class="diag">';
            foreach ($r['avisos'] as $a) $cuerpo .= '<div class="warn">• ' . $this->avisoHtml($a) . '</div>';
            $cuerpo .= '</div>';
        }

        if (!empty($r['creados']['jugadores'])) {
            $cuerpo .= '<h2>Jugadores que no estaban en la base</h2><div class="diag">';
            foreach ($r['creados']['jugadores'] as $j) $cuerpo .= '<div>• ' . e($j) . '</div>';
            $cuerpo .= '</div>';
        }

        if (!empty($r['creados']['arbitros'])) {
            $cuerpo .= '<h2>Árbitros que no estaban en la base</h2><div class="diag">';
            foreach ($r['creados']['arbitros'] as $a) $cuerpo .= '<div>• ' . e($a) . '</div>';
            $cuerpo .= '</div>';
        }

        if (!empty($r['creados']['tecnicos'])) {
            $cuerpo .= '<h2>Técnicos que no estaban en la base</h2><div class="diag">'
                . '<p class="sub">Se crean con su URL de Transfermarkt, así que van a aparecer solos '
                . 'en la lista de Carga de partidos y les vas a poder sondear los suyos.</p>';
            foreach ($r['creados']['tecnicos'] as $t) $cuerpo .= '<div>• ' . e($t) . '</div>';
            $cuerpo .= '</div>';
        }

        $cuerpo .= $this->bloque('Alineación', $p['alineacions'], ['_equipo' => 'Equipo', 'tipo' => 'Tipo',
            '_nombre' => 'Jugador', 'dorsal' => 'Dorsal', '_fuente' => 'De dónde sale el dorsal',
            'orden' => 'Puesto']);
        // El minuto y el descuento se muestran juntos («90+6»): son dos columnas
        // en la base pero un solo dato para leer. `_min` empieza con guión bajo,
        // así que es de puro display y no llega a la base.
        $conMin = function ($filas) {
            foreach ($filas as &$fila) {
                $fila['_min'] = \App\Services\MinutoHelper::texto(
                    isset($fila['minuto']) ? $fila['minuto'] : null,
                    isset($fila['adicionado']) ? $fila['adicionado'] : null, '');
            }
            unset($fila);
            return $filas;
        };

        $cuerpo .= $this->bloque('Goles', $conMin($p['gols']), ['_min' => 'Min', '_nombre' => 'Jugador',
            '_equipo' => 'Equipo', 'tipo' => 'Tipo', '_fuente' => 'Texto de Transfermarkt']);
        $cuerpo .= $this->bloque('Tarjetas', $conMin($p['tarjetas']), ['_min' => 'Min', '_nombre' => 'Jugador',
            '_equipo' => 'Equipo', 'tipo' => 'Tipo', '_fuente' => 'Texto de Transfermarkt']);
        $cuerpo .= $this->bloque('Cambios', $conMin($p['cambios']), ['_min' => 'Min', 'tipo' => 'Tipo',
            '_nombre' => 'Jugador', '_equipo' => 'Equipo', '_fuente' => 'Cómo lo deduje']);
        if (!empty($p['penals'])) {
            $cuerpo .= '<p class="sub" style="margin-top:24px">Los <b>penales fallados</b> se cargan con una fila '
                . 'por protagonista, igual que cuando los cargás a mano: el que lo tiró afuera va como '
                . '<b>Errado</b>, y en uno atajado van los dos — el pateador como <b>Atajado</b> y el arquero '
                . 'como <b>Atajó</b>. Los penales <b>convertidos</b> no salen en esta tabla: son un gol de tipo '
                . 'Penal y su fila «Convirtieron» se le crea al arquero al final.</p>';
        }
        $cuerpo .= $this->bloque('Penales fallados', $conMin(isset($p['penals']) ? $p['penals'] : []),
            ['_min' => 'Min', '_nombre' => 'Jugador', '_equipo' => 'Equipo', 'tipo' => 'Tipo',
             '_fuente' => 'Texto de Transfermarkt']);
        $cuerpo .= $this->bloque('Árbitros', $p['arbitros'],
            ['tipo' => 'Rol', '_nombre' => 'Árbitro', '_fuente' => 'Texto de Transfermarkt']);

        if (!empty($r['crudo_arbitros'])) {
            $cuerpo .= '<h2>Árbitros · crudo de Transfermarkt</h2>'
                . '<p class="sub">Tal como viene en el JSON. Es lo que hace falta para leer el rol de verdad '
                . 'en vez de inferirlo por la posición.</p>'
                . '<pre>' . e(json_encode($r['crudo_arbitros'],
                    JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '</pre>';
        }
        $cuerpo .= $this->bloque('Técnicos', isset($p['tecnicos']) ? $p['tecnicos'] : [],
            ['_equipo' => 'Equipo', '_nombre' => 'DT', '_estado' => 'Estado']);

        if (!empty($p['plantillas'])) {
            $cuerpo .= '<p class="sub" style="margin-top:24px">Los ' . count($p['plantillas']) . ' jugadores de arriba '
                . 'también se suman a la <b>plantilla</b> de su equipo en este torneo. Sin eso, la pantalla de '
                . '<code>/admin/alineaciones</code> no los ofrece en los desplegables y no se puede editar el partido a mano. '
                . 'Se usa la plantilla que el equipo ya tenga en <b>cualquier grupo del torneo</b> —una por torneo, aunque '
                . 'después pase de zona a fase final— y sólo se crea una nueva si no existía ninguna. '
                . 'A los que ya estén en la plantilla no se les toca el dorsal.</p>';
        }

        if ((string) $request->get('crudo', '0') === '1' && $r['crudo']) {
            $cuerpo .= '<h2>JSON crudo</h2><pre>' . e(json_encode($r['crudo'],
                    JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '</pre>';
        } else {
            $cuerpo .= '<p class="sub"><a href="' . e($request->fullUrl() . (strpos($request->fullUrl(), '?') === false ? '?' : '&') . 'crudo=1')
                . '">Ver el JSON crudo del partido</a> — útil cuando algo no se reconoce.</p>';
        }

        return $this->pagina('Detalle del partido', $cuerpo);
    }

    /**
     * Qué mostrar cuando la búsqueda automática no pudo decidir sola.
     *
     * Casi nunca es que TM no tenga el partido: es que hay dos o tres que
     * podrían serlo y no hay con qué desempatar (los clubes no están atados en
     * `equipo_tm`). Entonces no se manda al usuario a buscar la URL: se le
     * muestran los candidatos con fecha y nombres, y elige de un clic. Lo que
     * elige queda anotado, así que el partido no vuelve a preguntar.
     */
    private function sinGameId($partidoId, $buscado, $error = '')
    {
        if (!$partidoId) {
            return '<p class="err">Falta <code>?partido_id=</code>.</p>';
        }

        $encabezado = $error !== '' ? '<div class="err-box">' . $error . '</div>' : '';

        $candidatos = isset($buscado['candidatos']) ? $buscado['candidatos'] : [];

        $html = '<h1>' . ($candidatos ? '¿Cuál de estos es?' : 'No encontré este partido en Transfermarkt') . '</h1>'
            . '<p class="sub">' . $this->resumenPartido($partidoId) . '</p>'
            . $encabezado;

        if ($candidatos) {
            $html .= '<p class="sub">Estos son los partidos de Transfermarkt que podrían ser éste. '
                . 'No elijo yo porque los equipos no están atados a sus clubes de Transfermarkt y un gameId '
                . 'equivocado escribe la alineación de otro partido. Elegí vos y queda anotado para siempre.</p>'
                . '<div class="scroll"><table><thead><tr><th>Fecha</th><th>Partido en Transfermarkt</th>'
                . '<th>gameId</th><th></th><th></th></tr></thead><tbody>';

            foreach ($candidatos as $c) {
                $html .= '<tr>'
                    . '<td class="num">' . e((string) $c['dia']) . '</td>'
                    . '<td>' . e($c['local']) . ' vs ' . e($c['visita']) . '</td>'
                    . '<td class="num gris">' . e($c['game_id']) . '</td>'
                    . '<td><a href="' . e(\App\Services\Controles::TM_PARTIDO . $c['game_id'])
                    . '" target="_blank" rel="noopener">ver en TM</a></td>'
                    . '<td><a class="boton" href="'
                    . e(route('import_detalles.ver', ['partido_id' => (int) $partidoId, 'game_id' => $c['game_id']]))
                    . '">Es éste →</a></td>'
                    . '</tr>';
            }

            $html .= '</tbody></table></div>'
                . '<p class="sub">«Es éste» abre la vista previa: muestra qué va a escribir <b>antes</b> de tocar '
                . 'nada, y si los equipos no aparean con los de la base te avisa ahí mismo.</p>';
        } else {
            $html .= '<p class="sub">Para bajarle el detalle hace falta el <b>gameId</b> de Transfermarkt. '
                . 'Lo busqué en el staging, en el fixture de los dos clubes, en los partidos de los DTs '
                . 'y en el fixture de la competencia del torneo, y no apareció. La tabla de abajo dice '
                . 'qué contestó cada uno.</p>';
        }

        if (!empty($buscado['avisos'])) {
            $html .= '<div class="diag">';
            foreach ($buscado['avisos'] as $a) {
                $html .= '<div class="warn">• ' . e($a) . '</div>';
            }
            $html .= '</div>';
        }

        // El rastro es lo que convierte "no lo encontré" en un diagnóstico: dice si
        // cada fuente contestó, cuántos partidos trajo y de qué temporada. Sin eso,
        // "TM no lo tiene" y "TM me contestó el campeonato de este año" se ven igual.
        if (!empty($buscado['partida'])) {
            $html .= '<h2>Con qué arranqué</h2>'
                . '<p class="sub">' . e((string) $buscado['partida']) . '</p>';
        }

        if (!empty($buscado['rastro'])) {
            $html .= '<h2>Qué contestó cada fuente</h2>'
                . '<p class="sub">Mirá la columna <b>Período</b>: si el día del partido no cae adentro, '
                . 'esa fuente estaba mirando otra temporada y por eso no lo tenía.</p>'
                . '<div class="scroll"><table><thead><tr><th>Fuente</th><th>Partidos</th>'
                . '<th>Temporadas TM</th><th>Período</th><th>Qué pasó</th></tr></thead><tbody>';

            foreach ($buscado['rastro'] as $r) {
                $temps = !empty($r['temporadas']) ? implode(', ', $r['temporadas']) : '—';
                $per   = (!empty($r['desde']) && !empty($r['hasta']))
                    ? $r['desde'] . ' → ' . $r['hasta'] : '—';

                $html .= '<tr>'
                    . '<td>' . e((string) $r['fuente']) . '</td>'
                    . '<td class="num">' . ($r['partidos'] === null ? '—' : (int) $r['partidos']) . '</td>'
                    . '<td class="num gris">' . e($temps) . '</td>'
                    . '<td class="num">' . e($per) . '</td>'
                    . '<td>' . e((string) $r['nota']) . '</td>'
                    . '</tr>';
            }

            $html .= '</tbody></table></div>';
        }

        $html .= $this->comoCompletarTorneo($buscado);

        $html .= '<p class="sub"><b>Para que se rehaga solo la próxima vez</b>, alcanza con cualquiera de estas: '
            . 'que los dos equipos estén atados a su club de Transfermarkt en <code>equipo_tm</code> '
            . '(el sondeo del DT aprende esos mapeos solo); que los DTs del partido tengan cargada su '
            . 'URL de Transfermarkt; o que el torneo tenga cargado su <b>id de competencia</b> de '
            . 'Transfermarkt (Editar torneo → transfermarkt.com).</p>'
            . '<p class="sub"><b>Ojo con los campeonatos ya terminados.</b> Todas las rutas de fixture de '
            . 'la API devuelven la temporada <b>en curso</b> e ignoran el año que se les pide (verificado). '
            . 'Lo único que va hacia atrás en el tiempo son los partidos del DT, así que en un partido '
            . 'viejo la vía rápida es cargarle la URL de Transfermarkt a los DTs que lo dirigieron — '
            . 'o pegar la del partido, acá abajo.</p>';

        // Antes acá había un link al importador VIEJO (el de promiedos /
        // livefutbol, con tres campos de URL). Confundía por dos motivos: no se
        // entendía qué URL había que pegar, y ese camino usa otro escritor de
        // incidencias, sin los arreglos del importador nuevo (roles de árbitro
        // leídos y no inferidos, gol olímpico, penales, plantillas). Lo que hay
        // que pegar es la URL del partido EN TRANSFERMARKT, y el que la usa es
        // este importador.
        $html .= '<h2>Cargarlo a mano</h2>'
            . '<p class="sub">Si ya sabés cuál es el partido en Transfermarkt, abrí <b>su ficha</b> (la página del '
            . 'partido, no la del club ni la del torneo) y copiá acá la barra de direcciones. No recortes nada: de '
            . 'la URL saco el <b>gameId</b> solo. También podés pegar el número pelado. Queda así: '
            . '<code>transfermarkt.com/spielbericht/index/spielbericht/<b>4643374</b></code>.</p>'
            . '<form method="get" action="' . e(route('import_detalles.ver')) . '" class="acciones">'
            . '<input type="hidden" name="partido_id" value="' . (int) $partidoId . '">'
            // El placeholder NO puede parecer un valor ya cargado: con una URL
            // completa de ejemplo, se aprieta el botón creyendo que está puesta.
            . '<input type="text" name="game_id" size="70" required '
            . 'placeholder="pegá acá la URL del partido en Transfermarkt…"> '
            . '<button class="boton" type="submit">Ver qué trae →</button>'
            . '</form>'
            . '<p class="sub">Eso abre la <b>vista previa</b>: muestra la alineación, los goles, las tarjetas y los '
            . 'árbitros que va a escribir <b>antes</b> de tocar nada, y si los equipos no aparean con los de la base '
            . 'te avisa ahí mismo. Se guarda recién cuando lo confirmás, y ahí el gameId queda anotado para siempre: '
            . 'de ahí en más este partido se rehace solo.</p>'
            . '<p class="sub">Si el partido no está en Transfermarkt, queda el importador viejo, que carga las '
            . 'incidencias pegando la URL de <b>promiedos</b> o <b>livefutbol</b>: '
            . '<a href="' . e(route('fechas.importarPartido', ['partidoId' => (int) $partidoId])) . '">'
            . 'importar desde otra fuente</a>.</p>';

        return $html;
    }

    /**
     * Los pasos concretos para completarle al torneo lo que le falta de TM.
     *
     * El id de competencia y el seasonId no se pueden adivinar desde acá, pero
     * SÍ se puede llevar al usuario derecho a la página donde están: el fixture
     * del club en esa temporada lista los partidos agrupados por competencia, y
     * de esos links salen los dos datos. Decirle "cargalos" sin el link es
     * mandarlo a buscar a mano lo que ya sabemos dónde está.
     *
     * La temporada del link es TENTATIVA: se usa la del torneo si está cargada
     * y si no el año del partido menos uno (que es lo que vale para los
     * campeonatos de año calendario). Si no es esa, el desplegable de la propia
     * página de TM la cambia.
     */
    private function comoCompletarTorneo($buscado)
    {
        $ctx = isset($buscado['contexto']) && is_array($buscado['contexto']) ? $buscado['contexto'] : [];
        $t   = isset($ctx['torneo']) && is_array($ctx['torneo']) ? $ctx['torneo'] : null;

        if (!$t) {
            return '';
        }

        $nombre = trim($t['nombre'] . ' ' . $t['year']);
        $ajena  = isset($ctx['temporada_ajena']) ? $ctx['temporada_ajena'] : null;

        // Si TM está devolviendo otra temporada, cargarle los ids al torneo no
        // cambia nada para este partido: la API no sabe traer campeonatos
        // terminados. Mandarlo a cargarlos igual sería hacerle perder el tiempo.
        if ($ajena !== null) {
            return '<h2>Cómo completarlo</h2>'
                . '<p class="sub">Para <b>este</b> partido no hay nada que cargar. Transfermarkt está '
                . 'devolviendo otra temporada (' . e((string) $ajena) . ') y sus rutas de fixture ignoran '
                . 'el año que se les pide, así que un partido de un campeonato ya terminado no se puede '
                . 'encontrar por la API. La salida es pegar la URL a mano, acá abajo. '
                . 'Cargarle al torneo su id de competencia sigue valiendo la pena, pero para los partidos '
                . 'del campeonato <b>en curso</b>.</p>';
        }

        if ($t['comp'] !== '') {
            return '';
        }

        $anio      = (int) substr((string) (isset($ctx['dia']) ? $ctx['dia'] : ''), 0, 4);
        $tentativa = $t['season'] !== '' ? $t['season'] : (string) ($anio - 1);

        $html = '<h2>Cómo completarlo</h2>'
            . '<p class="sub">Al torneo «' . e($nombre) . '» le falta su <b>id de competencia</b> de '
            . 'Transfermarkt. Está en la URL de la competencia en TM, y la forma más corta de llegar es '
            . 'por el fixture de uno de estos dos clubes en esa temporada:</p><ol class="sub">';

        $links = '';

        foreach ((isset($ctx['clubes']) ? $ctx['clubes'] : []) as $c) {
            if (empty($c['tm'])) {
                continue;
            }

            $links .= ($links !== '' ? ' · ' : '')
                . '<a href="' . e(\App\Services\Controles::TM_CLUB_TEMPORADA . $c['tm']
                    . '/saison_id/' . $tentativa) . '" target="_blank" rel="noopener">'
                . e((string) $c['nombre']) . ' en TM →</a>';
        }

        $html .= $links !== ''
            ? '<li>' . $links . ' <span class="gris">(temporada ' . e($tentativa) . ', tentativa: '
                . 'si el partido del ' . e((string) $ctx['dia']) . ' no aparece ahí, cambiala en el '
                . 'desplegable «Season» de esa misma página)</span></li>'
            : '<li>Buscá el torneo en Transfermarkt. <span class="gris">No te puedo dar el link directo: '
                . 'ninguno de los dos equipos está atado a un club de TM en <code>equipo_tm</code>.</span></li>';

        $html .= '<li>Ubicá ahí la fila de este partido y hacé clic en el <b>nombre de la competencia</b>. '
                . 'De esa URL salen los dos datos: '
                . '<code>.../wettbewerb/<b>ARGC</b>/...?saison_id=<b>2024</b></code> — '
                . '<code>wettbewerb</code> es el <b>id de competencia</b> y <code>saison_id</code> es el '
                . '<b>seasonId</b>, tal cual, sin convertir nada.</li>'
            . '<li>Pegalos en <a href="' . e(route('torneos.edit', $t['id'])) . '">'
                . 'Editar «' . e($nombre) . '» → transfermarkt.com</a> y volvé a apretar el botón acá.</li>'
            . '</ol>'
            . '<p class="sub">Ojo con dos cosas: el <b>seasonId va uno atrás del año</b> que usás vos '
            . '(el Clausura 2026 es seasonId 2025), y en TM el <b>Apertura y el Clausura son competencias '
            . 'distintas</b>, con ids distintos, aunque sean del mismo año.</p>';

        return $html;
    }

    /**
     * Corrige `partidos.dia` a mano, desde el aviso de la vista previa.
     *
     * Es la ÚNICA parte del motor de detalle que toca la fecha, y sólo con un
     * clic del usuario. La regla del importador sigue en pie: bajar el detalle
     * nunca pisa la fecha, porque Transfermarkt guarda la ORIGINAL de los
     * partidos postergados y ahí el dato bueno es el nuestro. Acá el que sabe
     * cuál de los dos se movió es el usuario, y decide él.
     *
     * No gasta API: la fecha viene en la URL, calculada del JSON que la vista
     * previa ya había bajado.
     *
     * **La fila de staging no se toca a propósito**: `import_partidos` es la
     * foto del día que se bajó el fixture, no el estado de la base. Retocarla
     * borraría la evidencia de que al partido lo movieron, y ninguna pantalla
     * la usa más para mostrar la fecha.
     */
    public function fecha(Request $request)
    {
        $partidoId = (int) $request->get('partido_id', 0);
        $dia       = trim((string) $request->get('dia', ''));

        $volver = '<p class="sub"><a href="' . e(route('import_detalles.index')) . '">← Detalle de los partidos</a></p>';

        // Formato estricto: esto llega por la barra de direcciones y termina
        // escrito en la base sin pasar por ningún parser.
        if (!$partidoId || !preg_match('/^(\d{4}-\d{2}-\d{2})(?: (\d{2}:\d{2})(?::(\d{2}))?)?$/', $dia, $m)) {
            return $this->pagina('Fecha del partido', $volver
                . '<div class="err-box">Me falta el partido o la fecha viene mal escrita. '
                . 'Tiene que ser <code>AAAA-MM-DD</code> u <code>AAAA-MM-DD HH:MM:SS</code>.</div>');
        }
        $nueva = $m[1] . ' ' . (isset($m[2]) && $m[2] !== '' ? $m[2] : '00:00')
            . ':' . (isset($m[3]) && $m[3] !== '' ? $m[3] : '00');

        if (!strtotime($nueva) || checkdate((int) substr($nueva, 5, 2), (int) substr($nueva, 8, 2),
                (int) substr($nueva, 0, 4)) === false) {
            return $this->pagina('Fecha del partido', $volver
                . '<div class="err-box">La fecha <b>' . e($dia) . '</b> no existe en el calendario.</div>');
        }

        $partido = \App\Partido::find($partidoId);
        if (!$partido) {
            return $this->pagina('Fecha del partido', $volver
                . '<div class="err-box">No existe el partido #' . $partidoId . '.</div>');
        }

        $vieja = (string) $partido->dia;
        if (substr($vieja, 0, 19) === $nueva || substr($vieja, 0, 16) === substr($nueva, 0, 16)) {
            return $this->pagina('Fecha del partido', $volver
                . '<div class="ok-box">El partido #' . $partidoId . ' ya está el <b>'
                . e(substr($vieja, 0, 16)) . '</b>. No cambié nada.</div>');
        }

        // Un salto enorme es casi siempre una URL vieja o mal armada, no una
        // reprogramación. Antes que escribir cualquier cosa, se pregunta.
        $salto = $vieja !== '' ? abs((strtotime(substr($nueva, 0, 10)) - strtotime(substr($vieja, 0, 10))) / 86400) : 0;
        if ($salto > 400) {
            return $this->pagina('Fecha del partido', $volver
                . '<div class="err-box">No lo cambio: pasar el partido #' . $partidoId . ' del <b>'
                . e(substr($vieja, 0, 10)) . '</b> al <b>' . e(substr($nueva, 0, 10)) . '</b> son '
                . (int) $salto . ' días. Con esa distancia lo más probable es que el partido de la base '
                . 'y el de Transfermarkt no sean el mismo. Revisá el gameId antes de tocar la fecha.</div>');
        }

        $partido->forceFill(['dia' => $nueva])->save();

        $mapa = $this->mapaFechas([$partidoId]);
        $inc  = $this->linkIncidencias(isset($mapa[$partidoId]) ? $mapa[$partidoId] : null,
            'Incidencias del partido →');

        return $this->pagina('Fecha del partido', $volver
            . '<div class="ok-box">Listo: el partido #' . $partidoId . ' pasó del <b>'
            . e(substr($vieja, 0, 16)) . '</b> al <b>' . e(substr($nueva, 0, 16)) . '</b>.</div>'
            . '<p class="sub">Sólo cambió <code>partidos.dia</code>. La fila del importador conserva la fecha '
            . 'vieja a propósito: es la foto del día que se bajó el fixture y por eso el listado ahora la '
            . 'marca con «≠».' . ($inc !== '' ? ' ' . $inc : '') . '</p>'
            . '<p class="acciones"><a class="boton-sec" href="'
            . e(route('import_detalles.fecha', ['partido_id' => $partidoId, 'dia' => substr($vieja, 0, 19)]))
            . '">Deshacer (volver al ' . e(substr($vieja, 0, 10)) . ')</a></p>');
    }

    // ═════════════════════ EL gameId ES DE OTRO PARTIDO ═════════════════════

    /**
     * Los OTROS partidos que ya dicen ser este gameId en `import_partidos`.
     *
     * Devuelve la lista de `partido_id` distintos del que se está mirando.
     * Vacía es el caso normal: el gameId está libre o ya es de este partido.
     *
     * Un gameId en dos partidos es SIEMPRE un error de datos: o uno de los dos
     * está mal atado, o el partido está cargado dos veces en la base. Por eso
     * esto no se resuelve solo, se muestra y se decide.
     */
    private function duenosDelGameId($gameId, $partidoId)
    {
        $gameId    = trim((string) $gameId);
        $partidoId = (int) $partidoId;

        if ($gameId === '' || !$partidoId || !preg_match('/^\d{1,20}$/', $gameId)) return [];
        if (!Schema::hasTable('import_partidos')) return [];

        $ids = DB::table('import_partidos')
            ->where('fuente', 'transfermarkt')
            ->where('external_id', $gameId)
            ->whereNotNull('partido_id')
            ->where('partido_id', '<>', $partidoId)
            ->pluck('partido_id')
            ->all();

        return array_values(array_unique(array_map('intval', $ids)));
    }

    /**
     * Los OTROS gameId que dicen ser ESTE partido.
     *
     * Es el espejo de `duenosDelGameId()`, y la mitad que faltaba. Aquél
     * pregunta «¿este gameId ya es de otro partido?»; éste, «¿este partido ya es
     * de otro gameId?». Un gameId puede estar libre —nadie más lo reclama— y
     * aun así estar apuntando a un partido que YA es de otra ficha de TM.
     *
     * EL CASO (15-sep-2026, Atlético–Valencia, semifinal de la Europa League
     * 2012): en la base estaba cargada sólo la IDA (#25379, 19/04, 4-2). La
     * ficha de la VUELTA (26/04, 0-1 en Mestalla) aparejó contra ese mismo
     * partido —mismo par de equipos, siete días— y quedó atada ahí. Dos gameId,
     * un solo partido: la tanda bajó la vuelta adentro de la ida, y la ida
     * rebotó con «el partido #25379 ya tiene alineación cargada», un cartel que
     * habla de otra cosa. **El chequeo de clubes no puede verlo: los clubes SON
     * los mismos.** Lo único que chilló fue el aviso de localía.
     *
     * Devuelve [gameId => fila de staging], sin el `$gameId` que se pasa. Un
     * mismo gameId puede tener dos filas (la del sondeo del DT y la del
     * fixture): queda una sola, la más nueva, que es la que el sistema lee.
     */
    private function gameIdsDelPartido($partidoId, $gameId = '')
    {
        $partidoId = (int) $partidoId;
        $gameId    = trim((string) $gameId);

        if (!$partidoId) return [];
        if (!Schema::hasTable('import_partidos')) return [];

        $filas = DB::table('import_partidos')
            ->where('fuente', 'transfermarkt')
            ->where('partido_id', $partidoId)
            ->whereNotNull('external_id')->whereIn('estado', self::ESTADOS_ATADOS)
            ->orderBy('id', 'desc')
            ->get(['id', 'external_id', 'dia', 'local', 'club_nombre', 'rival_nombre',
                'goles_favor', 'goles_contra', 'ronda', 'estado', 'motivo', 'tecnico_id']);

        $out = [];
        foreach ($filas as $f) {
            $id = trim((string) $f->external_id);
            if ($id === '' || ($gameId !== '' && $id === $gameId)) continue;
            if (!isset($out[$id])) $out[$id] = $f;
        }

        return $out;
    }

    /**
     * Cuántos gameId distintos le apuntan a cada uno de estos partidos, para
     * marcarlos en la lista. Una sola consulta para todos; devuelve nada más
     * que los que tienen más de uno.
     */
    /**
     * El cartel de «más de un gameId», con los partidos NOMBRADOS.
     *
     * Antes sólo decía cuántos eran y mandaba a buscar la marca ×N «abajo». Pero
     * la tabla de abajo lista los partidos SIN detalle, y el caso típico —una
     * llave con una sola mitad cargada— ya tiene el detalle bajado: el cartel
     * contaba 2 y en la tabla no había ninguna ×N que mirar. Tampoco salía el
     * cartel cuando no quedaba nada pendiente, porque el listado retornaba
     * antes. Ahora el cartel nombra cada partido con su link, no depende de que
     * la fila se esté mostrando, y se dibuja aunque la lista esté vacía.
     *
     * $filas trae una fila por gameId, así que se toma la primera de cada
     * partido para los nombres.
     */
    private function cartelDobles(array $dobles, $filas, array $marcadores)
    {
        $datos = [];
        foreach ($filas as $f) {
            $pid = (int) $f->partido_id;
            if (!isset($dobles[$pid]) || isset($datos[$pid])) continue;
            $datos[$pid] = $f;
        }

        $html = '<div class="err-box"><b>Hay ' . count($dobles) . ' partido(s) con más de un gameId.</b><br>'
            . 'Dos fichas distintas de Transfermarkt dicen ser el mismo partido tuyo. Casi siempre es una '
            . '<b>llave de ida y vuelta</b> con una sola mitad cargada en la base: el mismo par de equipos a '
            . 'pocos días, que ningún chequeo de clubes distingue. Al que baje primero le queda la alineación '
            . 'del otro.<ul style="margin:8px 0 0 18px">';

        foreach ($dobles as $pid => $n) {
            $pid = (int) $pid;
            $f = isset($datos[$pid]) ? $datos[$pid] : null;
            $m = isset($marcadores[$pid]) ? $marcadores[$pid] : null;
            $texto = $f
                ? $this->diaDelPartido($f, $m) . ' · ' . e($f->competencia_nombre) . ' · '
                  . e($f->local ? $f->club_nombre : $f->rival_nombre) . ' vs '
                  . e($f->local ? $f->rival_nombre : $f->club_nombre)
                  . ' (' . $this->resultado($f, $m) . ')'
                : 'partido';
            $html .= '<li>' . $texto . ' <span class="id">#' . $pid . '</span> — '
                . '<a class="err" href="' . e(route('import_detalles.gameids', ['partido_id' => $pid]))
                . '"><b>×' . (int) $n . ' gameId: resolver</b></a></li>';
        }

        return $html . '</ul></div>';
    }

    private function partidosConVariosGameId(array $partidoIds)
    {
        $partidoIds = array_values(array_unique(array_filter(array_map('intval', $partidoIds))));

        if (!$partidoIds) return [];
        if (!Schema::hasTable('import_partidos')) return [];

        $cuenta = [];
        foreach (DB::table('import_partidos')
                     ->where('fuente', 'transfermarkt')
                     ->whereIn('partido_id', $partidoIds)
                     ->whereNotNull('external_id')->whereIn('estado', self::ESTADOS_ATADOS)
                     ->get(['partido_id', 'external_id']) as $f) {
            $id = trim((string) $f->external_id);
            if ($id === '') continue;
            $cuenta[(int) $f->partido_id][$id] = true;
        }

        $out = [];
        foreach ($cuenta as $pid => $ids) {
            if (count($ids) > 1) $out[(int) $pid] = count($ids);
        }

        return $out;
    }

    /**
     * Entrada por URL a la pantalla de «este partido tiene más de un gameId».
     * Se llega desde la marca ×N de la lista y desde la tanda.
     */
    public function gameIds(Request $request)
    {
        $partidoId = (int) $request->get('partido_id', 0);

        $volver = '<p class="sub"><a href="' . e(route('import_detalles.index'))
            . '">← Detalle de los partidos</a></p>';

        if (!$partidoId) {
            return $this->pagina('gameId del partido', $volver
                . '<div class="err-box">Me falta el partido. A esta pantalla se entra desde la marca '
                . '<b>×N</b> de la lista, no a mano.</div>');
        }

        // El que el sistema lee hoy es la fila MÁS NUEVA con external_id: el
        // mismo criterio que `correrUno()`. Ver `TmBuscarGameId::desatarOtras()`.
        $fila   = DB::table('import_partidos')->where('partido_id', $partidoId)
            ->whereNotNull('external_id')->whereIn('estado', self::ESTADOS_ATADOS)->orderBy('id', 'desc')->first();
        $gameId = $fila ? trim((string) $fila->external_id) : '';
        $otros  = $this->gameIdsDelPartido($partidoId, $gameId);

        if (!$otros) {
            return $this->pagina('gameId del partido', $volver
                . '<div class="ok-box">El partido #' . $partidoId . ' tiene un solo gameId'
                . ($gameId !== '' ? ' (<b>' . e($gameId) . '</b>)' : '') . ': no hay nada que decidir.</div>'
                . '<p class="acciones"><a class="boton" href="'
                . e(route('import_detalles.ver', ['partido_id' => $partidoId])) . '">Ver el partido →</a></p>');
        }

        return $this->pagina('gameId del partido', $this->partidoDosGameIds($partidoId, $gameId, $otros));
    }

    /**
     * La pantalla de decisión: dos (o más) gameId para un solo partido.
     *
     * Mismo criterio que `gameIdAjeno()`: se muestran los candidatos, se dice
     * qué pasa con cada uno y **no se dibuja ningún botón que escriba el
     * detalle**. Lo único que se ofrece es desatar el que no corresponde, que no
     * toca la base de partidos ni gasta una llamada.
     *
     * La columna que resuelve casi siempre es el DÍA, y la que confirma es la
     * LOCALÍA: la vuelta de una llave es el mismo cruce con local y visitante
     * dados vuelta (ver el bloque de llaves del importador de partidos).
     */
    private function partidoDosGameIds($partidoId, $gameId, array $otros)
    {
        $partidoId = (int) $partidoId;
        $d         = $this->datosPartido($partidoId);
        $alin      = $d ? (int) $d['detalle'] : 0;

        $todos = [];
        if ($gameId !== '') {
            $fila = DB::table('import_partidos')->where('fuente', 'transfermarkt')
                ->where('partido_id', $partidoId)->where('external_id', $gameId)
                ->orderBy('id', 'desc')->first();
            if ($fila) $todos[$gameId] = $fila;
        }
        foreach ($otros as $id => $f) $todos[$id] = $f;

        $html = '<p class="sub"><a href="' . e(route('import_detalles.index')) . '">← Detalle de los partidos</a></p>'
            . '<h1>Este partido tiene ' . count($todos) . ' gameId</h1>'
            . '<p class="sub">' . $this->resumenPartido($partidoId) . '</p>'
            . '<div class="err-box"><b>No bajé nada.</b> ' . count($todos) . ' fichas distintas de Transfermarkt '
            . 'dicen ser el partido <b>#' . $partidoId . '</b>. Una sola puede serlo. Si se baja igual, el '
            . 'partido queda con la alineación, los goles y las tarjetas del otro — y el chequeo de clubes del '
            . 'importador <b>no lo frena</b>, porque los dos son del mismo par de equipos.</div>';

        if ($d) {
            $html .= '<div class="diag"><b>En tu base</b> el #' . $partidoId . ' es <b>' . e($d['partido'])
                . '</b>, el <b>' . e($d['dia']) . '</b>'
                . ($d['goles'] !== '' ? ', ' . e($d['goles']) : '')
                . ($d['torneo'] !== '' ? ' · ' . e($d['torneo']) : '')
                . ($d['fecha'] !== '' ? ' · fecha ' . e($d['fecha']) : '')
                . ($alin ? ' · <b>' . $alin . '</b> en la alineación' : ' · sin alineación') . '.</div>';
        }

        $html .= '<div class="scroll"><table><thead><tr><th>gameId</th><th>Día en TM</th><th>Local</th><th></th>'
            . '<th>Visitante</th><th>Res.</th><th>Ronda</th><th>De dónde salió</th><th></th></tr></thead><tbody>';

        $primero = true;
        foreach ($todos as $id => $f) {
            $local  = $f->local ? $f->club_nombre : $f->rival_nombre;
            $visita = $f->local ? $f->rival_nombre : $f->club_nombre;
            $res    = ($f->goles_favor === null || $f->goles_contra === null)
                ? ''
                : ($f->local ? ((int) $f->goles_favor . ':' . (int) $f->goles_contra)
                             : ((int) $f->goles_contra . ':' . (int) $f->goles_favor));

            $html .= '<tr' . ($primero ? '' : ' class="warn"') . '>'
                . '<td class="num"><a href="' . e(\App\Services\Controles::TM_PARTIDO . $id)
                . '" target="_blank" rel="noopener">' . e($id) . '</a>'
                . ($primero ? ' <span class="sub">(el que lee el sistema)</span>' : '') . '</td>'
                . '<td class="num">' . e(substr((string) $f->dia, 0, 10)) . '</td>'
                . '<td>' . e((string) $local) . '</td>'
                . '<td class="num">vs</td>'
                . '<td>' . e((string) $visita) . '</td>'
                . '<td class="num">' . e($res) . '</td>'
                . '<td>' . e((string) $f->ronda) . '</td>'
                // `aplicado` quiere decir que ESTA fila creó el partido: ahí el
                // gameId es de este partido casi seguro, y el que sobra es el otro.
                . '<td class="sub">' . ((string) $f->estado === 'aplicado' ? '<b>creó este partido</b>' : '')
                . (((string) $f->estado === 'aplicado' && trim((string) $f->motivo) !== '') ? ' · ' : '')
                . e(mb_substr(trim((string) $f->motivo), 0, 90)) . '</td>'
                . '<td><a class="err" href="' . e(route('import_detalles.desatar',
                    ['partido_id' => $partidoId, 'game_id' => $id]))
                . '">no es este partido →</a></td>'
                . '</tr>';

            $primero = false;
        }

        $html .= '</tbody></table></div>'
            . '<p class="sub">Abrí las fichas de Transfermarkt y comparalas con la tuya: el <b>día</b> resuelve '
            . 'casi siempre, y la <b>localía</b> confirma — la vuelta de una llave es el mismo cruce con local y '
            . 'visitante al revés.</p>';

        $html .= '<h2>Qué hacer</h2>'
            . '<div class="diag">'
            . '<p><b>1. Son la ida y la vuelta de una llave</b> (o dos partidos distintos del mismo cruce) y en '
            . 'tu base hay uno solo. Es el caso más común. Desatá el que NO es este partido: la fila vuelve a '
            . 'quedar como <b>nueva</b>, con su gameId, y el importador te ofrece <b>crear el partido que falta</b>. '
            . 'Recién ahí bajale el detalle.</p>'
            . '<p><b>2. Uno de los dos gameId está mal.</b> Si al abrir las fichas ves que una no tiene nada que '
            . 'ver con este partido, desatala igual y listo.</p>'
            . '<p><b>3. El partido está cargado dos veces en la base.</b> Si los dos gameId son partidos reales y '
            . 'distintos pero tu base tiene uno solo, mirá antes si el otro no está cargado aparte: ahí lo que hay '
            . 'que arreglar es el apareo, no el gameId.</p>'
            . '</div>';

        if ($alin) {
            $html .= '<div class="warn-box"><b>Ojo: este partido ya tiene ' . $alin . ' en la alineación</b>, y '
                . 'salió de UNO de estos gameId — el que se bajó primero. La base no dice cuál. Si era el que '
                . 'desatás, el detalle quedó escrito donde no iba: desatar <b>no lo borra</b>. Se arregla con '
                . '<b>Rehacer</b> desde el gameId que queda, que reemplaza alineación, goles, tarjetas, cambios y '
                . 'árbitros.</div>';
        }

        return $html;
    }

    /**
     * Le saca a una fila del staging la afirmación «este gameId es el partido
     * #N», sin tocar el partido ni el gameId.
     *
     * Es lo contrario de `gameIdMover()`: allá el gameId es de este partido y
     * está atado al otro; acá el gameId es de OTRO partido —uno que la base
     * todavía no tiene— y está atado a éste. Por eso lo que se borra es el
     * `partido_id` y NO el `external_id`: el gameId es lo único que sirve para
     * cargar el partido que falta, y la fila vuelve a `nuevo` justamente para
     * que el importador lo ofrezca.
     *
     * No toca `partidos`, no borra alineaciones y no gasta llamadas. Con
     * `deshacer=1` vuelve a atar.
     */
    public function desatar(Request $request)
    {
        $partidoId = (int) $request->get('partido_id', 0);
        $gameId    = trim((string) $request->get('game_id', ''));
        $deshacer  = (string) $request->get('deshacer', '0') === '1';

        $volver = '<p class="sub"><a href="' . e(route('import_detalles.index')) . '">← Detalle de los partidos</a></p>';

        if (!$partidoId || !preg_match('/^\d{1,20}$/', $gameId)) {
            return $this->pagina('gameId del partido', $volver
                . '<div class="err-box">Me falta el partido o el gameId viene mal escrito. A esta pantalla se '
                . 'entra desde el aviso de «este partido tiene más de un gameId», no a mano.</div>');
        }

        $q = DB::table('import_partidos')->where('fuente', 'transfermarkt')->where('external_id', $gameId);
        if ($deshacer) {
            $q->whereNull('partido_id');
        } else {
            $q->where('partido_id', $partidoId);
        }
        $filas = $q->get(['id', 'partido_id', 'estado', 'motivo']);

        if (!count($filas)) {
            return $this->pagina('gameId del partido', $volver
                . '<div class="ok-box">No había nada que ' . ($deshacer ? 'volver a atar' : 'desatar') . ': '
                . 'ninguna fila del staging dice que el gameId <b>' . e($gameId) . '</b> '
                . ($deshacer ? 'esté suelto' : 'sea el partido #' . $partidoId) . '.</div>');
        }

        $n = 0;
        try {
            foreach ($filas as $f) {
                if ($deshacer) {
                    // `motivo` es varchar(191): se corta a mano, porque en MySQL
                    // no estricto un texto más largo se guarda cortado en silencio.
                    $nota   = 'gameId ' . $gameId . ' vuelto a atar al partido #' . $partidoId . ' a mano. '
                        . (string) $f->motivo;
                    $campos = ['partido_id' => $partidoId, 'estado' => 'duplicado'];
                } else {
                    $nota   = 'gameId ' . $gameId . ' desatado del partido #' . $partidoId
                        . ' a mano: no es ese partido (estado anterior: ' . (string) $f->estado . '). '
                        . (string) $f->motivo;
                    $campos = ['partido_id' => null, 'estado' => 'nuevo'];
                }

                DB::table('import_partidos')->where('id', $f->id)->update($campos + [
                    'motivo'     => mb_substr(trim($nota), 0, 191),
                    'updated_at' => now(),
                ]);
                $n++;
            }
        } catch (\Throwable $e) {
            return $this->pagina('gameId del partido', $volver
                . '<div class="err-box"><b>No pude.</b> ' . e(get_class($e) . ': ' . $e->getMessage()) . '</div>');
        }

        $alin = (int) DB::table('alineacions')->where('partido_id', $partidoId)->count();

        $cuerpo = $volver
            . ($deshacer
                ? '<div class="ok-box">Listo: el gameId <b>' . e($gameId) . '</b> vuelve a ser el partido <b>#'
                    . $partidoId . '</b> (' . $n . ' fila(s) del staging).</div>'
                : '<div class="ok-box">Listo: el gameId <b>' . e($gameId) . '</b> ya no dice ser el partido <b>#'
                    . $partidoId . '</b> (' . $n . ' fila(s) del staging). La fila quedó como <b>nueva</b>, con su '
                    . 'gameId intacto: el partido de Transfermarkt sigue identificado, lo que se borró es a qué '
                    . 'partido tuyo apuntaba.</div>');

        if (!$deshacer) {
            $cuerpo .= '<p class="sub">Si ese partido de verdad falta en tu base, <b>cargalo</b> —el importador '
                . 'de partidos ahora lo ofrece como nuevo— y recién después bajale el detalle. Mientras no exista, '
                . 'un sondeo nuevo del DT puede volver a aparearlo contra el #' . $partidoId . ': es el mismo par '
                . 'de equipos.</p>';

            if ($alin) {
                $cuerpo .= '<div class="warn-box"><b>El #' . $partidoId . ' sigue con ' . $alin . ' en la '
                    . 'alineación.</b> Desatar no borra nada. Si ese detalle había salido del gameId que acabás de '
                    . 'desatar, está en el partido equivocado: rehacelo desde el que quedó.</div>';
            }
        }

        $cuerpo .= '<p class="acciones">'
            . '<a class="boton" href="' . e(route('import_detalles.ver', ['partido_id' => $partidoId]))
            . '">Ver el partido #' . $partidoId . ' →</a>'
            . ($alin && !$deshacer
                ? '<a class="boton-sec err" href="' . e(route('import_detalles.bajar',
                    ['partido_id' => $partidoId, 'forzar' => 1]))
                    . '">Rehacer el detalle del #' . $partidoId . '</a>'
                : '')
            . '<a class="boton-sec" href="' . e(route('import_detalles.desatar',
                array_filter(['partido_id' => $partidoId, 'game_id' => $gameId,
                    'deshacer' => $deshacer ? null : 1])))
            . '">' . ($deshacer ? 'Volver a desatarlo' : 'Deshacer') . '</a>'
            . '</p>';

        return $this->pagina('gameId del partido', $cuerpo);
    }

    /**
     * La ficha corta de un partido, para poder comparar dos de un vistazo.
     *
     * `detalle` es lo que decide casi siempre: un partido con alineación
     * cargada ya tiene escrito lo que bajó de SU gameId.
     */
    private function datosPartido($partidoId)
    {
        $partidoId = (int) $partidoId;

        $p = DB::table('partidos')
            ->leftJoin('equipos as el', 'partidos.equipol_id', '=', 'el.id')
            ->leftJoin('equipos as ev', 'partidos.equipov_id', '=', 'ev.id')
            ->leftJoin('fechas', 'fechas.id', '=', 'partidos.fecha_id')
            ->leftJoin('grupos', 'grupos.id', '=', 'fechas.grupo_id')
            ->leftJoin('torneos', 'torneos.id', '=', 'grupos.torneo_id')
            ->where('partidos.id', $partidoId)
            ->first(['partidos.dia', 'partidos.golesl', 'partidos.golesv',
                'el.nombre as local', 'ev.nombre as visita',
                'fechas.numero as fecha_numero', 'torneos.nombre as torneo', 'torneos.year as anio']);

        if (!$p) return null;

        return [
            'id'      => $partidoId,
            'partido' => trim((string) $p->local . ' vs ' . (string) $p->visita),
            'dia'     => $p->dia ? substr((string) $p->dia, 0, 10) : '',
            'torneo'  => trim((string) $p->torneo . ' ' . (string) $p->anio),
            'fecha'   => (string) $p->fecha_numero,
            'goles'   => ($p->golesl === null || $p->golesv === null)
                ? '' : ((int) $p->golesl . '-' . (int) $p->golesv),
            'detalle' => (int) DB::table('alineacions')->where('partido_id', $partidoId)->count(),
        ];
    }

    /**
     * La pantalla del choque: los dos partidos al lado y una decisión.
     *
     * No dibuja NINGÚN botón de guardar. Lo que había antes era el cartel rojo
     * de `anotar()` debajo de una vista previa completa y de un botón verde que
     * escribía el partido equivocado; el cartel explicaba el problema y no daba
     * ninguna salida, así que el partido quedaba sin gameId para siempre.
     */
    private function gameIdAjeno($partidoId, $gameId, array $ajenos, $pegado = true)
    {
        $esteId = (int) $partidoId;

        $filas = [['rol' => 'El que estás mirando', 'id' => $esteId, 'd' => $this->datosPartido($esteId)]];
        foreach ($ajenos as $a) {
            $filas[] = ['rol' => 'El que tiene el gameId', 'id' => (int) $a, 'd' => $this->datosPartido((int) $a)];
        }

        $conDetalle = [];
        foreach ($filas as $f) {
            if ($f['id'] !== $esteId && $f['d'] && $f['d']['detalle']) $conDetalle[] = '#' . $f['id'];
        }

        $lista = '#' . implode(', #', $ajenos);

        $html = '<p class="sub"><a href="' . e(route('import_detalles.index')) . '">← Detalle de los partidos</a></p>'
            . '<h1>Ese gameId ya es de otro partido</h1>'
            . '<p class="sub">' . $this->resumenPartido($esteId) . '</p>'
            . '<div class="err-box"><b>No bajé nada.</b> El gameId <b>' . e($gameId) . '</b> está anotado en el '
            . 'staging como ' . (count($ajenos) > 1 ? 'los partidos <b>' : 'el partido <b>') . e($lista)
            . '</b>, no como el #' . $esteId . '. Si lo escribiera acá, este partido quedaría con la alineación, '
            . 'los goles y las tarjetas del otro: cuando los dos son del <b>mismo par de equipos</b> —el caso '
            . 'típico, la ida y la vuelta o dos fechas seguidas— el chequeo de clubes del importador no lo frena.'
            . '</div>';

        $html .= '<div class="scroll"><table><thead><tr><th>Cuál</th><th>Partido</th><th>Día</th>'
            . '<th>Torneo</th><th>Fecha</th><th>Res.</th><th>Detalle cargado</th><th></th></tr></thead><tbody>';

        foreach ($filas as $f) {
            $d = $f['d'];

            if (!$d) {
                $html .= '<tr class="warn"><td>' . e($f['rol']) . '</td>'
                    . '<td colspan="6" class="err">El partido #' . (int) $f['id'] . ' no existe: la fila del '
                    . 'staging apunta a un partido borrado.</td><td></td></tr>';
                continue;
            }

            $html .= '<tr' . ($f['id'] === $esteId ? '' : ' class="warn"') . '>'
                . '<td>' . e($f['rol']) . ' <span class="id">#' . (int) $f['id'] . '</span></td>'
                . '<td>' . e($d['partido']) . '</td>'
                . '<td class="num">' . e($d['dia']) . '</td>'
                . '<td>' . e($d['torneo']) . '</td>'
                . '<td class="num">' . e($d['fecha']) . '</td>'
                . '<td class="num">' . e($d['goles']) . '</td>'
                . '<td class="num">' . ($d['detalle']
                    ? '<b>' . $d['detalle'] . '</b> en la alineación' : '<span class="gris">no</span>') . '</td>'
                . '<td>' . ($f['id'] === $esteId ? '' : '<a href="'
                    . e(route('import_detalles.ver', ['partido_id' => (int) $f['id']])) . '">ver el #'
                    . (int) $f['id'] . '</a>') . '</td>'
                . '</tr>';
        }

        $html .= '</tbody></table></div>'
            . '<p class="sub">Abrí <a href="' . e(\App\Services\Controles::TM_PARTIDO . $gameId)
            . '" target="_blank" rel="noopener">la ficha del ' . e($gameId) . ' en Transfermarkt</a> y mirá el día '
            . 'y el resultado: eso dice cuál de los dos es.</p>';

        $html .= '<h2>Qué hacer</h2>'
            . '<div class="diag">'
            . ($pegado
                ? '<p><b>1. Te equivocaste de URL.</b> Es lo más común: la ficha que copiaste es la del partido '
                    . e($lista) . '. No hay nada que arreglar — pegá abajo la que corresponde.</p>'
                : '<p><b>1. Se equivocó el buscador.</b> Este gameId no lo pegaste vos: lo encontró la búsqueda '
                    . 'automática, y da el partido ' . e($lista) . '. Si ese es el bueno, el #' . $esteId
                    . ' hay que resolverlo a mano: buscalo en Transfermarkt y pegá su URL abajo.</p>')
            . '<p><b>2. El gameId es de este partido y está mal atado al otro.</b> Ahí sí hay que moverlo, '
            . 'con el botón de abajo. Le saca el gameId a ' . e($lista) . ' y se lo pone al #' . $esteId . '.</p>'
            . '<p><b>3. Son el mismo partido cargado dos veces.</b> Si en la tabla de arriba los dos dicen lo '
            . 'mismo, el problema no es el gameId: es que el partido está duplicado en la base. '
            . '<b>No muevas nada</b> — eso se arregla borrando o fusionando el duplicado, y recién después '
            . 'se baja el detalle.</p>'
            . '</div>';

        if ($conDetalle) {
            $html .= '<div class="warn-box"><b>Ojo:</b> ' . e(implode(', ', $conDetalle)) . ' ya tiene detalle '
                . 'cargado, y salió de este mismo gameId. Si el partido bueno resulta ser el #' . $esteId
                . ', ese detalle quedó escrito donde no iba y hay que revisarlo aparte: mover el gameId no lo '
                . 'borra.</div>';
        }

        $html .= '<p class="acciones"><a class="boton" href="'
            . e(route('import_detalles.gameid', ['partido_id' => $esteId, 'game_id' => $gameId]))
            . '">El ' . e($gameId) . ' es de este partido → movelo acá</a></p>'
            . '<p class="sub">Mover no baja nada: deja el gameId anotado y te lleva a la vista previa, que es '
            . 'donde se ve qué escribiría antes de tocar la base.</p>';

        // El formulario va ACÁ y no un link de vuelta a `ver?partido_id=N`: sin
        // `game_id` esa pantalla sale a buscar de nuevo y eso cuesta llamadas,
        // para terminar casi siempre en este mismo choque. La otra URL es lo
        // único que falta, así que se pide acá.
        $html .= '<h2>Pegar la URL que corresponde</h2>'
            . '<p class="sub">Abrí en Transfermarkt <b>la ficha del partido</b> que sí es el #' . $esteId
            . ' y copiá acá la barra de direcciones (o el número pelado). No gasta ninguna llamada hasta que '
            . 'apretes el botón.</p>'
            . '<form method="get" action="' . e(route('import_detalles.ver')) . '" class="acciones">'
            . '<input type="hidden" name="partido_id" value="' . $esteId . '">'
            . '<input type="text" name="game_id" size="70" required '
            . 'placeholder="pegá acá la URL del partido en Transfermarkt…"> '
            . '<button class="boton" type="submit">Ver qué trae →</button>'
            . '</form>';

        return $html;
    }

    /**
     * Mueve un gameId de un partido a otro. Se llega desde `gameIdAjeno()`,
     * que antes muestra los dos partidos y qué se está pisando.
     *
     * A las filas que dicen que este gameId es el OTRO partido se les saca el
     * `external_id`, NO el `partido_id` —mismo criterio que
     * `TmBuscarGameId::desatarOtras()`: lo único falso es la afirmación «este
     * gameId es ese partido», y el estado de la fila y los conteos por DT (que
     * miran `estado` + `partido_id`) no tienen por qué cambiar—. El número
     * viejo queda escrito en `motivo`.
     *
     * Las dos mitades van en una transacción: soltar el gameId del otro y que
     * después falle el anotado dejaría al gameId sin dueño, que es peor que el
     * choque que vinimos a arreglar.
     */
    public function gameIdMover(Request $request)
    {
        $partidoId = (int) $request->get('partido_id', 0);
        $gameId    = trim((string) $request->get('game_id', ''));

        $volver = '<p class="sub"><a href="' . e(route('import_detalles.index')) . '">← Detalle de los partidos</a></p>';

        if (!$partidoId || !preg_match('/^\d{1,20}$/', $gameId)) {
            return $this->pagina('gameId del partido', $volver
                . '<div class="err-box">Me falta el partido o el gameId viene mal escrito. A esta pantalla se '
                . 'entra desde el aviso de «ese gameId ya es de otro partido», no a mano.</div>');
        }

        if (!DB::table('partidos')->where('id', $partidoId)->exists()) {
            return $this->pagina('gameId del partido', $volver
                . '<div class="err-box">No existe el partido #' . $partidoId . '.</div>');
        }

        $ajenos = $this->duenosDelGameId($gameId, $partidoId);

        if (!$ajenos) {
            return $this->pagina('gameId del partido', $volver
                . '<div class="ok-box">No había nada que mover: el gameId <b>' . e($gameId) . '</b> no es de '
                . 'ningún otro partido.</div>'
                . '<p class="acciones"><a class="boton" href="'
                . e(route('import_detalles.ver', ['partido_id' => $partidoId, 'game_id' => $gameId]))
                . '">Ver qué trae el ' . e($gameId) . ' →</a></p>');
        }

        $anotador = new TmBuscarGameId;
        $ok       = false;
        $error    = '';
        $movidas  = 0;

        DB::beginTransaction();
        try {
            $filas = DB::table('import_partidos')
                ->where('fuente', 'transfermarkt')
                ->where('external_id', $gameId)
                ->whereIn('partido_id', $ajenos)
                ->get(['id', 'partido_id', 'motivo']);

            foreach ($filas as $f) {
                // `motivo` es varchar(191): se corta a mano, porque en MySQL no
                // estricto un texto más largo se guarda cortado en silencio.
                $nota = 'gameId ' . $gameId . ' movido del partido #' . (int) $f->partido_id . ' al #'
                    . $partidoId . ' a mano. ' . (string) $f->motivo;

                DB::table('import_partidos')->where('id', $f->id)->update([
                    'external_id' => null,
                    'motivo'      => mb_substr(trim($nota), 0, 191),
                    'updated_at'  => now(),
                ]);

                $movidas++;
            }

            $ok = $anotador->anotar($partidoId, $gameId,
                'movido a mano desde el partido #' . implode(', #', $ajenos));

            if ($ok) {
                DB::commit();
            } else {
                DB::rollBack();
                $error = $anotador->ultimoError !== ''
                    ? $anotador->ultimoError
                    : 'no sé por qué (anotar() devolvió false sin motivo)';
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            $error = get_class($e) . ': ' . $e->getMessage();
        }

        if (!$ok) {
            return $this->pagina('gameId del partido', $volver
                . '<div class="err-box"><b>No moví nada.</b> ' . e($error) . '<br>Se deshizo todo: el gameId '
                . e($gameId) . ' sigue siendo del partido ' . e('#' . implode(', #', $ajenos)) . ', como estaba.</div>');
        }

        $cuerpo = $volver
            . '<div class="ok-box">Listo: el gameId <b>' . e($gameId) . '</b> ahora es del partido <b>#'
            . $partidoId . '</b>. Le saqué el <code>external_id</code> a ' . $movidas . ' fila(s) del staging que '
            . 'lo daban como el partido ' . e('#' . implode(', #', $ajenos)) . ' (el número queda escrito en su '
            . '<code>motivo</code>, por si hay que rastrearlo).</div>';

        if ($anotador->desatados) {
            $cuerpo .= '<div class="ok-box">De paso, este partido tenía anotado el gameId <b>'
                . e(implode(', ', array_unique($anotador->desatados))) . '</b>: se lo saqué, porque el que lee '
                . 'el gameId de un partido se queda con la fila más nueva y si no las dos seguirían peleando.</div>';
        }

        $huerfanos = [];
        foreach ($ajenos as $a) {
            $d = $this->datosPartido((int) $a);
            if ($d && $d['detalle']) $huerfanos[] = '#' . (int) $a . ' (' . $d['detalle'] . ' en la alineación)';
        }

        if ($huerfanos) {
            $cuerpo .= '<div class="warn-box"><b>Falta una cosa más.</b> ' . e(implode(', ', $huerfanos))
                . ' tiene detalle cargado que salió de este mismo gameId, y mover el gameId no lo borra. '
                . 'Si ese partido no era éste, lo que tiene escrito es de otro partido: hay que rehacerle el '
                . 'detalle con el gameId que le corresponda, o borrárselo.</div>';
        }

        $cuerpo .= '<p class="acciones"><a class="boton" href="'
            . e(route('import_detalles.ver', ['partido_id' => $partidoId, 'game_id' => $gameId]))
            . '">Ver qué trae el ' . e($gameId) . ' →</a>'
            . '<a class="boton-sec" href="'
            . e(route('import_detalles.gameid', ['partido_id' => (int) $ajenos[0], 'game_id' => $gameId]))
            . '">Deshacer (devolvérselo al #' . (int) $ajenos[0] . ')</a></p>';

        return $this->pagina('gameId del partido', $cuerpo);
    }

    /**
     * El calendario de un club en una temporada, leído del HTML del sitio.
     *
     * **Una llamada trae todos los partidos de ese club en esa temporada**, con
     * su gameId. Existe porque la API no puede: once formas probadas en
     * sep-2026 —incluidas `/club/{id}/fixtures?seasonId=` y `?saison_id=`—
     * devuelven siempre la temporada en curso. El sitio sí tiene el pasado.
     *
     * Un crédito por club-temporada contra uno por partido de la búsqueda
     * automática, y contra pegar la URL a mano de a una.
     *
     * **Sólo escribe filas de partidos que YA están en la base.** Los que TM
     * tiene y nosotros no se listan, pero no se guardan: una fila «nueva» en el
     * staging la puede tomar el importador de fixture y crear un partido
     * duplicado. Acá el objetivo es resolverle el gameId a lo que ya existe.
     */
    public function clubHtml(Request $request)
    {
        set_time_limit(0);

        // Ver el comentario de `competenciaHtml`: `$pais` se usa en el
        // formulario, así que va acá arriba con el resto.
        $clubTm  = trim((string) $request->get('club_tm', ''));
        $season  = trim((string) $request->get('season', ''));
        $guardar = (string) $request->get('guardar', '0') === '1';
        $crudo   = (string) $request->get('crudo', '0') === '1';
        $pais    = trim((string) $request->get('pais', ''));

        $clubes = DB::table('equipo_tm')
            ->join('equipos', 'equipos.id', '=', 'equipo_tm.equipo_id')
            ->whereNotNull('equipo_tm.tm_club_id')
            ->orderBy('equipos.nombre')
            ->get(['equipo_tm.tm_club_id', 'equipo_tm.equipo_id', 'equipos.nombre']);

        $opciones = '<option value="">— elegí un club —</option>';
        foreach ($clubes as $c) {
            $opciones .= '<option value="' . e($c->tm_club_id) . '"'
                . ((string) $c->tm_club_id === $clubTm ? ' selected' : '') . '>'
                . e($c->nombre . '  ·  TM ' . $c->tm_club_id) . '</option>';
        }

        $cuerpo = '<p class="sub"><a href="' . e(route('import_detalles.index')) . '">← Detalle de los partidos</a></p>'
            . '<h1>Calendario de un club, del HTML de Transfermarkt</h1>'
            . '<p class="sub">Trae <b>todos los partidos de un club en una temporada</b> con su gameId, en '
            . '<b>una sola llamada</b>. Es el único camino que llega a las temporadas cerradas: las rutas de la '
            . 'API devuelven siempre la temporada en curso, aunque se les pida otra (probado con once formas '
            . 'distintas). Lo que se lee acá es la misma página que ves vos en el navegador.</p>'
            . '<p class="sub"><b>La temporada va uno atrás del año</b>, igual que en el resto del importador: '
            . 'el Clausura 2025 es <code>2024</code>.</p>'
            . '<form method="get" class="acciones">'
            . '<select name="club_tm" class="s2" data-placeholder="buscá el club…">' . $opciones . '</select> '
            . '<input type="text" name="season" value="' . e($season) . '" size="8" placeholder="ej 2024" required> '
            . '<input type="text" name="pais" value="' . e($pais) . '" size="4" placeholder="país"> '
            . '<button class="boton" type="submit">Leer el calendario</button>'
            . ' <span class="sub">1 crédito</span></form>'
            . '<p class="sub"><b>El campo «país»</b> es por dónde sale la petición. Vacío usa el del '
            . '<code>.env</code> (<code>eu</code>). Si la página vuelve sin partidos, probá <code>us</code>: '
            . 'desde Europa el sitio puede contestar el muro de consentimiento.</p>';

        if ($clubTm === '' || $season === '') {
            return $this->pagina('Calendario del club', $cuerpo
                . '<p class="sub">Elegí un club y una temporada. Los clubes de la lista son los que ya están '
                . 'atados a Transfermarkt en <code>equipo_tm</code>.</p>'
                . '<p class="sub">Si lo que querés destrabar es un <b>torneo entero</b> —sobre todo uno '
                . 'internacional, donde los clubes no están atados— conviene '
                . '<a href="' . e(route('import_detalles.competencia_html')) . '">Calendario de una '
                . 'competencia</a>: una llamada trae todos los partidos y de paso propone los mapeos que '
                . 'faltan en <code>equipo_tm</code>.</p>');
        }

        $svc = new \App\Services\TmFixtureClubHtml;

        try {
            $filas = $svc->leer($clubTm, $season, $crudo, $pais);
        } catch (\Throwable $e) {
            return $this->pagina('Calendario del club', $cuerpo . $this->cajaError($e));
        }

        $cuerpo .= '<p class="sub">Página leída: <a href="' . e(\App\Services\TmFixtureClubHtml::url($clubTm, $season))
            . '" target="_blank" rel="noopener">verla en Transfermarkt</a></p>';

        foreach ($svc->avisos as $a) {
            $cuerpo .= '<div class="err-box">' . e($a) . '</div>';
        }

        if ($filas === null || !$filas) {
            $cuerpo .= $crudo
                ? $this->diagnosticoCrudo($svc->crudo, \App\Services\TmFixtureClubHtml::url($clubTm, $season))
                : '<p class="acciones"><a class="boton" href="' . e(route('import_detalles.club_html',
                    ['club_tm' => $clubTm, 'season' => $season, 'pais' => $pais ?: null, 'crudo' => 1]))
                    . '">Ver qué llegó de verdad</a> '
                    . '<a class="boton-sec" href="' . e(route('import_detalles.club_html',
                        ['club_tm' => $clubTm, 'season' => $season, 'pais' => 'us']))
                    . '">Probar saliendo desde EE.UU.</a> '
                    . '<span class="sub">cada una vuelve a pedir la página: 1 crédito</span></p>';

            return $this->pagina('Calendario del club', $cuerpo);
        }

        // Mapa de clubes de TM a equipos nuestros: sin el rival mapeado el
        // apareo se hace igual, pero exigiendo un único candidato.
        $mapa      = DB::table('equipo_tm')->whereNotNull('tm_club_id')->pluck('equipo_id', 'tm_club_id')->all();
        $equipoId  = isset($mapa[$clubTm]) ? (int) $mapa[$clubTm] : 0;

        $ids       = array_values(array_filter(array_column($filas, 'game_id')));
        $enStaging = $ids
            // `whereNotNull('partido_id')` no es un detalle: un mismo gameId puede
            // tener varias filas —la del sondeo del DT y la del fixture— y sin
            // el filtro `pluck` se queda con la última, que puede ser la que
            // tiene `partido_id` en null. La pantalla mostraba entonces como
            // pendiente algo que ya estaba guardado, y parecía que el botón
            // «Guardar» no hacía nada.
            ? DB::table('import_partidos')->whereIn('external_id', $ids)
                ->whereNotNull('partido_id')
                ->pluck('partido_id', 'external_id')->all()
            : [];

        $cont        = ['leidos' => count($filas), 'ya' => 0, 'nuevos' => 0, 'sin' => 0,
            'guardados' => 0, 'fallados' => 0];
        $anotador    = new TmBuscarGameId;
        $primerFallo = '';
        $tabla       = '';

        foreach ($filas as $f) {
            $rivalId = (!empty($f['rival_tm']) && isset($mapa[$f['rival_tm']])) ? (int) $mapa[$f['rival_tm']] : 0;
            $yaEsta  = array_key_exists($f['game_id'], $enStaging) && $enStaging[$f['game_id']];

            $partidoId = 0;
            $motivo    = '';
            $sospecha  = [];   // candidatos cuando no elijo solo

            if ($yaEsta) {
                $partidoId = (int) $enStaging[$f['game_id']];
                $cont['ya']++;
                $motivo = 'ya lo tenía';
            } else {
                list($partidoId, $motivo, $sospecha) = $this->partidoDeFila($f, $equipoId, $rivalId);

                if ($partidoId) {
                    $cont['nuevos']++;

                    if ($guardar) {
                        $ok = $anotador->anotar($partidoId, $f['game_id'],
                            'calendario del club ' . $clubTm . ' temporada ' . $season . ' (HTML de Transfermarkt)');

                        if ($ok) {
                            $cont['guardados']++;
                        } else {
                            $cont['fallados']++;
                            if ($primerFallo === '') $primerFallo = $anotador->ultimoError;
                        }
                    }
                } else {
                    $cont['sin']++;
                }
            }

            $clase = $partidoId ? ($yaEsta ? '' : 'warn') : '';
            $tabla .= '<tr class="' . $clase . '">'
                . '<td class="num">' . e((string) ($f['dia'] ?: $f['dia_crudo'])) . '</td>'
                . '<td>' . e((string) $f['competencia']) . '</td>'
                . '<td>' . ($f['local'] === null ? '—' : ($f['local'] ? 'local' : 'visitante')) . '</td>'
                . '<td>' . e((string) $f['rival_nombre'])
                    . ($rivalId ? '' : ' <span class="err">(sin atar en equipo_tm)</span>') . '</td>'
                . '<td class="num">' . e((string) $f['resultado']) . '</td>'
                . '<td class="num gris">' . e((string) $f['game_id']) . '</td>'
                . '<td>' . ($partidoId
                    ? '<a href="' . e(route('import_detalles.ver', ['partido_id' => $partidoId])) . '">partido #'
                        . $partidoId . '</a>'
                    : '<span class="sub">' . e($motivo) . '</span>'
                        . $this->linksCandidatos($sospecha, $f['game_id'])) . '</td>'
                . '</tr>';
        }

        $cuerpo .= '<div class="cards">'
            . $this->card($cont['leidos'], 'partidos en la página')
            . $this->card($cont['ya'], 'ya tenían gameId', 'ok')
            . $this->card($cont['nuevos'], $guardar ? 'apareados' : 'para guardar', $cont['nuevos'] ? 'warn' : '')
            . $this->card($cont['sin'], 'sin partido en tu base')
            . ($guardar ? $this->card($cont['guardados'], 'guardados', 'ok') : '')
            . '</div>';

        if ($svc->descartadas) {
            $cuerpo .= '<p class="sub">Se descartaron <b>' . $svc->descartadas . '</b> filas sin fecha.</p>';
        }

        if ($guardar) {
            $cuerpo .= '<div class="ok-box">Guardados <b>' . $cont['guardados'] . '</b> gameId. '
                . 'Esos partidos ya se pueden bajar como cualquier otro.</div>'
                . ($cont['fallados']
                    ? '<div class="err-box"><b>' . $cont['fallados'] . '</b> no se pudieron guardar. '
                        . 'El primero: ' . e($primerFallo) . '</div>'
                    : '');
        } elseif ($cont['nuevos']) {
            $cuerpo .= '<p class="acciones"><a class="boton" href="'
                . e(route('import_detalles.club_html', ['club_tm' => $clubTm, 'season' => $season, 'guardar' => 1]))
                . '">Guardar los ' . $cont['nuevos'] . ' gameId</a> '
                . '<span class="sub">vuelve a leer la página, así que cuesta 1 crédito más</span></p>';
        } else {
            $cuerpo .= '<div class="ok-box"><b>No se escribió nada.</b> No hay ningún partido nuevo para atar '
                . 'en esta temporada de este club.</div>';
        }

        $cuerpo .= '<div class="scroll"><table><thead><tr><th>Día</th><th>Competencia</th><th>Localía</th>'
            . '<th>Rival en TM</th><th>Res.</th><th>gameId</th><th>Partido tuyo</th></tr></thead><tbody>'
            . $tabla . '</tbody></table></div>'
            . '<p class="sub">Las filas resaltadas son las que se van a guardar. Las que dicen <b>ya lo tenía</b> '
            . 'no se tocan. Y las que no aparean con ningún partido tuyo <b>no se guardan</b>: acá no se crean '
            . 'partidos, sólo se le pone el gameId a los que ya existen.</p>';

        return $this->pagina('Calendario del club', $cuerpo);
    }

    /**
     * Fichas cuyo nombre no está escrito en alfabeto latino, y su reparación.
     *
     * Nació de un desastre concreto: bajando Pyramids FC – Auckland City se
     * crearon 22 fichas con el nombre en árabe y una en chino. La causa estaba
     * en `NombreHelper::separarTM()`, que tomaba el `passportName` de TM —el
     * nombre legal, que para varios países viene en el alfabeto original— con
     * prioridad sobre todo lo demás. Ya está arreglado, **pero arreglarlo no
     * repara lo que ya se cargó**: `jugador_tm` mapea esos ids de TM a esas
     * fichas, así que volver a bajar el partido las reusa tal cual.
     *
     * Esto vuelve a leer el perfil de TM de cada una —de a 50, una llamada cada
     * 50— y las renombra con la lógica corregida. Sólo escribe cuando el nombre
     * nuevo **sí** está en latino: si TM no tiene ninguna forma latina de esa
     * persona, se deja como está y se lista aparte para verla a mano.
     */
    public function nombresAlfabeto(Request $request)
    {
        set_time_limit(0);

        $aplicar  = (string) $request->get('aplicar', '0') === '1';
        $escanear = (string) $request->get('escanear', '0') === '1';

        $cuerpo = '<p class="sub"><a href="' . e(route('import_detalles.index')) . '">← Detalle de los partidos</a></p>'
            . '<h1>Nombres en otro alfabeto</h1>'
            . '<p class="sub">Fichas cuyo nombre no tiene <b>ni una letra latina</b>: quedaron así porque el '
            . 'importador tomaba el <code>passportName</code> de Transfermarkt, que para varios países viene en '
            . 'el alfabeto original. En un sitio en castellano son ilegibles, no se pueden buscar ni ordenar, y '
            . 'se duplican sin que nadie lo note.</p>'
            . '<p class="sub">El importador ya está corregido —ahora elige la primera forma escrita en latino—, '
            . 'pero eso no repara las fichas que ya existen: <code>jugador_tm</code> las tiene mapeadas, así que '
            . 'volver a bajar el partido las reusa. Acá se releen los perfiles y se renombran.</p>';

        $rotas = $this->personasSinLatino($escanear);

        if (!$rotas) {
            return $this->pagina('Nombres en otro alfabeto', $cuerpo
                . '<div class="ok-box">No hay ninguna ficha con el nombre o el apellido en otro alfabeto'
                . ($escanear ? ' (mirando la tabla entera)' : '') . '.</div>'
                . ($escanear ? '' : '<p class="sub">La búsqueda usa un filtro en SQL para no recorrer toda la '
                    . 'tabla. Si sabés que hay fichas rotas y acá no aparecen, <a href="'
                    . e(route('import_detalles.nombres_alfabeto', ['escanear' => 1]))
                    . '">mirá la tabla entera</a> — es más lento pero no depende de cómo se porte el '
                    . 'REGEXP del motor.</p>'));
        }

        // El id de TM sale de jugador_tm; sin él no hay a quién releerle el perfil.
        $ids     = array_keys($rotas);
        $tmPorId = [];

        foreach (DB::table('jugador_tm')
                     ->join('jugadors', 'jugadors.id', '=', 'jugador_tm.jugador_id')
                     ->whereIn('jugadors.persona_id', $ids)
                     ->get(['jugadors.persona_id', 'jugador_tm.tm_player_id']) as $r) {
            $tmPorId[(int) $r->persona_id] = (string) $r->tm_player_id;
        }

        $conTm = array_values(array_filter($tmPorId));
        $sinTm = array_diff($ids, array_keys($tmPorId));

        $cuerpo .= '<div class="cards">'
            . $this->card(count($rotas), 'fichas en otro alfabeto', 'warn')
            . $this->card(count($conTm), 'con ficha de TM para releer')
            . $this->card(count($sinTm), 'sin id de TM', count($sinTm) ? 'err' : '')
            . '</div>';

        $perfiles = [];
        $llamadas = 0;

        if ($conTm) {
            // Los perfiles se cachean 10 minutos: mirar y después aplicar no
            // tiene que pagar dos veces la misma tanda.
            $llave = 'tm.perfiles.reparar.' . md5(implode(',', $conTm));

            if (\Illuminate\Support\Facades\Cache::has($llave)) {
                $perfiles = \Illuminate\Support\Facades\Cache::get($llave);
            } else {
                $informe  = ['llamadas' => 0];
                $perfiles = (new TmDetallePartido)->traerPerfiles($conTm, $informe);
                $llamadas = (int) $informe['llamadas'];
                \Illuminate\Support\Facades\Cache::put($llave, $perfiles, 600);
            }
        }

        $cambiados = 0;
        $sinLatino = 0;
        $fusiones  = 0;
        $fallaron  = 0;
        $tabla     = '';

        foreach ($rotas as $personaId => $vieja) {
            $tm     = isset($tmPorId[$personaId]) ? $tmPorId[$personaId] : null;
            $perfil = ($tm !== null && isset($perfiles[$tm])) ? $perfiles[$tm] : null;

            $nuevo  = null;
            $estado = '';

            if ($tm === null) {
                $estado = 'no tiene id de Transfermarkt: hay que corregirla a mano';
            } elseif ($perfil === null) {
                $estado = 'Transfermarkt no devolvió su perfil';
            } else {
                $d = \App\Services\NombreHelper::separarTM($perfil);

                // Sólo se escribe si lo nuevo ESTÁ en latino. Si TM no tiene
                // ninguna forma latina de esa persona, cambiar un nombre en
                // árabe por otro en árabe no arregla nada y encima pisa.
                if ($this->tieneLatino($d['apellido']) || $this->tieneLatino($d['nombre'])) {
                    $nuevo = $d;
                } else {
                    $sinLatino++;
                    $estado = 'Transfermarkt tampoco lo tiene en latino';
                }
            }

            // La misma persona puede YA estar cargada con su nombre en latino:
            // es el caso normal, no el raro. Renombrarla a secas choca contra el
            // índice único (nombre, apellido, nacimiento) y la pantalla entera se
            // caía con un 500 —«Duplicate entry 'Andriy-Lunin-1999-02-11'»— sin
            // aplicar nada de lo que venía después. Cuando ya está, no se
            // renombra: se fusiona, que es lo que corresponde.
            $choque = $nuevo ? $this->personaConEseNombre($personaId, $nuevo, $vieja['nacimiento']) : null;

            if ($nuevo && $choque && $aplicar) {
                $peso     = FusionPersonas::peso([$personaId, $choque]);
                $ganador  = PersonaDuplicadoController::sugerirGanador($personaId, $choque, $peso);
                $perdedor = $ganador === $personaId ? $choque : $personaId;

                try {
                    $r = FusionPersonas::fusionar($ganador, $perdedor);
                } catch (\Throwable $e) {
                    $r = ['ok' => false, 'mensaje' => $e->getMessage()];
                }

                if ($r['ok']) {
                    $fusiones++;
                    $estado = 'fusionada con #' . $choque . ' — queda la ficha #' . $ganador;

                    // Si la que sobrevivió es la rota, ahora sí se la puede
                    // renombrar: la otra ya no existe, no hay contra qué chocar.
                    if ($ganador === $personaId) {
                        DB::table('personas')->where('id', $personaId)->update([
                            'name'       => $nuevo['name'],
                            'nombre'     => $nuevo['nombre'],
                            'apellido'   => $nuevo['apellido'],
                            'updated_at' => now(),
                        ]);
                        $cambiados++;
                        $estado .= ', renombrada';
                    }
                } else {
                    $fallaron++;
                    $estado = 'no se pudo fusionar con #' . $choque . ': ' . $r['mensaje'];
                }
            } elseif ($nuevo && $choque) {
                $fusiones++;
                $estado = 'ya existe la ficha #' . $choque . ' con ese nombre: se fusionan';
            } elseif ($nuevo && $aplicar) {
                // Red por si el choque es contra un índice que no es el que se
                // mira acá: una ficha que revienta no puede tirar abajo la tanda.
                try {
                    DB::table('personas')->where('id', $personaId)->update([
                        'name'       => $nuevo['name'],
                        'nombre'     => $nuevo['nombre'],
                        'apellido'   => $nuevo['apellido'],
                        'updated_at' => now(),
                    ]);
                    $cambiados++;
                    $estado = 'renombrada';
                } catch (\Illuminate\Database\QueryException $e) {
                    $fallaron++;
                    $estado = ((int) ($e->errorInfo[1] ?? 0) === 1062)
                        ? 'ya hay otra ficha con ese nombre: hay que fusionarlas a mano'
                        : 'la base rechazó el cambio';
                }
            } elseif ($nuevo) {
                $cambiados++;
                $estado = 'lista para renombrar';
            }

            $tabla .= '<tr class="' . ($nuevo ? 'warn' : '') . '">'
                . '<td class="num gris">#' . (int) $personaId . '</td>'
                . '<td>' . e(trim($vieja['apellido'] . ', ' . $vieja['nombre']))
                    . ($vieja['name'] !== '' ? ' <span class="sub">· name: ' . e($vieja['name']) . '</span>' : '')
                    . '</td>'
                . '<td class="num gris">' . e((string) $tm) . '</td>'
                . '<td>' . ($nuevo ? '<b>' . e(trim($nuevo['apellido'] . ', ' . $nuevo['nombre'])) . '</b>' : '—') . '</td>'
                . '<td>' . e($estado) . '</td>'
                . '</tr>';
        }

        if ($llamadas) {
            $cuerpo .= '<p class="sub">' . $llamadas . ' llamada(s) a la API para releer los perfiles.</p>';
        }

        if ($aplicar) {
            \Illuminate\Support\Facades\Cache::forget('personas.sin_registros_ids');
            \Illuminate\Support\Facades\Cache::forget('personas.sin_fecha');

            $cuerpo .= '<div class="ok-box">Renombré <b>' . $cambiados . '</b> ficha(s)'
                . ($fusiones ? ' y fusioné <b>' . $fusiones . '</b> con la ficha que ya existía' : '')
                . '.</div>';

            if ($fallaron) {
                $cuerpo .= '<div class="err-box"><b>' . $fallaron . '</b> quedaron sin tocar: mirá el estado '
                    . 'en la tabla y resolvelas desde <a href="' . e(route('jugadores.verificarPersonas'))
                    . '">verificar personas</a>.</div>';
            }
        } elseif ($cambiados || $fusiones) {
            $etiqueta = $cambiados
                ? 'Renombrar las ' . $cambiados . ($fusiones ? ' y fusionar ' . $fusiones : '')
                : 'Fusionar las ' . $fusiones;

            $cuerpo .= '<p class="acciones"><a class="boton" href="'
                . e(route('import_detalles.nombres_alfabeto', ['aplicar' => 1])) . '">' . e($etiqueta)
                . '</a> <span class="sub">no gasta llamadas nuevas: los perfiles quedaron '
                . 'cacheados 10 minutos</span></p>';

            if ($fusiones) {
                $cuerpo .= '<p class="sub">Las marcadas «ya existe la ficha #N» <b>no se renombran</b>: esa '
                    . 'persona ya está cargada con su nombre en latino, así que las dos fichas se fusionan con '
                    . 'el mismo motor que <a href="' . e(route('jugadores.verificarPersonas'))
                    . '">verificar personas</a> — se queda la que tiene más registros y no se pierde ningún '
                    . 'dato de la otra.</p>';
            }
        } else {
            $cuerpo .= '<div class="err-box">No pude conseguir una forma latina para ninguna. '
                . 'Estas hay que corregirlas a mano.</div>';
        }

        $cuerpo .= '<div class="scroll"><table><thead><tr><th>Ficha</th><th>Como está</th><th>id TM</th>'
            . '<th>Como quedaría</th><th>Estado</th></tr></thead><tbody>'
            . $tabla . '</tbody></table></div>';

        return $this->pagina('Nombres en otro alfabeto', $cuerpo);
    }

    /**
     * La ficha que YA tiene ese nombre, si existe.
     *
     * `personas` tiene un índice único (nombre, apellido, nacimiento), así que
     * renombrar a una persona que ya está cargada en latino no es un repetido
     * silencioso: es un 1062 que corta la pantalla en la mitad de la tanda.
     * Y es el caso esperable — el jugador entró bien por un partido y mal por
     * otro—, por eso se busca antes de escribir.
     *
     * Con `nacimiento` en NULL MySQL no considera choque (dos NULL no son
     * iguales para un índice único): ahí no hay nada que evitar, y el repetido
     * lo decide a ojo verificar personas, que mira clubes y años.
     */
    private function personaConEseNombre($personaId, array $nuevo, $nacimiento)
    {
        if ($nacimiento === null || $nacimiento === '') {
            return null;
        }

        $fila = DB::table('personas')
            ->where('id', '<>', (int) $personaId)
            ->where('nombre', (string) $nuevo['nombre'])
            ->where('apellido', (string) $nuevo['apellido'])
            ->where('nacimiento', $nacimiento)
            ->first(['id']);

        return $fila ? (int) $fila->id : null;
    }


    /**
     * Qué llegó de verdad del sitio, cuando lo que llegó no se parece a lo que
     * se ve en el navegador.
     *
     * La primera vez que la pantalla de competencias dijo «no tiene ningún link
     * a una ficha de partido», la misma URL abierta a mano mostraba el
     * calendario completo. Sin ver el HTML que recibió el servidor no hay forma
     * de distinguir un muro de cookies, un bloqueo por IP, una respuesta
     * recortada o un cambio de maquetado: los cuatro se ven igual desde acá.
     */
    private function diagnosticoCrudo($html, $url)
    {
        $largo = strlen((string) $html);

        $marcas = [
            'spielbericht'      => 'links a fichas de partido',
            'gesamtspielplan'   => 'la palabra gesamtspielplan',
            'spielplandatum'    => 'la palabra spielplandatum',
            'consent'           => 'muro de consentimiento (consent)',
            'Zustimmung'        => 'muro de consentimiento en alemán',
            'cookiebot'         => 'Cookiebot',
            'Just a moment'     => 'desafío de Cloudflare',
            'cf-browser'        => 'desafío de Cloudflare',
            'captcha'           => 'captcha',
            'Access Denied'     => 'acceso denegado',
            '403 Forbidden'     => 'HTTP 403 en el cuerpo',
            'API Credits'       => 'créditos de ScraperAPI agotados',
        ];

        $filas = '';

        foreach ($marcas as $aguja => $texto) {
            $n = substr_count(strtolower((string) $html), strtolower($aguja));
            $filas .= '<tr class="' . ($n ? 'warn' : '') . '"><td>' . e($texto) . '</td>'
                . '<td class="num gris">' . e($aguja) . '</td>'
                . '<td class="num">' . ($n ?: '—') . '</td></tr>';
        }

        return '<h2>Qué llegó de verdad</h2>'
            . '<p class="sub">Esto es lo que recibió <b>el servidor</b>, que no es necesariamente lo que ves vos '
            . 'en el navegador: la petición sale por ScraperAPI desde Europa, con otra IP y sin tus cookies. '
            . 'Si acá no hay links a fichas de partido pero en tu pantalla sí, el problema no es el parseo.</p>'
            . '<div class="cards">' . $this->card($largo, 'bytes recibidos', $largo ? '' : 'err') . '</div>'
            . '<div class="scroll"><table><thead><tr><th>Qué busco</th><th>Texto</th><th>Veces</th></tr></thead>'
            . '<tbody>' . $filas . '</tbody></table></div>'
            . $this->diagnosticoParser($html)
            . '<h3>Primeros 4 KB</h3><pre>' . e(substr((string) $html, 0, 4000)) . '</pre>'
            . '<p class="sub">La página tal como la ves vos: <a href="' . e($url) . '" target="_blank" '
            . 'rel="noopener">abrirla en Transfermarkt</a>. Si ahí están los partidos y acá no, es la salida del '
            . 'servidor la que está viendo otra cosa.</p>';
    }


    /**
     * Qué ve el parser con el mismo HTML, probando las variantes de carga.
     *
     * Hizo falta porque llegó el caso que rompe la intuición: el servidor
     * recibió los 640 KB **con los 240 links adentro** y aun así el lector
     * encontró cero. O sea que el problema no era la red ni el país: era cómo
     * se le da ese HTML a DOMDocument. Con esto se ve en una sola pantalla cuál
     * de las formas de cargarlo funciona, sin gastar otra llamada.
     */
    private function diagnosticoParser($html)
    {
        $html = (string) $html;

        if ($html === '') {
            return '';
        }

        $variantes = [
            'loadHTML con el prefijo <?xml encoding="UTF-8"> (lo que usa el lector)'
                => function ($h) { $d = new \DOMDocument(); $d->loadHTML('<?xml encoding="UTF-8">' . $h); return $d; },
            'loadHTML pelado'
                => function ($h) { $d = new \DOMDocument(); $d->loadHTML($h); return $d; },
            'loadHTML con LIBXML_NOWARNING | LIBXML_NOERROR'
                => function ($h) { $d = new \DOMDocument(); $d->loadHTML($h, LIBXML_NOWARNING | LIBXML_NOERROR); return $d; },
            'loadHTML con LIBXML_PARSEHUGE'
                => function ($h) { $d = new \DOMDocument(); $d->loadHTML($h, LIBXML_PARSEHUGE); return $d; },
            'loadHTML con <meta charset> adelante'
                => function ($h) { $d = new \DOMDocument();
                    $d->loadHTML('<meta http-equiv="Content-Type" content="text/html; charset=utf-8">' . $h);
                    return $d; },
        ];

        $filas = '';

        foreach ($variantes as $texto => $cargar) {
            libxml_use_internal_errors(true);
            libxml_clear_errors();

            $aTodos = $aExacto = $aFlojo = 0;
            $fallo  = '';

            try {
                $dom = $cargar($html);
                $xp  = new \DOMXPath($dom);

                $aTodos  = $xp->query('//a')->length;
                $aExacto = $xp->query('//a[contains(@href, "/spielbericht/")]')->length;
                $aFlojo  = $xp->query('//a[contains(@href, "spielbericht")]')->length;
            } catch (\Throwable $e) {
                $fallo = get_class($e) . ': ' . $e->getMessage();
            }

            $errores = libxml_get_errors();
            libxml_clear_errors();

            $primero = '';
            foreach ($errores as $err) {
                $primero = trim($err->message) . ' (línea ' . $err->line . ')';
                break;
            }

            $filas .= '<tr class="' . ($aExacto ? 'warn' : '') . '">'
                . '<td>' . e($texto) . '</td>'
                . '<td class="num">' . $aTodos . '</td>'
                . '<td class="num"><b>' . $aExacto . '</b></td>'
                . '<td class="num">' . $aFlojo . '</td>'
                . '<td class="num">' . count($errores) . '</td>'
                . '<td class="sub">' . e($fallo !== '' ? $fallo : $primero) . '</td>'
                . '</tr>';
        }

        // Sin DOM: contar con una expresión regular sobre el texto crudo. Si
        // acá salen y en el DOM no, la salida es no usar DOMDocument.
        preg_match_all('#/spielbericht/(?:index/spielbericht/)?(\d+)#', $html, $m);
        $porRegex = count(array_unique($m[1]));

        return '<h2>Qué ve el parser</h2>'
            . '<p class="sub">El mismo HTML, cargado de cinco maneras. La columna que importa es '
            . '<b>links /spielbericht/</b>: es la que usa el lector para encontrar los partidos. '
            . 'Si una fila trae links y la primera no, ya sabemos con qué reemplazarla.</p>'
            . '<div class="cards">' . $this->card($porRegex, 'gameId distintos por regex', $porRegex ? 'ok' : '') . '</div>'
            . '<div class="scroll"><table><thead><tr><th>Cómo se carga</th><th>&lt;a&gt; en total</th>'
            . '<th>links /spielbericht/</th><th>con «spielbericht»</th><th>Errores libxml</th>'
            . '<th>Primer error</th></tr></thead><tbody>' . $filas . '</tbody></table></div>'
            . '<p class="sub">Los <b>gameId por regex</b> salen de buscar el patrón directamente en el texto, sin '
            . 'DOM. Si ese número es alto y todas las filas dan cero, el HTML está bien y el que no sirve es '
            . 'DOMDocument con esta página.</p>';
    }

    /**
     * El error, mostrado en la pantalla en vez de un 500 en blanco.
     *
     * En producción `APP_DEBUG` está apagado —y está bien que lo esté—, así que
     * una excepción no deja rastro visible: sólo «500 Server Error». En las
     * pantallas de diagnóstico eso es lo peor que puede pasar, porque son
     * justamente las que uno abre cuando algo ya está fallando. Se muestra la
     * clase, el mensaje y el archivo:línea, que es lo que hace falta para saber
     * si es un bug, un deploy incompleto o el sitio del otro lado.
     */
    private function cajaError(\Throwable $e)
    {
        return '<div class="err-box"><b>' . e(get_class($e)) . '</b><br>' . e($e->getMessage()) . '</div>'
            . '<p class="sub">' . e($e->getFile()) . ':' . (int) $e->getLine() . '</p>'
            . '<p class="sub">Si dice <i>Call to undefined method</i>, el deploy subió unos archivos y otros no: '
            . 'revisá que hayan viajado <code>app/Services/HttpHelper.php</code> y los dos lectores de '
            . 'calendarios.</p>';
    }

    /** ¿El texto tiene al menos una letra latina? */
    private function tieneLatino($s)
    {
        return (string) $s !== '' && preg_match('/\p{Latin}/u', (string) $s);
    }

    /**
     * Las personas con el nombre o el apellido escritos en otro alfabeto.
     *
     * **Se miran `nombre` y `apellido`, NO `name`.** Es el error que tuvo la
     * primera versión y por el que la pantalla decía «no hay ninguna» teniendo
     * 22 adelante: metía las tres columnas en una sola bolsa, y `name` guarda
     * el `shortName` de TM, que en estos casos sí venía en latino
     * («A. El Shenawy»). Con eso alcanzaba para que la ficha pareciera sana,
     * cuando lo roto es justamente lo que se muestra en todos lados —el
     * apellido y el nombre—. Que `name` esté en latino no es la prueba de que
     * está bien: es la prueba de que TM tenía la forma buena y no se usó.
     *
     * Alcanza con que **una** de las dos esté en otro alfabeto: media ficha en
     * árabe también está rota, y así se cubren las mezclas.
     *
     * El prefiltro en SQL es por letras ASCII —cualquier nombre latino de
     * verdad tiene al menos una— y después se confirma en PHP buscando
     * caracteres de otros alfabetos. Si el motor no soporta REGEXP, se barre la
     * tabla por tandas: es una pantalla de reparación, no una de todos los días.
     *
     * @return array persona_id => ['nombre' => .., 'apellido' => .., 'name' => ..]
     */
    private function personasSinLatino($escanear = false)
    {
        $otroAlfabeto = '/[\p{Arabic}\p{Hebrew}\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}'
            . '\p{Cyrillic}\p{Greek}\p{Thai}\p{Devanagari}\p{Armenian}\p{Georgian}]/u';

        $out       = [];
        $confirmar = function ($p) use (&$out, $otroAlfabeto) {
            $partes = trim((string) $p->nombre . ' ' . (string) $p->apellido);

            if ($partes !== '' && preg_match($otroAlfabeto, $partes)) {
                $out[(int) $p->id] = [
                    'nombre'     => (string) $p->nombre,
                    'apellido'   => (string) $p->apellido,
                    'name'       => (string) $p->name,
                    'nacimiento' => $p->nacimiento,
                ];
            }
        };

        // El escaneo completo es la red por si el REGEXP del motor no se
        // comporta como se espera: es lo que pasó una vez y dejó la pantalla
        // diciendo «no hay ninguna» con 22 adelante.
        if (!$escanear) {
            try {
                $filas = DB::table('personas')
                    ->where(function ($q) {
                        $q->whereRaw("COALESCE(nombre,'') NOT REGEXP '[a-zA-Z]'")
                          ->orWhereRaw("COALESCE(apellido,'') NOT REGEXP '[a-zA-Z]'");
                    })
                    ->limit(500)
                    ->get(['id', 'name', 'nombre', 'apellido', 'nacimiento']);

                foreach ($filas as $p) $confirmar($p);

                return $out;
            } catch (\Throwable $e) {
                // Sin REGEXP: se barre por tandas.
            }
        }

        DB::table('personas')->select('id', 'name', 'nombre', 'apellido', 'nacimiento')
            ->orderBy('id')->chunk(2000, function ($filas) use ($confirmar) {
                foreach ($filas as $p) $confirmar($p);
            });

        return $out;
    }

    /**
     * El calendario de una COMPETENCIA entera, del HTML de Transfermarkt.
     *
     * Una llamada = el torneo completo. Para el Mundial de Clubes 2025 son 63
     * partidos en una página; hacerlo club por club serían 32 llamadas y 32
     * clubes para atar a mano.
     *
     * Y como la página trae el **nombre** de cada club además del id, la misma
     * pasada propone los mapeos que faltan en `equipo_tm`. Eso es lo que
     * destraba los torneos internacionales: ahí el problema casi nunca es
     * encontrar el partido, es que los clubes no están atados.
     *
     * Las dos reglas de siempre: sólo escribe gameId de partidos que YA están
     * en la base, y con más de un candidato en la ventana de fechas no elige.
     */
    public function competenciaHtml(Request $request)
    {
        set_time_limit(0);

        // Todos los parámetros juntos y arriba: `$pais` se usa en el formulario,
        // que se arma en seguida, y definirlo más abajo —al lado de donde se
        // usa por segunda vez— dejó la pantalla tirando 500 por «Undefined
        // variable». Si una variable se usa en dos lugares, se declara antes
        // del primero, no del más obvio.
        $compId   = trim((string) $request->get('comp_id', ''));
        $season   = trim((string) $request->get('season', ''));
        $copa     = (string) $request->get('copa', '0') === '1';
        $guardar  = (string) $request->get('guardar', '0') === '1';
        $crudo    = (string) $request->get('crudo', '0') === '1';
        $pais     = trim((string) $request->get('pais', ''));
        $atar     = (array) $request->get('atar', []);          // tm_club_id => equipo_id
        $atarNom  = (array) $request->get('atar_nombre', []);   // tm_club_id => nombre en TM

        $cuerpo = '<p class="sub"><a href="' . e(route('import_detalles.index')) . '">← Detalle de los partidos</a></p>'
            . '<h1>Calendario de una competencia, del HTML de Transfermarkt</h1>'
            . '<p class="sub">Trae <b>el torneo entero de una temporada</b> con el gameId de cada partido, en '
            . '<b>una sola llamada</b>. Es el camino para los torneos internacionales y para cualquier campeonato '
            . 'ya terminado: las rutas de la API devuelven siempre la temporada en curso.</p>'
            . '<p class="sub"><b>Ojo con el tipo.</b> En Transfermarkt las ligas y las copas viven en rutas '
            . 'distintas, no es un parámetro. Torneo Clausura es una <b>liga</b> (<code>ARGC</code>); '
            . 'Copa Argentina (<code>ARCA</code>), Libertadores (<code>CLI</code>) y Mundial de Clubes '
            . '(<code>KLUB</code>) son <b>copas</b>. Si elegís mal, la página vuelve vacía.</p>'
            . '<p class="sub">El id de competencia lo podés sacar de la columna «Competencia» de '
            . '<a href="' . e(route('import_detalles.club_html')) . '">Calendario de un club</a>, o de '
            . '<code>import_partidos.competencia_external_id</code>. <b>La temporada va uno atrás del año</b>: '
            . 'todo lo de 2025 es <code>2024</code>.</p>'
            . '<form method="get" class="acciones">'
            . '<input type="text" name="comp_id" value="' . e($compId) . '" size="10" placeholder="ej KLUB" required> '
            . '<select name="copa" class="s2" data-placeholder="liga o copa">'
            . '<option value="0"' . (!$copa ? ' selected' : '') . '>liga</option>'
            . '<option value="1"' . ($copa ? ' selected' : '') . '>copa</option>'
            . '</select> '
            . '<input type="text" name="season" value="' . e($season) . '" size="8" placeholder="ej 2024" required> '
            . '<input type="text" name="pais" value="' . e($pais) . '" size="4" placeholder="país"> '
            . '<button class="boton" type="submit">Leer el calendario</button>'
            . ' <span class="sub">1 crédito</span></form>'
            . '<p class="sub"><b>El campo «país»</b> es por dónde sale la petición (ScraperAPI). Vacío usa el del '
            . '<code>.env</code>, que está en <code>eu</code> porque es lo que hace pasar el geo-block de la API. '
            . 'Pero el <b>sitio</b> no es la API: saliendo desde Europa puede contestar el muro de '
            . 'consentimiento en vez de la página. Si vuelve vacía, probá <code>us</code>.</p>';

        if ($compId === '' || $season === '') {
            return $this->pagina('Calendario de la competencia', $cuerpo);
        }

        // ── Atar a mano lo que el nombre no alcanzó a resolver ──────────────
        // Se guarda ANTES de leer la página, no después: así el apareo de
        // esta misma corrida ya usa el mapeo recién hecho y los partidos de
        // ese club aparecen atados sin gastar otra lectura.
        $atados = 0;
        if ($atar) {
            $mapeoManual = new \App\Services\MapeoClubesTm;
            foreach ($atar as $tmClub => $eqId) {
                $tmClub = trim((string) $tmClub);
                $eqId   = (int) $eqId;
                if ($tmClub === '' || !$eqId) continue;   // el que dejó vacío el select no se toca
                $mapeoManual->guardar($tmClub, $eqId,
                    isset($atarNom[$tmClub]) ? (string) $atarNom[$tmClub] : '',
                    'manual');
                $atados++;
            }
        }
        if ($atados) {
            $cuerpo .= '<div class="ok-box">Até <b>' . $atados . '</b> club(es) a mano en '
                . '<code>equipo_tm</code>. Ya valen para esta lectura y para todas las que vengan.</div>';
        }

        $svc = new \App\Services\TmFixtureCompetenciaHtml;

        // Si esto explota, explota con el motivo a la vista. Una pantalla que
        // existe para diagnosticar no puede contestar un 500 pelado.
        try {
            $filas = $svc->leerComp($compId, $season, $copa, $crudo, $pais);
        } catch (\Throwable $e) {
            return $this->pagina('Calendario de la competencia', $cuerpo . $this->cajaError($e));
        }

        $cuerpo .= '<p class="sub">Página leída: <a href="'
            . e(\App\Services\TmFixtureCompetenciaHtml::urlComp($compId, $season, $copa))
            . '" target="_blank" rel="noopener">verla en Transfermarkt</a></p>';

        foreach ($svc->avisos as $a) {
            $cuerpo .= '<div class="err-box">' . e($a) . '</div>';
        }

        if ($filas === null || !$filas) {
            $cuerpo .= $crudo
                ? $this->diagnosticoCrudo($svc->crudo, \App\Services\TmFixtureCompetenciaHtml::urlComp($compId, $season, $copa))
                : '<p class="acciones"><a class="boton" href="' . e(route('import_detalles.competencia_html',
                    ['comp_id' => $compId, 'season' => $season, 'copa' => $copa ? 1 : 0,
                     'pais' => $pais ?: null, 'crudo' => 1]))
                    . '">Ver qué llegó de verdad</a> '
                    . '<a class="boton-sec" href="' . e(route('import_detalles.competencia_html',
                        ['comp_id' => $compId, 'season' => $season, 'copa' => $copa ? 1 : 0, 'pais' => 'us']))
                    . '">Probar saliendo desde EE.UU.</a> '
                    . '<span class="sub">cada una vuelve a pedir la página: 1 crédito</span></p>';

            return $this->pagina('Calendario de la competencia', $cuerpo);
        }

        if ($crudo) {
            $cuerpo .= $this->diagnosticoCrudo($svc->crudo,
                \App\Services\TmFixtureCompetenciaHtml::urlComp($compId, $season, $copa));
        }

        $mapeo     = new \App\Services\MapeoClubesTm;
        $ids       = array_values(array_filter(array_column($filas, 'game_id')));
        // Ver el comentario de `clubHtml`: sin `whereNotNull` una fila del
        // sondeo del DT tapa a la del fixture y el partido figura pendiente
        // para siempre.
        $enStaging = DB::table('import_partidos')->whereIn('external_id', $ids)
            ->whereNotNull('partido_id')
            ->pluck('partido_id', 'external_id')->all();

        $cont        = ['leidos' => count($filas), 'ya' => 0, 'nuevos' => 0, 'sin' => 0,
            'guardados' => 0, 'fallados' => 0, 'otraFecha' => 0];
        $anotador    = new TmBuscarGameId;
        $primerFallo = '';
        $porAtar     = [];   // tm_club_id => ['nombre' => .., 'equipo_id' => ..] reconocidos por NOMBRE
        $sinAtar   = [];   // tm_club_id => nombre, los que no se reconocieron
        $tabla     = '';

        foreach ($filas as $f) {
            $equipos = [];
            // Cómo salió cada uno ('id' | 'nombre' | null). Se venía tirando
            // apenas se usaba para proponer el mapeo, y es el dato que después
            // distingue «falta el partido» de «este club es otro club».
            $comoEq  = [];

            foreach ([['local_tm', 'local_nombre'], ['visita_tm', 'visita_nombre']] as $par) {
                $tm     = $f[$par[0]];
                $nombre = $f[$par[1]];
                $como   = null;
                $eq     = $mapeo->resolver($tm, $nombre, $como);

                if ($eq && $como === 'nombre' && !isset($porAtar[$tm])) {
                    // Reconocido por nombre pero sin fila en equipo_tm: candidato
                    // a aprender. No se guarda solo — se propone.
                    $porAtar[$tm] = ['nombre' => $nombre, 'equipo_id' => (int) $eq];
                }

                if (!$eq && !isset($sinAtar[$tm])) {
                    $sinAtar[$tm] = $nombre;
                }

                $equipos[] = (int) $eq;
                $comoEq[]  = $eq ? $como : null;
            }

            $yaEsta    = array_key_exists($f['game_id'], $enStaging) && $enStaging[$f['game_id']];
            $partidoId = 0;
            $motivo    = '';
            $sospecha  = [];   // candidatos cuando no elijo solo

            if ($yaEsta) {
                $partidoId = (int) $enStaging[$f['game_id']];
                $cont['ya']++;
            } else {
                // Con uno solo de los dos clubes atado alcanza para intentar:
                // el apareo exige un único candidato en la ventana, así que no
                // se arriesga nada y se rescatan los partidos donde el rival
                // todavía no está mapeado.
                $eqA   = $equipos[0];
                $eqB   = $equipos[1];
                $comoA = $comoEq[0];
                $comoB = $comoEq[1];

                if (!$eqA && $eqB) {
                    $eqA   = $eqB;
                    $eqB   = 0;
                    // El «cómo» viaja con el equipo, no con la posición: si se
                    // queda pegado al lado, el que sigue mira el dato del otro.
                    $comoA = $comoB;
                    $comoB = null;
                }

                list($partidoId, $motivo, $sospecha) = $this->partidoDeFila($f, $eqA, $eqB, [$comoA, $comoB]);

                if ($partidoId) {
                    $cont['nuevos']++;

                    if ($guardar) {
                        $ok = $anotador->anotar($partidoId, $f['game_id'],
                            'calendario de la competencia ' . $compId . ' temporada ' . $season
                            . ' (HTML de Transfermarkt)');

                        if ($ok) {
                            $cont['guardados']++;
                        } else {
                            $cont['fallados']++;
                            if ($primerFallo === '') $primerFallo = $anotador->ultimoError;
                        }
                    }
                } else {
                    $cont['sin']++;
                    if ($sospecha) $cont['otraFecha']++;
                }
            }

            $tabla .= '<tr class="' . ($partidoId && !$yaEsta ? 'warn' : ($sospecha ? 'err' : '')) . '">'
                . '<td class="num">' . e((string) ($f['dia'] ?: $f['dia_crudo'])) . '</td>'
                . '<td>' . e((string) $f['local_nombre']) . ' vs ' . e((string) $f['visita_nombre']) . '</td>'
                . '<td class="num">' . e((string) $f['resultado']) . '</td>'
                . '<td class="num gris">' . e((string) $f['game_id']) . '</td>'
                . '<td>' . ($partidoId
                    ? '<a href="' . e(route('import_detalles.ver', ['partido_id' => $partidoId])) . '">partido #'
                        . $partidoId . '</a>' . ($yaEsta ? ' <span class="sub">ya lo tenía</span>' : '')
                    : '<span class="sub">' . e($motivo) . '</span>'
                        . $this->linksCandidatos($sospecha, $f['game_id'])) . '</td>'
                . '</tr>';
        }

        $cuerpo .= '<div class="cards">'
            . $this->card($cont['leidos'], 'partidos del torneo')
            . $this->card($cont['ya'], 'ya tenían gameId', 'ok')
            . $this->card($cont['nuevos'], $guardar ? 'apareados' : 'para guardar', $cont['nuevos'] ? 'warn' : '')
            . $this->card($cont['sin'] - $cont['otraFecha'], 'sin partido en tu base')
            // Ya no es sólo «otra fecha»: acá caen todas las filas donde no elegí
            // solo y te dejé los candidatos a un clic.
            . $this->card($cont['otraFecha'], 'para elegir a mano', $cont['otraFecha'] ? 'err' : '')
            . $this->card(count($porAtar), 'coinciden por nombre', count($porAtar) ? 'warn' : '')
            . $this->card(count($sinAtar), 'clubes desconocidos', count($sinAtar) ? 'err' : '')
            . ($guardar ? $this->card($cont['guardados'], 'guardados', 'ok') : '')
            . '</div>';

        if ($svc->descartadas) {
            $cuerpo .= '<p class="sub">Se descartaron <b>' . $svc->descartadas . '</b> filas: '
                . '<b>' . (int) $svc->sinFecha . '</b> sin fecha y '
                . '<b>' . (int) $svc->sinClubes . '</b> sin los dos clubes.</p>';
        }

        // ── Atar los clubes, de a uno ───────────────────────────────────────
        // Antes eran dos listas y dos flujos: los que reconocí por el nombre se
        // ataban todos de un saque con un botón, y los demás se elegían a mano.
        // El atado en bloque metía errores —el apareo por nombre acierta casi
        // siempre, pero «casi» no alcanza cuando un club mal atado carga los
        // partidos con el rival cambiado—, así que ahora hay una sola lista: el
        // reconocido viene con el equipo ya elegido en el select, y vos
        // confirmás, cambiás, o lo dejás vacío y no se toca.
        //
        // El orden sigue importando: cada club atado hace aparear más partidos,
        // así que atar va primero y guardar los gameId después.
        $paraAtar = [];

        foreach ($porAtar as $tm => $d) {
            $paraAtar[$tm] = ['nombre' => $d['nombre'], 'sugerido' => (int) $d['equipo_id']];
        }

        foreach ($sinAtar as $tm => $nombre) {
            if (!isset($paraAtar[$tm])) {
                $paraAtar[$tm] = ['nombre' => $nombre, 'sugerido' => 0];
            }
        }

        if ($paraAtar) {
            // Acá NO se manda a otra pantalla. La versión anterior linkeaba a
            // `import_partidos.fixture?mapear_tm=…`, pero ese parámetro sólo
            // hace algo cuando esa pantalla ya tiene un fixture cargado: el
            // link abría una página en blanco. El mapeo se resuelve donde está
            // el problema, y con select2 como todas las demás.
            $volverAca = route('import_detalles.competencia_html',
                ['comp_id' => $compId, 'season' => $season, 'copa' => $copa ? 1 : 0, 'pais' => $pais]);

            $opciones = '<option value=""></option>';
            foreach (\App\Equipo::select('id', 'nombre', 'pais')->orderBy('nombre')->get() as $eq) {
                $opciones .= '<option value="' . (int) $eq->id . '">' . e((string) $eq->nombre)
                    . ($eq->pais ? ' (' . e((string) $eq->pais) . ')' : '') . '</option>';
            }

            $cuerpo .= '<h2>Clubes para atar <span class="sub">(' . count($paraAtar) . ')</span></h2>'
                . '<p class="sub">Ninguno de estos está en <code>equipo_tm</code>. Los <b>resaltados</b> vienen '
                . 'con un equipo tuyo ya elegido porque el nombre coincide sin ambigüedad: es una propuesta, no '
                . 'una certeza. <b>Revisala una por una</b> — un club mal atado carga los partidos con el rival '
                . 'cambiado. El resto viene vacío. Elegí el equipo y guardá: cada uno queda atado por el id de '
                . 'Transfermarkt y no se vuelve a preguntar nunca más. Si el club <b>no existe</b> en tu base, '
                . '«Crear desde TM» lo da de alta con nombre, siglas, país y escudo y lo ata solo (cuesta 2 '
                . 'llamadas). <b>Los que dejes vacíos quedan como están</b>: si una propuesta no te cierra, '
                . 'borrala del select y seguí.</p>'
                . '<form method="get">'
                . '<input type="hidden" name="comp_id" value="' . e($compId) . '">'
                . '<input type="hidden" name="season" value="' . e($season) . '">'
                . '<input type="hidden" name="copa" value="' . ($copa ? '1' : '0') . '">'
                . '<input type="hidden" name="pais" value="' . e($pais) . '">'
                . '<div class="scroll"><table><thead><tr><th>Club en TM</th><th>id TM</th>'
                . '<th>Equipo tuyo</th><th></th></tr></thead><tbody>';

            foreach ($paraAtar as $tm => $d) {
                $sug = (int) $d['sugerido'];

                // El sugerido va marcado sobre la misma lista de opciones. El id
                // entre comillas no se confunde con otro: `value="12"` no es
                // prefijo de `value="123"` con la comilla de cierre puesta.
                $ops = $sug
                    ? str_replace('value="' . $sug . '"', 'value="' . $sug . '" selected', $opciones)
                    : $opciones;

                $cuerpo .= '<tr' . ($sug ? ' class="warn"' : '') . '>'
                    . '<td>' . e((string) $d['nombre'])
                        . ($sug ? ' <span class="sub">coincide por nombre</span>' : '') . '</td>'
                    . '<td class="num gris"><a target="_blank" rel="noopener" href="'
                        . e('https://www.transfermarkt.es/-/startseite/verein/' . rawurlencode((string) $tm))
                        . '">' . e((string) $tm) . '</a></td>'
                    . '<td><input type="hidden" name="atar_nombre[' . e((string) $tm) . ']" value="'
                        . e((string) $d['nombre']) . '">'
                        . '<select name="atar[' . e((string) $tm) . ']" class="s2" '
                        . 'data-placeholder="buscar equipo tuyo…">' . $ops . '</select></td>'
                    . '<td><a class="boton-sec" target="_blank" rel="noopener" href="'
                        . e(route('import_partidos.crear_equipo',
                            ['tm_id' => $tm, 'volver' => $volverAca]))
                        . '">Crear desde TM ↗</a></td>'
                    . '</tr>';
            }

            $cuerpo .= '</tbody></table></div>'
                . '<p class="acciones"><button class="boton" type="submit">Atar y volver a leer</button> '
                . '<span class="sub">hacelo antes de guardar los gameId: cada club atado aparea más partidos. '
                . 'Vuelve a leer la página, así que cuesta 1 crédito, y los partidos de esos clubes ya salen '
                . 'apareados en la misma corrida</span></p></form>';
        }

        if ($guardar) {
            $cuerpo .= '<div class="ok-box">Guardados <b>' . $cont['guardados'] . '</b> gameId.</div>'
                . ($cont['fallados']
                    ? '<div class="err-box"><b>' . $cont['fallados'] . '</b> no se pudieron guardar. '
                        . 'El primero: ' . e($primerFallo) . '</div>'
                    : '');
        } elseif ($cont['nuevos']) {
            $cuerpo .= '<p class="acciones"><a class="boton" href="'
                . e(route('import_detalles.competencia_html',
                    ['comp_id' => $compId, 'season' => $season, 'copa' => $copa ? 1 : 0, 'guardar' => 1]))
                . '">Guardar los ' . $cont['nuevos'] . ' gameId</a> '
                . '<span class="sub">vuelve a leer la página, así que cuesta 1 crédito más</span></p>';
        } else {
            $cuerpo .= '<div class="ok-box"><b>No se escribió nada.</b> No hay ningún partido nuevo para atar '
                . 'en este torneo.</div>';
        }

        $cuerpo .= '<div class="scroll"><table><thead><tr><th>Día</th><th>Partido en TM</th><th>Res.</th>'
            . '<th>gameId</th><th>Partido tuyo</th></tr></thead><tbody>'
            . $tabla . '</tbody></table></div>'
            . '<p class="sub">Las filas resaltadas son las que se van a guardar. Acá <b>no se crean partidos</b>: '
            . 'los que Transfermarkt tiene y vos no se listan, pero no se escriben. '
            . 'Si alguna dice <b>«no está en tu base»</b> de un partido que vos sabés que está, el problema '
            . 'no es el partido sino el mapeo del club: mirálo en '
            . '<a href="' . e(route('import_detalles.clubes_tm')) . '">Clubes de Transfermarkt</a>, '
            . 'que además acepta el número del partido y te dice si sus dos equipos están atados.</p>';

        return $this->pagina('Calendario de la competencia', $cuerpo);
    }

    /**
     * A qué partido de la base corresponde una fila del calendario de TM.
     *
     * Ventana de ±3 días como en el resto del importador: TM guarda la fecha
     * original de los postergados y la hora UTC puede correr el día. **Si queda
     * más de un candidato no elige ninguno**: un gameId equivocado escribe la
     * alineación de otro partido y después no se nota.
     */


    /**
     * Los candidatos, en la forma mínima que la pantalla necesita para ofrecerlos.
     *
     * `partidoDeFila()` devuelve esto como tercer valor cuando NO eligió. Antes
     * devolvía un solo id sospechado y el resto se perdía: si había dos
     * candidatos, la pantalla decía «no elijo» y ahí terminaba todo. Elegir
     * automáticamente sigue estando mal —un gameId equivocado escribe la
     * alineación de otro partido—, pero no ofrecer también: el que sabe cuál es
     * sos vos, y con un link alcanza.
     */
    private function candidatos($filas)
    {
        $out = [];

        foreach ($filas as $c) {
            $out[] = ['id' => (int) $c->id, 'dia' => substr((string) $c->dia, 0, 10)];
        }

        return $out;
    }

    /**
     * Los links «¿es éste?», uno por candidato.
     *
     * Cada uno abre la vista previa del partido CON el gameId de esta fila, así
     * que se ve qué alineación trae antes de escribir nada. No ata solo.
     */
    private function linksCandidatos(array $cands, $gameId)
    {
        if (!$cands) return '';

        $links = [];

        foreach ($cands as $c) {
            $links[] = '<a href="' . e(route('import_detalles.ver',
                    ['partido_id' => $c['id'], 'game_id' => $gameId]))
                . '"><b>¿es el #' . $c['id'] . '?</b> <span class="sub">' . e($c['dia']) . '</span></a>';

            // Cuando el candidato salió de «ese día jugó contra otro equipo», el
            // arreglo de fondo no es el gameId: es el club mal atado. El link a
            // los clubes del partido va al lado, porque atar por id arregla
            // TODAS las filas de ese club y no sólo ésta.
            if (!empty($c['clubes_tm'])) {
                $links[] = '<a href="' . e(route('import_detalles.clubes_tm', ['partido_id' => $c['id']]))
                    . '"><b>arreglar los clubes del #' . $c['id'] . '</b></a>';
            }
        }

        return ' ' . implode(' · ', $links);
    }

    /**
     * El partido tuyo que le corresponde a una fila del calendario de TM.
     *
     * `$como` dice CÓMO se resolvió cada club —`'id'` si salió de `equipo_tm`,
     * `'nombre'` si lo apareó el nombre normalizado— en el mismo orden que
     * `$equipoId` y `$rivalId`. No es un adorno: el que salió por id es un dato
     * tuyo y el que salió por nombre es una conjetura, así que cuando el par no
     * encuentra nada la conjetura es la primera sospechosa. Quien no lo sepa
     * puede no pasarlo: sin `$como` el comportamiento es exactamente el de antes.
     */
    private function partidoDeFila(array $f, $equipoId, $rivalId, array $como = [null, null])
    {
        if (empty($f['dia'])) {
            return [0, 'no pude leerle la fecha', []];
        }

        if (!$equipoId) {
            return [0, 'el club no está atado en equipo_tm', []];
        }

        $desde = date('Y-m-d', strtotime($f['dia'] . ' -3 days'));
        $hasta = date('Y-m-d', strtotime($f['dia'] . ' +3 days'));

        $q = DB::table('partidos')->whereDate('dia', '>=', $desde)->whereDate('dia', '<=', $hasta);

        if ($rivalId) {
            $q->where(function ($w) use ($equipoId, $rivalId) {
                $w->where(function ($x) use ($equipoId, $rivalId) {
                    $x->where('equipol_id', $equipoId)->where('equipov_id', $rivalId);
                })->orWhere(function ($x) use ($equipoId, $rivalId) {
                    $x->where('equipol_id', $rivalId)->where('equipov_id', $equipoId);
                });
            });
        } else {
            $q->where(function ($w) use ($equipoId) {
                $w->where('equipol_id', $equipoId)->orWhere('equipov_id', $equipoId);
            });
        }

        $cerca = $q->get(['id', 'dia', 'equipol_id', 'equipov_id', 'golesl', 'golesv']);

        if (count($cerca) === 1) {
            return [(int) $cerca[0]->id, '', []];
        }

        if (count($cerca) > 1) {
            // Dos partidos del mismo cruce a menos de tres días es raro, pero
            // si el resultado señala a uno solo, es ése.
            $uno = \App\Services\DesempatePartido::porResultado($cerca,
                isset($f['resultado']) ? $f['resultado'] : '', $equipoId, $rivalId);
            if ($uno) return [(int) $uno->id, '', []];

            // No elegir NO es no ofrecer. Se devuelven los candidatos para que
            // los elijas vos: la pantalla los pone como links y cada uno abre
            // la vista previa con este gameId, así ves qué trae antes de atar.
            return [0, 'hay ' . count($cerca) . ' partidos posibles en esa ventana y el resultado no '
                . 'desempata, así que elegí vos', $this->candidatos($cerca)];
        }

        // NO ESTÁ EN ESA FECHA NO ES NO ESTÁ. Con los dos equipos atados se
        // busca el mismo cruce en una ventana ancha: si aparece uno solo, el
        // partido existe y lo que no coincide es la fecha — que es un dato malo
        // en la base, no un partido faltante. Decir «no está en tu base» ahí es
        // mandar a cargar un duplicado.
        $lejos = [];
        if ($rivalId) {
            $lejos = DB::table('partidos')
                ->whereDate('dia', '>=', date('Y-m-d', strtotime($f['dia'] . ' -150 days')))
                ->whereDate('dia', '<=', date('Y-m-d', strtotime($f['dia'] . ' +150 days')))
                ->where(function ($w) use ($equipoId, $rivalId) {
                    $w->where(function ($x) use ($equipoId, $rivalId) {
                        $x->where('equipol_id', $equipoId)->where('equipov_id', $rivalId);
                    })->orWhere(function ($x) use ($equipoId, $rivalId) {
                        $x->where('equipol_id', $rivalId)->where('equipov_id', $equipoId);
                    });
                })
                ->get(['id', 'dia', 'equipol_id', 'equipov_id', 'golesl', 'golesv']);

            // Dos candidatos lejos suele ser una llave de ida y vuelta: el
            // mismo cruce, dos veces. El orden local/visitante los distingue
            // sin ambigüedad, y abstenerse ahí era decir «no está en tu base»
            // de un partido que sí está.
            if (count($lejos) > 1) {
                $mismoOrden = DB::table('partidos')
                    ->whereDate('dia', '>=', date('Y-m-d', strtotime($f['dia'] . ' -150 days')))
                    ->whereDate('dia', '<=', date('Y-m-d', strtotime($f['dia'] . ' +150 days')))
                    ->where('equipol_id', $equipoId)->where('equipov_id', $rivalId)
                    ->get(['id', 'dia', 'equipol_id', 'equipov_id', 'golesl', 'golesv']);

                if (count($mismoOrden) === 1) $lejos = $mismoOrden;
            }

            // Y si siguen empatados —el mismo cruce, de local, dos veces en el
            // mismo mes: fecha del campeonato y semifinal— desempata el
            // resultado, que es un dato tuyo y de TM a la vez.
            if (count($lejos) > 1) {
                $uno = \App\Services\DesempatePartido::porResultado($lejos,
                    isset($f['resultado']) ? $f['resultado'] : '', $equipoId, $rivalId);
                if ($uno) $lejos = [$uno];
            }

            if (count($lejos) === 1) {
                $otro  = $lejos[0];
                $suyo  = substr((string) $otro->dia, 0, 10);
                $dias  = (int) round((strtotime($suyo) - strtotime($f['dia'])) / 86400);

                // LA LOCALÍA DISTINGUE UNA REPROGRAMACIÓN DE LA OTRA MITAD DE LA
                // LLAVE. Arriba ya se usa para desempatar cuando los dos partidos
                // de la llave están cargados; con UNO solo cargado no se miraba
                // nada, y el cartel invitaba a atar («atalo igual») el partido
                // equivocado. Así la vuelta de Atlético–Valencia 2012 terminó
                // atada a la ida (#25379): mismo cruce, siete días, localía al
                // revés. Un partido que mueven de fecha NO cambia de cancha.
                $suLocal = ((int) $otro->equipol_id === (int) $equipoId);
                if ($f['local'] !== null && $suLocal !== (bool) $f['local']) {
                    return [0, 'en Transfermarkt este partido lo jugaste de '
                        . ($f['local'] ? 'LOCAL' : 'VISITANTE') . ' y el único del mismo cruce que tenés en la '
                        . 'base (el ' . $suyo . ') está al revés. Una reprogramación no cambia de cancha: esto '
                        . 'tiene toda la pinta de ser la OTRA mitad de la llave, un partido que todavía no está '
                        . 'cargado. Si igual creés que es éste —cancha neutral, partido mudado, o la localía '
                        . 'cargada al revés en tu base— abrilo y fijate antes de atar',
                        $this->candidatos($lejos)];
                }

                return [0, 'el mismo cruce está en tu base pero el ' . $suyo . ', '
                    . abs($dias) . ' días ' . ($dias > 0 ? 'después' : 'antes')
                    . '. Puede ser un partido suspendido y reanudado (TM guarda la fecha original '
                    . 'y vos la de la reanudación) o una reprogramación: en los dos casos es el mismo '
                    . 'partido y el mismo gameId. Si al abrirlo ves que es éste, atalo igual: la fecha '
                    . 'es un dato tuyo y no cambia qué trae el gameId', $this->candidatos($lejos)];
            }
        }

        // EL CLUB QUE SALIÓ POR NOMBRE PUEDE SER OTRO CLUB. Con los dos equipos
        // atados por id, cero partidos en ±150 días quiere decir que el partido
        // falta. Pero si uno de los dos lo resolvió el NOMBRE, lo que falta
        // puede ser el mapeo: el nombre corto de TM —«Sport Boys»— matchea sin
        // ambigüedad contra otro equipo tuyo —«Sport Boys» de Perú, no «Sport
        // Boys Warnes» de Bolivia— y entonces el par que se busca no existió
        // nunca. El guard de homónimos no lo ve: las claves no son iguales.
        //
        // La llave es el equipo que SÍ salió por id, que es un dato tuyo: se
        // mira con quién jugó ESE día y se dice el nombre, que es lo que delata
        // al club cambiado. No ata nada —el gameId sigue sin escribirse solo—,
        // pero deja el arreglo a un clic. Una query, cero llamadas a la API.
        $ancla        = 0;   // el resuelto por id
        $dudoso       = 0;   // el resuelto por nombre
        $anclaEsLocal = false;

        if ($rivalId && isset($como[0]) && isset($como[1])) {
            if ($como[0] === 'id' && $como[1] === 'nombre') {
                $ancla        = (int) $equipoId;
                $dudoso       = (int) $rivalId;
                $anclaEsLocal = true;
            } elseif ($como[1] === 'id' && $como[0] === 'nombre') {
                $ancla        = (int) $rivalId;
                $dudoso       = (int) $equipoId;
                $anclaEsLocal = false;
            }
        }

        if ($ancla) {
            // La misma ventana chica del apareo normal: un club juega una vez
            // por semana, así que a ±3 días lo normal es que haya uno solo. Con
            // dos o más no se dice nada, como en todo el resto de la pantalla.
            $eseDia = DB::table('partidos')
                ->whereDate('dia', '>=', $desde)->whereDate('dia', '<=', $hasta)
                ->where(function ($w) use ($ancla) {
                    $w->where('equipol_id', $ancla)->orWhere('equipov_id', $ancla);
                })
                ->get(['id', 'dia', 'equipol_id', 'equipov_id', 'golesl', 'golesv']);

            if (count($eseDia) === 1) {
                $p       = $eseDia[0];
                $esLocal = (int) $p->equipol_id === $ancla;
                $otro    = $esLocal ? (int) $p->equipov_id : (int) $p->equipol_id;

                // El resultado acá no desempata —hay un solo candidato— pero
                // decirlo ahorra abrir la ficha: si coincide, es éste.
                $coincide = null;

                if (preg_match('/(\d+)\s*:\s*(\d+)/', isset($f['resultado']) ? (string) $f['resultado'] : '', $mr)
                    && $p->golesl !== null && $p->golesv !== null) {
                    $suyoAncla = $esLocal ? (int) $p->golesl : (int) $p->golesv;
                    $suyoOtro  = $esLocal ? (int) $p->golesv : (int) $p->golesl;
                    $tmAncla   = $anclaEsLocal ? (int) $mr[1] : (int) $mr[2];
                    $tmOtro    = $anclaEsLocal ? (int) $mr[2] : (int) $mr[1];
                    $coincide  = ($suyoAncla === $tmAncla && $suyoOtro === $tmOtro);
                }

                // El club de TM sospechoso es el del lado que salió por nombre,
                // y su id es lo que hay que pegar en «Atar un club a mano».
                $ladoDudoso = ($como[0] === 'nombre') ? 'local' : 'visita';
                $tmNombre   = isset($f[$ladoDudoso . '_nombre']) ? (string) $f[$ladoDudoso . '_nombre'] : '';
                $tmId       = isset($f[$ladoDudoso . '_tm']) ? (string) $f[$ladoDudoso . '_tm'] : '';

                $cands = $this->candidatos($eseDia);
                if (isset($cands[0])) $cands[0]['clubes_tm'] = true;

                return [0, 'ese día ' . $this->nombreEquipo($ancla) . ' jugó contra «'
                    . $this->nombreEquipo($otro) . '» #' . $otro . ', no contra «'
                    . $this->nombreEquipo($dudoso) . '» #' . $dudoso
                    . ($coincide === true ? ', y el resultado coincide' : '')
                    . ($coincide === false ? ' (ojo: el resultado NO coincide con el de TM)' : '')
                    . '. El club de TM' . ($tmNombre !== '' ? ' «' . $tmNombre . '»' : '')
                    . ($tmId !== '' ? ' (id ' . $tmId . ')' : '')
                    . ' no está en equipo_tm: lo resolvió el nombre, y en tu base ese nombre es '
                    . 'otro club. Atalo por id al equipo que jugó de verdad y volvé a leer el calendario: '
                    . 'se arreglan todas las filas de ese club de una', $cands];
            }
        }

        // «No está en tu base» a secas es un callejón sin salida: no se puede
        // saber si el partido falta de verdad o si un club quedó atado al
        // equipo equivocado (hay dos Fortaleza, dos Nacional, dos Independiente
        // …). Se dice a qué equipo tuyo resolvió cada nombre de TM: si uno no
        // es, el problema está en `equipo_tm` y se ve de una.
        $nomTm = [];
        foreach (['local_nombre', 'visita_nombre', 'rival_nombre'] as $k) {
            if (!empty($f[$k])) $nomTm[] = (string) $f[$k];
        }

        $atados = [];
        if ($equipoId) $atados[] = '#' . $equipoId . ' ' . $this->nombreEquipo($equipoId);
        if ($rivalId)  $atados[] = '#' . $rivalId . ' ' . $this->nombreEquipo($rivalId);

        // Y sobre todo: qué encontró la ventana ancha. Cero y «varios» son
        // diagnósticos opuestos —falta el partido / está pero no elijo— y
        // hasta acá los dos salían con la misma frase, que no dejaba avanzar.
        $ancha = '';
        if ($rivalId && count($lejos) > 1) {
            $cuales = [];
            foreach ($lejos as $l) {
                $cuales[] = '#' . (int) $l->id . ' del ' . substr((string) $l->dia, 0, 10);
            }
            $ancha = '. Ojo: entre esos dos equipos hay ' . count($lejos) . ' partidos tuyos en ±150 días ('
                . implode(', ', $cuales) . '), y ni el orden local/visitante ni el resultado los '
                . 'desempatan, así que no elijo. Si alguno de ésos es este partido, abrilo y atalo a mano';
        } elseif ($rivalId) {
            $ancha = '. Tampoco hay ningún partido entre esos dos equipos en ±150 días, así que o el '
                . 'partido no está cargado, o está cargado con OTROS equipos tuyos (dos fichas del mismo '
                . 'club). Ponelo en «Clubes de Transfermarkt» por número de partido y salís de la duda';
        }

        return [0, 'no está en tu base'
            . ($nomTm ? ' — TM dice «' . implode('» vs «', $nomTm) . '»' : '')
            . ($atados ? ' y eso quedó atado a ' . implode(' y ', $atados) : '')
            . $ancha
            . ($rivalId ? '' : ' (el rival no está atado)'), $this->candidatos($lejos)];
    }

    /**
     * El gameId que hay adentro de lo que el usuario pegó.
     *
     * Acepta el número pelado o la URL de la ficha del partido. **No adivina:**
     * si no puede identificarlo con seguridad devuelve vacío, y quien llama lo
     * dice. Un gameId equivocado escribe la alineación de OTRO partido encima
     * del que se estaba mirando, y eso después no se nota.
     *
     * El caso que obliga a tener cuidado es `?saison_id=2024`: si se toma
     * cualquier número de la URL, un año de cuatro dígitos pasa por gameId.
     */
    private function gameIdDesde($texto)
    {
        $texto = trim((string) $texto);

        if ($texto === '') {
            return '';
        }

        if (preg_match('/^\d+$/', $texto)) {
            return $texto;
        }

        // La URL de la ficha lo dice explícitamente: es la lectura confiable.
        if (preg_match('#spielbericht/(\d+)#i', $texto, $m)) {
            return $m[1];
        }

        // Si no, sólo un número largo, y sólo si es el único: un gameId tiene
        // siete dígitos y un año cuatro, pero ante el empate no se elige.
        if (preg_match_all('/\d{6,}/', $texto, $m)) {
            $unicos = array_values(array_unique($m[0]));

            if (count($unicos) === 1) {
                return $unicos[0];
            }
        }

        return '';
    }

    /** "Equipo A vs Equipo B · 2026-08-19", para saber de qué partido hablamos. */
    private function resumenPartido($partidoId)
    {
        $p = DB::table('partidos')
            ->join('equipos as el', 'partidos.equipol_id', '=', 'el.id')
            ->join('equipos as ev', 'partidos.equipov_id', '=', 'ev.id')
            ->where('partidos.id', (int) $partidoId)
            ->first(['partidos.dia', 'el.nombre as local', 'ev.nombre as visita']);

        if (!$p) {
            return 'Partido #' . (int) $partidoId;
        }

        return e($p->local) . ' vs ' . e($p->visita)
            . ($p->dia ? ' · ' . e(substr((string) $p->dia, 0, 10)) : '')
            . ' · partido #' . (int) $partidoId;
    }

    // ═══════════════════════════════ TANDA ═══════════════════════════════

    public function tanda(Request $request)
    {
        set_time_limit(0);

        $tecnicoId = (int) $request->get('tecnico_id', 0);
        $n = max(1, min(50, (int) $request->get('n', 10)));
        // rehacer=1: en vez de los que faltan, vuelve a bajar los que YA tienen
        // detalle. Sirve cuando el importador aprendió algo nuevo (plantillas,
        // técnicos, un tipo de gol) después de haberlos cargado.
        $rehacer = (string) $request->get('rehacer', '0') === '1';
        $desde   = (int) $request->get('offset', 0);

        $comp  = trim((string) $request->get('comp', ''));
        $ronda = trim((string) $request->get('ronda', ''));

        // origen=sin_detalle: la cola son los partidos que el repaso de tipos de
        // gol marcó como «nunca se le bajó el detalle». No hace falta offset —
        // `importar()` le borra la marca a cada uno, así que la cola se vacía
        // sola y la tanda siguiente agarra los que quedan.
        $origen     = trim((string) $request->get('origen', ''));
        $sinDetalle = $origen === 'sin_detalle' && $this->columnaSinDetalle();
        // Encadenar tandas, igual que en el repaso de tipos de gol.
        $seguir     = (string) $request->get('seguir', '0') === '1';
        // saltar: en la tanda común, cuántos del principio de la cola ya
        // fallaron en tandas anteriores de la cadena. Los que fallan NO salen
        // de la cola (siguen sin alineación) y, como la cola va en orden y
        // los que salen bien desaparecen, los fallidos quedan siempre adelante:
        // saltearlos por offset evita pagar la misma llamada tanda tras tanda.
        $normal     = !$sinDetalle && !$rehacer;
        $saltar     = $normal ? max(0, (int) $request->get('saltar', 0)) : 0;

        if ($sinDetalle) {
            $q = $this->sinDetalleQ($tecnicoId, $comp, $ronda);
        } else {
            $q = DB::table('import_partidos')
                ->whereNotNull('partido_id')->whereNotNull('external_id')
                ->whereIn('estado', ['aplicado', 'duplicado']);
            // Los que todavía no se jugaron no tienen detalle que bajar: TM
            // contesta vacío, se paga la llamada igual y, como la cola va del
            // más nuevo al más viejo, encabezaban TODAS las tandas (fecha del
            // 08/11/2026 de LaLiga y la Ligue 1). Entran solos cuando se jueguen.
            // Margen de 3 h: lo de hoy a la noche todavía no terminó.
            if (!$rehacer) $q->where('dia', '<=', now()->subHours(3));
            // Los que TM ya contestó SIN alineación (amateurs, partidos viejos)
            // quedan marcados y no vuelven a la cola: si no, cada tanda nueva
            // desde cero los pagaba otra vez. «Rehacer» los sigue viendo.
            if (!$rehacer && $this->columnaTmSinAlineacion()) $q->whereNull('tm_sin_alineacion_at');
            if ($comp !== '')  $q->where('competencia_external_id', $comp);
            if ($ronda !== '') $q->where('ronda', $ronda);
            if ($rehacer) {
                $q->whereIn('partido_id', function ($sub) {
                    $sub->from('alineacions')->select('partido_id')->distinct();
                });
            } else {
                $q->whereNotIn('partido_id', function ($sub) {
                    $sub->from('alineacions')->select('partido_id')->distinct();
                });
            }
            if ($tecnicoId) $q->where('tecnico_id', $tecnicoId);
        }

        // Con `sin_detalle` se piden de más y se deduplica en PHP: el staging
        // tiene una fila por DT, así que el mismo partido puede venir dos veces
        // y se bajaría dos veces (dos llamadas por el mismo dato).
        $colaBase = clone $q;
        $filas = $q->orderBy('dia', 'desc')->orderBy('id')
            ->offset($rehacer && !$sinDetalle ? $desde : $saltar)
            ->limit($sinDetalle ? $n * 3 : $n)->get();

        if ($sinDetalle) {
            $unicas = [];
            foreach ($filas as $f) {
                $id = (int) $f->partido_id;
                if (!isset($unicas[$id]) && count($unicas) < $n) $unicas[$id] = $f;
            }
            $filas = collect(array_values($unicas));
        }

        $fechas = $this->mapaFechas($filas->pluck('partido_id')->all());

        // A los que ya tienen alineación hay que bajarles el detalle con
        // `forzar`: sin eso `importar()` corta porque el partido «ya está
        // cargado» y estos son justamente los que están cargados a mano.
        $conAlineacion = [];
        if ($sinDetalle && $filas->isNotEmpty()) {
            foreach (DB::table('alineacions')->whereIn('partido_id', $filas->pluck('partido_id')->all())
                         ->select('partido_id')->distinct()->get() as $a) {
                $conAlineacion[(int) $a->partido_id] = true;
            }
        }

        $imp = new TmDetallePartido;
        $ok = 0; $fallaron = 0; $llamadas = 0; $nuevos = 0;
        // Escritos pero SIN alineación (TM no la tiene: amateurs, partidos
        // viejos). La cola es «partidos sin alineación», así que siguen en la
        // cola, adelante de todo: sin contarlos acá, la tanda siguiente de la
        // cadena volvía a agarrar los mismos 10 y pagaba las mismas llamadas
        // para siempre (KNVB Beker 2000/01: «quedan 114» sin bajar nunca).
        $sinAlineacion = 0;
        $detalle = '';
        // Tope de tiempo por tanda (15/11): con ScraperAPI lento, 10 partidos con
        // reintentos (getJson hasta ~225 s, cada foto hasta ~215 s) pasaban los 600 s
        // de nginx/PHP-FPM y la tanda moría a mitad con un 504. Pasados 300 s no se
        // empieza otro: los que quedan siguen en la cola y la cadena los toma.
        $inicioTanda = microtime(true);
        $procesados  = 0;

        foreach ($filas as $f) {
            if ($procesados > 0 && microtime(true) - $inicioTanda > 300) {
                $detalle .= '<div class="sub">⏱ Corté la tanda a los ' . (int) (microtime(true) - $inicioTanda)
                    . ' s: los ' . (count($filas) - $procesados) . ' que faltaban quedan para la siguiente.</div>';
                break;
            }
            $procesados++;
            $etiqueta = e($f->club_nombre . ' vs ' . $f->rival_nombre) . ' <span class="id">'
                . e(substr((string) $f->dia, 0, 10)) . ' · partido #' . (int) $f->partido_id . '</span>';
            $inc = $this->linkIncidencias(isset($fechas[(int) $f->partido_id]) ? $fechas[(int) $f->partido_id] : null);

            // ANTES DE BAJAR NADA: un partido, un gameId. La tanda no pasa por
            // `correrUno()`, así que acá hay que preguntarlo de nuevo — y si no
            // se pregunta, el primero de la llave le escribe su alineación al
            // partido del otro y el segundo rebota con «ya tiene alineación
            // cargada». Con `rehacer`/`forzar` es peor: se pisan entre ellos en
            // silencio, tanda tras tanda. Cuesta cero llamadas.
            $otrosIds = $this->gameIdsDelPartido((int) $f->partido_id, (string) $f->external_id);
            if ($otrosIds) {
                $fallaron++;
                $detalle .= '<div><span class="err">✘</span> ' . $etiqueta . ' — <b>salteado</b>: el partido #'
                    . (int) $f->partido_id . ' tiene ' . (count($otrosIds) + 1) . ' gameId apuntándole ('
                    . e(implode(', ', array_merge([(string) $f->external_id], array_keys($otrosIds))))
                    . '). Uno solo puede ser este partido. · <a href="'
                    . e(route('import_detalles.gameids', ['partido_id' => (int) $f->partido_id]))
                    . '">resolverlo →</a></div>';
                continue;
            }

            $forzar = $rehacer || isset($conAlineacion[(int) $f->partido_id]);
            $r = $imp->importar((int) $f->partido_id, (string) $f->external_id,
                ['escribir' => true, 'forzar' => $forzar]);
            $llamadas += (int) $r['llamadas'];
            $nuevos   += count($r['creados']['jugadores']);

            if ($r['escrito']) {
                $ok++;
                if (empty($r['plan']['alineacions'])) {
                    $sinAlineacion++;
                    // Sólo si el partido tiene más de una semana: lo reciente
                    // TM lo puede completar en los días siguientes.
                    if ($this->columnaTmSinAlineacion()
                        && strtotime((string) $f->dia) < strtotime('-7 days')) {
                        DB::table('import_partidos')->where('partido_id', (int) $f->partido_id)
                            ->update(['tm_sin_alineacion_at' => now()]);
                    }
                }
                $detalle .= '<div><span class="ok">✔</span> ' . $etiqueta . ' — '
                    . count($r['plan']['alineacions']) . ' en la alineación, '
                    . count($r['plan']['gols']) . ' goles, '
                    . count($r['plan']['tarjetas']) . ' tarjetas, '
                    . count($r['plan']['cambios']) . ' cambios'
                    . (count(isset($r['plan']['penals']) ? $r['plan']['penals'] : [])
                        ? ', ' . count($r['plan']['penals']) . ' de penales fallados' : '')
                    . (count($r['plan']['arbitros']) ? ', ' . count($r['plan']['arbitros']) . ' árbitros' : '')
                    . ' · <a href="' . e(route('import_detalles.ver', ['partido_id' => (int) $f->partido_id])) . '">ver</a>'
                    . ($inc !== '' ? ' · ' . $inc : '') . '</div>';
            } else {
                $fallaron++;
                $detalle .= '<div><span class="err">✘</span> ' . $etiqueta . ' — ' . e((string) $r['error'])
                    . (strpos((string) $r['error'], 'Los clubes no coinciden') !== false
                        ? $this->linkEquipoVacio((int) $f->partido_id) : '')
                    . '</div>';
            }
            foreach ($r['avisos'] as $a) {
                $detalle .= '<div class="sub" style="margin-left:18px">• ' . $this->avisoHtml($a) . '</div>';
            }
        }

        $filtrosTanda = array_filter(['tecnico_id' => $tecnicoId ?: null,
            'comp' => $comp ?: null, 'ronda' => $ronda ?: null]);

        // Se recuenta DESPUÉS de la tanda: los que salieron bien ya no están.
        $quedanSinDetalle = $sinDetalle
            ? (clone $this->sinDetalleQ($tecnicoId, $comp, $ronda))->distinct()->count('partido_id')
            : 0;
        // Tanda común: lo que sigue sin detalle, menos los ya fallidos de la cadena.
        // También los que se escribieron sin alineación: siguen en la cola.
        $saltarProx   = $saltar + $fallaron + ($normal ? $sinAlineacion : 0);
        $quedanNormal = $normal ? max(0, $colaBase->distinct()->count('partido_id') - $saltarProx) : 0;

        $cuerpo = '<p class="sub"><a href="' . e(route('import_detalles.index', array_filter(['tecnico_id' => $tecnicoId ?: null,
                'comp' => $comp ?: null, 'ronda' => $ronda ?: null]))) . '">← Detalle de los partidos</a></p>'
            . '<h1>' . ($sinDetalle ? 'Partidos sin detalle de Transfermarkt'
                : ($rehacer ? 'Rehacer detalles' : 'Tanda de detalles')) . '</h1>'
            . ($sinDetalle ? '<p class="sub">Son los que marcó el <a href="'
                . e(route('import_detalles.tipos_gol', $filtrosTanda)) . '">repaso de lo ya cargado</a>: ninguno de '
                . 'sus goles apareó con los de Transfermarkt, o sea que el detalle nunca se bajó y los goles son '
                . 'los que cargaste a mano. Al que ya tenía alineación se le baja con <b>forzar</b> —se reemplaza '
                . 'alineación, goles, tarjetas, cambios y árbitros— y al que no, de una. Cada uno que sale bien '
                . '<b>se borra solo de la lista</b>.</p>' : '')
            . ($rehacer ? '<p class="sub">Se vuelve a bajar el detalle de partidos que <b>ya lo tenían</b>: '
                . 'reemplaza alineación, goles, tarjetas, cambios y árbitros, y completa lo que el importador '
                . 'no sabía hacer cuando los cargaste (plantillas, técnicos). Van del ' . ($desde + 1)
                . ' al ' . ($desde + $n) . ' de la lista, del más nuevo al más viejo.</p>' : '')
            . '<div class="cards">'
            . $this->card($ok, 'Cargados', 'ok')
            . $this->card($fallaron, 'Con problema', $fallaron ? 'err' : '')
            . $this->card($nuevos, 'Jugadores nuevos', $nuevos ? 'warn' : '')
            . $this->card($llamadas, 'Llamadas a la API')
            . ($sinDetalle ? $this->card($quedanSinDetalle, 'Quedan sin detalle',
                $quedanSinDetalle ? 'warn' : 'ok') : '')
            . ($normal ? $this->card($quedanNormal, 'Quedan en la cola', $quedanNormal ? 'warn' : 'ok') : '')
            . ($normal && $saltarProx ? $this->card($saltarProx, 'Salteados (error o sin alineación en TM)', 'err') : '')
            . '</div>';

        // ── Encadenar, igual que el repaso de tipos de gol ─────────────────
        // Mismo freno: si la tanda no pudo con NINGUNO, la siguiente haría lo
        // mismo para siempre.
        $quedanCadena = $sinDetalle ? $quedanSinDetalle : $quedanNormal;
        if (($sinDetalle || $normal) && $seguir && $quedanCadena > 0 && $ok > 0) {
            $prox = $filtrosTanda; $prox['n'] = $n; $prox['seguir'] = 1;
            if ($sinDetalle) $prox['origen'] = 'sin_detalle';
            if ($normal && $saltarProx) $prox['saltar'] = $saltarProx;
            $urlProx = route('import_detalles.tanda', $prox);
            $cuerpo .= '<div class="ok-box" id="seguir-caja"><b>Sigo solo.</b> Quedan <b>' . $quedanCadena
                . '</b> partidos sin detalle: arranco la próxima tanda de ' . min($n, $quedanCadena)
                . ' en <b id="seguir-seg">8</b> segundos. '
                . '<a class="boton-sec" href="#" id="seguir-parar">Parar</a> '
                . '<span class="sub">o cerrá la pestaña — lo que ya se bajó está guardado.</span></div>'
                . '<script>(function(){var s=8,'
                . 'c=document.getElementById("seguir-seg"),p=document.getElementById("seguir-parar"),'
                . 't=setInterval(function(){s--;if(c){c.textContent=s;}'
                . 'if(s<=0){clearInterval(t);location.href=' . json_encode($urlProx) . ';}},1000);'
                . 'if(p){p.addEventListener("click",function(e){e.preventDefault();clearInterval(t);'
                . 'document.getElementById("seguir-caja").innerHTML='
                . json_encode('<b>Parado.</b> Quedan ' . $quedanCadena . ' partidos sin detalle.') . ';});}})();</script>';
        } elseif (($sinDetalle || $normal) && $seguir && $quedanCadena > 0 && $ok === 0) {
            $cuerpo .= '<div class="err-box"><b>Corté la cadena.</b> Esta tanda no pudo con ninguno de los '
                . 'partidos que intentó, así que la siguiente haría lo mismo. Mirá los errores de abajo antes '
                . 'de volver a largarla.'
                . ($normal ? ' Si son casos sueltos, <a href="' . e(route('import_detalles.tanda', $filtrosTanda
                    + ['n' => $n, 'seguir' => 1, 'saltar' => $saltarProx])) . '">seguir salteándolos</a>.' : '')
                . '</div>';
        } elseif ($normal && $seguir && $quedanNormal === 0) {
            $cuerpo .= '<div class="ok-box"><b>Listo: no queda ningún partido sin detalle</b>'
                . (!empty($filtrosTanda) ? ' con este filtro' : '')
                . ($saltarProx ? ' salvo los ' . $saltarProx . ' que fallaron' : '') . '.</div>';
        } elseif ($sinDetalle && $quedanSinDetalle === 0) {
            $cuerpo .= '<div class="ok-box"><b>Listo: no queda ningún partido marcado sin detalle</b>'
                . (!empty($filtrosTanda) ? ' con este filtro' : '') . '.</div>';
        }

        if ($filas->isEmpty()) {
            $cuerpo .= '<div class="ok-box">No quedaban partidos ' . ($sinDetalle ? 'marcados sin detalle'
                : 'sin detalle') . '.</div>';
        } else {
            $cuerpo .= '<p class="acciones"><a class="boton" href="'
                . e(route('import_detalles.tanda', array_filter(['tecnico_id' => $tecnicoId ?: null, 'n' => $n,
                    'comp' => $comp ?: null, 'ronda' => $ronda ?: null,
                    'origen' => $sinDetalle ? 'sin_detalle' : null,
                    'rehacer' => $rehacer ? 1 : null,
                    'offset' => ($rehacer && !$sinDetalle) ? ($desde + $n) : null,
                    'saltar' => ($normal && $saltarProx) ? $saltarProx : null])))
                . '">' . ($sinDetalle ? 'Otra tanda de ' . min($n, max(1, $quedanSinDetalle))
                    : ($rehacer ? 'Rehacer los ' . $n . ' siguientes' : 'Otra tanda de ' . $n)) . '</a>'
                . ($sinDetalle ? '<a class="boton-sec" href="' . e(route('import_detalles.tipos_gol', $filtrosTanda))
                    . '">Volver al repaso</a>' : '')
                . '<a class="boton-sec" href="' . e(route('import_detalles.index', array_filter(['tecnico_id' => $tecnicoId ?: null,
                'comp' => $comp ?: null, 'ronda' => $ronda ?: null]))) . '">Volver a la lista</a></p>'
                . '<div class="diag">' . $detalle . '</div>';
        }

        return $this->pagina('Tanda de detalles', $cuerpo);
    }

    // ═══════════════════════════ PENALES FALLADOS ═══════════════════════════

    /**
     * Los partidos a los que todavía no se les preguntó por los penales fallados.
     *
     * Hasta el 31/08/2026 el importador no leía `actions.missedPenalties`, así
     * que a todo lo cargado antes le puede faltar un penal errado o atajado.
     * **Cuáles, no se puede saber desde la base**: el dato sólo existe en
     * Transfermarkt y hay que preguntarlo partido por partido. Por eso la lista
     * son TODOS los partidos con detalle cargado sin revisar, y por eso el
     * resultado queda anotado en `import_partidos.penales_revisado_at`: la
     * llamada se paga una sola vez y la lista se achica sola.
     *
     * El pase escribe SÓLO `penals`. No toca alineación, goles, tarjetas,
     * cambios ni árbitros, no crea jugadores y no baja fotos.
     */
    public function penales(Request $request)
    {
        set_time_limit(0);

        $tecnicoId = (int) $request->get('tecnico_id', 0);
        $comp      = trim((string) $request->get('comp', ''));
        $ronda     = trim((string) $request->get('ronda', ''));
        $n         = max(1, min(50, (int) $request->get('n', 10)));
        $correr    = (string) $request->get('correr', '0') === '1';
        // Un partido puntual, aunque ya esté marcado como revisado. Sirve para
        // volver sobre uno que quedó con un aviso (por ejemplo un penal que no
        // se pudo cargar porque faltaba el jugador) sin desmarcar nada a mano.
        $unPartido = (int) $request->get('partido_id', 0);

        $filtros = array_filter(['tecnico_id' => $tecnicoId ?: null,
            'comp' => $comp ?: null, 'ronda' => $ronda ?: null]);

        $cuerpo = '<p class="sub"><a href="' . e(route('import_detalles.index', $filtros)) . '">← Detalle de los partidos</a></p>'
            . '<h1>Penales fallados de lo ya cargado</h1>';

        if (!Schema::hasColumn('import_partidos', 'penales_revisado_at')) {
            return $this->pagina('Penales fallados', $cuerpo
                . '<div class="err-box">Falta la columna <code>import_partidos.penales_revisado_at</code>. '
                . 'Corré la migración <code>2026_08_31_120000_add_penales_revisado_to_import_partidos</code> '
                . '(o el SQL suelto <code>database/penales_revisado.sql</code>) y volvé. Sin esa columna no hay '
                . 'dónde anotar qué partidos ya se revisaron, y el pase se repetiría entero cada vez.</div>');
        }

        $cuerpo .= '<p class="sub">Hasta el 31/08/2026 el importador no leía los penales que <b>no fueron gol</b>, '
            . 'así que a los partidos cargados antes les puede faltar un <b>Errado</b>, un <b>Atajado</b> o un '
            . '<b>Atajó</b>. Cuáles lo tienen no se puede saber sin preguntarle a Transfermarkt: es '
            . '<b>1 llamada por partido</b>. Este pase pregunta y escribe <b>sólo</b> las filas de <code>penals</code> '
            . '—no toca alineación, goles, tarjetas ni cambios, no crea jugadores y no baja fotos— y deja el partido '
            . 'marcado como revisado, así la llamada se paga una sola vez.</p>';

        // Base: partidos con detalle cargado (tienen alineación) que todavía no
        // se revisaron. Los que no tienen detalle no van: cuando se lo bajes,
        // el importador ya trae los penales.
        $base = function () use ($tecnicoId, $comp, $ronda) {
            $q = DB::table('import_partidos')
                ->whereNotNull('partido_id')->whereNotNull('external_id')
                ->whereIn('estado', ['aplicado', 'duplicado'])
                ->whereNull('penales_revisado_at')
                // Los de clubes cruzados no entran: este pase tampoco los puede
                // escribir y la llamada se tira igual. Ver `marcarClubesMal()`.
                ->when($this->columnaClubesMal(), function ($q) {
                    return $q->whereNull('clubes_mal_at');
                })
                ->whereIn('partido_id', function ($sub) {
                    $sub->from('alineacions')->select('partido_id')->distinct();
                });
            if ($tecnicoId) $q->where('tecnico_id', $tecnicoId);
            if ($comp !== '')  $q->where('competencia_external_id', $comp);
            if ($ronda !== '') $q->where('ronda', $ronda);
            return $q;
        };

        $pendientes = (clone $base())->distinct()->count('partido_id');
        $revisados  = DB::table('import_partidos')->whereNotNull('penales_revisado_at')
            ->distinct()->count('partido_id');

        $hechos = 0; $fallaron = 0; $llamadas = 0; $conPenales = 0; $filasNuevas = 0;
        $detalle = ''; $jugadoresNuevos = [];
        // Los clubes cruzados se marcan también desde acá: la llamada la paga
        // igual este pase, y el partido es el mismo.
        $clubesMalIds = []; $clubesBienIds = [];

        if ($correr && ($pendientes || $unPartido)) {
            // De a uno y en orden: el más nuevo primero, que es lo que más
            // mirás. Si algo se cae, los demás siguen.
            $lote = $unPartido
                ? DB::table('import_partidos')->where('partido_id', $unPartido)
                    ->whereNotNull('external_id')->whereIn('estado', self::ESTADOS_ATADOS)->orderByDesc('id')->limit(1)->get()
                : (clone $base())->orderByDesc('dia')->limit($n)->get();
            $imp  = new TmDetallePartido;
            $fechasLote = $this->mapaFechas($lote->pluck('partido_id')->all());

            foreach ($lote as $f) {
                $r = $imp->soloPenales((int) $f->partido_id, (string) $f->external_id);
                $llamadas += (int) $r['llamadas'];
                foreach ((isset($r['creados']) ? $r['creados'] : []) as $c) $jugadoresNuevos[] = $c;

                $etiqueta = e($f->club_nombre . ' vs ' . $f->rival_nombre) . ' <span class="id">'
                    . e(substr((string) $f->dia, 0, 10)) . ' · partido #' . (int) $f->partido_id . '</span>';
                $inc = $this->linkIncidencias(isset($fechasLote[(int) $f->partido_id])
                    ? $fechasLote[(int) $f->partido_id] : null);

                if (!$r['escrito']) {
                    $fallaron++;
                    // Mismo criterio que en el repaso de tipos de gol: si los
                    // clubes no aparean, el renglón tiene que decir con qué
                    // gameId y llevar a la pantalla donde se arregla, y el
                    // partido queda marcado para que no vuelva a pagar la
                    // llamada en cada tanda. Ver `marcarClubesMal()`.
                    $salida = '';
                    if (!empty($r['clubes_mal'])) {
                        $clubesMalIds[] = (int) $f->partido_id;
                        $salida = ' <span class="sub">· gameId <a target="_blank" rel="noopener" href="'
                            . e('https://www.transfermarkt.es/-/index/spielbericht/'
                                . rawurlencode((string) $f->external_id)) . '">'
                            . e((string) $f->external_id) . '</a> · <a href="'
                            . e(route('import_detalles.clubes_tm', ['partido_id' => (int) $f->partido_id]))
                            . '"><b>arreglar los clubes del #' . (int) $f->partido_id . '</b></a></span>';
                        $salida .= $this->linkEquipoVacio((int) $f->partido_id);
                    }
                    $detalle .= '<div><span class="err">✘</span> ' . $etiqueta . ' — '
                        . e((string) $r['error']) . $salida . '</div>';
                } else {
                    $hechos++;
                    $clubesBienIds[] = (int) $f->partido_id;
                    $cuantas = count($r['penals']);
                    if ($cuantas) {
                        $conPenales++;
                        $filasNuevas += $cuantas;
                        $quienes = [];
                        foreach ($r['penals'] as $p) {
                            $quienes[] = e($p['_nombre']) . ' <b>' . e($p['tipo']) . '</b>'
                                . ($p['minuto'] === null ? '' : ' ('
                                    . \App\Services\MinutoHelper::texto($p['minuto'], $p['adicionado'] ?? null) . '\')');
                        }
                        $detalle .= '<div><span class="ok">✔</span> ' . $etiqueta . ' — '
                            . implode(' · ', $quienes)
                            . ' · <a href="' . e(route('penales.index', ['partidoId' => (int) $f->partido_id])) . '">penales</a>'
                            . ($inc !== '' ? ' · ' . $inc : '') . '</div>';
                    } else {
                        $detalle .= '<div class="sub">· ' . $etiqueta . ' — sin penales fallados</div>';
                    }
                }
                foreach ($r['avisos'] as $a) {
                    $detalle .= '<div class="sub" style="margin-left:18px">• ' . $this->avisoHtml($a) . '</div>';
                }
            }

            TmDetallePartido::marcarClubesMal($clubesMalIds, true);
            TmDetallePartido::marcarClubesMal($clubesBienIds, false);

            // Los recién revisados ya no están pendientes.
            $pendientes = (clone $base())->distinct()->count('partido_id');
        }

        $cuerpo .= '<div class="cards">'
            . $this->card($pendientes, 'Sin revisar', $pendientes ? 'warn' : 'ok')
            . $this->card($revisados + $hechos, 'Ya revisados', 'ok')
            . ($correr ? $this->card($hechos, 'Revisados ahora', 'ok') : '')
            . ($correr ? $this->card($conPenales, 'Con penales', $conPenales ? 'warn' : '') : '')
            . ($correr ? $this->card($filasNuevas, 'Filas creadas', $filasNuevas ? 'warn' : '') : '')
            . ($correr && $fallaron ? $this->card($fallaron, 'Con problema', 'err') : '')
            . ($correr && $jugadoresNuevos ? $this->card(count($jugadoresNuevos), 'Jugadores nuevos', 'warn') : '')
            . ($correr ? $this->card($llamadas, 'Llamadas a la API') : '')
            . '</div>';

        if (!empty($jugadoresNuevos)) {
            $cuerpo .= '<h2>Jugadores que no estaban en la base</h2>'
                . '<p class="sub">Eran el pateador o el arquero de un penal y no estaban mapeados, así que los creé '
                . 'para no perder el penal. Quedan con <b>revisar</b> puesto y sin foto: repasalos en '
                . '<a href="' . e(route('import_detalles.revisar')) . '">Jugadores por revisar</a>.</p>'
                . '<div class="diag">';
            foreach ($jugadoresNuevos as $j) $cuerpo .= '<div>• ' . e($j) . '</div>';
            $cuerpo .= '</div>';
        }

        if (!$pendientes) {
            $cuerpo .= '<div class="ok-box">No queda ningún partido sin revisar'
                . (!empty($filtros) ? ' con este filtro' : '') . '.</div>';
        } else {
            $params = $filtros; $params['n'] = $n; $params['correr'] = 1;
            $cuerpo .= '<p class="acciones">'
                . '<a class="boton" href="' . e(route('import_detalles.penales', $params)) . '">'
                . 'Revisar los ' . min($n, $pendientes) . ' más nuevos</a>'
                . ' <span class="sub">' . min($n, $pendientes) . ' llamadas · quedan <b>' . $pendientes . '</b></span>';

            foreach ([25, 50] as $otro) {
                if ($otro === $n || $otro > $pendientes) continue;
                $p2 = $filtros; $p2['n'] = $otro; $p2['correr'] = 1;
                $cuerpo .= ' <a class="boton-sec" href="' . e(route('import_detalles.penales', $p2)) . '">'
                    . 'de a ' . $otro . '</a>';
            }
            $cuerpo .= '</p>'
                . '<p class="sub">Conviene filtrar por competencia y hacer primero los torneos que te importan: '
                . 'con <b>' . $pendientes . '</b> partidos pendientes, revisarlos todos son ' . $pendientes
                . ' llamadas. Un partido sin penales también queda marcado, así que nunca se pregunta dos veces.</p>';
        }

        if ($detalle !== '') {
            $cuerpo .= '<h2>Lo que hizo esta tanda</h2><div class="diag">' . $detalle . '</div>'
                . '<p class="sub">Si alguna línea de acá arriba tiene un aviso, arreglá lo que haga falta y volvé a '
                . 'pasar <b>ese</b> partido con <code>?partido_id=NNN&amp;correr=1</code>: eso lo rehace aunque ya '
                . 'esté marcado como revisado, y no toca a los demás.</p>';
        }

        $cuerpo .= $this->bloquePendientesPenales($base());

        return $this->pagina('Penales fallados', $cuerpo);
    }

    /** Los próximos que se van a revisar, para saber por dónde va la cosa. */
    private function bloquePendientesPenales($consulta)
    {
        $filas = (clone $consulta)->orderByDesc('dia')->limit(40)->get();
        if ($filas->isEmpty()) return '';

        $fechas = $this->mapaFechas($filas->pluck('partido_id')->all());

        $out = '<h2>Los próximos <span class="sub">(' . count($filas) . ' de los más nuevos)</span></h2>'
            . '<div class="scroll"><table><thead><tr><th>Fecha</th><th>Competencia</th><th>Partido</th>'
            . '<th>gameId</th><th></th></tr></thead><tbody>';

        foreach ($filas as $f) {
            $inc = $this->linkIncidencias(isset($fechas[(int) $f->partido_id]) ? $fechas[(int) $f->partido_id] : null);
            $out .= '<tr>'
                . '<td class="num">' . e(substr((string) $f->dia, 0, 10)) . '</td>'
                . '<td>' . e((string) $f->competencia_nombre) . '</td>'
                . '<td>' . e($f->club_nombre . ' vs ' . $f->rival_nombre)
                . ' <span class="id">#' . (int) $f->partido_id . '</span></td>'
                . '<td class="num"><span class="id">' . e((string) $f->external_id) . '</span></td>'
                . '<td><a href="' . e(route('penales.index', ['partidoId' => (int) $f->partido_id])) . '">Penales</a>'
                . ($inc !== '' ? ' · ' . $inc : '') . '</td>'
                . '</tr>';
        }

        return $out . '</tbody></table></div>';
    }

    // ═══════════════════════════ TIPOS DE GOL ═══════════════════════════

    /**
     * Relevamiento de tipos de gol sobre lo YA cargado.
     *
     * El caso que lo motivó: el gol olímpico. Transfermarkt lo manda como
     * `actionId` 211 ("direct corner") y hasta el 01/09/2026 el importador no
     * lo conocía, así que caía en «Jugada» con un aviso de "tipo de gol no
     * reconocido". El tipo ya existe, pero un arreglo nuevo no repara lo viejo:
     * los partidos cargados antes lo siguen teniendo mal.
     *
     * Cuáles son NO se puede saber desde la base —«Jugada» y «Olímpico» son la
     * misma fila, mismo jugador y mismo minuto—, así que hay que preguntarle a
     * Transfermarkt partido por partido: 1 llamada cada uno. Por eso el
     * resultado queda anotado en `import_partidos.tipos_gol_revisado_at` y la
     * lista se achica sola.
     *
     * De paso corrige cualquier otro tipo que esté distinto (una cabeza cargada
     * como jugada, un tiro libre como penal). Lo único que escribe es
     * `gols.tipo` de filas que ya existían: no agrega ni borra goles, no crea
     * jugadores y no toca nada más del partido.
     */
    public function tiposGol(Request $request)
    {
        set_time_limit(0);

        $tecnicoId = (int) $request->get('tecnico_id', 0);
        $comp      = trim((string) $request->get('comp', ''));
        $ronda     = trim((string) $request->get('ronda', ''));
        // El tope es 100 y no más: `set_time_limit(0)` saca el límite de PHP pero
        // NO el del servidor web. Una tanda de 200 son 10-15 minutos en una sola
        // request y el hosting la corta con un 504 — el trabajo igual se hace y
        // se marca partido por partido, pero te quedás sin el informe, que es
        // justamente para lo que se corre. Para tandas largas está `seguir`.
        $n         = max(1, min(100, (int) $request->get('n', 10)));
        $correr    = (string) $request->get('correr', '0') === '1';
        // Encadenar tandas: al terminar una, la página se vuelve a pedir sola
        // hasta que no quede ninguno. Cada request sigue siendo corta (no hay
        // 504) y el informe de cada tanda se ve pasar.
        $seguir    = (string) $request->get('seguir', '0') === '1';
        // Pasada barata: sólo los partidos que tienen algún gol cargado como
        // «Jugada», que es donde cayeron los olímpicos. Deja afuera los que sólo
        // pueden tener otro tipo de error, más raro.
        $soloJugada = (string) $request->get('solo_jugada', '0') === '1';
        // Un partido puntual, aunque ya esté marcado. Para volver sobre uno que
        // quedó con un aviso, sin desmarcar nada a mano.
        $unPartido = (int) $request->get('partido_id', 0);

        $filtros = array_filter(['tecnico_id' => $tecnicoId ?: null,
            'comp' => $comp ?: null, 'ronda' => $ronda ?: null]);

        $cuerpo = '<p class="sub"><a href="' . e(route('import_detalles.index', $filtros)) . '">← Detalle de los partidos</a></p>'
            . '<h1>Repaso de lo ya cargado</h1>';

        if (!Schema::hasColumn('import_partidos', 'tipos_gol_revisado_at')) {
            return $this->pagina('Tipos de gol', $cuerpo
                . '<div class="err-box">Falta la columna <code>import_partidos.tipos_gol_revisado_at</code>. '
                . 'Corré la migración <code>2026_09_01_100000_add_gol_olimpico</code> '
                . '(o el SQL suelto <code>database/sql/gol_olimpico.sql</code>) y volvé. Esa migración es la que '
                . 'agrega el tipo <b>Olímpico</b> al enum de <code>gols</code>: sin ella no hay dónde guardar la '
                . 'corrección, y sin la columna no hay dónde anotar qué partidos ya se preguntaron.</div>');
        }

        if (!Schema::hasColumn('import_partidos', 'minutos_revisado_at')) {
            return $this->pagina('Repaso de lo ya cargado', $cuerpo
                . '<div class="err-box">Falta la columna <code>import_partidos.minutos_revisado_at</code>. '
                . 'Corré la migración <code>2026_09_05_100000_add_adicionado_a_incidencias</code> y volvé. Esa '
                . 'migración agrega la columna <code>adicionado</code> —el «+6» del 90+6— a goles, tarjetas, '
                . 'cambios y penales, y la marca de qué partidos ya se repasaron.</div>');
        }

        $cuerpo .= '<p class="sub">Este pase hace <b>dos</b> repasos con la misma llamada, porque los dos salen '
            . 'del mismo JSON: el <b>tipo de cada gol</b> y el <b>minuto</b> de cada incidencia.</p>'
            . '<p class="sub"><b>Los minutos de descuento.</b> Hasta el 05/09/2026 el descuento se perdía, y cada '
            . 'fuente lo perdía distinto: el importador de Transfermarkt tiraba el <code>addedTime</code> (el gol '
            . 'de los 90+6 quedaba cargado como 90) y el scraper de promiedos lo sumaba (quedaba como 96), salvo '
            . 'el del primer tiempo, que colapsaba a 45. Dos goles del mismo jugador en el descuento quedaban '
            . 'indistinguibles de una carga duplicada — por eso los marcaba el control «Goles repetidos». Este pase '
            . 'les escribe el minuto del reloj y el descuento por separado, en las <b>cuatro</b> tablas: goles, '
            . 'tarjetas, cambios y penales. Acepta las tres formas viejas para reconocer la misma jugada, y '
            . '<b>no crea ni borra ninguna fila</b>: sólo corrige el minuto de las que ya estaban.</p>'
            . '<p class="sub">Hasta el 01/09/2026 el <b>gol olímpico</b> no existía como tipo: Transfermarkt lo '
            . 'manda como <code>direct corner</code> (actionId 211) y el importador lo cargaba como <b>Jugada</b>. '
            . 'Cuáles son no se puede saber desde la base —«Jugada» y «Olímpico» son la misma fila—, así que hay que '
            . 'preguntarlo: es <b>1 llamada por partido</b>. Este pase pregunta y escribe <b>sólo</b> el '
            . '<code>tipo</code> de goles que ya están cargados —no agrega ni borra goles, no toca la alineación, '
            . 'los cambios ni las tarjetas, y no crea jugadores— y deja el partido marcado, así la llamada se paga '
            . 'una sola vez.</p>'
            . '<p class="sub">Ya que se paga la llamada, se controlan <b>todos</b> los tipos, no sólo el olímpico: '
            . 'cualquier gol que la base tenga distinto de lo que dice Transfermarkt se corrige, y al final de la '
            . 'tanda queda el cruce completo —lo que decía la base contra lo que dice TM— para ver si hay algún '
            . 'error sistemático.</p>'
            . '<p class="sub">Un gol que la base tiene como <b>En Contra</b> y Transfermarkt no (o al revés) '
            . '<b>no se toca</b>: eso cambia de equipo el gol y, si el apareo estuviera mal, no se notaría. Esos '
            . 'casos salen como aviso para mirarlos a mano. Los partidos sin ningún gol cargado no entran en la '
            . 'lista: no hay nada que corregir y no vale la pena gastarles una llamada.</p>';

        $base = function () use ($tecnicoId, $comp, $ronda, $soloJugada) {
            $q = DB::table('import_partidos')
                ->whereNotNull('partido_id')->whereNotNull('external_id')
                ->whereIn('estado', ['aplicado', 'duplicado'])
                // Afuera los que ya sabemos que tienen los clubes cruzados: el
                // pase no los puede arreglar (el chequeo corre después de bajar
                // el JSON) y volverlos a intentar es una llamada tirada por
                // tanda, para siempre. Salen en su propia lista, más abajo.
                ->when($this->columnaClubesMal(), function ($q) {
                    return $q->whereNull('clubes_mal_at');
                })
                // Entra si le falta cualquiera de los dos repasos. Son marcas
                // distintas a propósito: los 6323 que ya figuran revisados de
                // tipo lo fueron cuando el descuento todavía se tiraba.
                ->where(function ($w) {
                    $w->whereNull('tipos_gol_revisado_at')->orWhereNull('minutos_revisado_at');
                })
                // Con algo cargado que repasar. Mira las cuatro tablas: un 0 a 0
                // con tarjetas no tiene goles pero sí minutos para corregir.
                // EXISTS y no IN: `partido_id` está indexado en las cuatro (es
                // FK), así que es una búsqueda por índice y no una tabla derivada.
                ->where(function ($w) {
                    foreach (['gols', 'tarjetas', 'cambios', 'penals'] as $t) {
                        $w->orWhereRaw('EXISTS (SELECT 1 FROM `' . $t . '` WHERE `' . $t
                            . '`.partido_id = import_partidos.partido_id)');
                    }
                });
            if ($soloJugada) {
                $q->whereIn('partido_id', function ($sub) {
                    $sub->from('gols')->select('partido_id')->where('tipo', 'Jugada')->distinct();
                });
            }
            if ($tecnicoId) $q->where('tecnico_id', $tecnicoId);
            if ($comp !== '')  $q->where('competencia_external_id', $comp);
            if ($ronda !== '') $q->where('ronda', $ronda);
            return $q;
        };

        // ── Volver a preguntar lo ya revisado ─────────────────────────────
        // Un arreglo nuevo no repara lo viejo. Cuando el mapeo de tipos aprende
        // algo —el 01/09/2026 aprendió que "penalty rebound" es Jugada y no
        // Penal—, los partidos que ya se revisaron siguen con lo que se les
        // escribió antes. Esto les saca la marca para que vuelvan a la cola.
        // No gasta ni una llamada por sí solo: sólo repone la lista.
        $desmarcar = trim((string) $request->get('desmarcar', ''));

        $revisadosQ = function ($soloPenal = false, $columna = 'tipos_gol_revisado_at') use ($tecnicoId, $comp, $ronda) {
            $q = DB::table('import_partidos')
                ->whereNotNull('partido_id')->whereNotNull('external_id')
                ->whereIn('estado', ['aplicado', 'duplicado'])
                ->whereNotNull($columna);
            if ($soloPenal) {
                $q->whereIn('partido_id', function ($s) {
                    $s->from('gols')->select('partido_id')->where('tipo', 'Penal')->distinct();
                });
            }
            if ($tecnicoId) $q->where('tecnico_id', $tecnicoId);
            if ($comp !== '')  $q->where('competencia_external_id', $comp);
            if ($ronda !== '') $q->where('ronda', $ronda);
            return $q;
        };

        $desmarcados = 0;
        if ($desmarcar === 'penal' || $desmarcar === 'todos') {
            $desmarcados = (clone $revisadosQ($desmarcar === 'penal'))->distinct()->count('partido_id');
            $revisadosQ($desmarcar === 'penal')->update(['tipos_gol_revisado_at' => null]);
        } elseif ($desmarcar === 'cambios_impares') {
            // Los que marcan los controles «Entra sin salir» y «Sale sin entrar»
            // (sqlPartidosImpares() barre las dos direcciones a propósito: una
            // pareja partida por el descuento deja un minuto de cada lado).
            //
            // Un cambio son dos filas —«Entra» y «Sale»— sin vínculo entre sí:
            // lo único que las une es el minuto. Hasta el 09/09/2026 este
            // repaso corregía protagonista por protagonista, así que cuando al
            // compañero no lo podía aparear —no está en `jugador_tm`, o su
            // fila quedó a más de un minuto y el jugador tiene dos filas en el
            // partido— movía una sola y partía la pareja. Por eso el control
            // saltó a 3299 partidos DESPUÉS del barrido, no antes.
            //
            // Ya está arreglado (ver App\Services\CambiosPareja: la pareja
            // viaja pegada), pero eso no repara lo que quedó escrito: hay que
            // volver a pasarlos. Son 1 llamada cada uno, y sólo esos — no hace
            // falta desmarcar los 19203.
            $q = $revisadosQ(false, 'minutos_revisado_at')
                ->whereIn('partido_id', function ($s) {
                    $s->fromRaw('(' . CambiosPareja::sqlPartidosImpares() . ') as ci')
                        ->select('partido_id');
                });
            $desmarcados = (clone $q)->distinct()->count('partido_id');
            $q->update(['minutos_revisado_at' => null]);
        } elseif ($desmarcar === 'minutos') {
            // Para cuando el repaso de minutos aprenda algo nuevo. Hoy no hace
            // falta para el barrido inicial: ningún partido tiene esa marca.
            $desmarcados = (clone $revisadosQ(false, 'minutos_revisado_at'))->distinct()->count('partido_id');
            $revisadosQ(false, 'minutos_revisado_at')->update(['minutos_revisado_at' => null]);
        }

        $pendientes = (clone $base())->distinct()->count('partido_id');
        // Revisado del todo es con los DOS repasos hechos: el de tipos y el de
        // minutos. Con uno solo el partido sigue en la cola, así que contarlo
        // como revisado haría que los dos números no cierren.
        $revisados  = DB::table('import_partidos')->whereNotNull('tipos_gol_revisado_at')
            ->whereNotNull('minutos_revisado_at')
            ->distinct()->count('partido_id');

        $hechos = 0; $fallaron = 0; $llamadas = 0; $corregidos = 0; $conCambios = 0; $olimpicos = 0;
        // El repaso de minutos, que viaja en la misma llamada.
        $minCorregidos = 0; $minPartidos = 0; $minSueltos = 0;
        $detalle = '';
        // Control de TODOS los tipos de la tanda: qué decía la base y qué dice
        // Transfermarkt, gol por gol. Se acumula acá y se muestra abajo.
        $matriz = []; $sueltosTm = 0; $sueltosBase = 0; $sinDetalle = 0;
        // Los que salen «sin detalle» y los que sí lo tienen, para dejarlo
        // anotado en la base al final de la tanda. Ver `marcarSinDetalle()`.
        $sinDetalleIds = []; $conDetalleIds = [];
        // Lo mismo para los clubes cruzados: los que hay que marcar y los que
        // aparearon bien (a esos se les saca la marca si la tenían).
        $clubesMalIds = []; $clubesBienIds = []; $clubesMal = 0;

        if ($correr && ($pendientes || $unPartido)) {
            $lote = $unPartido
                ? DB::table('import_partidos')->where('partido_id', $unPartido)
                    ->whereNotNull('external_id')->whereIn('estado', self::ESTADOS_ATADOS)->orderByDesc('id')->limit(1)->get()
                : (clone $base())->orderByDesc('dia')->limit($n)->get();
            $imp = new TmDetallePartido;
            $fechasLote = $this->mapaFechas($lote->pluck('partido_id')->all());

            // ¿Cuáles ya tienen alineación? Decide si el link de abajo tiene que
            // ir con `forzar` (rehacer) o alcanza con bajar. Una sola consulta.
            $conAlineacion = [];
            foreach (DB::table('alineacions')->whereIn('partido_id', $lote->pluck('partido_id')->all())
                         ->select('partido_id')->distinct()->get() as $a) {
                $conAlineacion[(int) $a->partido_id] = true;
            }

            foreach ($lote as $f) {
                $r = $imp->soloTiposDeGol((int) $f->partido_id, (string) $f->external_id);
                $llamadas += (int) $r['llamadas'];
                $sinDetalleTm = false;

                $etiqueta = e($f->club_nombre . ' vs ' . $f->rival_nombre) . ' <span class="id">'
                    . e(substr((string) $f->dia, 0, 10)) . ' · partido #' . (int) $f->partido_id . '</span>';
                $inc = $this->linkIncidencias(isset($fechasLote[(int) $f->partido_id])
                    ? $fechasLote[(int) $f->partido_id] : null);

                if (!$r['escrito']) {
                    $fallaron++;
                    // El renglón decía el problema y no daba ninguna salida: ni
                    // el gameId para mirar la ficha en TM ni la pantalla donde
                    // se arregla el club. Un error sin salida es un callejón, y
                    // en el continuado encima dura ocho segundos.
                    $salida = '';
                    if (!empty($r['clubes_mal'])) {
                        $clubesMal++;
                        $clubesMalIds[] = (int) $f->partido_id;
                        $salida = ' <span class="sub">· gameId <a target="_blank" rel="noopener" href="'
                            . e('https://www.transfermarkt.es/-/index/spielbericht/'
                                . rawurlencode((string) $f->external_id)) . '">'
                            . e((string) $f->external_id) . '</a> · <a href="'
                            . e(route('import_detalles.clubes_tm', ['partido_id' => (int) $f->partido_id]))
                            . '"><b>arreglar los clubes del #' . (int) $f->partido_id . '</b></a></span>';
                        $salida .= $this->linkEquipoVacio((int) $f->partido_id);
                    }
                    $detalle .= '<div><span class="err">✘</span> ' . $etiqueta . ' — '
                        . e((string) $r['error']) . $salida . '</div>';
                } else {
                    $hechos++;
                    $clubesBienIds[] = (int) $f->partido_id;
                    $olimpicos += (int) $r['olimpicos'];
                    foreach ((isset($r['matriz']) ? $r['matriz'] : []) as $clave => $cuantos) {
                        $matriz[$clave] = (isset($matriz[$clave]) ? $matriz[$clave] : 0) + $cuantos;
                    }
                    $sueltosTm   += (int) (isset($r['sueltos_tm']) ? $r['sueltos_tm'] : 0);
                    $sueltosBase += (int) (isset($r['sueltos_base']) ? $r['sueltos_base'] : 0);

                    // Ni un gol apareó, y de los dos lados había goles: eso no es
                    // un problema de tipos, es que a este partido NUNCA se le bajó
                    // el detalle. Los goles son los que cargó el usuario y los
                    // goleadores de TM no están mapeados — el mapeo lo crea la
                    // bajada del detalle, no el emparejamiento del fixture.
                    $sinDetalleTm = ((int) (isset($r['apareados']) ? $r['apareados'] : 0)) === 0
                        && (int) $r['goles_tm'] > 0 && (int) $r['goles_base'] > 0;

                    if (!empty($r['cambios'])) {
                        $conCambios++;
                        $corregidos += count($r['cambios']);
                        $qué = [];
                        foreach ($r['cambios'] as $c) {
                            $qué[] = e($c['nombre'])
                                . ($c['minuto'] === null ? '' : ' ' . ($c['minuto_texto'] ?? $c['minuto']) . '\'')
                                . ' <span class="sub">' . e($c['de']) . ' →</span> <b>' . e($c['a']) . '</b>'
                                . ($c['fuente'] !== '' ? ' <span class="id">(' . e($c['fuente']) . ')</span>' : '');
                        }
                        $detalle .= '<div><span class="ok">✔</span> ' . $etiqueta . ' — '
                            . implode(' · ', $qué)
                            . ($inc !== '' ? ' · ' . $inc : '') . '</div>';
                    } elseif ($sinDetalleTm) {
                        $detalle .= '<div class="sub"><span class="warn">·</span> ' . $etiqueta
                            . ' — no pude comparar ninguno de sus ' . (int) $r['goles_base'] . ' gol(es)</div>';
                    } else {
                        $detalle .= '<div class="sub">· ' . $etiqueta . ' — los ' . (int) $r['goles_base']
                            . ' gol(es) ya estaban bien'
                            . ((int) $r['olimpicos'] ? ' (' . (int) $r['olimpicos'] . ' olímpico/s)' : '') . '</div>';
                    }

                    // ── Los minutos, en la misma llamada ──────────────────
                    $min = (isset($r['minutos']) && is_array($r['minutos'])) ? $r['minutos'] : null;
                    if ($min !== null) {
                        $minSueltos += (int) $min['sueltos_tm'];
                        if (!empty($min['cambios'])) {
                            $minPartidos++;
                            $minCorregidos += count($min['cambios']);
                            $qm = [];
                            foreach ($min['cambios'] as $c) {
                                $qm[] = e($c['nombre']) . ' <span class="id">' . e($c['que'])
                                    . ($c['tipo'] ? ' ' . e($c['tipo']) : '') . '</span> '
                                    . '<span class="sub">' . e($c['de']) . ' →</span> <b>' . e($c['a']) . '</b>'
                                    . ($c['flojo'] ? ' <span class="id">(apareo flojo)</span>' : '');
                            }
                            $detalle .= '<div style="margin-left:18px"><span class="ok">✔</span> '
                                . '<b>minutos</b> — ' . implode(' · ', $qm) . '</div>';
                        }
                    }
                }
                // Con el diagnóstico de arriba, una línea sirve más que un aviso
                // por cada gol suelto.
                if ($sinDetalleTm) {
                    $sinDetalle++;
                    $sinDetalleIds[] = (int) $f->partido_id;
                    $rehacer = isset($conAlineacion[(int) $f->partido_id]);
                    $linkBajar = route('import_detalles.bajar', array_filter([
                        'partido_id' => (int) $f->partido_id, 'forzar' => $rehacer ? 1 : null]));
                    $sinMapear = (int) (isset($r['sueltos_sin_mapear']) ? $r['sueltos_sin_mapear'] : 0);
                    $detalle .= '<div class="sub" style="margin-left:18px">• <b>A este partido nunca se le bajó el '
                        . 'detalle de Transfermarkt.</b> Ninguno de sus ' . (int) $r['goles_base'] . ' gol(es) apareó '
                        . 'con los ' . (int) $r['goles_tm'] . ' que tiene TM'
                        . ($sinMapear ? ', y ' . $sinMapear . ' de los goleadores de TM ni siquiera están mapeados '
                            . '(el mapeo lo crea la bajada del detalle)' : '')
                        . ': los goles son los que cargaste vos. Corregirles el tipo acá no alcanza — '
                        . '<a href="' . e($linkBajar) . '"><b>' . ($rehacer ? 'rehacele' : 'bajale') . ' el detalle</b></a>'
                        . ', que por la misma llamada deja bien la alineación, los cambios, las tarjetas, los árbitros '
                        . 'y los tipos de gol, y encima mapea a los jugadores para siempre.</div>';
                } else {
                    // Apareó algún gol: el mapeo existe, o sea que el detalle se
                    // bajó alguna vez. Si venía marcado, se le saca la marca.
                    if ($r['escrito']) $conDetalleIds[] = (int) $f->partido_id;
                    foreach ((isset($r['avisos_apareo']) ? $r['avisos_apareo'] : []) as $a) {
                        $detalle .= '<div class="sub" style="margin-left:18px">• ' . $this->avisoHtml($a) . '</div>';
                    }
                }

                foreach ($r['avisos'] as $a) {
                    $detalle .= '<div class="sub" style="margin-left:18px">• ' . $this->avisoHtml($a) . '</div>';
                }
            }

            // Que el aviso sobreviva a la tanda. En el continuado el informe se
            // lo lleva la tanda siguiente ocho segundos después: sin esto los
            // «rehacele el detalle» pasan de largo y no queda rastro de cuáles
            // eran. Anotados, salen en la lista de abajo hasta que se arreglen.
            TmDetallePartido::marcarSinDetalle($sinDetalleIds, true);
            TmDetallePartido::marcarSinDetalle($conDetalleIds, false);

            // Y que los de clubes cruzados salgan de la cola: el pase no los
            // puede arreglar, así que reintentarlos es una llamada tirada por
            // tanda. El que aparea bien pierde la marca en el acto.
            TmDetallePartido::marcarClubesMal($clubesMalIds, true);
            TmDetallePartido::marcarClubesMal($clubesBienIds, false);

            $pendientes = (clone $base())->distinct()->count('partido_id');
        }

        // ── Segunda etapa: los partidos que ni siquiera tienen gameId ──────
        // Sin gameId no hay a quién preguntarle el tipo de gol. `TmBuscarGameId`
        // lo encuentra con lo que ya tenemos cargado (el staging, el fixture de
        // los dos clubes, los partidos de los DTs y el fixture de la competencia
        // del torneo) y lo deja anotado: a partir de ahí el partido entra solo
        // en la lista de arriba. OJO: en un campeonato ya terminado la única
        // fuente que llega es la de los DTs — la API sólo sirve la temporada en
        // curso. Ver la memoria [[buscar-gameid]].
        $buscarIds = (string) $request->get('buscar_ids', '0') === '1';
        $nIds      = max(1, min(50, (int) $request->get('n_ids', 10)));

        // Va con LEFT JOIN y no con NOT EXISTS a propósito: `import_partidos`
        // no tiene índice por `partido_id` (ver `Controles::agregarTransfermarkt`),
        // y un NOT EXISTS correlacionado sería un scan de la tabla entera por
        // cada partido. La migración 2026_09_01_110000 agrega ese índice; sin
        // ella esto igual anda, pero lento.
        $sinGameId = function () {
            return DB::table('partidos')
                ->whereIn('partidos.id', function ($s) {
                    $s->from('gols')->select('partido_id')->distinct();
                })
                // No tiene ninguna fila de staging con gameId...
                ->leftJoin('import_partidos as ipg', function ($j) {
                    $j->on('ipg.partido_id', '=', 'partidos.id')->whereNotNull('ipg.external_id');
                })
                // ...ni una marca de "ya lo busqué y no apareció".
                ->leftJoin('import_partidos as ipx', function ($j) {
                    $j->on('ipx.partido_id', '=', 'partidos.id')
                        ->whereNull('ipx.external_id')
                        ->where('ipx.estado', 'excluido')
                        ->where('ipx.motivo', 'like', 'sin gameId%');
                })
                ->whereNull('ipg.id')->whereNull('ipx.id');
        };

        $porBuscar   = (clone $sinGameId())->count();
        $yaBuscados  = $this->sinGameIdPendientes()->distinct()->count('ipx.partido_id');

        $idsHallados = 0; $idsFallados = 0; $idsLlamadas = 0; $detalleIds = '';

        if ($buscarIds && $porBuscar) {
            $lote = (clone $sinGameId())->orderByDesc('partidos.dia')
                ->limit($nIds)->get(['partidos.id', 'partidos.dia']);
            $buscador = new TmBuscarGameId;

            foreach ($lote as $p) {
                $r = $buscador->buscar((int) $p->id);
                $idsLlamadas += (int) (isset($r['llamadas']) ? $r['llamadas'] : 0);
                $resumen = $this->resumenPartido((int) $p->id);

                if (!empty($r['game_id'])) {
                    $buscador->anotar((int) $p->id, $r['game_id'], 'gameId encontrado desde el control de tipos de gol');
                    $idsHallados++;
                    $detalleIds .= '<div><span class="ok">✔</span> ' . $resumen . ' — gameId <b>'
                        . e((string) $r['game_id']) . '</b>'
                        . (!empty($r['como']) ? ' <span class="id">(' . e((string) $r['como']) . ')</span>' : '')
                        . '</div>';
                } else {
                    $idsFallados++;
                    $this->marcarSinGameId((int) $p->id, count(isset($r['candidatos']) ? $r['candidatos'] : []));
                    $cuantos = count(isset($r['candidatos']) ? $r['candidatos'] : []);
                    $detalleIds .= '<div><span class="warn">?</span> ' . $resumen . ' — '
                        . ($cuantos
                            ? 'hay ' . $cuantos . ' partido(s) posible(s) y no elijo yo'
                            : 'no lo encontré en Transfermarkt')
                        . ' · <a href="' . e(route('import_detalles.ver', ['partido_id' => (int) $p->id])) . '">'
                        . ($cuantos ? 'elegir a mano' : 'ver por qué y cargarlo a mano') . '</a></div>';
                    foreach ((isset($r['avisos']) ? $r['avisos'] : []) as $a) {
                        $detalleIds .= '<div class="sub" style="margin-left:18px">• ' . e($a) . '</div>';
                    }
                }
            }

            // Los que aparecieron ya son parte de la lista de arriba.
            $porBuscar  = (clone $sinGameId())->count();
            $pendientes = (clone $base())->distinct()->count('partido_id');
            $yaBuscados = $this->sinGameIdPendientes()->distinct()->count('ipx.partido_id');
        }

        // ── Sembrar la lista con lo ya revisado ───────────────────────────
        // Un arreglo nuevo no repara lo viejo: los partidos que se revisaron
        // ANTES de que existiera la marca ya están dados por revisados y no
        // vuelven a la cola, así que su aviso se perdió con la tanda. Éste los
        // recupera **sin gastar una sola llamada**, leyendo la base.
        //
        // LA SEÑAL: si el detalle se bajó alguna vez, `importar()` dejó
        // mapeado en `jugador_tm` a CADA jugador de la alineación —el mapeo lo
        // crea la bajada, no hay otra forma de que exista. Entonces un partido
        // con gameId y goles cargados en el que NINGÚN jugador de su alineación
        // está mapeado (o que directamente no tiene alineación) es un partido
        // al que nunca se le bajó el detalle. Es la misma conclusión a la que
        // llega el repaso pagando una llamada, pero deducida de la base.
        //
        // Al revés no puede fallar: un detalle bajado siempre deja mapeos, así
        // que no marca partidos sanos. Y se queda corto —no se caza— con los
        // que tienen la alineación cargada a mano pero con jugadores que la
        // siembra de `jugador_tm` ya había mapeado por su URL de TM.
        $sembrados = 0;
        if ((string) $request->get('sembrar_sin_detalle', '0') === '1' && $this->columnaSinDetalle()) {
            $qs = DB::table('import_partidos')
                ->whereNotNull('partido_id')->whereNotNull('external_id')
                ->whereIn('estado', ['aplicado', 'duplicado'])
                ->whereNull('sin_detalle_at')
                ->whereIn('partido_id', function ($sub) {
                    $sub->from('gols')->select('partido_id')->distinct();
                })
                ->whereNotExists(function ($sub) {
                    $sub->select(DB::raw(1))
                        ->from('alineacions as al')
                        ->join('jugador_tm as jt', 'jt.jugador_id', '=', 'al.jugador_id')
                        ->whereColumn('al.partido_id', 'import_partidos.partido_id');
                });
            if ($tecnicoId) $qs->where('tecnico_id', $tecnicoId);
            if ($comp !== '')  $qs->where('competencia_external_id', $comp);
            if ($ronda !== '') $qs->where('ronda', $ronda);

            $ids = $qs->distinct()->pluck('partido_id')->all();

            TmDetallePartido::marcarSinDetalle($ids, true);
            $sembrados = count($ids);
        }

        // Todos los que quedaron marcados «sin detalle», no sólo los de esta
        // tanda: ese número no se achica solo, hay que ir a rehacerlos.
        $sinDetalleTotal = $this->columnaSinDetalle()
            ? (clone $this->sinDetalleQ($tecnicoId, $comp, $ronda))->distinct()->count('partido_id')
            : 0;

        // Lo mismo para los clubes cruzados: el número no se achica solo.
        $clubesMalTotal = $this->columnaClubesMal()
            ? (clone $this->clubesMalQ($tecnicoId, $comp, $ronda))->distinct()->count('partido_id')
            : 0;

        $cuerpo .= '<div class="cards">'
            . $this->card($pendientes, 'Sin revisar', $pendientes ? 'warn' : 'ok')
            . $this->card($revisados + $hechos, 'Ya revisados', 'ok')
            . ($correr ? $this->card($hechos, 'Revisados ahora', 'ok') : '')
            . ($correr ? $this->card($corregidos, 'Goles corregidos', $corregidos ? 'warn' : '') : '')
            . ($correr ? $this->card($olimpicos, 'Olímpicos', $olimpicos ? 'warn' : '') : '')
            . ($correr ? $this->card($minCorregidos, 'Minutos corregidos', $minCorregidos ? 'warn' : '') : '')
            . ($sinDetalleTotal ? $this->card($sinDetalleTotal, 'Sin detalle de TM', 'warn') : '')
            . ($clubesMalTotal ? $this->card($clubesMalTotal, 'Clubes cruzados', 'err') : '')
            . ($correr && $fallaron ? $this->card($fallaron, 'Con problema', 'err') : '')
            . ($correr ? $this->card($llamadas, 'Llamadas a la API') : '')
            . ($buscarIds ? $this->card($idsHallados, 'gameId encontrados', $idsHallados ? 'ok' : '') : '')
            . ($buscarIds ? $this->card($idsFallados, 'Sin gameId', $idsFallados ? 'warn' : '') : '')
            . ($buscarIds ? $this->card($idsLlamadas, 'Llamadas de la búsqueda') : '')
            . '</div>';

        // ── Encadenar tandas ──────────────────────────────────────────────
        // Con `seguir`, al terminar una tanda la página se vuelve a pedir sola
        // hasta vaciar la cola. Cada request sigue siendo corta —por eso no se
        // sube el tope de la tanda— y el informe de cada una se ve pasar.
        //
        // El freno importante es el segundo: si la tanda no pudo con NINGUNO
        // (la API caída, la clave vencida, el proxy bloqueado), la siguiente
        // haría exactamente lo mismo y quedaría dando vueltas para siempre.
        if ($seguir && $correr && $pendientes > 0 && $hechos > 0) {
            $prox = $filtros;
            $prox['n'] = $n; $prox['correr'] = 1; $prox['seguir'] = 1;
            if ($soloJugada) $prox['solo_jugada'] = 1;
            $urlProx = route('import_detalles.tipos_gol', $prox);

            $cuerpo .= '<div class="ok-box" id="seguir-caja"><b>Sigo solo.</b> Quedan <b>' . $pendientes
                . '</b> partidos: arranco la próxima tanda de ' . min($n, $pendientes)
                . ' en <b id="seguir-seg">8</b> segundos. '
                . '<a class="boton-sec" href="#" id="seguir-parar">Parar</a> '
                . '<span class="sub">o cerrá la pestaña — lo que ya se hizo está guardado y marcado.</span></div>'
                . '<script>(function(){var s=8,'
                . 'c=document.getElementById("seguir-seg"),p=document.getElementById("seguir-parar"),'
                . 't=setInterval(function(){s--;if(c){c.textContent=s;}'
                . 'if(s<=0){clearInterval(t);location.href=' . json_encode($urlProx) . ';}},1000);'
                . 'if(p){p.addEventListener("click",function(e){e.preventDefault();clearInterval(t);'
                . 'document.getElementById("seguir-caja").innerHTML='
                . json_encode('<b>Parado.</b> Quedan ' . $pendientes . ' partidos sin revisar.') . ';});}})();</script>';
        } elseif ($seguir && $correr && $pendientes > 0 && $hechos === 0) {
            $cuerpo .= '<div class="err-box"><b>Corté la cadena.</b> Esta tanda no pudo con ninguno de los '
                . 'partidos que intentó, así que la siguiente haría lo mismo. Mirá los errores de abajo '
                . '—casi siempre es la API— antes de volver a largarla.</div>';
        } elseif ($seguir && $correr && $pendientes === 0) {
            $cuerpo .= '<div class="ok-box"><b>Listo: no queda ningún partido sin revisar.</b></div>';
        }

        // ── Los que nunca tuvieron detalle ────────────────────────────────
        // Va ACÁ, arriba de todo y no en el informe de la tanda: en el modo
        // continuado el informe dura ocho segundos. Esta lista sale de la marca
        // guardada, así que no depende de que hayas llegado a leerla.
        if ($sembrados) {
            $cuerpo .= '<div class="ok-box"><b>' . $sembrados . ' partido(s) entraron a la lista de sin '
                . 'detalle.</b> Salen de la base, no de Transfermarkt: tienen gameId y goles cargados, y '
                . 'ninguno de los jugadores de su alineación está mapeado en <code>jugador_tm</code> —ese mapeo '
                . 'lo crea la bajada del detalle, así que si no está, nunca se bajó. No costó ninguna llamada.</div>';
        }

        // ── Los que tienen los clubes cruzados ────────────────────────────
        // Va antes que el resto por la misma razón que la lista de sin detalle:
        // el informe de la tanda dura ocho segundos en el continuado, y estos
        // son los únicos que ya no se arreglan solos pasándolos de nuevo.
        if ($clubesMalTotal) {
            $cuerpo .= $this->bloqueClubesMal($clubesMalTotal, $tecnicoId, $comp, $ronda, $clubesMal);
        }

        if ($sinDetalleTotal) {
            $cuerpo .= $this->bloqueSinDetalle($sinDetalleTotal, $tecnicoId, $comp, $ronda, $sinDetalle);
        } elseif ($this->columnaSinDetalle() && !$sembrados) {
            $cuerpo .= '<p class="sub">No hay ningún partido marcado <b>sin detalle de Transfermarkt</b>. '
                . 'El repaso los va marcando solo a medida que los encuentra, y '
                . '<a href="' . e(route('import_detalles.tipos_gol', $filtros + ['sembrar_sin_detalle' => 1]))
                . '">buscar en la base</a> —gratis— agrega los que tienen gameId y goles pero ningún jugador '
                . 'de su alineación mapeado en <code>jugador_tm</code>.</p>';
        }

        // ── De qué universo estamos hablando ──────────────────────────────
        // Dos cosas que la pantalla no decía y hacían que «sin revisar» pareciera
        // un número demasiado chico: qué filtros están puestos (el de la URL se
        // arrastra y no se ve), y que el control sólo alcanza a los partidos que
        // tienen gameId de Transfermarkt. A un partido cargado a mano no hay a
        // quién preguntarle el tipo de gol.
        $enLaBase = function ($sub) {
            $sub->from('gols')->select('partido_id')->distinct();
        };

        $pendientesSinFiltro = DB::table('import_partidos')
            ->whereNotNull('partido_id')->whereNotNull('external_id')
            ->whereIn('estado', ['aplicado', 'duplicado'])
            ->where(function ($w) {
                $w->whereNull('tipos_gol_revisado_at')->orWhereNull('minutos_revisado_at');
            })
            ->whereIn('partido_id', $enLaBase)
            ->distinct()->count('partido_id');

        $conGoles = DB::table('gols')->distinct()->count('partido_id');
        $alcanzables = DB::table('import_partidos')
            ->whereNotNull('partido_id')->whereNotNull('external_id')
            ->whereIn('estado', ['aplicado', 'duplicado'])
            ->whereIn('partido_id', $enLaBase)
            ->distinct()->count('partido_id');
        $fueraDeAlcance = max(0, $conGoles - $alcanzables);

        $puestos = [];
        if ($tecnicoId) {
            $nombreDt = (string) DB::table('tecnicos')
                ->join('personas', 'personas.id', '=', 'tecnicos.persona_id')
                ->where('tecnicos.id', $tecnicoId)->value('personas.name');
            $puestos[] = 'el DT <b>' . e($nombreDt !== '' ? $nombreDt : '#' . $tecnicoId) . '</b>';
        }
        if ($comp !== '')  $puestos[] = 'la competencia <b>' . e($comp) . '</b>';
        if ($ronda !== '') $puestos[] = 'la fecha <b>' . e($ronda) . '</b>';
        if ($soloJugada)   $puestos[] = 'sólo los partidos con algún gol de <b>Jugada</b>';

        if (!empty($puestos)) {
            $cuerpo .= '<div class="diag"><b>Ojo: esos ' . $pendientes . ' son con filtro.</b> '
                . 'Estás mirando ' . implode(' · ', $puestos) . '.<br>'
                . 'Sin ningún filtro quedan <b>' . $pendientesSinFiltro . '</b> partidos sin revisar. '
                . '<a href="' . e(route('import_detalles.tipos_gol')) . '">Ver todos, sin filtros</a></div>';
        }

        $cuerpo .= '<p class="sub"><b>Hasta dónde llega esto:</b> en la base hay <b>' . $conGoles
            . '</b> partidos con goles cargados, y <b>' . $alcanzables . '</b> de ellos tienen gameId de '
            . 'Transfermarkt. El gameId es lo único que hace falta: sin él no hay a quién preguntarle de qué fue '
            . 'cada gol. Los otros <b>' . $fueraDeAlcance . '</b> se cargaron a mano o por planilla y nunca pasaron '
            . 'por el importador — pero el gameId se puede <b>buscar</b>, y eso los mete en el relevamiento.</p>';

        // ── El bloque de la búsqueda de gameId ────────────────────────────
        $cuerpo .= '<h2>Partidos sin gameId <span class="sub">(' . $porBuscar . ' por buscar)</span></h2>'
            . '<p class="sub">La búsqueda no adivina: cruza la fecha y los equipos que ya tenés cargados contra '
            . 'cuatro fuentes, en orden — el <b>staging</b> (gratis, por si el fixture ya se bajó alguna vez), el '
            . '<b>fixture de los dos clubes</b>, los <b>partidos de los DTs</b> y el <b>fixture de la competencia</b> '
            . 'del torneo. Si en la ventana de fechas queda más de un candidato <b>no elige ninguno</b> y te los '
            . 'ofrece para que elijas vos: un gameId equivocado escribiría el detalle de otro partido.</p>'
            . '<p class="sub"><b>Los partidos viejos son el caso difícil.</b> Todas las rutas de fixture de la API '
            . 'devuelven la temporada <b>en curso</b> e ignoran el año que se les pide (once formas probadas), así '
            . 'que de la API la única fuente que llega al pasado es la de los DTs. Para un campeonato terminado '
            . 'conviene, antes de la tanda, o bien tener cargada la URL de Transfermarkt de los DTs, o bien pasar '
            . 'por <a href="' . e(route('import_detalles.club_html')) . '">Calendario de un club</a>, que lee la '
            . 'temporada entera del sitio en una sola llamada.</p>'
            . '<p class="sub">Cuesta <b>1 a 4 llamadas por partido</b>, y bastante menos cuando son del mismo club '
            . 'o el mismo DT: cada lista se reusa 10 minutos. El que aparece queda anotado para siempre y pasa solo '
            . 'a la lista de arriba (y de paso le sirve al resto del importador: detalle, penales, resultados). '
            . 'El que no aparece queda marcado para <b>no volver a pagarlo</b> en cada tanda.</p>';

        if ($porBuscar) {
            $cuerpo .= '<p class="acciones">'
                . '<a class="boton" href="' . e(route('import_detalles.tipos_gol',
                    ['buscar_ids' => 1, 'n_ids' => $nIds])) . '">Buscar el gameId de ' . min($nIds, $porBuscar)
                . ' partidos</a>';
            foreach ([25, 50] as $otro) {
                if ($otro === $nIds || $otro > $porBuscar) continue;
                $cuerpo .= ' <a class="boton-sec" href="' . e(route('import_detalles.tipos_gol',
                    ['buscar_ids' => 1, 'n_ids' => $otro])) . '">de a ' . $otro . '</a>';
            }
            $cuerpo .= ' <span class="sub">van del más nuevo al más viejo</span></p>';
        } else {
            $cuerpo .= '<div class="ok-box">No queda ningún partido con goles al que le falte el gameId '
                . '(sin contar los que ya se buscaron sin suerte).</div>';
        }

        if ($yaBuscados) {
            $cuerpo .= $this->listaSinGameId($yaBuscados);
        }

        if ($detalleIds !== '') {
            $cuerpo .= '<h3>Lo que encontró la búsqueda</h3><div class="diag">' . $detalleIds . '</div>';
        }

        if (!$pendientes) {
            $cuerpo .= '<div class="ok-box">No queda ningún partido sin revisar'
                . (!empty($filtros) ? ' con este filtro' : '') . ($soloJugada ? ' entre los que tienen goles de Jugada' : '')
                . '.</div>';
        } else {
            $params = $filtros; $params['n'] = $n; $params['correr'] = 1;
            if ($soloJugada) $params['solo_jugada'] = 1;
            $cuerpo .= '<p class="acciones">'
                . '<a class="boton" href="' . e(route('import_detalles.tipos_gol', $params)) . '">'
                . 'Revisar los ' . min($n, $pendientes) . ' más nuevos</a>'
                . ' <span class="sub">' . min($n, $pendientes) . ' llamadas · quedan <b>' . $pendientes . '</b></span>';

            foreach ([25, 50, 100] as $otro) {
                if ($otro === $n || $otro > $pendientes) continue;
                $p2 = $params; $p2['n'] = $otro;
                $cuerpo .= ' <a class="boton-sec" href="' . e(route('import_detalles.tipos_gol', $p2)) . '">'
                    . 'de a ' . $otro . '</a>';
            }
            $cuerpo .= '</p>';

            // Para las tandas largas: en vez de pedir 500 de una —que el
            // hosting corta— se piden de a $n y la página se encadena sola.
            $pSeguir = $params; $pSeguir['seguir'] = 1;
            $cuerpo .= '<p class="acciones">'
                . '<a class="boton" href="' . e(route('import_detalles.tipos_gol', $pSeguir)) . '">'
                . 'Seguir solo hasta terminar</a> <span class="sub">tandas de ' . $n
                . ', una atrás de otra, con 8 segundos para frenar entre una y otra. '
                . 'Son <b>' . $pendientes . '</b> llamadas en total: dejá la pestaña abierta y andá a hacer otra cosa. '
                . 'Si algo se rompe, corta solo.</span></p>';

            $p3 = $filtros; $p3['n'] = $n;
            if (!$soloJugada) $p3['solo_jugada'] = 1;
            $cuerpo .= '<p class="acciones"><a class="boton-sec" href="' . e(route('import_detalles.tipos_gol', $p3)) . '">'
                . ($soloJugada ? 'Mirar todos los partidos con goles' : 'Sólo los que tienen goles de «Jugada»')
                . '</a> <span class="sub">'
                . ($soloJugada
                    ? 'ahora estás viendo sólo los que pueden tener un olímpico escondido'
                    : 'es la pasada barata: el olímpico viejo siempre quedó cargado como Jugada')
                . '</span></p>'
                . '<p class="sub">Conviene filtrar por competencia y hacer primero los torneos que te importan. '
                . 'Un partido que estaba todo bien también queda marcado, así que nunca se pregunta dos veces.</p>';
        }

        // ── Volver a preguntar: los botones ───────────────────────────────
        if ($desmarcados) {
            $cuerpo .= '<div class="ok-box"><b>' . $desmarcados . ' partido(s) volvieron a la cola.</b> '
                . 'Se les borró la marca de revisado, así que la próxima tanda los vuelve a preguntar con el '
                . 'mapeo de tipos como está hoy. Eso son ' . $desmarcados . ' llamadas: hacelas cuando quieras.</div>';
        }

        $reRevisables    = (clone $revisadosQ(false))->distinct()->count('partido_id');
        $reRevisablesPen = (clone $revisadosQ(true))->distinct()->count('partido_id');

        if ($reRevisables) {
            $cuerpo .= '<h2>Volver a preguntar lo ya revisado</h2>'
                . '<p class="sub">Un arreglo nuevo no repara lo viejo: si el mapeo aprendió algo después de que '
                . 'pasaste un partido, ese partido quedó con lo de antes. El <b>01/09/2026</b> aprendió que '
                . '<code>penalty rebound</code> (rebote de penal) es <b>Jugada</b> y no Penal — antes la regla '
                . 'del penal se lo llevaba puesto porque el texto dice "penalty". Sacarles la marca no gasta '
                . 'nada; volver a preguntarlos, 1 llamada cada uno.</p>'
                . '<p class="acciones">'
                . ($reRevisablesPen
                    ? '<a class="boton" href="' . e(route('import_detalles.tipos_gol',
                        $filtros + ['desmarcar' => 'penal'])) . '">Los que tienen algún gol de Penal ('
                        . $reRevisablesPen . ')</a> <span class="sub">es donde puede haber quedado mal el rebote</span>'
                    : '')
                . ' <a class="boton-sec" href="' . e(route('import_detalles.tipos_gol',
                    $filtros + ['desmarcar' => 'todos'])) . '">Todos los revisados (' . $reRevisables . ')</a>'
                . '</p>'
                . '<p class="sub"><b>Los cambios con la pareja partida.</b> Hasta el <b>09/09/2026</b> este '
                . 'repaso corregía el minuto de a una fila, y un cambio son <b>dos</b> —el que entra y el que '
                . 'sale— sin nada que las una salvo el minuto: cuando al compañero no lo podía aparear (no está '
                . 'en <code>jugador_tm</code>, o su fila estaba a más de un minuto) movía una sola y partía la '
                . 'pareja. Por eso el control <b>«Entra sin salir»</b> se llenó DESPUÉS del barrido. Ya está '
                . 'arreglado —la pareja viaja pegada—, pero lo ya escrito hay que volver a pasarlo.</p>'
                . '<p class="acciones"><a class="boton" href="' . e(route('import_detalles.tipos_gol',
                    $filtros + ['desmarcar' => 'cambios_impares']))
                . '">Los que marca «Entra sin salir» / «Sale sin entrar»</a> <span class="sub">vuelven a la cola sólo esos; '
                . 'después, «Seguir solo hasta terminar» y listo</span></p>'
                . (!empty($filtros) ? '<p class="sub">Ojo: respeta los filtros que tenés puestos.</p>' : '');
        }

        $cuerpo .= $this->bloqueMatrizTipos($matriz, $sueltosTm, $sueltosBase);

        if ($detalle !== '') {
            $cuerpo .= '<h2>Lo que hizo esta tanda</h2><div class="diag">' . $detalle . '</div>'
                . '<p class="sub">Si alguna línea tiene un aviso, arreglá lo que haga falta y volvé a pasar '
                . '<b>ese</b> partido con <code>?partido_id=NNN&amp;correr=1</code>: eso lo rehace aunque ya esté '
                . 'marcado, y no toca a los demás.</p>';
        }

        $cuerpo .= $this->bloqueOlimpicos();
        $cuerpo .= $this->bloquePendientesTiposGol($base());

        return $this->pagina('Tipos de gol', $cuerpo);
    }

    /**
     * Deja anotado que a este partido ya se le buscó el gameId y no salió.
     *
     * Sin esta marca, cada tanda volvería a pagar la búsqueda de los mismos
     * partidos irresolubles. La fila va con `external_id` en NULL —así queda
     * afuera de todas las consultas que piden gameId, incluida la de esta misma
     * pantalla— y con `tecnico_id` en NULL, igual que las que escribe
     * `TmBuscarGameId::anotar()`: el tablero de cobertura agrupa por DT, así que
     * no la muestra.
     *
     * Si más adelante el gameId aparece (elegido a mano entre los candidatos),
     * `anotar()` inserta SU propia fila con el gameId y el partido vuelve solo a
     * la lista.
     */
    /**
     * Los partidos marcados como "lo busqué y no apareció" que SIGUEN sin gameId.
     *
     * La marca existe para no volver a pagar la búsqueda en cada tanda, así que
     * no se borra nunca. Pero el partido se puede haber resuelto después por
     * otro camino —el calendario del club, o pegando la URL a mano— y entonces
     * seguir listándolo es mandar a trabajar sobre algo que ya está hecho. El
     * LEFT JOIN contra una fila con `external_id` saca a esos.
     */
    private function sinGameIdPendientes()
    {
        return DB::table('import_partidos as ipx')
            ->join('partidos', 'partidos.id', '=', 'ipx.partido_id')
            ->leftJoin('import_partidos as ipg', function ($j) {
                $j->on('ipg.partido_id', '=', 'ipx.partido_id')->whereNotNull('ipg.external_id');
            })
            ->whereNotNull('ipx.partido_id')
            ->whereNull('ipx.external_id')
            ->where('ipx.estado', 'excluido')
            ->where('ipx.motivo', 'like', 'sin gameId%')
            ->whereNull('ipg.id');
    }

    /**
     * Los partidos que ya se buscaron sin suerte, con su salida al lado.
     *
     * Antes esto era un número suelto y una instrucción para escribir una URL a
     * mano: el residuo de cada tanda quedaba ahí y no se trabajaba nunca. Son
     * pocos —dos de cincuenta en el Clausura 2025— y cada uno se resuelve en un
     * clic, así que lo que hace falta es la lista, no el conteo.
     *
     * El consejo también cambió: **`equipo_tm` no sirve para un campeonato ya
     * terminado.** Todas las rutas de fixture de la API devuelven la temporada
     * en curso (verificado sep-2026), así que atar los clubes no cambia nada en
     * un partido viejo. Lo que va hacia atrás en el tiempo son los partidos del
     * DT, y si no, pegar la URL.
     */
    private function listaSinGameId($total)
    {
        $filas = $this->sinGameIdPendientes()
            ->orderByDesc('partidos.dia')
            ->limit(40)
            ->get(['ipx.partido_id', 'ipx.motivo']);

        $html = '<h3>Ya buscados y sin gameId <span class="sub">(' . (int) $total . ')</span></h3>'
            . '<p class="sub">Quedaron marcados y no se vuelven a intentar solos. '
            . '<b>Si el partido es de un campeonato ya terminado, atar los clubes en <code>equipo_tm</code> '
            . 'no cambia nada</b>: todas las rutas de fixture de Transfermarkt devuelven la temporada en curso. '
            . 'Lo único que va hacia atrás en el tiempo son los partidos del DT — cargale la URL de TM a los '
            . 'que dirigieron ese partido y volvé a entrar acá — o entrá al partido y pegá ahí la URL de '
            . 'Transfermarkt, que lo resuelve de una y para siempre.</p>'
            . '<p class="sub"><b>Atajos, que leen del sitio y no de la API:</b> '
            . '<a href="' . e(route('import_detalles.club_html')) . '">Calendario de un club</a> trae todos los '
            . 'partidos de un club en una temporada con su gameId, en <b>una sola llamada</b> — sirve cuando los '
            . 'que faltan se repiten entre pocos clubes. '
            . '<a href="' . e(route('import_detalles.competencia_html')) . '">Calendario de una competencia</a> '
            . 'trae el <b>torneo entero</b>, también en una llamada, y encima propone los mapeos de '
            . '<code>equipo_tm</code> que falten: es el que hay que usar en los torneos internacionales, donde '
            . 'lo que falla no es encontrar el partido sino que los clubes no están atados.</p>'
            . '<p class="sub"><a href="' . e(route('import_detalles.clubes_tm')) . '">Clubes de '
            . 'Transfermarkt</a> muestra a qué equipo tuyo está atado cada club, y al revés. Es la pantalla '
            . 'para cuando el calendario dice «no está en tu base» de un partido que sí está.</p>'
            . '<div class="diag">';

        foreach ($filas as $f) {
            $id = (int) $f->partido_id;

            $html .= '<div><span class="warn">?</span> ' . $this->resumenPartido($id)
                . ' <span class="sub">' . e((string) $f->motivo) . '</span>'
                . ' · <a href="' . e(route('import_detalles.ver', ['partido_id' => $id]))
                . '">ver por qué y cargarlo a mano</a></div>';
        }

        $html .= '</div>';

        if ($total > count($filas)) {
            $html .= '<p class="sub">Se listan los ' . count($filas) . ' más nuevos de ' . (int) $total . '.</p>';
        }

        return $html;
    }

    private function marcarSinGameId($partidoId, $candidatos = 0)
    {
        try {
            $partido = DB::table('partidos')->where('id', (int) $partidoId)->first();
            if (!$partido) return;

            $ya = DB::table('import_partidos')->where('partido_id', (int) $partidoId)
                ->whereNull('external_id')->where('estado', 'excluido')
                ->where('motivo', 'like', 'sin gameId%')->first();
            if ($ya) return;

            DB::table('import_partidos')->insert([
                'fuente'       => 'transfermarkt',
                'external_id'  => null,
                'tecnico_id'   => null,
                'partido_id'   => (int) $partidoId,
                'equipo_id'    => $partido->equipol_id,
                'rival_id'     => $partido->equipov_id,
                'club_nombre'  => $this->nombreEquipo($partido->equipol_id),
                'rival_nombre' => $this->nombreEquipo($partido->equipov_id),
                'local'        => 1,
                'dia'          => $partido->dia,
                'estado'       => 'excluido',
                'motivo'       => $candidatos
                    ? 'sin gameId: quedaron ' . (int) $candidatos . ' candidatos y hay que elegir a mano'
                    : 'sin gameId: no lo encontré con el fixture de los clubes ni con los partidos de los DTs',
                'created_at'   => now(),
                'updated_at'   => now(),
            ]);
        } catch (\Exception $e) {
            \Log::error('marcarSinGameId partido ' . (int) $partidoId . ': ' . $e->getMessage());
        }
    }

    /**
     * Control de TODOS los tipos de gol de la tanda, no sólo del olímpico.
     *
     * Filas = lo que decía la base, columnas = lo que dice Transfermarkt. La
     * diagonal es lo que ya estaba bien; todo lo de afuera es una diferencia.
     * Sirve para ver de un vistazo si hay un error sistemático —cabezas
     * cargadas como jugada, tiros libres como penal— y no sólo el gol que
     * fuimos a buscar.
     *
     * Las diferencias que tocan «En Contra» se pintan distinto: esas NO se
     * escriben (cambian de equipo el gol), quedan para revisar a mano.
     */
    private function bloqueMatrizTipos(array $matriz, $sueltosTm, $sueltosBase)
    {
        if (empty($matriz) && !$sueltosTm && !$sueltosBase) return '';

        // SIEMPRE los seis tipos, aparezcan o no en esta tanda. Mostrar sólo los
        // que salieron hacía que «Olímpico» —que es raro y es justo el que se
        // fue a buscar— desapareciera de la tabla, y no se distinguía «no hubo
        // ninguno» de «esto no lo estoy mirando». Con la grilla fija, un cero es
        // un dato. Si algún día TM trae un tipo que no conocemos, se agrega al
        // final en lugar de tapar nada.
        $tipos = ['Jugada', 'Cabeza', 'Penal', 'Tiro Libre', 'Olímpico', 'En Contra'];
        foreach ($matriz as $clave => $n) {
            foreach (explode('||', $clave) as $t) {
                if ($t !== '' && !in_array($t, $tipos, true)) $tipos[] = $t;
            }
        }

        $valor = function ($de, $a) use ($matriz) {
            $k = $de . '||' . $a;
            return isset($matriz[$k]) ? (int) $matriz[$k] : 0;
        };

        $iguales = 0; $distintos = 0; $sinTocar = 0;
        foreach ($matriz as $clave => $n) {
            $partes = explode('||', $clave);
            $de = $partes[0]; $a = isset($partes[1]) ? $partes[1] : '';
            if ($de === $a) { $iguales += (int) $n; continue; }
            $distintos += (int) $n;
            if ($de === 'En Contra' || $a === 'En Contra') $sinTocar += (int) $n;
        }
        $total = $iguales + $distintos;

        $out = '<h2>Control de tipos de esta tanda</h2>'
            . '<p class="sub">Los <b>' . $total . '</b> goles que se pudieron aparear, cruzados: '
            . 'la fila es lo que tenía la base y la columna lo que dice Transfermarkt. '
            . '<b>' . $iguales . '</b> coincidían y <b>' . $distintos . '</b> no'
            . ($sinTocar ? ', de los cuales ' . $sinTocar . ' toca(n) «En Contra» y quedaron sin corregir '
                . '(cambia de equipo el gol: van a mano)' : '')
            . '. Lo de la diagonal ya estaba bien; lo de afuera es lo que este pase corrigió. '
            . 'Los seis tipos están siempre, salieran o no en esta tanda: un cero también dice algo.</p>';

        $out .= '<div class="scroll"><table><thead><tr>'
            . '<th>Base ╲ Transfermarkt</th>';
        foreach ($tipos as $t) $out .= '<th>' . e($t) . '</th>';
        $out .= '<th>Total</th></tr></thead><tbody>';

        foreach ($tipos as $de) {
            $fila = ''; $totalFila = 0;
            foreach ($tipos as $a) {
                $n = $valor($de, $a);
                $totalFila += $n;
                if ($n === 0) {
                    $fila .= '<td class="num gris">·</td>';
                } elseif ($de === $a) {
                    $fila .= '<td class="num gris">' . $n . '</td>';
                } elseif ($de === 'En Contra' || $a === 'En Contra') {
                    $fila .= '<td class="num err"><b>' . $n . '</b></td>';
                } else {
                    $fila .= '<td class="num warn"><b>' . $n . '</b></td>';
                }
            }
            // La fila vacía se muestra igual, en gris: «no hubo ninguno» es
            // información, y la tabla queda igual de tanda a tanda.
            $out .= '<tr' . ($totalFila === 0 ? ' class="gris"' : '') . '><th>' . e($de) . '</th>' . $fila
                . '<td class="num">' . ($totalFila ?: '·') . '</td></tr>';
        }

        $out .= '<tr><th>Total</th>';
        foreach ($tipos as $a) {
            $n = 0;
            foreach ($tipos as $de) $n += $valor($de, $a);
            $out .= '<td class="num">' . $n . '</td>';
        }
        $out .= '<td class="num"><b>' . $total . '</b></td></tr>';
        $out .= '</tbody></table></div>';

        $out .= '<p class="sub">Referencia: <span class="gris">gris</span> = coincidían · '
            . '<span class="warn"><b>ámbar</b></span> = se corrigió · '
            . '<span class="err"><b>rojo</b></span> = toca «En Contra», no se tocó.'
            . (($sueltosTm || $sueltosBase)
                ? ' Además quedaron afuera del cruce <b>' . (int) $sueltosTm . '</b> gol(es) que Transfermarkt '
                . 'tiene y no encontré cargados, y <b>' . (int) $sueltosBase . '</b> cargado(s) que Transfermarkt '
                . 'no tiene: los detalla el listado de abajo, uno por uno.'
                : '')
            . '</p>';

        return $out;
    }

    /**
     * Los olímpicos que hay en la base hoy. Es el resultado del relevamiento:
     * la lista que antes no se podía hacer porque el tipo no existía.
     */
    private function bloqueOlimpicos()
    {
        $filas = DB::table('gols')
            ->join('jugadors', 'gols.jugador_id', '=', 'jugadors.id')
            ->join('personas', 'jugadors.persona_id', '=', 'personas.id')
            ->join('partidos', 'gols.partido_id', '=', 'partidos.id')
            ->leftJoin('equipos as el', 'partidos.equipol_id', '=', 'el.id')
            ->leftJoin('equipos as ev', 'partidos.equipov_id', '=', 'ev.id')
            ->where('gols.tipo', 'Olímpico')
            ->select('gols.id', 'gols.minuto', 'gols.adicionado', 'gols.partido_id', 'partidos.dia', 'partidos.fecha_id',
                'personas.name as jugador', 'jugadors.id as jugador_id',
                'el.nombre as local', 'ev.nombre as visitante')
            ->orderByDesc('partidos.dia')->limit(100)->get();

        $total = DB::table('gols')->where('tipo', 'Olímpico')->count();

        if ($filas->isEmpty()) {
            return '<h2>Olímpicos cargados</h2><div class="diag">Todavía no hay ninguno. '
                . 'Aparecen acá a medida que el relevamiento los encuentra.</div>';
        }

        $out = '<h2>Olímpicos cargados <span class="sub">(' . $total . ')</span></h2>'
            . '<div class="scroll"><table><thead><tr><th>Fecha</th><th>Partido</th><th>Jugador</th>'
            . '<th>Min.</th><th></th></tr></thead><tbody>';

        foreach ($filas as $g) {
            $inc = $this->linkIncidencias($g->fecha_id);
            $out .= '<tr>'
                . '<td class="num">' . e(substr((string) $g->dia, 0, 10)) . '</td>'
                . '<td>' . e($g->local . ' vs ' . $g->visitante)
                . ' <span class="id">#' . (int) $g->partido_id . '</span></td>'
                . '<td><a href="' . e(route('jugadores.ver', ['jugadorId' => (int) $g->jugador_id])) . '">'
                . e((string) $g->jugador) . '</a></td>'
                . '<td class="num">' . ($g->minuto === null ? '—'
                    : \App\Services\MinutoHelper::texto($g->minuto, $g->adicionado) . '\'') . '</td>'
                . '<td>' . $inc . '</td>'
                . '</tr>';
        }

        return $out . '</tbody></table></div>'
            . ($total > count($filas) ? '<p class="sub">Se muestran los ' . count($filas) . ' más nuevos.</p>' : '');
    }

    /** Los próximos que se van a revisar, para saber por dónde va la cosa. */
    /**
     * ¿Está la columna de la marca? La migración
     * `2026_09_06_100000_add_sin_detalle_a_import_partidos` puede no haber
     * corrido, y eso no tiene que romper la pantalla: sin columna, no hay lista.
     */
    /**
     * `import_partidos.tm_sin_alineacion_at` (migración
     * `2026_10_12_180000_add_tm_sin_alineacion_a_import_partidos`). Sin la
     * columna la tanda anda como antes: no marca ni filtra.
     */
    private function columnaTmSinAlineacion()
    {
        static $hay = null;
        if ($hay === null) $hay = Schema::hasColumn('import_partidos', 'tm_sin_alineacion_at');
        return $hay;
    }

    private function columnaSinDetalle()
    {
        return Schema::hasColumn('import_partidos', 'sin_detalle_at');
    }

    /**
     * Lo mismo para `clubes_mal_at` (migración
     * `2026_09_11_100000_add_clubes_mal_a_import_partidos`): sin la columna no
     * hay marca ni lista, y las dos pantallas siguen andando como antes.
     */
    private function columnaClubesMal()
    {
        static $hay = null;
        if ($hay === null) $hay = Schema::hasColumn('import_partidos', 'clubes_mal_at');
        return $hay;
    }

    /** Los partidos marcados «los clubes no coinciden», con los filtros puestos. */
    private function clubesMalQ($tecnicoId = 0, $comp = '', $ronda = '')
    {
        $q = DB::table('import_partidos')
            ->whereNotNull('partido_id')->whereNotNull('external_id')
            ->whereNotNull('clubes_mal_at')
            ->whereIn('estado', ['aplicado', 'duplicado']);

        if ($tecnicoId) $q->where('tecnico_id', $tecnicoId);
        if ($comp !== '')  $q->where('competencia_external_id', $comp);
        if ($ronda !== '') $q->where('ronda', $ronda);

        return $q;
    }

    /**
     * La lista de los partidos cuyos clubes no aparean con los de Transfermarkt.
     *
     * No es un error de la tanda: es un dato que hay que arreglar a mano, y son
     * las dos únicas causas posibles —un club nuestro partido en dos equipos, o
     * un gameId que es de otro partido—. Mientras tanto el partido está fuera de
     * la cola, así que no se lleva una llamada por tanda.
     *
     * La marca la borra sola el primer pase que consigue aparearlos: arreglado
     * el club (o movido el gameId), se vuelve a pasar ese partido con
     * `?partido_id=N&correr=1` y sale de esta lista sin tocar nada más.
     */
    private function bloqueClubesMal($total, $tecnicoId = 0, $comp = '', $ronda = '', $enEstaTanda = 0)
    {
        $filas = (clone $this->clubesMalQ($tecnicoId, $comp, $ronda))
            ->orderByDesc('dia')->limit(60)->get();

        // Una fila por partido: el staging puede tener dos (el mismo partido
        // visto desde los dos DTs).
        $unicas = [];
        foreach ($filas as $f) {
            $id = (int) $f->partido_id;
            if (!isset($unicas[$id])) $unicas[$id] = $f;
        }

        $out = '<h2>Los clubes no coinciden <span class="sub">(' . (int) $total . ')</span></h2>'
            . '<div class="err-box"><b>Para estos partidos, Transfermarkt dice otros clubes que los que los '
            . 'juegan en tu base.</b> No se escribe nada —si el apareo estuviera mal, el pase les metería los '
            . 'goles de otro partido— y están <b>fuera de la cola</b>: así no se llevan una llamada por tanda.'
            . ($enEstaTanda ? ' <b>' . (int) $enEstaTanda . '</b> salieron en esta tanda.' : '')
            . '</div>'
            . '<p class="sub">Sólo hay dos causas. <b>1)</b> Un club tuyo quedó partido en <b>dos equipos</b>: '
            . 'cuando un club se muda o se rebautiza, Transfermarkt <b>renombra el mismo verein</b> —al revés que '
            . 'cuando se fusiona, que crea uno nuevo— y el partido viejo llega con el nombre nuevo, así que el '
            . 'importador creó un equipo aparte (Cortuluá / Internacional de Palmira). Eso se arregla '
            . '<a href="' . e(route('import_detalles.fusionar_equipos')) . '">unificando los dos equipos</a>, no '
            . 'tocando el mapeo: un verein no puede apuntar a dos equipos. <b>2)</b> El <code>gameId</code> es de '
            . '<b>otro partido</b>, y entonces el club que sobra no tiene nada que ver. De quién es un gameId lo '
            . 'decide la ficha de Transfermarkt, no la base.</p>'
            . '<p class="sub">Cada renglón abre la pantalla que contesta la pregunta entera: qué equipos juegan el '
            . 'partido en tu base y qué clubes de TM apuntan a cada uno. <b>Ver no gasta llamadas.</b> Arreglado el '
            . 'club, «Volver a pasarlo» lo rehace (1 llamada) y lo saca de esta lista solo.</p>'
            . '<div class="scroll"><table><thead><tr><th>Partido</th><th>Día</th><th>gameId</th>'
            . '<th>Qué hacer</th></tr></thead><tbody>';

        foreach ($unicas as $id => $f) {
            $out .= '<tr><td>' . e((string) $f->club_nombre . ' vs ' . (string) $f->rival_nombre)
                . ' <span class="sub">#' . $id . '</span></td>'
                . '<td class="sub">' . e(substr((string) $f->dia, 0, 10)) . '</td>'
                . '<td class="num gris"><a target="_blank" rel="noopener" href="'
                . e('https://www.transfermarkt.es/-/index/spielbericht/' . rawurlencode((string) $f->external_id))
                . '">' . e((string) $f->external_id) . '</a></td>'
                . '<td><a class="boton-sec" href="'
                . e(route('import_detalles.clubes_tm', ['partido_id' => $id])) . '">Ver los clubes</a> '
                . '<a class="boton-sec" href="'
                . e(route('import_detalles.tipos_gol', ['partido_id' => $id, 'correr' => 1]))
                . '">Volver a pasarlo</a></td></tr>';
        }

        return $out . '</tbody></table></div>'
            . (count($unicas) < $total ? '<p class="sub">Se muestran los ' . count($unicas)
                . ' más nuevos de ' . (int) $total . '.</p>' : '');
    }

    /** Los partidos marcados «nunca se le bajó el detalle», con los filtros puestos. */
    private function sinDetalleQ($tecnicoId = 0, $comp = '', $ronda = '')
    {
        $q = DB::table('import_partidos')
            ->whereNotNull('partido_id')->whereNotNull('external_id')
            ->whereNotNull('sin_detalle_at')
            ->whereIn('estado', ['aplicado', 'duplicado']);

        if ($tecnicoId) $q->where('tecnico_id', $tecnicoId);
        if ($comp !== '')  $q->where('competencia_external_id', $comp);
        if ($ronda !== '') $q->where('ronda', $ronda);

        return $q;
    }

    /**
     * La lista de los partidos a los que nunca se les bajó el detalle.
     *
     * El repaso de tipos de gol los detecta sin pagar nada extra —ninguno de
     * sus goles apareó con los de Transfermarkt y de los dos lados había goles—
     * pero el aviso vivía sólo en el informe de la tanda. Con `seguir=1` ese
     * informe se va ocho segundos después: los «rehacele el detalle» se pasaban
     * de largo y no quedaba forma de saber cuáles eran. Ahora quedan marcados en
     * `import_partidos.sin_detalle_at` y salen acá hasta que se arreglen.
     *
     * La marca la borra sola la bajada del detalle (`TmDetallePartido::importar`):
     * la lista se vacía a medida que se trabajan, no hay que tildar nada.
     */
    private function bloqueSinDetalle($total, $tecnicoId = 0, $comp = '', $ronda = '', $enEstaTanda = 0)
    {
        $filtros = array_filter(['tecnico_id' => $tecnicoId ?: null,
            'comp' => $comp ?: null, 'ronda' => $ronda ?: null]);

        $filas = (clone $this->sinDetalleQ($tecnicoId, $comp, $ronda))
            ->orderByDesc('dia')->limit(60)->get();

        // Una fila por partido: el staging puede tener varias (aplicado y
        // duplicado son el mismo partido visto desde los dos DTs).
        $unicas = [];
        foreach ($filas as $f) {
            $id = (int) $f->partido_id;
            if (!isset($unicas[$id])) $unicas[$id] = $f;
        }

        $conAlineacion = [];
        if (!empty($unicas)) {
            foreach (DB::table('alineacions')->whereIn('partido_id', array_keys($unicas))
                         ->select('partido_id')->distinct()->get() as $a) {
                $conAlineacion[(int) $a->partido_id] = true;
            }
        }
        $fechas = $this->mapaFechas(array_keys($unicas));

        $out = '<h2>Sin detalle de Transfermarkt <span class="sub">(' . (int) $total . ')</span></h2>'
            . '<div class="err-box"><b>A estos partidos nunca se les bajó el detalle.</b> Los goles son los que '
            . 'cargaste vos y los goleadores de Transfermarkt ni siquiera están mapeados, así que corregirles el '
            . 'tipo de gol no alcanza: <b>hay que bajarles el detalle</b>, que por la misma llamada deja bien la '
            . 'alineación, los cambios, las tarjetas, los árbitros y los tipos de gol, y de paso mapea a los '
            . 'jugadores para siempre.'
            . ($enEstaTanda ? ' <b>' . (int) $enEstaTanda . '</b> salieron en esta tanda.' : '')
            . '</div>'
            . '<p class="sub">El repaso los descubre gratis, pero antes el aviso vivía sólo en el informe de la '
            . 'tanda y en el <b>continuado</b> se lo llevaba la tanda siguiente a los ocho segundos. Ahora quedan '
            . '<b>anotados</b>: esta lista aguanta la cadena, el cierre de la pestaña y el 504, y se vacía sola a '
            . 'medida que se les baja el detalle. Cuesta <b>1 llamada por partido</b> (más las fotos de los '
            . 'jugadores que haya que crear).</p>';

        $p = $filtros; $p['origen'] = 'sin_detalle'; $p['n'] = 10;
        $out .= '<p class="acciones">'
            . '<a class="boton" href="' . e(route('import_detalles.tanda', $p)) . '">Bajarles el detalle de a '
            . min(10, (int) $total) . '</a>';
        foreach ([25, 50] as $otro) {
            if ($otro > $total) continue;
            $p2 = $p; $p2['n'] = $otro;
            $out .= ' <a class="boton-sec" href="' . e(route('import_detalles.tanda', $p2)) . '">de a '
                . $otro . '</a>';
        }
        $pSeguir = $p; $pSeguir['seguir'] = 1;
        $out .= ' <a class="boton-sec" href="' . e(route('import_detalles.tanda', $pSeguir))
            . '">Seguir solo hasta terminar</a> <span class="sub">van del más nuevo al más viejo</span></p>';

        $out .= '<p class="acciones"><a class="boton-sec" href="'
            . e(route('import_detalles.tipos_gol', $filtros + ['sembrar_sin_detalle' => 1]))
            . '">Buscar más en la base</a> <span class="sub">gratis: agrega los partidos con gameId y goles en '
            . 'los que ningún jugador de la alineación está mapeado en <code>jugador_tm</code> — el mapeo lo crea '
            . 'la bajada del detalle, así que sin mapeo nunca se bajó. Es la forma de recuperar los avisos que se '
            . 'perdieron en las tandas viejas, sin gastar llamadas.</span></p>';

        $out .= '<div class="scroll"><table><thead><tr><th>Fecha</th><th>Competencia</th><th>Partido</th>'
            . '<th>gameId</th><th></th><th></th></tr></thead><tbody>';

        foreach ($unicas as $id => $f) {
            $rehacer = isset($conAlineacion[$id]);
            $link = route('import_detalles.bajar', array_filter([
                'partido_id' => $id, 'forzar' => $rehacer ? 1 : null]));
            $inc = $this->linkIncidencias(isset($fechas[$id]) ? $fechas[$id] : null);

            $out .= '<tr>'
                . '<td class="num">' . e(substr((string) $f->dia, 0, 10)) . '</td>'
                . '<td>' . e((string) $f->competencia_nombre) . '</td>'
                . '<td>' . e($f->club_nombre . ' vs ' . $f->rival_nombre)
                . ' <span class="id">#' . $id . '</span></td>'
                . '<td class="num"><span class="id">' . e((string) $f->external_id) . '</span></td>'
                . '<td><a href="' . e($link) . '"><b>' . ($rehacer ? 'Rehacer' : 'Bajar') . ' el detalle</b></a></td>'
                . '<td>' . $inc . '</td>'
                . '</tr>';
        }

        $out .= '</tbody></table></div>';

        if ($total > count($unicas)) {
            $out .= '<p class="sub">Se listan los ' . count($unicas) . ' más nuevos de ' . (int) $total . '.</p>';
        }

        return $out;
    }

    private function bloquePendientesTiposGol($consulta)
    {
        $filas = (clone $consulta)->orderByDesc('dia')->limit(40)->get();
        if ($filas->isEmpty()) return '';

        $fechas = $this->mapaFechas($filas->pluck('partido_id')->all());

        $out = '<h2>Los próximos <span class="sub">(' . count($filas) . ' de los más nuevos)</span></h2>'
            . '<div class="scroll"><table><thead><tr><th>Fecha</th><th>Competencia</th><th>Partido</th>'
            . '<th>gameId</th><th></th></tr></thead><tbody>';

        foreach ($filas as $f) {
            $inc = $this->linkIncidencias(isset($fechas[(int) $f->partido_id]) ? $fechas[(int) $f->partido_id] : null);
            $out .= '<tr>'
                . '<td class="num">' . e(substr((string) $f->dia, 0, 10)) . '</td>'
                . '<td>' . e((string) $f->competencia_nombre) . '</td>'
                . '<td>' . e($f->club_nombre . ' vs ' . $f->rival_nombre)
                . ' <span class="id">#' . (int) $f->partido_id . '</span></td>'
                . '<td class="num"><span class="id">' . e((string) $f->external_id) . '</span></td>'
                . '<td>' . $inc . '</td>'
                . '</tr>';
        }

        return $out . '</tbody></table></div>';
    }

    // ═══════════════════════════ DIAGNÓSTICO ═══════════════════════════

    /**
     * Qué devuelve tmapi para un árbitro, un DT o un jugador, y qué saca de ahí
     * el parser. `personaDesdePerfil()` se escribió con el JSON de jugadores;
     * si árbitros o DTs traen otras claves, se ve acá.
     *
     *   /admin/import-detalles/arbitro?tm_id=5325&tipo=arbitro
     */
    public function arbitro(Request $request)
    {
        set_time_limit(0);

        $tmId = trim((string) $request->get('tm_id', ''));
        $tipo = (string) $request->get('tipo', 'arbitro');
        if (!in_array($tipo, ['arbitro', 'tecnico', 'jugador', 'equipo'], true)) $tipo = 'arbitro';

        // Los clubes no usan /profil/: van por /startseite/.
        $perfilTm = ['arbitro' => 'profil/schiedsrichter', 'tecnico' => 'profil/trainer',
            'jugador' => 'profil/spieler', 'equipo' => 'startseite/verein'];

        $opts = '';
        foreach (['arbitro' => 'Árbitro', 'tecnico' => 'DT',
                     'jugador' => 'Jugador (referencia)', 'equipo' => 'Club'] as $k => $v) {
            $opts .= '<option value="' . $k . '"' . ($tipo === $k ? ' selected' : '') . '>' . e($v) . '</option>';
        }

        $cuerpo = '<p class="sub"><a href="' . e(route('import_detalles.revisar')) . '">← Jugadores y árbitros por revisar</a></p>'
            . '<h1>Diagnóstico de perfiles de Transfermarkt</h1>'
            . '<p class="sub">Árbitros y DTs se crean con el mismo parser que los jugadores '
            . '(<code>personaDesdePerfil</code>). Si a alguno le falta la fecha de nacimiento o la nacionalidad, '
            . 'es porque su JSON usa otras claves. Mirá un jugador también: ese es el que el parser SÍ entiende.</p>'
            . '<form method="get" style="margin:12px 0">'
            . '<select name="tipo" class="s2" data-placeholder="qué tipo de ficha">' . $opts . '</select> '
            . '<input name="tm_id" value="' . e($tmId) . '" placeholder="id de TM, ej 5325" size="18"> <button>Ver</button>'
            . ' <span class="sub">el id sale del link TM de la lista de revisión, o de la URL del perfil</span></form>';

        if ($tmId === '') {
            return $this->pagina('Diagnóstico de perfiles', $cuerpo
                . '<div class="diag">Pegá un id de Transfermarkt para ver el JSON crudo y qué interpreta el importador. '
                . 'Cuesta hasta 4 llamadas a la API.</div>');
        }

        $r = TmDetallePartido::diagnosticarPersonaTm($tmId, $tipo);

        $cuerpo .= '<p class="sub">' . (int) $r['llamadas'] . ' llamada(s) a la API · '
            . '<a target="_blank" href="https://www.transfermarkt.es/-/' . $perfilTm[$tipo] . '/' . e($tmId)
            . '">ver el perfil en TM ↗</a>'
            . ($tipo === 'equipo'
                ? ' · <a target="_blank" href="https://www.transfermarkt.es/-/datenfakten/verein/' . e($tmId)
                  . '">Datos y hechos ↗</a> <span class="sub">(fundación, estadio, socios: no están en la API)</span>'
                : '') . '</p>';

        if (empty($r['perfil'])) {
            $cuerpo .= '<div class="err-box">Ninguna ruta devolvió un perfil para ese id. '
                . 'Mirá abajo qué contestó cada una.</div>';
        } elseif ($tipo === 'equipo') {
            $cuerpo .= '<div class="ok-box">Perfil encontrado. Los clubes todavía no se importan: '
                . 'este crudo es para ver qué campos hay (escudo, fundación, estadio, país, socios) '
                . 'antes de escribir el importador.</div>'
                . '<h2>Perfil crudo</h2><pre>' . e(json_encode($r['perfil'],
                    JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '</pre>';
        } else {
            $d = $r['datos'];
            $fila = function ($k, $v) {
                return '<tr><td>' . e($k) . '</td><td>'
                    . ($v === null || $v === '' ? '<span class="err">— vacío —</span>' : '<b>' . e($v) . '</b>')
                    . '</td></tr>';
            };
            $per = isset($d['persona']) ? $d['persona'] : [];
            $cuerpo .= '<h2>Lo que saca el parser hoy</h2>'
                . '<div class="scroll"><table><thead><tr><th>Campo</th><th>Valor</th></tr></thead><tbody>'
                . $fila('name', isset($d['name']) ? $d['name'] : null)
                . $fila('nombre', isset($per['nombre']) ? $per['nombre'] : null)
                . $fila('apellido', isset($per['apellido']) ? $per['apellido'] : null)
                . $fila('nacimiento', isset($per['nacimiento']) ? $per['nacimiento'] : null)
                . $fila('nacionalidad', isset($per['nacionalidad']) ? $per['nacionalidad'] : null)
                . $fila('ciudad', isset($per['ciudad']) ? $per['ciudad'] : null)
                . '</tbody></table></div>'
                . '<p class="sub"><b>Ojo:</b> si nacionalidad sale vacía, la persona NO queda sin nacionalidad — '
                . '<code>personas.nacionalidad</code> tiene DEFAULT \'Argentina\' en la base y la rellena sola. '
                . 'Un dato faltante se convierte en un dato falso.</p>'
                . '<h2>Perfil crudo</h2><pre>' . e(json_encode($r['perfil'],
                    JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '</pre>';
        }

        foreach ($r['rutas'] as $ruta => $json) {
            $cuerpo .= '<h2>' . e($ruta) . '</h2><pre>'
                . e($json === null || $json === false
                    ? 'sin respuesta'
                    : json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))
                . '</pre>';
        }

        if (!empty($r['avisos'])) {
            $cuerpo .= '<h2>Avisos</h2><div class="diag">';
            foreach ($r['avisos'] as $a) $cuerpo .= '<div class="warn">• ' . $this->avisoHtml($a) . '</div>';
            $cuerpo .= '</div>';
        }

        return $this->pagina('Diagnóstico de perfiles', $cuerpo);
    }

    /**
     * Explora qué rutas de competencia existen en tmapi. Es el paso previo a
     * decidir si un torneo EN CURSO (Liga Profesional, Conmebol) se puede
     * cargar por fixture en vez de fecha por fecha a mano desde livefutbol.
     *
     *   /admin/import-detalles/competencia?comp_id=ARGC&season=2025&ronda=1
     */
    public function competencia(Request $request)
    {
        set_time_limit(0);

        $compId = trim((string) $request->get('comp_id', ''));
        $season = trim((string) $request->get('season', ''));
        $ronda  = trim((string) $request->get('ronda', ''));
        $clubId = trim((string) $request->get('club_id', ''));

        $cuerpo = '<p class="sub"><a href="' . e(route('import_partidos.index')) . '">← Carga de partidos</a></p>'
            . '<h1>Diagnóstico de competencias</h1>'
            . '<p class="sub">Busca una ruta que devuelva la <b>lista de partidos</b> con su <code>gameId</code>. '
            . 'Es lo único que falta para cargar un torneo en curso: con el gameId, el importador de detalle '
            . 'ya trae alineaciones e incidencias. <b>Cada ruta cuesta 1 crédito.</b><br>'
            . 'Ya sabemos que <code>/games</code>, <code>/matches</code>, <code>matchday</code> y <code>round</code> '
            . 'dan 404, y que <code>/competition/{id}/fixtures?seasonId=</code> <b>ignora la temporada</b>: '
            . 'pedida la 2024 de ARGC devolvió el Clausura 2026 (verificado sep-2026).<br>'
            . '<b>La pregunta abierta es si hay alguna forma de pedir una temporada pasada.</b> El sitio la tiene '
            . '(<code>transfermarkt.es/cd-riestra/spielplan/verein/19775/saison_id/2024</code> lista el Clausura '
            . '2025 entero), así que acá se prueban todas las formas de la ruta del <b>club con temporada</b>, que '
            . 'nunca se probaron. Si alguna contesta la temporada pedida, los partidos viejos se pueden traer solos; '
            . 'si no, hay que cargarlos a mano de a uno.<br>'
            . 'El id de competencia sale de <code>primaryCompetitionId</code> de un club (ej <code>ARGC</code>) '
            . 'o de <code>import_partidos.competencia_external_id</code>. El de club, de <code>equipo_tm</code> '
            . '(Vélez es <code>1029</code>).</p>'
            . '<form method="get" style="margin:12px 0">'
            . '<input name="comp_id" value="' . e($compId) . '" placeholder="comp id, ej ARGC" size="14"> '
            . '<input name="season" value="' . e($season) . '" placeholder="temporada, ej 2025" size="12"> '
            . '<input name="ronda" value="' . e($ronda) . '" placeholder="fecha nº" size="9"> '
            . '<input name="club_id" value="' . e($clubId) . '" placeholder="club TM, ej 1029" size="12"> '
            . '<button>Probar</button></form>';

        if ($compId === '' && $clubId === '') {
            return $this->pagina('Diagnóstico de competencias', $cuerpo
                . '<div class="diag">Pegá un id de competencia y/o uno de club para arrancar.</div>');
        }

        $r = TmDetallePartido::diagnosticarCompetencia($compId ?: '', $season ?: null, $ronda ?: null, $clubId ?: null);

        $vivas = 0;
        foreach ($r['rutas'] as $info) if (!empty($info['ok'])) $vivas++;

        $cuerpo .= '<div class="cards">'
            . $this->card($r['llamadas'], 'rutas probadas')
            . $this->card($vivas, 'con datos', $vivas ? 'ok' : 'err')
            . '</div>';

        $cuerpo .= '<div class="scroll"><table><thead><tr><th>Ruta</th><th>¿Responde?</th>'
            . '<th>Items</th><th>Temporadas TM</th><th>Período</th><th>Rama</th>'
            . '<th>Claves de primer nivel</th></tr></thead><tbody>';
        foreach ($r['rutas'] as $ruta => $info) {
            // Se resalta la que trae la temporada PEDIDA, no la que trae muchos
            // items: una ruta que contesta 240 partidos del año en curso no
            // sirve para un partido viejo, y es exactamente lo que venía
            // pasando sin que se notara.
            $laPedida = $season !== '' && in_array((string) $season, $info['temporadas'], true);

            $cuerpo .= '<tr' . ($laPedida ? ' class="warn"' : '') . '>'
                . '<td><code>' . e($ruta) . '</code></td>'
                . '<td>' . (!empty($info['ok']) ? '<span class="ok">sí</span>' : '<span class="err">no</span>') . '</td>'
                . '<td class="num">' . ((int) $info['items'] ?: '—') . '</td>'
                . '<td class="num">' . ($info['temporadas']
                    ? ($laPedida ? '<b class="ok">' : '<span class="gris">')
                        . e(implode(', ', $info['temporadas']))
                        . ($laPedida ? '</b>' : '</span>')
                    : '—') . '</td>'
                . '<td class="num">' . e($info['periodo'] ?: '—') . '</td>'
                . '<td>' . e($info['rama'] ?: '—') . '</td>'
                . '<td>' . e(implode(', ', $info['claves']) ?: '—') . '</td>'
                . '</tr>';
        }
        $cuerpo .= '</tbody></table></div>'
            . '<p class="sub"><b>La columna que decide es «Temporadas TM».</b> Sirve la ruta que devuelve la '
            . 'temporada que le pediste' . ($season !== '' ? ' (<b>' . e($season) . '</b>)' : '')
            . ', no la que devuelve más items: contestar 240 partidos del año en curso cuando pediste el anterior '
            . 'es contestar que no sabe. La columna <b>Período</b> lo confirma con las fechas reales, y '
            . '<b>Rama</b> dice de qué clave cuelga la lista.</p>';

        foreach ($r['rutas'] as $ruta => $info) {
            if (empty($info['ok'])) continue;
            $txt = json_encode($info['json'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $corte = '';
            if (strlen($txt) > 12000) {
                $txt = substr($txt, 0, 12000);
                $corte = '<p class="sub">(recortado: se muestran los primeros 12 KB)</p>';
            }
            $cuerpo .= '<h2>' . e($ruta) . '</h2><pre>' . e($txt) . '</pre>' . $corte;
        }

        return $this->pagina('Diagnóstico de competencias', $cuerpo);
    }

    // ═══════════════════════════ PLANTILLAS ═══════════════════════════

    /**
     * Completa las plantillas de los partidos que YA tienen la alineación
     * cargada. No toca Transfermarkt: todo sale de `alineacions`.
     *
     * Los partidos que se importaron antes de que el detalle escribiera
     * `plantilla_jugadors` quedaron con la alineación bien pero fuera de la
     * plantilla del torneo, y por eso `/admin/alineaciones` no los deja editar.
     * Esto los repara sin volver a bajar nada.
     */
    /**
     * Completa el marcador de los partidos que quedaron sin resultado, leyendo
     * el fixture que ya está guardado en `import_partidos`. **No gasta ninguna
     * llamada a la API.**
     *
     * Hace falta porque el detalle escribe el marcador recién desde que se
     * agregó `completarMarcador()`: todo lo que se bajó antes quedó sin
     * resultado, y como esos partidos ya tienen la alineación, volver a darles
     * "Bajar" corta antes de tocar nada. Nunca pisa un resultado cargado.
     */
    public function resultados(Request $request)
    {
        set_time_limit(0);

        $tecnicoId = (int) $request->get('tecnico_id', 0);
        $comp      = trim((string) $request->get('comp', ''));
        $ronda     = trim((string) $request->get('ronda', ''));
        $aplicar   = (string) $request->get('aplicar', '0') === '1';

        $q = DB::table('import_partidos')
            ->whereNotNull('partido_id')->whereNotNull('payload')
            ->whereIn('estado', ['aplicado', 'duplicado']);
        if ($tecnicoId) $q->where('tecnico_id', $tecnicoId);
        if ($comp !== '')  $q->where('competencia_external_id', $comp);
        if ($ronda !== '') $q->where('ronda', $ronda);

        $ids = array_values(array_unique(array_map('intval', $q->limit(5000)->pluck('partido_id')->all())));

        $r = TmDetallePartido::marcadoresDesdeStaging($ids, $aplicar);

        $filtros = array_filter(['tecnico_id' => $tecnicoId ?: null, 'comp' => $comp ?: null, 'ronda' => $ronda ?: null]);

        $cuerpo = '<p class="sub"><a href="' . e(route('import_detalles.index', $filtros)) . '">← Detalle de los partidos</a></p>'
            . '<h1>Resultados de lo ya cargado</h1>'
            . '<p class="sub">Los partidos que bajaste antes de que el detalle escribiera el marcador quedaron con las '
            . 'incidencias completas pero <b>sin resultado</b>. Volver a darles "Bajar" no los arregla: como ya tienen '
            . 'alineación, el importador corta antes. Esto les carga el marcador desde el fixture que ya está guardado: '
            . '<b>no gasta ninguna llamada a la API</b> y nunca pisa un resultado que ya esté cargado.</p>';

        $cuerpo .= '<div class="cards">'
            . $this->card(count($ids), 'Partidos mirados')
            . $this->card($r['mirados'], 'Sin resultado', $r['mirados'] ? 'warn' : 'ok')
            . $this->card($r['con_marcador'], 'Con marcador en el fixture', 'ok')
            . $this->card($r['mirados'] - $r['con_marcador'], 'Sin dato', ($r['mirados'] - $r['con_marcador']) ? 'warn' : '')
            . ($aplicar ? $this->card($r['escritos'], 'Cargados', 'ok') : '')
            . '</div>';

        if (!$r['mirados']) {
            $cuerpo .= '<div class="ok-box">No hay ningún partido sin resultado' . ($comp !== '' || $ronda !== '' || $tecnicoId ? ' con este filtro' : '') . '.</div>';
            return $this->pagina('Resultados', $cuerpo);
        }

        if ($aplicar) {
            $cuerpo .= '<div class="ok-box">Listo: ' . (int) $r['escritos'] . ' partido(s) con el resultado cargado.</div>';
        } else {
            $params = $filtros; $params['aplicar'] = 1;
            $cuerpo .= '<p class="acciones"><a class="boton" href="' . e(route('import_detalles.resultados', $params))
                . '">Cargar estos ' . (int) $r['con_marcador'] . ' resultados</a>'
                . ' <span class="sub">recién acá se escribe</span></p>';
        }

        $fechas = $this->mapaFechas(array_map(function ($f) { return $f['partido_id']; }, $r['filas']));

        $cuerpo .= '<div class="scroll"><table><thead><tr>'
            . '<th>Fecha</th><th>Local</th><th>Res.</th><th>Visitante</th><th>Partido</th><th></th><th></th>'
            . '</tr></thead><tbody>';
        foreach ($r['filas'] as $f) {
            $inc = $this->linkIncidencias(isset($fechas[$f['partido_id']]) ? $fechas[$f['partido_id']] : null);
            $cuerpo .= '<tr>'
                . '<td class="num">' . e($f['dia'] ? substr($f['dia'], 0, 10) : '—') . '</td>'
                . '<td>' . e($this->nombreEquipo($f['equipol_id'])) . '</td>'
                . '<td class="num">' . ($f['gl'] === null ? '—' : '<b>' . (int) $f['gl'] . ':' . (int) $f['gv'] . '</b>') . '</td>'
                . '<td>' . e($this->nombreEquipo($f['equipov_id'])) . '</td>'
                . '<td class="num"><span class="id">#' . (int) $f['partido_id'] . '</span></td>'
                . '<td class="sub">' . ($f['motivo'] ? '<span class="warn">' . e($f['motivo']) . '</span>'
                    : ($aplicar ? '<span class="ok">cargado</span>' : 'listo para cargar')) . '</td>'
                . '<td>' . ($inc !== '' ? $inc : '') . '</td>'
                . '</tr>';
        }
        $cuerpo .= '</tbody></table></div>';

        return $this->pagina('Resultados', $cuerpo);
    }

    /** Nombre de un equipo, cacheado: estas tablas repiten los mismos. */
    private function nombreEquipo($id)
    {
        static $cache = [];
        if (!$id) return '?';
        if (!isset($cache[$id])) {
            $e = \App\Equipo::select('nombre')->find($id);
            $cache[$id] = $e ? $e->nombre : ('#' . $id);
        }
        return $cache[$id];
    }

    public function plantillas(Request $request)
    {
        set_time_limit(0);

        $tecnicoId = (int) $request->get('tecnico_id', 0);
        $torneoId  = (int) $request->get('torneo_id', 0);
        $aplicar   = (string) $request->get('aplicar', '0') === '1';

        if ($torneoId) {
            // UN torneo: todos sus partidos, importados o cargados a mano. Es lo
            // que usa el Control de torneos («Juegan y no tienen plantilla»),
            // p. ej. para rearmar una plantilla que se borró por error.
            $ids = DB::table('partidos')
                ->join('fechas', 'fechas.id', '=', 'partidos.fecha_id')
                ->join('grupos', 'grupos.id', '=', 'fechas.grupo_id')
                ->where('grupos.torneo_id', $torneoId)
                ->pluck('partidos.id')->all();
        } else {
            // Sin filtro mira TODOS los importados y carga sus alineaciones en
            // memoria: con la base de hoy (30/11/2026) eso tira 500 por memoria.
            // Usar con tecnico_id o torneo_id.
            $q = DB::table('import_partidos')
                ->whereNotNull('partido_id')->whereIn('estado', ['aplicado', 'duplicado']);
            if ($tecnicoId) $q->where('tecnico_id', $tecnicoId);
            $ids = $q->pluck('partido_id')->all();
        }

        $r = TmDetallePartido::plantillasDesdeAlineaciones($ids, $aplicar);

        $volver = array_filter(['tecnico_id' => $tecnicoId ?: null, 'torneo_id' => $torneoId ?: null]);
        $cuerpo = '<p class="sub"><a href="' . e(route('import_detalles.index', $volver)) . '">← Detalle de los partidos</a></p>'
            . '<h1>Plantillas de lo ya cargado</h1>'
            . '<p class="sub">Los partidos que cargaste antes de que el importador escribiera plantillas quedaron con '
            . 'la alineación completa pero sus jugadores fuera de la <b>plantilla del torneo</b>. Se ven bien en la ficha, '
            . 'pero <code>/admin/alineaciones</code> no los ofrece en los desplegables y no se pueden editar a mano. '
            . 'Esto lo arregla leyendo las alineaciones que ya están en tu base: <b>no gasta ninguna llamada a la API</b>.</p>';

        $cuerpo .= '<div class="cards">'
            . $this->card($r['partidos'], 'Partidos con alineación')
            . $this->card($r['alineaciones'], 'Filas de alineación')
            . $this->card(count($r['faltantes']), 'Fuera de la plantilla', count($r['faltantes']) ? 'warn' : 'ok')
            . $this->card($r['plantillas_nuevas'], 'Plantillas a crear', $r['plantillas_nuevas'] ? 'warn' : '')
            . ($aplicar ? $this->card($r['agregados'], 'Agregados', 'ok') : '')
            . ($aplicar && $r['fallidas'] ? $this->card($r['fallidas'], 'Rechazados', 'err') : '')
            . '</div>';

        if ($aplicar) {
            $cuerpo .= $r['fallidas']
                ? '<div class="err-box">Se agregaron ' . (int) $r['agregados'] . ', pero la base rechazó '
                . (int) $r['fallidas'] . '. Mirá los avisos.</div>'
                : '<div class="ok-box">Listo: ' . (int) $r['agregados'] . ' jugador(es) sumados a su plantilla.</div>';

            if (!empty($r['avisos'])) {
                $cuerpo .= '<h2>Avisos</h2><div class="diag">';
                foreach ($r['avisos'] as $a) $cuerpo .= '<div class="warn">• ' . $this->avisoHtml($a) . '</div>';
                $cuerpo .= '</div>';
            }
            $cuerpo .= '<p class="acciones">'
                . '<a class="boton" href="' . e(route('import_detalles.index', $volver)) . '">Volver a la lista</a>'
                . '<a class="boton-sec" href="' . e(route('import_detalles.plantillas', $volver)) . '">Volver a revisar</a></p>';
            return $this->pagina('Plantillas', $cuerpo);
        }

        if (empty($r['faltantes'])) {
            $cuerpo .= '<div class="ok-box">No falta nadie: todos los jugadores de las alineaciones ya están en la '
                . 'plantilla de su equipo en ese torneo' . ($tecnicoId ? ' (para este DT)' : '') . ($torneoId ? ' (torneo #' . $torneoId . ')' : '') . '.</div>';
            return $this->pagina('Plantillas', $cuerpo);
        }

        $params = $volver;
        $params['aplicar'] = 1;
        $cuerpo .= '<p class="acciones"><a class="boton" href="' . e(route('import_detalles.plantillas', $params))
            . '">Sumarlos a la plantilla (' . count($r['faltantes']) . ')</a>'
            . ' <span class="sub">no se le toca el dorsal a nadie que ya esté cargado</span></p>';

        $cuerpo .= '<div class="scroll"><table><thead><tr><th>Torneo</th><th>Equipo</th><th>Jugador</th>'
            . '<th>Dorsal</th><th>Plantilla</th><th>Partido</th></tr></thead><tbody>';
        $n = 0;
        foreach ($r['faltantes'] as $f) {
            if ($n++ >= 500) break;
            $cuerpo .= '<tr>'
                . '<td>' . e($f['_torneo']) . '</td>'
                . '<td>' . e($f['_equipo']) . '</td>'
                . '<td>' . e($f['_nombre']) . '</td>'
                . '<td class="num">' . e($f['dorsal'] === null || $f['dorsal'] === '' ? '—' : $f['dorsal']) . '</td>'
                . '<td class="num">' . ($f['_plantilla'] ? '<span class="id">#' . (int) $f['_plantilla'] . '</span>' : '<span class="warn">se crea</span>') . '</td>'
                . '<td class="num"><span class="id">#' . (int) $f['partido_id'] . '</span></td>'
                . '</tr>';
        }
        $cuerpo .= '</tbody></table></div>';
        if (count($r['faltantes']) > 500) {
            $cuerpo .= '<p class="sub">Se muestran 500 de ' . count($r['faltantes']) . '. Se aplican todos igual.</p>';
        }

        return $this->pagina('Plantillas', $cuerpo);
    }

    // ═══════════════════════════ MAPEO Y REVISIÓN ═══════════════════════════

    /** Llena jugador_tm con los jugadores que ya tenés y tienen transfermarkt_url. */
    public function sembrar(Request $request)
    {
        set_time_limit(0);
        $r = TmDetallePartido::sembrarDesdeUrls();

        $cuerpo = '<p class="sub"><a href="' . e(route('import_detalles.index')) . '">← Detalle de los partidos</a></p>'
            . '<h1>Siembra de jugador_tm</h1>'
            . '<p class="sub">Se lee el <code>/spieler/NNN</code> de <code>jugadors.transfermarkt_url</code> y se ata cada '
            . 'jugador a su id de Transfermarkt. Es lo que evita que el importador cree de nuevo a alguien que ya tenés.</p>'
            . '<div class="cards">'
            . $this->card($r['creados'], 'Mapeos nuevos', $r['creados'] ? 'ok' : 'gris')
            . $this->card($r['ya_estaban'], 'Ya estaban')
            . $this->card($r['repuntados'], 'Repuntados', $r['repuntados'] ? 'ok' : 'gris')
            . $this->card($r['n_conflictos'], 'Chocan con otra ficha', $r['n_conflictos'] ? 'err' : 'gris')
            . $this->card($r['sin_id'], 'URL sin id', $r['sin_id'] ? 'warn' : 'gris')
            . '</div>'

            . (($r['creados'] === 0 && $r['repuntados'] === 0 && $r['ya_estaban'] > 0 && $r['n_conflictos'] === 0)
                ? '<div class="ok-box"><b>No había nada que sembrar: los ' . $r['ya_estaban'] . ' ya estaban atados.</b><br>'
                . '"Ya estaban" no es un error. El mapeo lo crea también el importador cuando baja una alineación '
                . '(<code>origen=api</code>), así que la siembra sólo tiene trabajo con jugadores nuevos.</div>'
                : '')

            . ($r['repuntados']
                ? '<div class="ok-box">Se repuntaron ' . $r['repuntados'] . ' mapeo(s) que apuntaban a una ficha borrada.</div>'
                : '');

        if ($r['n_conflictos']) {
            $ids = [];
            foreach ($r['conflictos'] as $c) { $ids[] = $c['ficha_url']; $ids[] = $c['ficha_mapeo']; }
            $nombres = [];
            foreach (DB::table('jugadors')
                ->join('personas', 'personas.id', '=', 'jugadors.persona_id')
                ->whereIn('jugadors.id', array_unique($ids))
                ->select('jugadors.id', 'personas.apellido', 'personas.nombre', 'personas.nacimiento')
                ->get() as $p) {
                $nombres[(int) $p->id] = trim($p->apellido . ', ' . $p->nombre)
                    . ($p->nacimiento ? ' (' . substr((string) $p->nacimiento, 0, 4) . ')' : '');
            }

            $cuerpo .= '<h2>Chocan con el mapeo (' . $r['n_conflictos'] . ')</h2>'
                . '<p class="sub">El id de Transfermarkt de la izquierda ya está atado a la ficha de la derecha, que '
                . 'también existe. <b>No se tocó nada</b>: pisar el mapeo dejaría los partidos ya cargados colgados de '
                . 'la ficha equivocada. Si las dos fichas son la misma persona, fusionalas; si no, sacale la URL a la '
                . 'que no corresponde.</p>'
                . '<div class="scroll"><table><thead><tr>'
                . '<th>TM</th><th>La URL la tiene</th><th>El mapeo apunta a</th><th></th></tr></thead><tbody>';
            foreach ($r['conflictos'] as $c) {
                $a = isset($nombres[$c['ficha_url']]) ? $nombres[$c['ficha_url']] : ('ficha ' . $c['ficha_url']);
                $b = isset($nombres[$c['ficha_mapeo']]) ? $nombres[$c['ficha_mapeo']] : ('ficha ' . $c['ficha_mapeo']);
                $cuerpo .= '<tr>'
                    . '<td><a target="_blank" href="https://www.transfermarkt.es/-/profil/spieler/' . e($c['tm']) . '">' . e($c['tm']) . '</a></td>'
                    . '<td>' . e($a) . ' <span class="sub">#' . (int) $c['ficha_url'] . '</span></td>'
                    . '<td>' . e($b) . ' <span class="sub">#' . (int) $c['ficha_mapeo'] . '</span></td>'
                    . '<td><a href="' . e(route('jugadores.edit', $c['ficha_url'])) . '">Editar la de la URL</a>'
                    . ' · <a href="' . e(route('jugadores.edit', $c['ficha_mapeo'])) . '">Editar la del mapeo</a></td>'
                    . '</tr>';
            }
            $cuerpo .= '</tbody></table></div>';
            if ($r['n_conflictos'] > count($r['conflictos'])) {
                $cuerpo .= '<p class="sub">Se muestran los primeros ' . count($r['conflictos']) . '.</p>';
            }
        }

        $cuerpo .= '<p class="acciones"><a class="boton" href="' . e(route('import_detalles.index')) . '">Volver</a></p>';

        return $this->pagina('Siembra de jugador_tm', $cuerpo);
    }

    /** Jugadores que creó el importador y todavía no repasó nadie. */
    public function revisar(Request $request)
    {
        if ($request->filled('ok')) {
            DB::table('jugador_tm')->where('id', (int) $request->get('ok'))->update(['revisar' => 0, 'updated_at' => now()]);
            return redirect()->route('import_detalles.revisar');
        }
        if ($request->filled('ok_arb')) {
            DB::table('arbitro_tm')->where('id', (int) $request->get('ok_arb'))->update(['revisar' => 0, 'updated_at' => now()]);
            return redirect()->route('import_detalles.revisar');
        }
        if ((string) $request->get('todos', '0') === '1') {
            DB::table('jugador_tm')->where('revisar', 1)->update(['revisar' => 0, 'updated_at' => now()]);
            DB::table('arbitro_tm')->where('revisar', 1)->update(['revisar' => 0, 'updated_at' => now()]);
            return redirect()->route('import_detalles.revisar');
        }

        // "Está mal": el apareo de TM con un árbitro nuestro no es esa persona.
        // Se corta el puente en `arbitro_tm` y nada más: el árbitro de la base
        // casi siempre es alguien real y bien cargado —el error es haberlo
        // atado a otro id de Transfermarkt—, así que borrarlo sería peor.
        // Los partidos que ya se cargaron con el árbitro equivocado se
        // arreglan con "Rehacer": ese borra los árbitros del partido y los
        // vuelve a escribir, y esta vez el id de TM ya no está atado a nadie,
        // con lo cual se crea el árbitro que corresponde.
        if ($request->filled('mal_arb')) {
            $fila = DB::table('arbitro_tm')->where('id', (int) $request->get('mal_arb'))->first();
            if (!$fila) return redirect()->route('import_detalles.revisar');

            $nombre = DB::table('arbitros')
                ->join('personas', 'personas.id', '=', 'arbitros.persona_id')
                ->where('arbitros.id', $fila->arbitro_id)->value('personas.name');

            $partidos = DB::table('partido_arbitros')
                ->join('partidos', 'partidos.id', '=', 'partido_arbitros.partido_id')
                ->where('partido_arbitros.arbitro_id', (int) $fila->arbitro_id)
                ->select('partidos.id', 'partidos.dia', 'partido_arbitros.tipo')
                ->orderBy('partidos.dia', 'desc')->limit(100)->get();

            DB::table('arbitro_tm')->where('id', (int) $fila->id)->delete();

            $cuerpo = '<p class="sub"><a href="' . e(route('import_detalles.revisar')) . '">← Jugadores y árbitros por revisar</a></p>'
                . '<h1>Apareo deshecho</h1>'
                . '<div class="ok-box">El árbitro de Transfermarkt <b>' . e($fila->tm_referee_id) . '</b>'
                . (isset($fila->nombre_tm) && $fila->nombre_tm !== '' ? ' (' . e($fila->nombre_tm) . ')' : '')
                . ' ya no está atado a <b>' . e($nombre ?: ('#' . $fila->arbitro_id)) . '</b>. '
                . 'Al árbitro de la base no lo toqué.</div>'
                . '<p class="sub">Ahora hay que rehacer los partidos donde se haya cargado mal. '
                . '<b>Rehacer</b> borra los árbitros del partido y los vuelve a bajar: como el id de TM ya no apunta '
                . 'a nadie, esta vez se va a crear el árbitro que corresponde. Ojo que gasta llamadas a la API.</p>';

            if ($partidos->isEmpty()) {
                $cuerpo .= '<div class="ok-box">Ese árbitro no figura en ningún partido: no hay nada que rehacer.</div>';
            } else {
                $cuerpo .= '<p class="sub">Estos son <b>todos</b> los partidos donde figura ' . e($nombre ?: 'ese árbitro')
                    . ' — no todos vienen del importador. Rehacé sólo los que sepas que cargó él.</p>'
                    . '<div class="scroll"><table><thead><tr><th>Partido</th><th>Día</th><th>Rol</th><th></th></tr></thead><tbody>';
                foreach ($partidos as $p) {
                    $cuerpo .= '<tr>'
                        . '<td class="num">#' . (int) $p->id . '</td>'
                        . '<td class="num">' . e(substr((string) $p->dia, 0, 10)) . '</td>'
                        . '<td>' . e($p->tipo) . '</td>'
                        . '<td><a class="err" href="' . e(route('import_detalles.bajar',
                            ['partido_id' => (int) $p->id, 'forzar' => 1])) . '">Rehacer</a></td>'
                        . '</tr>';
                }
                $cuerpo .= '</tbody></table></div>';
            }

            $cuerpo .= '<p class="acciones"><a class="boton" href="' . e(route('import_detalles.revisar')) . '">Volver</a></p>';
            return $this->pagina('Apareo deshecho', $cuerpo);
        }

        $arbitros = DB::table('arbitro_tm')
            ->join('arbitros', 'arbitros.id', '=', 'arbitro_tm.arbitro_id')
            ->join('personas', 'personas.id', '=', 'arbitros.persona_id')
            ->where('arbitro_tm.revisar', 1)
            ->select('arbitro_tm.id', 'arbitro_tm.tm_referee_id', 'arbitro_tm.arbitro_id', 'arbitro_tm.created_at',
                'arbitro_tm.nombre_tm',
                'personas.name', 'personas.nombre', 'personas.apellido', 'personas.nacimiento', 'personas.nacionalidad')
            ->orderBy('arbitro_tm.created_at', 'desc')->limit(200)->get();

        $filas = DB::table('jugador_tm')
            ->join('jugadors', 'jugadors.id', '=', 'jugador_tm.jugador_id')
            ->join('personas', 'personas.id', '=', 'jugadors.persona_id')
            ->where('jugador_tm.revisar', 1)
            ->select('jugador_tm.id', 'jugador_tm.tm_player_id', 'jugador_tm.jugador_id', 'jugador_tm.created_at',
                'personas.name', 'personas.nombre', 'personas.apellido', 'personas.nacimiento',
                'personas.ciudad', 'personas.nacionalidad', 'jugadors.tipoJugador')
            ->orderBy('jugador_tm.created_at', 'desc')
            ->limit(500)->get();

        $cuerpo = '<p class="sub"><a href="' . e(route('import_detalles.index')) . '">← Detalle de los partidos</a></p>'
            . '<h1>Jugadores creados por el importador</h1>'
            . '<p class="sub">Se dieron de alta solos al cargar una alineación. Repasá que el nombre, la fecha de '
            . 'nacimiento y la nacionalidad estén bien, y marcalos como vistos.</p>';

        if ($filas->isEmpty() && $arbitros->isEmpty()) {
            $cuerpo .= '<div class="ok-box">No queda ninguno por revisar.</div>';
            return $this->pagina('Jugadores por revisar', $cuerpo);
        }

        if (!$arbitros->isEmpty()) {
            $cuerpo .= '<h2>Árbitros</h2>'
                . '<p class="sub">Compará las dos columnas de nombre: <b>en Transfermarkt</b> es lo que dice la fuente '
                . 'y <b>en la base</b> es a quién quedó atado. Si no son la misma persona, <b>Está mal</b> corta el apareo.</p>'
                . '<div class="scroll"><table><thead><tr>'
                . '<th>Alta</th><th>En Transfermarkt</th><th>En la base</th><th>Apellido, nombre</th><th>Nacimiento</th>'
                . '<th>Nacionalidad</th><th>TM</th><th></th></tr></thead><tbody>';
            foreach ($arbitros as $a) {
                $distinto = $this->apellidoDistinto(isset($a->nombre_tm) ? $a->nombre_tm : '', $a->apellido);
                $cuerpo .= '<tr>'
                    . '<td class="num">' . e(substr((string) $a->created_at, 0, 10)) . '</td>'
                    . '<td>' . e((isset($a->nombre_tm) && $a->nombre_tm !== '') ? $a->nombre_tm : '—') . '</td>'
                    . '<td>' . e($a->name) . ($distinto ? ' <span class="err">¿otro apellido?</span>' : '') . '</td>'
                    . '<td>' . e($a->apellido . ', ' . $a->nombre) . '</td>'
                    . '<td class="num">' . e($a->nacimiento ?: '—') . '</td>'
                    . '<td>' . e($a->nacionalidad ?: '—') . '</td>'
                    . '<td><a target="_blank" href="https://www.transfermarkt.es/-/profil/schiedsrichter/' . e($a->tm_referee_id) . '">' . e($a->tm_referee_id) . '</a></td>'
                    . '<td><a href="' . e(route('arbitros.edit', $a->arbitro_id)) . '">Editar</a>'
                    . ' · <a href="' . e(route('import_detalles.arbitro', ['tm_id' => $a->tm_referee_id, 'tipo' => 'arbitro'])) . '">Diagnóstico</a>'
                    . ' · <a href="' . e(route('import_detalles.revisar', ['ok_arb' => $a->id])) . '">Visto</a>'
                    . ' · <a class="err" href="' . e(route('import_detalles.revisar', ['mal_arb' => $a->id]))
                    . '" title="No es esa persona: corta el apareo con Transfermarkt">Está mal</a></td>'
                    . '</tr>';
            }
            $cuerpo .= '</tbody></table></div><h2>Jugadores</h2>';
        }

        if ($filas->isEmpty()) {
            return $this->pagina('Jugadores por revisar', $cuerpo . '<p class="sub">No queda ningún jugador por revisar.</p>');
        }

        $cuerpo .= '<p class="acciones"><a class="boton-sec" href="' . e(route('import_detalles.revisar', ['todos' => 1]))
            . '">Marcar todos como vistos (' . count($filas) . ')</a></p>'
            . '<div class="scroll"><table><thead><tr>'
            . '<th>Alta</th><th>Nombre</th><th>Apellido, nombre</th><th>Nacimiento</th><th>Ciudad</th>'
            . '<th>Nacionalidad</th><th>Puesto</th><th>TM</th><th></th></tr></thead><tbody>';

        foreach ($filas as $f) {
            $falta = (!$f->nacimiento ? ' <span class="err">sin fecha</span>' : '')
                . (!$f->nacionalidad ? ' <span class="err">sin país</span>' : '');
            $cuerpo .= '<tr>'
                . '<td class="num">' . e(substr((string) $f->created_at, 0, 10)) . '</td>'
                . '<td>' . e($f->name) . '</td>'
                . '<td>' . e($f->apellido . ', ' . $f->nombre) . $falta . '</td>'
                . '<td class="num">' . e($f->nacimiento ?: '—') . '</td>'
                . '<td>' . e($f->ciudad ?: '—') . '</td>'
                . '<td>' . e($f->nacionalidad ?: '—') . '</td>'
                . '<td>' . e($f->tipoJugador ?: '—') . '</td>'
                . '<td><a target="_blank" href="https://www.transfermarkt.es/-/profil/spieler/' . e($f->tm_player_id) . '">' . e($f->tm_player_id) . '</a></td>'
                . '<td><a href="' . e(route('jugadores.edit', $f->jugador_id)) . '">Editar</a>'
                . ' · <a href="' . e(route('import_detalles.arbitro', ['tm_id' => $f->tm_player_id, 'tipo' => 'jugador'])) . '">Diagnóstico</a>'
                . ' · <a href="' . e(route('import_detalles.revisar', ['ok' => $f->id])) . '">Visto</a></td>'
                . '</tr>';
        }
        $cuerpo .= '</tbody></table></div>';

        return $this->pagina('Jugadores por revisar', $cuerpo);
    }

    // ═══════════════════════════ AUXILIARES ═══════════════════════════

    /**
     * Los avisos se escapan siempre (traen datos crudos de Transfermarkt).
     * Después de escapar, los tokens [[plantilla:N]] se convierten en un link
     * a la edición de esa plantilla, para poder arreglar el dorsal de una.
     */
    private function avisoHtml($texto)
    {
        $html = e($texto);
        $html = preg_replace_callback('/\[\[plantilla:(\d+)\]\]/', function ($m) {
            return '<a href="' . e(route('plantillas.edit', (int) $m[1])) . '" target="_blank">abrir la plantilla ↗</a>';
        }, $html);
        // Dos fichas con el mismo nombre peleándose un dorsal: eso se arregla
        // fusionando, no en la plantilla.
        return str_replace('[[repetidos]]',
            '<a href="' . e(route('jugadores.verificarPersonas')) . '" target="_blank">verificar personas ↗</a>',
            $html);
    }

    /**
     * partido_id => fecha_id, para linkear a "Datos complementarios"
     * (`fechas.show`): la pantalla desde donde se editan alineaciones, goles,
     * tarjetas, jueces, sustituciones y penales de cada partido.
     */
    private function mapaFechas(array $partidoIds)
    {
        $mapa = [];
        $ids = array_values(array_unique(array_filter(array_map('intval', $partidoIds))));
        foreach (array_chunk($ids, 500) as $trozo) {
            foreach (DB::table('partidos')->whereIn('id', $trozo)->select('id', 'fecha_id')->get() as $p) {
                $mapa[(int) $p->id] = (int) $p->fecha_id;
            }
        }
        return $mapa;
    }

    /**
     * Las filas de `incidencias` de este partido: quitas o sumas de puntos con
     * observaciones (`IncidenciaController`), que se cargan **a mano** y que el
     * importador no toca nunca — rehacer el detalle no las borra.
     *
     * Son dos consultas por página y ninguna llamada a la API.
     */
    private function bloqueIncidenciasPartido($partidoId)
    {
        $partidoId = (int) $partidoId;
        if (!$partidoId) return '';

        $filas = DB::table('incidencias')
            ->leftJoin('equipos', 'equipos.id', '=', 'incidencias.equipo_id')
            ->where('incidencias.partido_id', $partidoId)
            ->select('incidencias.id', 'incidencias.puntos', 'incidencias.observaciones',
                'incidencias.tipo', 'incidencias.torneo_id', 'equipos.nombre AS equipo')
            ->orderBy('incidencias.id')
            ->get();

        // El torneo sale del partido (partidos → fechas → grupos), no de la
        // incidencia: hace falta también cuando NO hay ninguna, que es
        // justamente el caso en que se quiere cargar la primera. El
        // formulario lo pide sí o sí: `incidencias.create` sin `torneoId`
        // muere en el findOrFail.
        $torneoId = (int) DB::table('partidos')
            ->join('fechas', 'fechas.id', '=', 'partidos.fecha_id')
            ->join('grupos', 'grupos.id', '=', 'fechas.grupo_id')
            ->where('partidos.id', $partidoId)
            ->value('grupos.torneo_id');

        if (!$torneoId && $filas->count()) $torneoId = (int) $filas->first()->torneo_id;

        $links = '';
        if ($torneoId) {
            $links = ' <a class="boton-sec" href="' . e(route('incidencias.create',
                    ['torneoId' => $torneoId, 'partidoId' => $partidoId]))
                . '" target="_blank">Nueva incidencia →</a>'
                . ' <a class="boton-sec" href="' . e(route('incidencias.index', ['torneoId' => $torneoId]))
                . '" target="_blank">Las del torneo →</a>';
        }

        if ($filas->isEmpty()) {
            return '<h2>Incidencias</h2>'
                . '<p class="sub">Este partido <b>no tiene ninguna incidencia cargada</b> '
                . '(quitas o sumas de puntos).' . $links . '</p>';
        }

        $out = '<h2>Incidencias <span class="sub">(' . $filas->count() . ')</span></h2>'
            . '<p class="sub">Se cargan a mano y el importador no las toca: rehacer el detalle '
            . 'no las borra.' . $links . '</p>'
            . '<div class="scroll"><table><thead><tr><th>Tipo</th><th>Equipo</th><th>Puntos</th>'
            . '<th>Observaciones</th><th></th></tr></thead><tbody>';
        $etiquetas = \App\Incidencia::etiquetas();

        foreach ($filas as $f) {
            $obs = trim((string) $f->observaciones);
            $out .= '<tr>'
                . '<td>' . e($f->tipo ? ($etiquetas[$f->tipo] ?? $f->tipo) : 'Sin clasificar') . '</td>'
                . '<td>' . e($f->equipo !== null && $f->equipo !== '' ? $f->equipo : '—') . '</td>'
                . '<td class="num">' . e((string) $f->puntos) . '</td>'
                // La observación es texto libre y puede ser un párrafo: es la
                // única celda de estas pantallas que puede cortar renglón.
                . '<td style="white-space:normal">' . e($obs !== '' ? $obs : '—') . '</td>'
                . '<td><a href="' . e(route('incidencias.edit', (int) $f->id))
                . '" target="_blank">Editar</a></td>'
                . '</tr>';
        }

        return $out . '</tbody></table></div>';
    }

    /** Link a las incidencias del partido. Vacío si no sabemos la fecha. */
    /**
     * El renglón «Los clubes no coinciden» con un #0 del lado «Base» no es un
     * mapeo mal aprendido: es un partido cargado sin equipo. Sin este link el
     * cartel es un callejón sin salida, porque la pantalla de clubes de TM no
     * puede arreglarlo.
     */
    private function linkEquipoVacio($partidoId)
    {
        $p = DB::table('partidos')->where('id', (int) $partidoId)
            ->select('equipol_id', 'equipov_id')->first();
        if (!$p) return '';
        if ($this->existeEquipo($p->equipol_id) && $this->existeEquipo($p->equipov_id)) return '';

        return ' <span class="sub">· <a href="' . e(route('import_detalles.equipos_vacios'))
            . '"><b>este partido está cargado sin un equipo: completalo acá</b></a></span>';
    }

    private function linkIncidencias($fechaId, $texto = 'Incidencias')
    {
        if (!$fechaId) return '';
        return '<a href="' . e(route('fechas.show', (int) $fechaId)) . '" target="_blank">' . e($texto) . '</a>';
    }

    private function tecnicosConPartidos()
    {
        return DB::table('import_partidos')
            ->join('tecnicos', 'tecnicos.id', '=', 'import_partidos.tecnico_id')
            ->join('personas', 'personas.id', '=', 'tecnicos.persona_id')
            ->where('import_partidos.estado', 'aplicado')
            ->whereNotNull('import_partidos.partido_id')
            ->select('tecnicos.id', 'personas.name AS nombre', DB::raw('COUNT(*) AS n'))
            ->groupBy('tecnicos.id', 'personas.name')
            ->orderBy('personas.name')
            ->get();
    }

    /** Tabla genérica del plan: columnas => títulos. */
    private function bloque($titulo, array $filas, array $columnas)
    {
        if (empty($filas)) {
            return '<h2>' . e($titulo) . '</h2><p class="sub">Nada.</p>';
        }
        $out = '<h2>' . e($titulo) . ' <span class="sub">(' . count($filas) . ')</span></h2>'
            . '<div class="scroll"><table><thead><tr>';
        foreach ($columnas as $t) $out .= '<th>' . e($t) . '</th>';
        $out .= '</tr></thead><tbody>';
        foreach ($filas as $f) {
            $clase = !empty($f['_dudoso']) ? ' class="warn"' : '';
            $out .= '<tr' . $clase . '>';
            foreach ($columnas as $k => $t) {
                $v = isset($f[$k]) ? $f[$k] : null;
                $num = in_array($k, ['minuto', '_min', 'orden', 'dorsal'], true) ? ' class="num"' : '';
                $out .= '<td' . $num . '>' . e($v === null || $v === '' ? '—' : (string) $v) . '</td>';
            }
            $out .= '</tr>';
        }
        return $out . '</tbody></table></div>';
    }

    /**
     * ¿El apellido que tenemos en la base no aparece en el nombre que mandó
     * Transfermarkt? Es la señal de un apareo equivocado: dos personas que
     * comparten los nombres de pila (Juan Pablo Belatti y Juan Pablo González)
     * y nada más. Sólo pinta la fila; no decide nada.
     */
    private function apellidoDistinto($nombreTm, $apellidoBase)
    {
        $limpiar = function ($t) {
            $t = mb_strtolower(trim((string) $t), 'UTF-8');
            $t = strtr($t, ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ü'=>'u','ñ'=>'n',
                'à'=>'a','è'=>'e','ì'=>'i','ò'=>'o','ù'=>'u','ç'=>'c']);
            return preg_replace('/[^a-z0-9 ]+/u', ' ', $t);
        };

        $tm  = $limpiar($nombreTm);
        $ape = $limpiar($apellidoBase);
        if (trim($tm) === '' || trim($ape) === '') return false;

        foreach (preg_split('/\s+/', trim($ape)) as $t) {
            if (mb_strlen($t) < 3) continue;
            if (mb_strpos($tm, $t) !== false) return false;   // algo del apellido está: bien
        }
        return true;
    }

    /**
     * Mapeos con Transfermarkt que apuntan a una ficha que ya no existe.
     *
     * `jugador_tm` y `arbitro_tm` no tienen foreign key contra `jugadors` /
     * `arbitros`. Hasta ago-2026 ni la fusión de personas ni el borrado de
     * huérfanas las repuntaban, así que unificar dos fichas dejaba el mapeo
     * apuntando a la que se borró. Después, en el próximo partido de ese
     * jugador, el importador escribía ese id fantasma: MySQL lo rechazaba con
     * un 1452 —pero recién después de haberle sacado el dorsal al jugador de
     * verdad, que es lo que pasó con el 16 de Atenas de San Carlos—.
     *
     * Las dos puntas ya están tapadas (el importador ignora los mapeos muertos,
     * y la fusión y el borrado los repuntan o los borran). Esto es para los que
     * quedaron de antes: **un arreglo nuevo no repara lo viejo**.
     *
     * Borrarlos no pierde nada y NO gasta llamadas a la API: la próxima vez que
     * ese jugador aparezca en un partido, el importador lo aparea de nuevo por
     * apellido + fecha de nacimiento y vuelve a atar la fila, esta vez a la
     * ficha que sobrevivió.
     */

    /**
     * Qué club de Transfermarkt está atado a qué equipo tuyo.
     *
     * Existe por un caso concreto: el calendario de la Libertadores decía «no
     * está en tu base» de un Vélez–Fortaleza que SÍ estaba cargado, y no había
     * ninguna forma de mirar `equipo_tm` desde la aplicación. Un mapeo no se
     * puede confiar a la memoria: hay dos Fortaleza, dos Nacional, dos
     * Independiente, y el que está mal no avisa — simplemente deja de aparear.
     *
     * Se puede entrar por tres lados: por un nombre, por el id de TM, o por un
     * partido tuyo, que es el que contesta «¿por qué este partido no aparea?».
     */
    /** El <option> de todos tus equipos, para los selects de atado. */
    private function opcionesEquipos()
    {
        $out = '<option value=""></option>';
        foreach (\App\Equipo::select('id', 'nombre', 'pais')->orderBy('nombre')->get() as $eq) {
            $out .= '<option value="' . (int) $eq->id . '">' . e((string) $eq->nombre)
                . ($eq->pais ? ' (' . e((string) $eq->pais) . ')' : '') . '</option>';
        }
        return $out;
    }

    public function clubesTm(Request $request)
    {
        $buscar    = trim((string) $request->get('buscar', ''));
        $partidoId = (int) $request->get('partido_id', 0);
        $mapTm     = trim((string) $request->get('map_tm', ''));
        $mapEquipo = (int) $request->get('map_equipo', 0);
        $mapNombre = trim((string) $request->get('map_nombre', ''));

        $cuerpo = '<p class="sub"><a href="' . e(route('import_detalles.index')) . '">← Detalle de los partidos</a></p>'
            . '<h1>Clubes de Transfermarkt atados a equipos tuyos</h1>'
            . '<p class="sub">Es el contenido de <code>equipo_tm</code>, que es lo que decide si una fila del '
            . 'calendario de TM encuentra tu partido. Cuando el calendario dice <b>«no está en tu base»</b> de un '
            . 'partido que vos sabés que está, casi siempre el problema es acá: un club atado al equipo '
            . 'equivocado, o no atado a ninguno.</p>'
            . '<form method="get" class="acciones">'
            . '<input type="text" name="buscar" value="' . e($buscar) . '" size="24" '
            . 'placeholder="nombre o id de TM, ej Fortaleza"> '
            . '<input type="text" name="partido_id" value="' . ($partidoId ?: '') . '" size="8" '
            . 'placeholder="o partido #"> '
            . '<button class="boton" type="submit">Ver</button> '
            . '<span class="sub">no gasta ninguna llamada: es todo de tu base</span></form>'
            // El otro arreglo posible, que desde acá no se ve: cuando el club
            // está bien atado pero el equipo tuyo está partido en dos.
            . '<p class="sub">Si el problema es al revés —un club tuyo quedó <b>partido en dos equipos</b> porque '
            . 'Transfermarkt le renombró el verein (Cortuluá / Internacional de Palmira)— el mapeo no se puede '
            . 'arreglar: <code>tm_club_id</code> es único. Eso se resuelve '
            . '<a href="' . e(route('import_detalles.fusionar_equipos')) . '"><b>unificando los dos equipos</b></a>.</p>';

        // ── Guardar un remapeo ──────────────────────────────────────────────
        if ($mapTm !== '' && $mapEquipo) {
            (new \App\Services\MapeoClubesTm)->guardar($mapTm, $mapEquipo, $mapNombre, 'manual');
            $cuerpo .= '<div class="ok-box">Club de TM <code>' . e($mapTm) . '</code> atado a '
                . e((string) $this->nombreEquipo($mapEquipo)) . ' <span class="sub">#' . $mapEquipo . '</span>. '
                . 'Volvé a leer el calendario y el partido debería aparear.</div>';
        }

        // El <select> de equipos se usa en varios bloques de abajo: se arma una
        // sola vez. Antes vivía adentro del bloque de búsqueda, y por eso atar
        // un club sólo se podía desde ahí.
        $opcionesEquipos = $this->opcionesEquipos();

        // ── Atar un club a mano, exista o no la fila ─────────────────────────
        // ESTE ES EL CASO QUE FALTABA. La búsqueda de más abajo sólo encuentra
        // clubes que YA están en `equipo_tm`, y el bloque del partido no tenía
        // ningún botón: si el club se venía resolviendo por NOMBRE —que no
        // escribe en `equipo_tm`— o estaba atado con otro `nombre_tm`, la
        // pantalla te mostraba el problema y no te dejaba tocarlo.
        $cuerpo .= '<details' . ($buscar === '' && !$partidoId ? '' : ' open') . '>'
            . '<summary>Atar un club de Transfermarkt a mano</summary>'
            . '<div class="diag" style="margin-top:8px">'
            . '<p class="sub">Sirve aunque el club <b>no aparezca en ninguna búsqueda</b>: si TM lo venía '
            . 'resolviendo por nombre no hay fila en <code>equipo_tm</code> que encontrar. El id está en la URL '
            . 'del club: <code>/startseite/verein/<b>1234</b></code>. Atar por id le gana al nombre para siempre, '
            . 'y si ya existía la fila la pisa.</p>'
            . '<form method="get" class="acciones">'
            . ($partidoId ? '<input type="hidden" name="partido_id" value="' . $partidoId . '">' : '')
            . ($buscar !== '' ? '<input type="hidden" name="buscar" value="' . e($buscar) . '">' : '')
            . '<input type="text" name="map_tm" size="10" placeholder="id de TM" required> '
            . '<input type="text" name="map_nombre" size="22" placeholder="nombre en TM (opcional)"> '
            . '<select name="map_equipo" class="s2" data-placeholder="equipo tuyo…" required>'
            . $opcionesEquipos . '</select> '
            . '<button class="boton">Atar</button>'
            . '</form></div></details>';

        // ── Por un partido tuyo: «¿por qué éste no aparea?» ─────────────────
        if ($partidoId) {
            $p = DB::table('partidos')->where('id', $partidoId)->first();

            if (!$p) {
                $cuerpo .= '<div class="err-box">No existe el partido #' . $partidoId . '.</div>';
            } else {
                $cuerpo .= '<h2>Partido #' . $partidoId . '</h2>'
                    . '<p class="sub">' . e((string) $this->nombreEquipo($p->equipol_id)) . ' vs '
                    . e((string) $this->nombreEquipo($p->equipov_id)) . ' · '
                    . e(substr((string) $p->dia, 0, 10)) . '</p>'
                    . '<p class="sub">Para que el calendario de Transfermarkt encuentre este partido, los dos '
                    . 'clubes de TM tienen que estar atados <b>a estos dos equipos</b>. Si en TM el partido lo '
                    . 'juegan otros ids, no hay apareo posible por más que el partido exista.</p>'
                    . '<div class="scroll"><table><thead><tr><th>Equipo tuyo</th><th>Clubes de TM que lo apuntan</th>'
                    . '</tr></thead><tbody>';

                foreach ([$p->equipol_id, $p->equipov_id] as $eqId) {
                    $ates = DB::table('equipo_tm')->where('equipo_id', (int) $eqId)
                        ->get(['tm_club_id', 'nombre_tm', 'origen']);

                    $celda = count($ates) ? '' : '<span class="err">ninguno — este equipo no está atado a '
                        . 'ningún club de Transfermarkt, así que ningún calendario lo va a encontrar</span>';

                    foreach ($ates as $a) {
                        $celda .= ($celda !== '' ? '<br>' : '')
                            . '<a target="_blank" rel="noopener" href="'
                            . e('https://www.transfermarkt.es/-/startseite/verein/' . rawurlencode((string) $a->tm_club_id))
                            . '">' . e((string) $a->tm_club_id) . '</a> · ' . e((string) $a->nombre_tm)
                            . ' <span class="sub">(' . e((string) $a->origen) . ')</span>';
                    }

                    // Poder atar DESDE ACÁ es el punto: éste es el bloque al que
                    // llegás cuando el detalle te dice que los clubes no
                    // coinciden, y era el único que no dejaba hacer nada.
                    $celda .= '<div style="margin-top:6px"><form method="get" class="acciones">'
                        . '<input type="hidden" name="partido_id" value="' . $partidoId . '">'
                        . '<input type="hidden" name="map_equipo" value="' . (int) $eqId . '">'
                        . '<input type="text" name="map_tm" size="10" placeholder="id de TM" required> '
                        . '<input type="text" name="map_nombre" size="18" placeholder="nombre en TM"> '
                        . '<button>Atar a este equipo</button></form></div>';

                    $cuerpo .= '<tr><td>' . e((string) $this->nombreEquipo($eqId))
                        . ' <span class="sub">#' . (int) $eqId . '</span></td>'
                        . '<td>' . $celda . '</td></tr>';
                }

                $cuerpo .= '</tbody></table></div>';
            }
        }

        // ── Por nombre o por id de TM ───────────────────────────────────────
        if ($buscar !== '') {
            $opciones = $opcionesEquipos;

            $ates = DB::table('equipo_tm')
                ->where(function ($w) use ($buscar) {
                    $w->where('nombre_tm', 'like', '%' . $buscar . '%')
                        ->orWhere('tm_club_id', $buscar);
                })
                ->orderBy('nombre_tm')->get(['tm_club_id', 'nombre_tm', 'equipo_id', 'origen']);

            $cuerpo .= '<h2>Atados que coinciden con «' . e($buscar) . '» <span class="sub">('
                . count($ates) . ')</span></h2>';

            if (!count($ates)) {
                $cuerpo .= '<div class="err-box">Ningún club de Transfermarkt con ese nombre o ese id está '
                    . 'atado. Si el calendario igual no lo marcó como «desconocido», es que lo resolvió '
                    . '<b>por nombre</b>, que anda hasta que aparece un homónimo. '
                    . '<b>Ese es el caso que se arregla atándolo por id</b>: usá «Atar un club de Transfermarkt '
                    . 'a mano», arriba — buscar acá no lo va a encontrar nunca, porque no hay fila.</div>';
            } else {
                $cuerpo .= '<div class="scroll"><table><thead><tr><th>Club en TM</th><th>id TM</th>'
                    . '<th>Apunta a</th><th>Enganche</th><th>Cambiar</th></tr></thead><tbody>';

                foreach ($ates as $a) {
                    $cuerpo .= '<tr><td>' . e((string) $a->nombre_tm) . '</td>'
                        . '<td class="num gris"><a target="_blank" rel="noopener" href="'
                        . e('https://www.transfermarkt.es/-/startseite/verein/' . rawurlencode((string) $a->tm_club_id))
                        . '">' . e((string) $a->tm_club_id) . '</a></td>'
                        . '<td>' . e((string) $this->nombreEquipo($a->equipo_id))
                        . ' <span class="sub">#' . (int) $a->equipo_id . '</span></td>'
                        . '<td class="sub">' . e((string) $a->origen) . '</td>'
                        . '<td><form method="get">'
                        . '<input type="hidden" name="buscar" value="' . e($buscar) . '">'
                        . '<input type="hidden" name="map_tm" value="' . e((string) $a->tm_club_id) . '">'
                        . '<input type="hidden" name="map_nombre" value="' . e((string) $a->nombre_tm) . '">'
                        . '<select name="map_equipo" class="s2" data-placeholder="otro equipo…">' . $opciones
                        . '</select> <button>Cambiar</button></form></td></tr>';
                }

                $cuerpo .= '</tbody></table></div>';
            }
        }

        // ── Equipos tuyos con ese nombre, atados o no ────────────────────────
        // La otra mitad de la pregunta: si el club de TM no aparece atado, hay
        // que saber a qué equipo tuyo habría que atarlo — y si tenés dos con el
        // mismo nombre, que es la trampa que hace fallar el apareo por nombre.
        if ($buscar !== '') {
            $mios = \App\Equipo::where('nombre', 'like', '%' . $buscar . '%')
                ->orderBy('nombre')->get(['id', 'nombre', 'pais']);

            $cuerpo .= '<h2>Equipos tuyos que coinciden <span class="sub">(' . count($mios) . ')</span></h2>';

            if (!count($mios)) {
                $cuerpo .= '<div class="err-box">Ninguno. Si el club juega el torneo y no está en tu base, '
                    . 'los partidos de ese club no se van a poder aparear hasta que lo crees.</div>';
            } else {
                if (count($mios) > 1) {
                    $cuerpo .= '<div class="err-box"><b>Ojo: hay ' . count($mios) . ' equipos tuyos con nombre '
                        . 'parecido.</b> El apareo por nombre se abstiene cuando hay homónimos, así que estos '
                        . 'clubes <b>tienen</b> que estar atados por id de TM o no van a aparear nunca.</div>';
                }

                $cuerpo .= '<div class="scroll"><table><thead><tr><th>Equipo tuyo</th><th>País</th>'
                    . '<th>Clubes de TM atados</th></tr></thead><tbody>';

                foreach ($mios as $eq) {
                    $ids = DB::table('equipo_tm')->where('equipo_id', (int) $eq->id)
                        ->pluck('tm_club_id')->all();

                    $cuerpo .= '<tr><td>' . e((string) $eq->nombre) . ' <span class="sub">#' . (int) $eq->id
                        . '</span></td><td class="sub">' . e((string) $eq->pais) . '</td>'
                        . '<td>' . ($ids ? e(implode(', ', $ids))
                            : '<span class="warn">ninguno</span>') . '</td></tr>';
                }

                $cuerpo .= '</tbody></table></div>';
            }
        }

        if ($buscar === '' && !$partidoId) {
            $total = DB::table('equipo_tm')->count();
            $cuerpo .= '<p class="sub">Hay <b>' . (int) $total . '</b> clubes atados. Buscá uno por nombre, '
                . 'o poné el número de un partido tuyo para ver si sus dos equipos están atados.</p>';
        }

        return $this->pagina('Clubes de Transfermarkt', $cuerpo);
    }

    public function mapeos(Request $request)
    {
        if ((string) $request->get('limpiar', '0') === '1') {
            $borradas = TmDetallePartido::limpiarMapeosRotos();
            return redirect()->route('import_detalles.mapeos')
                ->with('ok_mapeos', $borradas['jugador'] + $borradas['arbitro']);
        }

        $rotos = TmDetallePartido::mapeosRotos();
        $total = count($rotos['jugador']) + count($rotos['arbitro']);

        $cuerpo = '<p class="sub"><a href="' . e(route('import_detalles.index')) . '">← Detalle de los partidos</a></p>'
            . '<h1>Mapeos rotos</h1>'
            . '<p class="sub">¿Mapeos que apuntan a una ficha que existe pero es de OTRO jugador? Ver <a href="' . e(route('import_detalles.mapeos_dudosos')) . '">Mapeos dudosos</a>.</p>'
            . '<p class="sub">Filas de <code>jugador_tm</code> y <code>arbitro_tm</code> que apuntan a una ficha '
            . 'que ya no existe: se la llevó una fusión de personas o el borrado de huérfanas. '
            . 'Borrarlas no pierde nada y no gasta ni una llamada a la API — la próxima vez que ese jugador '
            . 'aparezca en un partido se vuelve a aparear solo, contra la ficha que quedó.</p>';

        if (session('ok_mapeos') !== null) {
            $cuerpo .= '<div class="ok-box">Limpié ' . (int) session('ok_mapeos') . ' fila(s).</div>';
        }

        if (!$total) {
            $cuerpo .= '<div class="ok-box">No hay ninguno: todos los mapeos apuntan a una ficha que existe.</div>';
            return $this->pagina('Mapeos rotos', $cuerpo);
        }

        $cuerpo .= '<p class="acciones"><a class="boton" href="'
            . e(route('import_detalles.mapeos', ['limpiar' => 1])) . '">Limpiar los ' . $total . '</a></p>';

        foreach (['jugador' => ['Jugadores', 'jugador'], 'arbitro' => ['Árbitros', 'árbitro']] as $rol => $textos) {
            if (empty($rotos[$rol])) continue;
            $cuerpo .= '<h2>' . e($textos[0]) . ' (' . count($rotos[$rol]) . ')</h2>'
                . '<table><thead><tr><th>id TM</th><th>nombre que trajo TM</th>'
                . '<th>' . e($textos[1]) . ' que ya no existe</th><th>origen</th><th>atado el</th></tr></thead><tbody>';
            foreach ($rotos[$rol] as $r) {
                $cuerpo .= '<tr>'
                    . '<td>' . e((string) $r->tm_id) . '</td>'
                    . '<td>' . e($r->nombre_tm !== null && $r->nombre_tm !== '' ? $r->nombre_tm : '—') . '</td>'
                    . '<td>#' . (int) $r->ficha_id . '</td>'
                    . '<td>' . e($r->origen !== null ? $r->origen : '—') . '</td>'
                    . '<td>' . e($r->created_at !== null ? substr((string) $r->created_at, 0, 10) : '—') . '</td>'
                    . '</tr>';
            }
            $cuerpo .= '</tbody></table>';
        }

        return $this->pagina('Mapeos rotos', $cuerpo);
    }

    /**
     * Mapeos de jugadores atados sólo por el nombre de pila (oct-2026). Ver
     * TmDetallePartido::candidatosMapeoDudoso() para el porqué.
     *
     * Sin `verificar`: muestra lo último verificado (guardado un día en cache)
     * y no gasta nada. Con `verificar=1`: baja los perfiles de TM de a 50 y
     * vuelve a calcular.
     */
    public function mapeosDudosos(Request $request)
    {
        $llave = 'import_detalles.mapeos_dudosos';
        $volver = '<p class="sub"><a href="' . e(route('import_detalles.mapeos')) . '">← Mapeos rotos</a>'
            . ' · <a href="' . e(route('import_detalles.index')) . '">Detalle de los partidos</a></p>';

        if ((string) $request->get('verificar', '0') === '1') {
            set_time_limit(0);
            $tm = new TmDetallePartido();
            $informe = ['llamadas' => 0];
            $filas = TmDetallePartido::candidatosMapeoDudoso();
            $res = $tm->verificarMapeosDudosos($filas, $informe);
            \Illuminate\Support\Facades\Cache::put($llave, [
                'cuando' => now()->format('d/m/Y H:i'), 'llamadas' => $informe['llamadas'], 'filas' => $res,
            ], 86400);
            return redirect()->route('import_detalles.mapeos_dudosos');
        }

        $candidatos = count(TmDetallePartido::candidatosMapeoDudoso());
        $guardado = \Illuminate\Support\Facades\Cache::get($llave);

        $cuerpo = $volver
            . '<h1>Mapeos dudosos de jugadores</h1>'
            . '<p class="sub">Hasta octubre de 2026 el importador unía a un jugador de TM con una ficha de la base '
            . 'si nacieron el mismo día y compartían dos palabras del nombre, <b>aunque las dos fueran el nombre de '
            . 'pila</b>. Así Jesse González («José Luis González Gudina») quedó atado a José Gayà («José Luis Gayà '
            . 'Peña») y los partidos del arquero de Dallas se le cargaron a Gayà. El criterio ya está corregido; '
            . 'esta pantalla busca los mapeos que se hicieron antes.</p>'
            . '<p class="sub">Hay <b>' . $candidatos . '</b> mapeos automáticos donde el apellido que muestra TM no '
            . 'aparece en la ficha (filtro grueso, sin llamadas). Verificarlos baja el perfil de TM de cada uno: '
            . '<b>' . (int) ceil($candidatos / 50) . '</b> llamada(s) a la API.</p>'
            . '<p class="acciones"><a class="boton" href="' . e(route('import_detalles.mapeos_dudosos', ['verificar' => 1]))
            . '">Verificar contra TM</a></p>';

        if (session('ok_desatar')) {
            $cuerpo .= '<div class="ok-box">' . session('ok_desatar') . '</div>';
        }
        $cuerpo .= $this->seccionSeparados();
        $cuerpo .= $this->seccionFichasConVariosTm();

        if (!$guardado) {
            $cuerpo .= '<p class="sub">Todavía no se verificó nada (o pasó más de un día).</p>';
            return $this->pagina('Mapeos dudosos', $cuerpo);
        }

        $malos = []; $sinPerfil = 0; $bien = 0;
        foreach ($guardado['filas'] as $r) {
            if ($r['estado'] === 'mal') $malos[] = $r;
            elseif ($r['estado'] === 'ok') $bien++;
            else $sinPerfil++;
        }

        $cuerpo .= '<p class="sub">Verificado el ' . e($guardado['cuando']) . ' (' . (int) $guardado['llamadas']
            . ' llamada(s)): <b>' . count($malos) . '</b> que el criterio de hoy NO uniría · ' . $bien
            . ' bien atados (apodos, apellido abreviado distinto) · ' . $sinPerfil . ' sin perfil en TM.</p>'
            . '<p class="sub">Que el criterio de hoy no los una <b>no prueba</b> que sean dos personas: un apellido '
            . 'con una letra cambiada (Cagigas / Gagigas) o transliterado (Ahmad / Ahmed) también cae acá. Compará '
            . 'los nombres completos y las fechas: si se ven como dos personas distintas, <b>Separar</b>. Si es la misma '
            . 'persona, <b>Es el mismo</b>: queda confirmado y no vuelve a salir.</p>';

        if (!$malos) {
            $cuerpo .= '<div class="ok-box">Ninguno: todos los candidatos comparten algún apellido con su ficha.</div>';
            return $this->pagina('Mapeos dudosos', $cuerpo);
        }

        // Se calcula al mostrar, con lo que ya quedó guardado: no hace falta
        // volver a verificar (ni gastar llamadas) para ordenar.
        $tm = new TmDetallePartido();
        foreach ($malos as $i => $r) {
            $malos[$i]['parecido'] = $tm->parecidoApellidos($r['tm']['apellido'], $r['tm']['nombre'],
                $r['fila']->apellido, $r['fila']->nombre);
        }
        usort($malos, function ($a, $b) { return $a['parecido'] - $b['parecido']; });

        $partidos = DB::table('alineacions')
            ->whereIn('jugador_id', array_map(function ($r) { return (int) $r['fila']->jugador_id; }, $malos))
            ->groupBy('jugador_id')->selectRaw('jugador_id, COUNT(DISTINCT partido_id) AS n')->pluck('n', 'jugador_id')->all();

        $umbral = 75;
        $distintos = array_values(array_filter($malos, function ($r) use ($umbral) { return $r['parecido'] < $umbral; }));
        $parecidos = array_values(array_filter($malos, function ($r) use ($umbral) { return $r['parecido'] >= $umbral; }));

        $cuerpo .= '<h2>Apellidos que no se parecen (' . count($distintos) . ')</h2>'
            . '<p class="sub">Acá está el problema de verdad: el caso Gayà / González. Revisá cada una; casi '
            . 'todas son para <b>Separar</b>. Pueden colarse apodos (TM con el nombre futbolero, la base con el '
            . 'legal).</p>'
            . $this->tablaMapeosDudosos($distintos, $partidos)
            . '<h2>Mismo apellido escrito distinto (' . count($parecidos) . ')</h2>'
            . '<p class="sub">Parecido ' . $umbral . '% o más (Alesandria / Alessandria, Castillo / Castrillo, '
            . 'transliteraciones). Casi seguro es la <b>misma persona</b> con el apellido mal cargado en algún lado: '
            . '<b>no separar</b> — se crearía una ficha duplicada. Apretá <b>Es el mismo</b> para sacarlo de la lista (y, si '
            . 'querés, corregí el apellido de la ficha).</p>'
            . $this->tablaMapeosDudosos($parecidos, $partidos);

        return $this->pagina('Mapeos dudosos', $cuerpo);
    }

    // ═══════ FICHAS MEZCLADAS: más de un id de TM en la misma ficha (oct-2026) ═══════
    //
    // Mellizos Quina: Minzum (TM 104415) quedó atado a la ficha de Nelinho
    // (#15590) y todos sus partidos se cargaron a Nelinho. Hacerlo a mano —
    // separar, mover club por club, rehacer los partidos donde jugaron juntos —
    // no escala, y con mellizos que jugaron en el mismo club Mover por club ni
    // siquiera sirve. Esta pantalla lo hace en lote:
    //
    //   1. Clasificar (1 llamada cada 50 ids): misma persona / dos personas
    //      con dueño claro / dudosa. Ver TmDetallePartido::clasificarFichasMezcladas.
    //   2. Confirmar las «misma» (origen = confirmado) y separar las «dos».
    //   3. Rehacer TODOS los partidos de la ficha vieja que tengan gameId: con
    //      el mapeo ya corregido, cada partido escribe a cada uno en su ficha.
    //      1 llamada por partido. Al terminar se limpia la plantilla.

    const LLAVE_MEZCLADAS = 'import_detalles.fichas_mezcladas';
    const LLAVE_MEZCLADAS_SEP = 'import_detalles.fichas_mezcladas_separados';

    /** Filas de jugador_tm de las fichas con 2+ ids, salvo las ya confirmadas. */
    private function filasFichasMezcladas()
    {
        $fichas = DB::table('jugador_tm')
            ->groupBy('jugador_id')
            ->havingRaw('COUNT(DISTINCT tm_player_id) > 1')
            ->havingRaw("SUM(CASE WHEN origen = 'confirmado' THEN 0 ELSE 1 END) > 0")
            ->pluck('jugador_id')->all();
        if (!$fichas) return [];

        return DB::table('jugador_tm as jt')
            ->join('jugadors as j', 'j.id', '=', 'jt.jugador_id')
            ->join('personas as p', 'p.id', '=', 'j.persona_id')
            ->whereIn('jt.jugador_id', $fichas)
            ->orderBy('p.apellido')->orderBy('jt.jugador_id')->orderBy('jt.tm_player_id')
            ->get(['jt.jugador_id', 'jt.tm_player_id', 'jt.nombre_tm', 'jt.origen', 'j.transfermarkt_url',
                'p.apellido', 'p.nombre', 'p.nacimiento'])
            ->all();
    }

    public function fichasMezcladas(Request $request)
    {
        $volver = '<p class="sub"><a href="' . e(route('import_detalles.mapeos_dudosos')) . '">← Mapeos dudosos</a></p>';
        $filas = $this->filasFichasMezcladas();

        if ((string) $request->get('clasificar', '0') === '1') {
            set_time_limit(0);
            $tm = new TmDetallePartido();
            $informe = ['llamadas' => 0];
            $res = $tm->clasificarFichasMezcladas($filas, $informe);
            \Illuminate\Support\Facades\Cache::put(self::LLAVE_MEZCLADAS, [
                'cuando' => now()->format('d/m/Y H:i'), 'llamadas' => $informe['llamadas'], 'fichas' => $res,
            ], 86400);
            return redirect()->route('import_detalles.fichas_mezcladas');
        }

        $nFichas = count(array_unique(array_map(function ($r) { return (int) $r->jugador_id; }, $filas)));
        $cuerpo = $volver . '<h1>Fichas mezcladas</h1>'
            . '<p class="sub">Fichas con <b>más de un id de TM</b>: casi siempre dos personas (mellizos, homónimos '
            . 'con la misma fecha) cuyos partidos se cargaron en una sola ficha. Hay <b>' . $nFichas . '</b>.</p>'
            . '<ol class="sub"><li><b>Clasificar</b>: baja los perfiles de TM (' . (int) ceil(max(1, count($filas)) / 50)
            . ' llamada) y decide cuáles son la misma persona con dos perfiles y, si son dos, quién es el dueño de la ficha.</li>'
            . '<li><b>Confirmar</b> las que son la misma persona y <b>Separar</b> las que son dos (1 llamada por separado).</li>'
            . '<li><b>Rehacer los partidos</b> de cada ficha separada: 1 llamada por partido. Reemplaza alineación, goles, '
            . 'tarjetas, cambios y árbitros de esos partidos con lo de TM (lo editado a mano en ellos se pierde) y '
            . 'al final arregla la plantilla.</li></ol>'
            . '<p class="acciones"><a class="boton" href="' . e(route('import_detalles.fichas_mezcladas', ['clasificar' => 1]))
            . '">Clasificar</a></p>';

        if (session('ok_mezcladas')) $cuerpo .= '<div class="ok-box">' . session('ok_mezcladas') . '</div>';
        $cuerpo .= $this->seccionMezcladasSeparadas();

        $guardado = \Illuminate\Support\Facades\Cache::get(self::LLAVE_MEZCLADAS);
        if (!$guardado) {
            return $this->pagina('Fichas mezcladas', $cuerpo . '<p class="sub">Todavía no se clasificó (o pasó más de un día).</p>');
        }

        // Sólo las que siguen pendientes (las ya separadas o confirmadas no vuelven).
        $vigentes = [];
        foreach ($filas as $r) $vigentes[(int) $r->jugador_id] = true;
        $grupos = ['dos' => [], 'misma' => [], 'dudosa' => []];
        foreach ($guardado['fichas'] as $jid => $c) {
            if (isset($vigentes[(int) $jid])) $grupos[$c['tipo']][(int) $jid] = $c;
        }
        $partidos = $vigentes ? DB::table('alineacions')->whereIn('jugador_id', array_keys($vigentes))
            ->groupBy('jugador_id')->selectRaw('jugador_id, COUNT(DISTINCT partido_id) AS n')
            ->pluck('n', 'jugador_id')->all() : [];

        $cuerpo .= '<p class="sub">Clasificado el ' . e($guardado['cuando']) . ' (' . (int) $guardado['llamadas']
            . ' llamada(s)). Esto <b>no verifica carreras</b>: decide por fecha y nombres. Mirá la lista antes de apretar.</p>';

        $form = function ($ruta, $texto, $n) {
            if (!$n) return '';
            return '<form method="post" action="' . e(route($ruta)) . '" style="margin:.5em 0">'
                . '<input type="hidden" name="_token" value="' . e(csrf_token()) . '">'
                . '<button class="boton" type="submit">' . e($texto) . '</button></form>';
        };

        $cuerpo .= '<h2>Dos personas (' . count($grupos['dos']) . ')</h2>'
            . '<p class="sub">Se queda en la ficha el <b>dueño</b>; los otros ids se sueltan y van a su propia ficha '
            . '(la que ya exista con su nombre o una nueva).</p>'
            . $this->tablaMezcladas($grupos['dos'], $partidos)
            . $form('import_detalles.fichas_mezcladas_separar', 'Separar las ' . count($grupos['dos']), count($grupos['dos']))
            . '<h2>La misma persona con dos perfiles en TM (' . count($grupos['misma']) . ')</h2>'
            . '<p class="sub">Misma fecha, mismos nombres de pila y apellido igual o casi igual. Confirmar no toca '
            . 'ningún partido: sólo las saca de esta lista.</p>'
            . $this->tablaMezcladas($grupos['misma'], $partidos)
            . $form('import_detalles.fichas_mezcladas_confirmar', 'Confirmar las ' . count($grupos['misma']), count($grupos['misma']))
            . '<h2>Dudosas (' . count($grupos['dudosa']) . ')</h2>'
            . '<p class="sub">No se pudo decidir solo. Se resuelven a mano en Mapeos dudosos (Separar en el id que no '
            . 'es el dueño) y después se rehacen desde «Separadas» acá arriba.</p>'
            . $this->tablaMezcladas($grupos['dudosa'], $partidos);

        return $this->pagina('Fichas mezcladas', $cuerpo);
    }

    private function tablaMezcladas(array $grupo, array $partidos)
    {
        if (!$grupo) return '<div class="ok-box">Ninguna.</div>';
        $h = '<table><thead><tr><th>ficha</th><th>nació (base)</th><th>partidos</th><th>id TM</th><th>según TM</th>'
            . '<th>nació (TM)</th><th></th></tr></thead><tbody>';
        foreach ($grupo as $jid => $c) {
            $f = $c['ficha'];
            $ids = array_keys($c['tm']);
            if (!$ids) $ids = ['?'];
            $primero = true;
            foreach ($ids as $id) {
                $id = (string) $id;
                $t = isset($c['tm'][$id]) ? $c['tm'][$id] : null;
                $rol = '';
                if ($c['tipo'] === 'dos') {
                    $rol = $id === (string) $c['dueno'] ? '<b class="ok">dueño</b>' : '<b class="err">separar</b>';
                }
                $h .= '<tr>'
                    . ($primero ? '<td rowspan="' . count($ids) . '"><a href="' . e(route('jugadores.ver', ['jugadorId' => (int) $jid]))
                        . '" target="_blank">#' . (int) $jid . ' ' . e(trim($f->apellido . ', ' . $f->nombre)) . '</a>'
                        . '<br><small>' . e($c['motivo']) . '</small></td>'
                        . '<td rowspan="' . count($ids) . '">' . e($f->nacimiento ? substr((string) $f->nacimiento, 0, 10) : '—') . '</td>'
                        . '<td rowspan="' . count($ids) . '">' . (int) ($partidos[(int) $jid] ?? 0) . '</td>' : '')
                    . '<td><a href="https://www.transfermarkt.es/-/profil/spieler/' . e($id) . '" target="_blank">' . e($id) . '</a></td>'
                    . '<td>' . e($t ? trim($t['apellido'] . ', ' . $t['nombre']) : '—') . '</td>'
                    . '<td>' . e($t && $t['nacimiento'] ? $t['nacimiento'] : '—') . '</td>'
                    . '<td>' . $rol
                    . ($primero && $c['tipo'] === 'dudosa'
                        ? '<form method="post" style="display:inline" action="' . e(route('import_detalles.fichas_mezcladas_confirmar')) . '">'
                          . '<input type="hidden" name="_token" value="' . e(csrf_token()) . '">'
                          . '<input type="hidden" name="jugador_id" value="' . (int) $jid . '">'
                          . '<button class="boton-sec" type="submit">Es la misma</button></form>'
                        : '')
                    . '</td></tr>';
                $primero = false;
            }
        }
        return $h . '</tbody></table>';
    }

    public function fichasMezcladasConfirmar(Request $request)
    {
        $guardado = \Illuminate\Support\Facades\Cache::get(self::LLAVE_MEZCLADAS);
        $n = 0;
        // Con jugador_id: «Es la misma» de una dudosa, revisada a mano.
        $solo = (int) $request->input('jugador_id', 0);
        if ($solo) {
            $n = DB::table('jugador_tm')->where('jugador_id', $solo)->update(['origen' => 'confirmado']);
            return redirect()->route('import_detalles.fichas_mezcladas')
                ->with('ok_mezcladas', 'Ficha #' . $solo . ': confirmé ' . $n . ' mapeo(s) como la misma persona. No toqué ningún partido.');
        }
        if ($guardado) {
            foreach ($guardado['fichas'] as $jid => $c) {
                if ($c['tipo'] !== 'misma') continue;
                $n += DB::table('jugador_tm')->where('jugador_id', (int) $jid)
                    ->whereIn('tm_player_id', array_keys($c['tm']))->update(['origen' => 'confirmado']);
            }
        }
        return redirect()->route('import_detalles.fichas_mezcladas')
            ->with('ok_mezcladas', 'Confirmé ' . $n . ' mapeo(s) como la misma persona. No toqué ningún partido.');
    }

    public function fichasMezcladasSeparar(Request $request)
    {
        set_time_limit(0);
        $guardado = \Illuminate\Support\Facades\Cache::get(self::LLAVE_MEZCLADAS);
        $vigentes = [];
        foreach ($this->filasFichasMezcladas() as $r) $vigentes[(int) $r->jugador_id][(string) $r->tm_player_id] = true;

        $lineas = [];
        if ($guardado) {
            foreach ($guardado['fichas'] as $jid => $c) {
                if ($c['tipo'] !== 'dos' || !isset($vigentes[(int) $jid])) continue;
                foreach ($c['separar'] as $tmId) {
                    $tmId = (string) $tmId;
                    if (!isset($vigentes[(int) $jid][$tmId])) continue;   // ya no está atado ahí
                    $tm = new TmDetallePartido();
                    $informe = ['llamadas' => 0];
                    $r = $tm->separarMapeoJugador($tmId, $informe);
                    $quien = isset($c['tm'][$tmId]) ? trim($c['tm'][$tmId]['apellido'] . ', ' . $c['tm'][$tmId]['nombre']) : 'TM ' . $tmId;
                    if (!$r['ok']) {
                        $lineas[] = '<li><span class="err">✘</span> ' . e($quien) . ' (TM ' . e($tmId) . '): ' . e($r['mensaje']) . '</li>';
                        continue;
                    }
                    $this->anotarSeparado($tmId, (int) $r['viejo'], (int) $r['nuevo']);
                    $this->anotarMezcladaSeparada($tmId, (int) $r['viejo'], (int) $r['nuevo']);
                    $lineas[] = '<li><span class="ok">✔</span> ' . e($quien) . ' (TM ' . e($tmId) . ') → '
                        . e($r['descripcion']) . '</li>';
                }
            }
        }

        return redirect()->route('import_detalles.fichas_mezcladas')
            ->with('ok_mezcladas', $lineas ? '<b>Separados:</b><ul>' . implode('', $lineas) . '</ul>Ahora rehacé los '
                . 'partidos de cada uno en «Separadas».' : 'No había nada para separar (¿clasificaste?).');
    }

    private function anotarMezcladaSeparada($tmId, $viejo, $nuevo)
    {
        $lista = \Illuminate\Support\Facades\Cache::get(self::LLAVE_MEZCLADAS_SEP, []);
        $lista[(string) $tmId] = ['viejo' => (int) $viejo, 'nuevo' => (int) $nuevo,
            'cuando' => now()->format('d/m/Y H:i')];
        \Illuminate\Support\Facades\Cache::put(self::LLAVE_MEZCLADAS_SEP, $lista, 86400 * 90);
    }

    private function seccionMezcladasSeparadas()
    {
        $lista = \Illuminate\Support\Facades\Cache::get(self::LLAVE_MEZCLADAS_SEP, []);
        if (!$lista) return '';

        $ids = [];
        foreach ($lista as $s) { $ids[] = $s['viejo']; $ids[] = $s['nuevo']; }
        $nombres = DB::table('jugadors')->join('personas', 'personas.id', '=', 'jugadors.persona_id')
            ->whereIn('jugadors.id', $ids)->get(['jugadors.id', 'personas.apellido', 'personas.nombre'])
            ->keyBy('id');
        $nom = function ($id) use ($nombres) {
            $n = $nombres->get($id);
            return '#' . (int) $id . ($n ? ' ' . trim($n->apellido . ', ' . $n->nombre) : '');
        };

        $h = '<h2>Separadas: rehacer sus partidos (' . count($lista) . ')</h2>'
            . '<table><thead><tr><th>id TM</th><th>estaba en</th><th>ahora en</th><th>estado</th><th></th></tr></thead><tbody>';
        foreach ($lista as $tmId => $s) {
            $estado = \Illuminate\Support\Facades\Cache::get($this->llaveColaMezclada($s['viejo'], $s['nuevo']));
            $txt = !$estado ? 'sin empezar'
                : (empty($estado['cola']) ? 'listo · ' . (int) $estado['ok'] . ' rehechos'
                    . (count($estado['fallados']) ? ', ' . count($estado['fallados']) . ' con problema' : '')
                    . (count($estado['sin_game']) ? ', ' . count($estado['sin_game']) . ' sin gameId' : '')
                  : 'faltan ' . count($estado['cola']) . ' de ' . (int) $estado['total']);
            $h .= '<tr><td>' . e($tmId) . '</td><td>' . e($nom($s['viejo'])) . '</td><td>' . e($nom($s['nuevo'])) . '</td>'
                . '<td>' . e($txt) . '</td><td><a class="boton" href="' . e(route('import_detalles.fichas_mezcladas_rehacer',
                    ['viejo' => $s['viejo'], 'nuevo' => $s['nuevo'], 'seguir' => 1])) . '" target="_blank">'
                . (!$estado ? 'Rehacer partidos' : (empty($estado['cola']) ? 'Ver' : 'Seguir')) . '</a></td></tr>';
        }
        return $h . '</tbody></table>';
    }

    private function llaveColaMezclada($viejo, $nuevo)
    {
        return 'import_detalles.fichas_mezcladas_cola.' . (int) $viejo . '-' . (int) $nuevo;
    }

    /**
     * Rehace, en tandas, los partidos donde está la ficha vieja. La lista se
     * congela la primera vez (la ficha vieja va saliendo de los partidos a
     * medida que se rehacen, así que recalcularla cada vez saltearía partidos).
     */
    public function fichasMezcladasRehacer(Request $request)
    {
        set_time_limit(0);
        $viejo = (int) $request->get('viejo', 0);
        $nuevo = (int) $request->get('nuevo', 0);
        $n = max(1, min(30, (int) $request->get('n', 10)));
        $seguir = (string) $request->get('seguir', '0') === '1';
        $volver = '<p class="sub"><a href="' . e(route('import_detalles.fichas_mezcladas')) . '">← Fichas mezcladas</a></p>';
        if (!$viejo || !$nuevo || $viejo === $nuevo) {
            return $this->pagina('Rehacer', $volver . '<div class="err-box">Faltan las dos fichas.</div>');
        }

        $llave = $this->llaveColaMezclada($viejo, $nuevo);
        $estado = \Illuminate\Support\Facades\Cache::get($llave);
        if (!$estado) {
            $partidos = DB::table('alineacions')->where('jugador_id', $viejo)
                ->distinct()->pluck('partido_id')->map(function ($x) { return (int) $x; })->all();
            $gameDe = [];
            foreach (array_chunk($partidos, 500) as $trozo) {
                foreach (DB::table('import_partidos')->whereIn('partido_id', $trozo)->whereNotNull('external_id')
                             ->whereIn('estado', ['aplicado', 'duplicado'])->orderBy('id')
                             ->get(['partido_id', 'external_id']) as $f) {
                    if (!isset($gameDe[(int) $f->partido_id])) $gameDe[(int) $f->partido_id] = (string) $f->external_id;
                }
            }
            $cola = []; $sinGame = [];
            foreach ($partidos as $pid) {
                if (isset($gameDe[$pid])) $cola[] = ['partido_id' => $pid, 'game_id' => $gameDe[$pid]];
                else $sinGame[] = $pid;
            }
            $estado = ['cola' => $cola, 'sin_game' => $sinGame, 'ok' => 0, 'fallados' => [],
                'total' => count($cola), 'plantillas' => null];
        }

        $tm = new TmDetallePartido();
        $ok = 0; $fallaron = 0; $llamadas = 0; $detalle = '';
        $tanda = array_splice($estado['cola'], 0, $n);
        foreach ($tanda as $item) {
            $pid = (int) $item['partido_id'];
            $etiqueta = 'partido #' . $pid . ' · <a href="' . e(route('import_detalles.ver', ['partido_id' => $pid])) . '">ver</a>';
            $otros = $this->gameIdsDelPartido($pid, (string) $item['game_id']);
            if ($otros) {
                $fallaron++;
                $estado['fallados'][] = $pid;
                $detalle .= '<div><span class="err">✘</span> ' . $etiqueta . ' — tiene más de un gameId: <a href="'
                    . e(route('import_detalles.gameids', ['partido_id' => $pid])) . '">resolverlo</a></div>';
                continue;
            }
            $r = $tm->importar($pid, (string) $item['game_id'], ['escribir' => true, 'forzar' => true]);
            $llamadas += (int) $r['llamadas'];
            if ($r['escrito']) {
                $ok++;
                $estado['ok']++;
                $detalle .= '<div><span class="ok">✔</span> ' . $etiqueta . '</div>';
            } else {
                $fallaron++;
                $estado['fallados'][] = $pid;
                $detalle .= '<div><span class="err">✘</span> ' . $etiqueta . ' — ' . e((string) $r['error']) . '</div>';
            }
            foreach ($r['avisos'] as $a) {
                $detalle .= '<div class="sub" style="margin-left:18px">• ' . $this->avisoHtml($a) . '</div>';
            }
        }

        if (empty($estado['cola']) && $estado['plantillas'] === null) {
            $estado['plantillas'] = $this->limpiarPlantillasMezcladas($viejo, $nuevo);
        }
        \Illuminate\Support\Facades\Cache::put($llave, $estado, 86400 * 90);

        $quedan = count($estado['cola']);
        $cuerpo = $volver . '<h1>Rehacer partidos de la ficha separada</h1>'
            . '<p class="sub">Partidos donde estaba la ficha #' . $viejo . '. Con el mapeo corregido, cada uno queda '
            . 'en su ficha (#' . $viejo . ' o #' . $nuevo . ').</p>'
            . '<div class="cards">'
            . $this->card($ok, 'Rehechos en esta tanda', 'ok')
            . $this->card($fallaron, 'Con problema', $fallaron ? 'err' : '')
            . $this->card($llamadas, 'Llamadas a la API')
            . $this->card($quedan, 'Quedan', $quedan ? 'warn' : 'ok')
            . '</div>';

        if ($quedan && $seguir && $ok > 0) {
            $urlProx = route('import_detalles.fichas_mezcladas_rehacer', ['viejo' => $viejo, 'nuevo' => $nuevo, 'n' => $n, 'seguir' => 1]);
            $cuerpo .= '<div class="ok-box" id="seguir-caja"><b>Sigo solo</b> en <b id="seguir-seg">5</b> segundos. '
                . '<a class="boton-sec" href="#" id="seguir-parar">Parar</a></div>'
                . '<script>(function(){var s=5,c=document.getElementById("seguir-seg"),p=document.getElementById("seguir-parar"),'
                . 't=setInterval(function(){s--;if(c){c.textContent=s;}if(s<=0){clearInterval(t);location.href='
                . json_encode($urlProx) . ';}},1000);if(p){p.addEventListener("click",function(e){e.preventDefault();'
                . 'clearInterval(t);document.getElementById("seguir-caja").innerHTML="<b>Parado.</b>";});}})();</script>';
        } elseif ($quedan) {
            $cuerpo .= ($seguir && $ok === 0 && $tanda ? '<div class="err-box"><b>Corté la cadena:</b> esta tanda no pudo con '
                . 'ninguno. Mirá los errores.</div>' : '')
                . '<p class="acciones"><a class="boton" href="' . e(route('import_detalles.fichas_mezcladas_rehacer',
                    ['viejo' => $viejo, 'nuevo' => $nuevo, 'n' => $n, 'seguir' => 1])) . '">Seguir</a></p>';
        } else {
            $cuerpo .= '<div class="ok-box"><b>Listo.</b> ' . (int) $estado['ok'] . ' partidos rehechos de ' . (int) $estado['total'] . '.</div>';
            if ($estado['plantillas']) {
                $cuerpo .= '<h2>Plantillas</h2><ul>';
                foreach ($estado['plantillas'] as $l) $cuerpo .= '<li>' . e($l) . '</li>';
                $cuerpo .= '</ul>';
            }
        }

        if ($estado['fallados']) {
            $cuerpo .= '<h2>Con problema (' . count($estado['fallados']) . ')</h2><p class="sub">';
            foreach (array_unique($estado['fallados']) as $pid) {
                $cuerpo .= '<a href="' . e(route('import_detalles.ver', ['partido_id' => (int) $pid])) . '">#' . (int) $pid . '</a> ';
            }
            $cuerpo .= '</p>';
        }
        if ($estado['sin_game']) {
            $cuerpo .= '<h2>Sin gameId (' . count($estado['sin_game']) . ')</h2><p class="sub">Se cargaron por otro '
                . 'camino y no se pueden rehacer desde TM: si en alguno el que jugó es el otro, corregilo a mano.</p><p class="sub">';
            foreach ($estado['sin_game'] as $pid) {
                $cuerpo .= '<a href="' . e(url('admin/alineaciones') . '?partidoId=' . (int) $pid) . '" target="_blank">#'
                    . (int) $pid . '</a> ';
            }
            $cuerpo .= '</p>';
        }

        return $this->pagina('Rehacer', $cuerpo . ($detalle ? '<div class="diag">' . $detalle . '</div>' : ''));
    }

    /**
     * Después de rehacer: en cada torneo+equipo donde ahora juega la ficha
     * nueva y la vieja no jugó ningún partido, la fila de la vieja en la
     * plantilla es la del otro (el importador la puso ahí con el mapeo malo).
     * Si la nueva no está, se le pasa la fila; si está, se borra la de la vieja
     * y la nueva hereda el dorsal si no tenía (caso N. Quina con el 20 en Ayacucho).
     */
    private function limpiarPlantillasMezcladas($viejo, $nuevo)
    {
        $jugo = [];
        foreach (DB::table('alineacions as a')
                     ->join('partidos as p', 'p.id', '=', 'a.partido_id')
                     ->join('fechas as f', 'f.id', '=', 'p.fecha_id')
                     ->join('grupos as g', 'g.id', '=', 'f.grupo_id')
                     ->whereIn('a.jugador_id', [$viejo, $nuevo])
                     ->select('a.jugador_id', 'a.equipo_id', 'g.torneo_id')->distinct()->get() as $r) {
            $jugo[(int) $r->jugador_id][(int) $r->torneo_id . '-' . (int) $r->equipo_id] = true;
        }

        $lineas = [];
        foreach (array_keys(isset($jugo[$nuevo]) ? $jugo[$nuevo] : []) as $k) {
            if (isset($jugo[$viejo][$k])) continue;
            list($torneoId, $equipoId) = array_map('intval', explode('-', $k));
            $plantillas = DB::table('plantillas')->join('grupos', 'grupos.id', '=', 'plantillas.grupo_id')
                ->where('grupos.torneo_id', $torneoId)->where('plantillas.equipo_id', $equipoId)
                ->pluck('plantillas.id')->all();
            if (!$plantillas) continue;

            $filaViejo = DB::table('plantilla_jugadors')->whereIn('plantilla_id', $plantillas)->where('jugador_id', $viejo)->first();
            if (!$filaViejo) continue;
            $filaNuevo = DB::table('plantilla_jugadors')->whereIn('plantilla_id', $plantillas)->where('jugador_id', $nuevo)->first();
            $donde = $this->nombreEquipo($equipoId) . ' (torneo #' . $torneoId . ')';

            try {
                if (!$filaNuevo) {
                    DB::table('plantilla_jugadors')->where('id', $filaViejo->id)->update(['jugador_id' => $nuevo]);
                    $lineas[] = $donde . ': la fila de #' . $viejo . ' pasó a #' . $nuevo
                        . ($filaViejo->dorsal ? ' con el ' . $filaViejo->dorsal : '') . '.';
                } else {
                    DB::table('plantilla_jugadors')->where('id', $filaViejo->id)->delete();
                    $txt = $donde . ': saqué a #' . $viejo;
                    if (($filaNuevo->dorsal === null || $filaNuevo->dorsal === '' || (int) $filaNuevo->dorsal === 0)
                        && $filaViejo->dorsal) {
                        DB::table('plantilla_jugadors')->where('id', $filaNuevo->id)->update(['dorsal' => $filaViejo->dorsal]);
                        $txt .= ' y #' . $nuevo . ' quedó con el ' . $filaViejo->dorsal;
                    }
                    $lineas[] = $txt . '.';
                }
            } catch (\Exception $ex) {
                $lineas[] = $donde . ': no pude arreglarla (' . $ex->getMessage() . '). Revisala a mano.';
            }
        }
        if (!$lineas) $lineas[] = 'No hizo falta tocar ninguna plantilla.';
        return $lineas;
    }

    /**
     * Fichas con MÁS DE UN id de TM atado (oct-2026). Sin llamadas a la API.
     *
     * Un id de TM es una persona: si dos ids caen en la misma ficha, uno está
     * mal atado y sus partidos se cargaron en la ficha del otro. Caso mellizos
     * Quina (TM 82584 Nelinho / 104415 Minzum, misma fecha y los nombres al
     * revés): la pantalla de arriba no los ve porque comparten apellido.
     * Desde oct-2026 el importador ya no ata un id a una ficha que tiene otro
     * (fichaDeOtroTm); esto es para los que quedaron de antes.
     *
     * Abajo, un formulario para separar cualquier id a mano.
     */
    private function seccionFichasConVariosTm()
    {
        $fichas = array_values(array_unique(array_map(function ($r) { return (int) $r->jugador_id; },
            $this->filasFichasMezcladas())));

        $cuerpo = '<h2>Fichas con más de un id de TM (' . count($fichas) . ')</h2>'
            . '<p class="acciones"><a class="boton" href="' . e(route('import_detalles.fichas_mezcladas'))
            . '">Resolverlas en lote →</a></p>'
            . '<p class="sub">Dos ids de TM en la misma ficha casi siempre son dos personas (mellizos, homónimos '
            . 'con la misma fecha): los partidos de uno se cargaron en la ficha del otro. Abrí los dos perfiles y '
            . 'apretá <b>Separar</b> en el que <b>no</b> es el dueño de la ficha; después movés sus clubes. Si TM '
            . 'tiene de verdad dos perfiles de la misma persona, no toques nada.</p>';

        if ($fichas) {
            $filas = DB::table('jugador_tm as jt')
                ->join('jugadors as j', 'j.id', '=', 'jt.jugador_id')
                ->join('personas as p', 'p.id', '=', 'j.persona_id')
                ->whereIn('jt.jugador_id', $fichas)
                ->orderBy('p.apellido')->orderBy('jt.jugador_id')->orderBy('jt.tm_player_id')
                ->get(['jt.jugador_id', 'jt.tm_player_id', 'jt.nombre_tm', 'jt.origen', 'j.transfermarkt_url',
                    'p.apellido', 'p.nombre', 'p.nacimiento']);
            $partidos = DB::table('alineacions')->whereIn('jugador_id', $fichas)
                ->groupBy('jugador_id')->selectRaw('jugador_id, COUNT(DISTINCT partido_id) AS n')
                ->pluck('n', 'jugador_id')->all();

            $cuerpo .= '<table><thead><tr><th>ficha</th><th>nació (base)</th><th>partidos</th><th>id TM</th>'
                . '<th>nombre en TM</th><th>origen</th><th></th></tr></thead><tbody>';
            foreach ($filas as $f) {
                $urlId = ($f->transfermarkt_url && preg_match('~/spieler/(\d+)~', $f->transfermarkt_url, $m)) ? $m[1] : null;
                $cuerpo .= '<tr>'
                    . '<td><a href="' . e(route('jugadores.ver', ['jugadorId' => (int) $f->jugador_id])) . '" target="_blank">#'
                    . (int) $f->jugador_id . ' ' . e(trim($f->apellido . ', ' . $f->nombre)) . '</a></td>'
                    . '<td>' . e($f->nacimiento ? substr((string) $f->nacimiento, 0, 10) : '—') . '</td>'
                    . '<td>' . (int) ($partidos[$f->jugador_id] ?? 0) . '</td>'
                    . '<td><a href="https://www.transfermarkt.es/-/profil/spieler/' . e($f->tm_player_id) . '" target="_blank">'
                    . e($f->tm_player_id) . '</a>'
                    . ((string) $urlId === (string) $f->tm_player_id ? ' <small>(el de la ficha)</small>' : '') . '</td>'
                    . '<td>' . e((string) $f->nombre_tm) . '</td>'
                    . '<td>' . e((string) $f->origen) . '</td>'
                    . '<td><form method="post" style="display:inline" target="_blank" action="'
                    . e(route('import_detalles.mapeos_dudosos_desatar')) . '">'
                    . '<input type="hidden" name="_token" value="' . e(csrf_token()) . '">'
                    . '<input type="hidden" name="tm_id" value="' . e($f->tm_player_id) . '">'
                    . '<button class="boton" type="submit">Separar</button></form></td>'
                    . '</tr>';
            }
            $cuerpo .= '</tbody></table>';
        } else {
            $cuerpo .= '<div class="ok-box">Ninguna.</div>';
        }

        $cuerpo .= '<p class="sub" style="margin-top:1em">Separar un id de TM a mano (1 llamada a la API): '
            . '<form method="post" style="display:inline" target="_blank" action="'
            . e(route('import_detalles.mapeos_dudosos_desatar')) . '">'
            . '<input type="hidden" name="_token" value="' . e(csrf_token()) . '">'
            . '<input type="text" name="tm_id" placeholder="id de TM" size="10" required> '
            . '<button class="boton" type="submit">Separar</button></form></p>';

        return $cuerpo;
    }

    private function tablaMapeosDudosos(array $malos, array $partidos)
    {
        if (!$malos) return '<div class="ok-box">Ninguno.</div>';

        $tmDeFicha = $this->perfilesTmDeFichas(
            array_map(function ($r) { return (int) $r['fila']->jugador_id; }, $malos));

        $cuerpo = '<table><thead><tr><th>id TM</th><th>según TM</th><th>nació (TM)</th>'
            . '<th>ficha de la base</th><th>nació (base)</th><th>parecido</th><th>partidos de la ficha</th><th></th></tr></thead><tbody>';
        foreach ($malos as $r) {
            $f = $r['fila'];
            $fechaBase = $f->nacimiento ? substr((string) $f->nacimiento, 0, 10) : '—';
            $fechaTm = $r['tm']['nacimiento'] ?: '—';
            $cuerpo .= '<tr>'
                . '<td><a href="https://www.transfermarkt.es/-/profil/spieler/' . e($f->tm_player_id) . '" target="_blank">'
                . e($f->tm_player_id) . '</a></td>'
                . '<td>' . e(trim($r['tm']['apellido'] . ', ' . $r['tm']['nombre'])) . '<br><small>' . e($f->nombre_tm) . '</small></td>'
                . '<td>' . e($fechaTm) . '</td>'
                . '<td>#' . (int) $f->jugador_id . ' ' . e(trim($f->apellido . ', ' . $f->nombre))
                . '<br><small>' . $this->linksFicha((int) $f->jugador_id, $f->apellido . ' ' . $f->nombre,
                    $tmDeFicha, (string) $f->tm_player_id) . '</small></td>'
                . '<td>' . e($fechaBase) . ($fechaBase !== $fechaTm ? ' <b class="err">≠</b>' : '') . '</td>'
                . '<td>' . (int) $r['parecido'] . '%</td>'
                . '<td>' . (int) ($partidos[$f->jugador_id] ?? 0) . '</td>'
                . '<td><form method="post" style="display:inline" target="_blank" action="' . e(route('import_detalles.mapeos_dudosos_desatar')) . '">'
                . '<input type="hidden" name="_token" value="' . e(csrf_token()) . '">'
                . '<input type="hidden" name="tm_id" value="' . e($f->tm_player_id) . '">'
                . '<button class="boton" type="submit">Separar</button></form>'
                . ' <form method="post" style="display:inline" action="' . e(route('import_detalles.mapeos_dudosos_confirmar')) . '">'
                . '<input type="hidden" name="_token" value="' . e(csrf_token()) . '">'
                . '<input type="hidden" name="tm_id" value="' . e($f->tm_player_id) . '">'
                . '<button class="boton-sec" type="submit">Es el mismo</button></form></td>'
                . '</tr>';
        }
        $cuerpo .= '</tbody></table>';

        return $cuerpo;
    }

    const LLAVE_SEPARADOS = 'import_detalles.mapeos_separados';

    /** Los separados se guardan 90 días: hasta mover todos sus clubes. */
    private function anotarSeparado($tmId, $viejo, $nuevo)
    {
        $lista = \Illuminate\Support\Facades\Cache::get(self::LLAVE_SEPARADOS, []);
        $lista[(string) $tmId] = ['viejo' => (int) $viejo, 'nuevo' => (int) $nuevo, 'cuando' => now()->format('d/m/Y H:i')];
        \Illuminate\Support\Facades\Cache::put(self::LLAVE_SEPARADOS, $lista, 86400 * 90);
    }

    /**
     * Vuelve a abrir la página de los clubes de un separado. Acepta `viejo` en
     * la URL para los que se separaron antes de que esto se anotara. El
     * destino sale SIEMPRE del mapeo actual de `jugador_tm`, no de la URL.
     * Con `listo=1` lo saca de la lista de separados.
     */
    public function mapeosDudososClubes(Request $request)
    {
        $tmId  = trim((string) $request->get('tm_id', ''));
        $lista = \Illuminate\Support\Facades\Cache::get(self::LLAVE_SEPARADOS, []);
        $volver = '<p class="sub"><a href="' . e(route('import_detalles.mapeos_dudosos')) . '">← Mapeos dudosos</a></p>';

        if ((string) $request->get('listo', '0') === '1') {
            unset($lista[$tmId]);
            \Illuminate\Support\Facades\Cache::put(self::LLAVE_SEPARADOS, $lista, 86400 * 90);
            return redirect()->route('import_detalles.mapeos_dudosos');
        }

        $viejo = (int) $request->get('viejo', isset($lista[$tmId]) ? $lista[$tmId]['viejo'] : 0);
        $nuevo = (int) DB::table('jugador_tm')->where('tm_player_id', $tmId)->value('jugador_id');
        if (!preg_match('/^\d{1,20}$/', $tmId) || !$viejo || !$nuevo) {
            return $this->pagina('Separar', $volver . '<div class="err-box">No encuentro ese separado (falta el id de TM, '
                . 'la ficha vieja, o el id de TM ya no tiene mapeo).</div>');
        }
        if ($viejo === $nuevo) {
            return $this->pagina('Separar', $volver . '<div class="err-box">El id ' . e($tmId) . ' vuelve a apuntar a la '
                . 'ficha #' . $viejo . ': no está separado.</div>');
        }
        if (!isset($lista[$tmId])) $this->anotarSeparado($tmId, $viejo, $nuevo);

        return $this->pantallaSeparado($tmId, $viejo, $nuevo, null);
    }

    /** La sección «Separados» de la pantalla de mapeos dudosos. */
    private function seccionSeparados()
    {
        $lista = \Illuminate\Support\Facades\Cache::get(self::LLAVE_SEPARADOS, []);
        if (!$lista) return '';

        $ids = [];
        foreach ($lista as $x) { $ids[] = $x['viejo']; $ids[] = $x['nuevo']; }
        $nombres = DB::table('jugadors')->join('personas', 'personas.id', '=', 'jugadors.persona_id')
            ->whereIn('jugadors.id', $ids)->get(['jugadors.id', 'personas.apellido', 'personas.nombre'])->keyBy('id');
        $nom = function ($id) use ($nombres) {
            $p = $nombres->get($id);
            return $p ? '#' . $id . ' ' . trim($p->apellido . ', ' . $p->nombre) : '#' . $id;
        };

        $html = '<h2>Separados (' . count($lista) . ')</h2>'
            . '<p class="sub">Ya tienen su ficha propia. Desde acá se vuelve a la página de los clubes para terminar de '
            . 'mover. Cuando movés todo lo del jugador de TM, apretá <b>Listo</b>.</p>'
            . '<table><thead><tr><th>id TM</th><th>ficha nueva</th><th>ficha vieja</th><th>separado</th><th></th></tr></thead><tbody>';
        foreach ($lista as $tm => $x) {
            $html .= '<tr><td>' . e($tm) . '</td><td>' . e($nom($x['nuevo'])) . '</td><td>' . e($nom($x['viejo'])) . '</td>'
                . '<td>' . e($x['cuando']) . '</td>'
                . '<td><a class="boton" href="' . e(route('import_detalles.mapeos_dudosos_clubes', ['tm_id' => $tm])) . '" target="_blank">Clubes</a>'
                . ' <a class="boton-sec" href="' . e(route('import_detalles.mapeos_dudosos_clubes', ['tm_id' => $tm, 'listo' => 1])) . '">Listo</a></td></tr>';
        }
        return $html . '</tbody></table>';
    }

    /**
     * Para cada ficha, los ids de TM que apuntan a ella: los de `jugador_tm` y
     * el de `jugadors.transfermarkt_url`. Sirve para linkear el perfil del
     * DUEÑO de la ficha (no el del jugador que se le pegó por error).
     *
     * @return array jugador_id => [tm_id => true, ...]
     */
    private function perfilesTmDeFichas(array $jugadorIds)
    {
        $out = [];
        $jugadorIds = array_values(array_unique(array_filter(array_map('intval', $jugadorIds))));
        if (!$jugadorIds) return $out;

        foreach (DB::table('jugador_tm')->whereIn('jugador_id', $jugadorIds)->get(['jugador_id', 'tm_player_id']) as $x) {
            $out[(int) $x->jugador_id][(string) $x->tm_player_id] = true;
        }
        foreach (DB::table('jugadors')->whereIn('id', $jugadorIds)->whereNotNull('transfermarkt_url')
                     ->get(['id', 'transfermarkt_url']) as $x) {
            if (preg_match('~/spieler/(\d+)~', (string) $x->transfermarkt_url, $m)) {
                $out[(int) $x->id][$m[1]] = true;
            }
        }
        return $out;
    }

    /**
     * Links de una ficha: la ficha en el sitio, y su perfil de TM — el del
     * dueño, sin contar `$excluirTm` (el id que está mal atado). Si la ficha
     * no tiene otro id de TM, un link a la búsqueda de TM por el nombre.
     */
    private function linksFicha($jugadorId, $nombre, array $tmDeFicha, $excluirTm = '')
    {
        $links = ['<a href="' . e(route('jugadores.ver', ['jugadorId' => (int) $jugadorId])) . '" target="_blank">ficha</a>'];

        $ids = isset($tmDeFicha[$jugadorId]) ? array_keys($tmDeFicha[$jugadorId]) : [];
        $ids = array_values(array_filter($ids, function ($id) use ($excluirTm) { return (string) $id !== (string) $excluirTm; }));
        foreach ($ids as $id) {
            $links[] = '<a href="https://www.transfermarkt.es/-/profil/spieler/' . e($id) . '" target="_blank">TM ' . e($id) . '</a>';
        }
        if (!$ids) {
            $links[] = '<a href="https://www.transfermarkt.es/schnellsuche/ergebnis/schnellsuche?query='
                . rawurlencode(trim($nombre)) . '" target="_blank">buscar en TM</a>';
        }
        return implode(' · ', $links);
    }

    /**
     * «Es el mismo»: confirma el mapeo (TmDetallePartido::confirmarMapeoJugador)
     * para que no vuelva a aparecer en las próximas verificaciones.
     */
    public function mapeosDudososConfirmar(Request $request)
    {
        $tmId = trim((string) $request->input('tm_id', ''));
        if (!preg_match('/^\d{1,20}$/', $tmId)) {
            return redirect()->route('import_detalles.mapeos_dudosos');
        }
        $n = TmDetallePartido::confirmarMapeoJugador($tmId);

        $llave = 'import_detalles.mapeos_dudosos';
        $guardado = \Illuminate\Support\Facades\Cache::get($llave);
        $nombre = $tmId;
        if ($guardado) {
            foreach ($guardado['filas'] as $x) {
                if ((string) $x['fila']->tm_player_id === $tmId && !empty($x['tm'])) {
                    $nombre = trim($x['tm']['apellido'] . ', ' . $x['tm']['nombre']);
                }
            }
            $guardado['filas'] = array_values(array_filter($guardado['filas'], function ($x) use ($tmId) {
                return (string) $x['fila']->tm_player_id !== $tmId;
            }));
            \Illuminate\Support\Facades\Cache::put($llave, $guardado, 86400);
        }

        return redirect()->route('import_detalles.mapeos_dudosos')->with('ok_desatar', $n
            ? 'Listo: ' . e($nombre) . ' queda confirmado y no vuelve a aparecer en esta pantalla.'
            : 'El id ' . e($tmId) . ' ya no tenía mapeo.');
    }

    /**
     * «Separar»: desata el mapeo, le da al jugador de TM su propia ficha
     * (TmDetallePartido::separarMapeoJugador, 1 llamada) y ofrece, por cada
     * club de la ficha vieja, el link a «Mover registros» (MoverRegistros) ya
     * cargado con origen y destino. Mover es otro paso, con su vista previa:
     * los partidos de la ficha vieja incluyen los del dueño verdadero, y qué
     * club es de quién lo decide el usuario.
     */
    public function mapeosDudososDesatar(Request $request)
    {
        set_time_limit(0);
        $tmId = trim((string) $request->input('tm_id', ''));
        $volver = '<p class="sub"><a href="' . e(route('import_detalles.mapeos_dudosos')) . '">← Mapeos dudosos</a></p>';
        if (!preg_match('/^\d{1,20}$/', $tmId)) {
            return $this->pagina('Separar', $volver . '<div class="err-box">Falta el id de TM.</div>');
        }

        $tm = new TmDetallePartido();
        $informe = ['llamadas' => 0];
        $r = $tm->separarMapeoJugador($tmId, $informe);

        $avisos = '';
        if (!empty($r['avisos'])) {
            $avisos = '<h2>Avisos</h2><ul>';
            foreach ($r['avisos'] as $a) $avisos .= '<li>' . e($a) . '</li>';
            $avisos .= '</ul>';
        }

        if (!$r['ok']) {
            return $this->pagina('Separar', $volver . '<div class="err-box">' . e($r['mensaje']) . '</div>' . $avisos);
        }

        // Sacarlo de lo verificado, así la lista no lo sigue ofreciendo.
        $llave = 'import_detalles.mapeos_dudosos';
        $guardado = \Illuminate\Support\Facades\Cache::get($llave);
        if ($guardado) {
            $guardado['filas'] = array_values(array_filter($guardado['filas'], function ($x) use ($tmId) {
                return (string) $x['fila']->tm_player_id !== $tmId;
            }));
            \Illuminate\Support\Facades\Cache::put($llave, $guardado, 86400);
        }

        // Se anota, así la página de los clubes se puede volver a abrir.
        $this->anotarSeparado($tmId, (int) $r['viejo'], (int) $r['nuevo']);

        return $this->pantallaSeparado($tmId, (int) $r['viejo'], (int) $r['nuevo'], !empty($r['creado']), $avisos);
    }

    /**
     * La página de los clubes para mover, después de separar. Se arma igual
     * recién separado y cuando se vuelve a abrir desde «Separados».
     */
    private function pantallaSeparado($tmId, $viejoId, $nuevoId, $creado, $avisos = '')
    {
        $volver = '<p class="sub"><a href="' . e(route('import_detalles.mapeos_dudosos')) . '">← Mapeos dudosos</a></p>';
        $r = ['viejo' => (int) $viejoId, 'nuevo' => (int) $nuevoId, 'creado' => $creado];

        $fichas = DB::table('jugadors')->join('personas', 'personas.id', '=', 'jugadors.persona_id')
            ->whereIn('jugadors.id', [$r['viejo'], $r['nuevo']])
            ->get(['jugadors.id', 'jugadors.persona_id', 'personas.apellido', 'personas.nombre'])->keyBy('id');
        $viejo = $fichas->get($r['viejo']);
        $nuevo = $fichas->get($r['nuevo']);
        if (!$viejo || !$nuevo) {
            return $this->pagina('Separar', $volver . '<div class="err-box">No encuentro alguna de las dos fichas (#'
                . $r['viejo'] . ' / #' . $r['nuevo'] . ').</div>' . $avisos);
        }

        $clubes = DB::table('alineacions as a')
            ->join('partidos', 'partidos.id', '=', 'a.partido_id')
            ->leftJoin('equipos', 'equipos.id', '=', 'a.equipo_id')
            ->where('a.jugador_id', $r['viejo'])
            ->groupBy('a.equipo_id', 'equipos.nombre')
            ->orderBy(DB::raw('MIN(partidos.dia)'))
            ->get([DB::raw('a.equipo_id'), DB::raw('equipos.nombre'), DB::raw('COUNT(DISTINCT a.partido_id) AS n'),
                DB::raw('MIN(partidos.dia) AS desde'), DB::raw('MAX(partidos.dia) AS hasta')]);

        $nomViejo = trim($viejo->apellido . ', ' . $viejo->nombre);
        $nomNuevo = trim($nuevo->apellido . ', ' . $nuevo->nombre);
        $tmDeFicha = $this->perfilesTmDeFichas([$r['viejo'], $r['nuevo']]);

        $cuerpo = $volver . '<h1>Separar</h1>'
            . '<div class="ok-box">El id de TM ' . e($tmId) . ' ya no apunta a #' . (int) $r['viejo'] . ' ' . e($nomViejo)
            . '. ' . ($r['creado'] === null ? 'Su ficha: ' : ($r['creado'] ? 'Le creé su ficha: ' : 'Ya estaba en la base: ')) . '#' . (int) $r['nuevo'] . ' '
            . e($nomNuevo) . '.' . ($r['creado'] === null ? '' : ' Todavía no moví ningún partido.') . '</div>'
            . '<table><tbody>'
            . '<tr><td>Jugador de TM (ficha nueva)</td><td><b>#' . (int) $r['nuevo'] . ' ' . e($nomNuevo) . '</b></td><td>'
            . '<a href="https://www.transfermarkt.es/-/profil/spieler/' . e($tmId) . '" target="_blank">perfil TM ' . e($tmId) . '</a>'
            . ' · <a href="https://www.transfermarkt.es/-/leistungsdatendetails/spieler/' . e($tmId) . '" target="_blank">partidos por club</a>'
            . ' · <a href="' . e(route('jugadores.ver', ['jugadorId' => (int) $r['nuevo']])) . '" target="_blank">ficha</a></td></tr>'
            . '<tr><td>Dueño de la ficha vieja</td><td><b>#' . (int) $r['viejo'] . ' ' . e($nomViejo) . '</b></td><td>'
            . $this->linksFicha((int) $r['viejo'], $viejo->apellido . ' ' . $viejo->nombre, $tmDeFicha, $tmId) . '</td></tr>'
            . '</tbody></table>'
            . '<p class="sub">Elegí el club donde jugaba <b>' . e($nomNuevo) . '</b> y apretá <b>Mover</b>: se abre '
            . '«Mover registros» con vista previa, y de ese club pasan a la ficha nueva las alineaciones, los goles, '
            . 'las tarjetas, los cambios, los penales (también los convertidos) y la plantilla. Los clubes del otro '
            . '(' . e($nomViejo) . ') no los toques.</p>'
            . '<table><thead><tr><th>club en la ficha vieja</th><th>partidos</th><th>desde</th><th>hasta</th><th></th></tr></thead><tbody>';
        foreach ($clubes as $c) {
            $link = $c->equipo_id
                ? '<a class="boton" href="' . e(route('personas.mover.form', [
                    'origen' => (int) $viejo->persona_id, 'destino' => (int) $nuevo->persona_id, 'rol' => 'jugador',
                    'equipos' => (int) $c->equipo_id,
                    'etiqueta' => 'Separar TM ' . $tmId . ' (nombre de pila)',
                ])) . '" target="_blank">Mover</a>'
                : '—';
            $cuerpo .= '<tr><td>' . e($c->nombre ?: '¿sin equipo?') . '</td><td>' . (int) $c->n . '</td>'
                . '<td>' . e(substr((string) $c->desde, 0, 10)) . '</td><td>' . e(substr((string) $c->hasta, 0, 10)) . '</td>'
                . '<td>' . $link . '</td></tr>';
        }
        $cuerpo .= '</tbody></table>';

        // Partidos donde jugaron LOS DOS, uno en cada equipo (se enfrentaron).
        // Con el bug quedaron los dos en la misma ficha: la alineación se
        // separa sola al mover (tiene equipo), pero goles, tarjetas y cambios
        // no tienen equipo y Mover los marca como dudosos. Se arreglan
        // rehaciendo el partido desde TM, DESPUÉS de mover: con el mapeo ya
        // corregido, el rehacer escribe cada cosa en la ficha que va.
        $cruces = DB::table('alineacions as a')
            ->join('partidos', 'partidos.id', '=', 'a.partido_id')
            ->whereIn('a.jugador_id', [$r['viejo'], $r['nuevo']])
            ->groupBy('a.partido_id', 'partidos.dia')
            ->havingRaw('COUNT(DISTINCT a.equipo_id) > 1')
            ->orderBy('partidos.dia')
            ->get([DB::raw('a.partido_id'), DB::raw('partidos.dia')]);

        if (count($cruces)) {
            $equiposDe = [];
            foreach (DB::table('partidos')->whereIn('partidos.id', $cruces->pluck('partido_id')->all())
                         ->leftJoin('equipos as l', 'l.id', '=', 'partidos.equipol_id')
                         ->leftJoin('equipos as v', 'v.id', '=', 'partidos.equipov_id')
                         ->get(['partidos.id', 'l.nombre as local', 'v.nombre as visitante']) as $x) {
                $equiposDe[(int) $x->id] = trim($x->local . ' – ' . $x->visitante);
            }
            $cuerpo .= '<h2>Partidos donde jugaron los dos (' . count($cruces) . ')</h2>'
                . '<p class="sub">Uno en cada equipo. Primero <b>Mover</b> el club; recién después <b>Rehacer</b> cada uno '
                . 'de estos (1 llamada a la API cada uno): así los goles, tarjetas y cambios quedan en la ficha correcta. '
                . 'Si rehacés antes de mover, vuelve a salir todo bien igual, pero la alineación de la ficha vieja de ese '
                . 'partido ya no la vas a ver en Mover.</p><table><tbody>';
            foreach ($cruces as $c) {
                $pid = (int) $c->partido_id;
                $cuerpo .= '<tr><td>' . e(substr((string) $c->dia, 0, 10)) . '</td>'
                    . '<td>' . e(isset($equiposDe[$pid]) ? $equiposDe[$pid] : '#' . $pid) . '</td>'
                    . '<td><a href="' . e(route('import_detalles.ver', ['partido_id' => $pid])) . '" target="_blank">Ver</a>'
                    . ' · <a class="err" href="' . e(route('import_detalles.bajar', ['partido_id' => $pid, 'forzar' => 1]))
                    . '" target="_blank">Rehacer</a></td></tr>';
            }
            $cuerpo .= '</tbody></table>';
        }

        $cuerpo .= $avisos;

        return $this->pagina('Separar', $cuerpo);
    }

    private function card($n, $label, $tono = '')
    {
        return '<div class="card ' . $tono . '"><b>' . (int) $n . '</b><span>' . e($label) . '</span></div>';
    }

    /**
     * Estas pantallas se arman como HTML acá y se muestran dentro del layout
     * de administración (`resources/views/import/pagina.blade.php`), para tener
     * el menú de siempre. El CSS vive allá, prefijado con `.import-tm`.
     */
    /**
     * Las columnas de la base que apuntan a `equipos.id`.
     *
     * Se descubren solas —no hay lista escrita a mano que sobreviva a la
     * próxima tabla— leyendo las foreign keys del esquema. A eso se le suman
     * las que **no tienen** foreign key, que son las de siempre: los mapeos y
     * el staging se crearon a mano y nunca la tuvieron (ver la memoria
     * [[mapeos-tm-rotos]]: una tabla sin foreign key es una promesa que nadie
     * cumple).
     *
     * Devuelve `[['tabla' => t, 'columna' => c, 'de' => 'fk'|'lista'], ...]`.
     */
    /**
     * Todas las columnas que apuntan a `equipos.id`.
     *
     * La lista vive en `DuplicadosEquipos` porque la usan las dos pantallas: la
     * de unificar (para mudar las filas) y la de equipos repetidos (para contar
     * cuánto tiene cada ficha). Con dos listas, un día una diría «ficha vacía»
     * de una ficha que la otra todavía muda.
     */
    private function columnasDeEquipo()
    {
        return \App\Services\DuplicadosEquipos::columnasDeEquipo();
    }

    /**
     * Columnas que *parecen* apuntar a un equipo y no están cubiertas.
     *
     * No se tocan: se muestran. Es el único freno honesto contra el error que
     * arruinaría una fusión —dejar filas apuntando a un equipo que ya no juega
     * nada—, sin caer en el otro, que es pisar una columna que se llama igual
     * y significa otra cosa.
     */
    private function columnasSospechosas(array $cubiertas)
    {
        $base = DB::getDatabaseName();
        $ya = [];
        foreach ($cubiertas as $c) $ya[$c['tabla'] . '.' . $c['columna']] = true;

        $out = [];
        $filas = DB::select(
            'SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.COLUMNS '
            . 'WHERE TABLE_SCHEMA = ? AND (COLUMN_NAME LIKE ? OR COLUMN_NAME = ?) '
            . 'ORDER BY TABLE_NAME, COLUMN_NAME', [$base, 'equipo%\_id', 'rival_id']);
        foreach ($filas as $f) {
            if ($f->t === 'equipos') continue;
            if (isset($ya[$f->t . '.' . $f->c])) continue;
            $out[] = ['tabla' => $f->t, 'columna' => $f->c];
        }
        return $out;
    }

    /**
     * Filas que chocarían contra un índice único al mover la columna.
     *
     * Sin esto la fusión se cae a la mitad con un 1062 y —dentro de la
     * transacción— no pasa nada, pero no sabés por qué. Con esto se sabe antes
     * y se ve exactamente cuántas filas hay que resolver a mano.
     */
    private function choquesAlMover($tabla, $columna, $origen, $destino)
    {
        $base = DB::getDatabaseName();
        $filas = DB::select(
            'SELECT INDEX_NAME AS i, COLUMN_NAME AS c FROM information_schema.STATISTICS '
            . 'WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND NON_UNIQUE = 0 '
            . 'ORDER BY INDEX_NAME, SEQ_IN_INDEX', [$base, $tabla]);

        $indices = [];
        foreach ($filas as $f) $indices[$f->i][] = $f->c;

        $out = [];
        foreach ($indices as $nombre => $cols) {
            if (!in_array($columna, $cols, true)) continue;

            $otras = array_values(array_diff($cols, [$columna]));
            $sql = 'SELECT COUNT(*) AS n FROM `' . $tabla . '` a JOIN `' . $tabla . '` b ON b.`'
                . $columna . '` = ?';
            foreach ($otras as $o) $sql .= ' AND a.`' . $o . '` <=> b.`' . $o . '`';
            $sql .= ' WHERE a.`' . $columna . '` = ?';

            $n = (int) DB::select($sql, [$destino, $origen])[0]->n;
            if ($n) $out[] = ['indice' => $nombre, 'columnas' => $cols, 'filas' => $n];
        }
        return $out;
    }

    /**
     * Unificar dos equipos que son el mismo club.
     *
     * Por qué existe: Transfermarkt **renombra el verein** cuando un club se
     * muda o se rebautiza —Cortuluá pasó a ser Internacional de Palmira y la
     * ficha `verein/17467` sigue teniendo las temporadas desde 2002—, al revés
     * que cuando se fusiona o se refunda, donde crea una entidad nueva y deja
     * la vieja con el año entre paréntesis (ver [[clubes-fusionados-tm]]).
     * Entonces el partido viejo llega con el nombre NUEVO y el importador creó
     * un equipo aparte: quedan dos equipos nuestros para un solo club, y todos
     * los partidos viejos fallan el chequeo de clubes.
     *
     * Eso NO se arregla con `equipo_tm`: `tm_club_id` es unique, así que atar el
     * verein al equipo viejo rompe los partidos nuevos y al revés. Hay que
     * unificar los dos equipos, y para equipos no había ninguna herramienta
     * (`FusionPersonas` es de personas).
     *
     * Reglas de la pantalla, en el mismo espíritu que la fusión de personas:
     * primero se mira y después se aplica (nada se escribe sin `aplicar=1`), la
     * lista de tablas sale del esquema y no de la memoria, los choques contra
     * índices únicos se cuentan ANTES y bloquean el botón, todo va en una
     * transacción, y **no se borra nada**: el equipo que se vacía queda ahí para
     * que lo mires y lo borres vos.
     */
    public function fusionarEquipos(Request $request)
    {
        set_time_limit(0);

        $origen  = (int) $request->get('origen', 0);
        $destino = (int) $request->get('destino', 0);
        $aplicar = (string) $request->get('aplicar', '0') === '1';

        $cuerpo = '<p class="sub"><a href="' . e(route('import_detalles.clubes_tm')) . '">← Clubes de '
            . 'Transfermarkt</a> · <a href="' . e(route('import_detalles.equipos_repetidos'))
            . '">Equipos que parecen el mismo club</a></p>'
            . '<h1>Unificar dos equipos que son el mismo club</h1>'
            . '<p class="sub">Para cuando un club tuyo quedó <b>partido en dos equipos</b>. Pasa porque '
            . 'Transfermarkt <b>renombra el mismo verein</b> cuando el club se muda o se rebautiza —Cortuluá y '
            . '«Internacional de Palmira» son la misma ficha, con las temporadas desde 2002 adentro—, así que el '
            . 'partido viejo llega con el nombre nuevo y el importador creó un equipo aparte. Mientras estén '
            . 'separados, <b>todos los partidos viejos fallan el chequeo de clubes</b> y no se les puede bajar ni '
            . 'repasar nada.</p>'
            . '<p class="sub">Atar el club de TM al equipo viejo no alcanza: <code>equipo_tm.tm_club_id</code> es '
            . 'único, o sea que un verein apunta a <b>un</b> equipo. Arregla los partidos viejos y rompe los nuevos. '
            . 'Hay que unificar.</p>'
            . '<p class="sub"><b>No gasta ninguna llamada</b>: es todo de tu base. Mirar no escribe nada.</p>';

        $opciones = $this->opcionesEquipos();

        $cuerpo .= '<form method="get" class="acciones">'
            . '<label class="sub">El que <b>se va</b> (sus registros se mudan)</label> '
            . '<select name="origen" class="s2" data-placeholder="equipo que se va…" required>'
            . $this->conSeleccion($opciones, $origen) . '</select> '
            . '<label class="sub">El que <b>queda</b></label> '
            . '<select name="destino" class="s2" data-placeholder="equipo que queda…" required>'
            . $this->conSeleccion($opciones, $destino) . '</select> '
            . '<button class="boton" type="submit">Ver qué se movería</button></form>';

        if (!$origen || !$destino) {
            $cuerpo .= '<p class="sub">Si no sabés cuáles están partidos en dos, la lista la arma sola '
                . '<a href="' . e(route('import_detalles.equipos_repetidos')) . '">Equipos que parecen el mismo '
                . 'club</a>.</p>'
                . '<p class="sub">Elegí los dos equipos. Conviene que <b>se vaya el que tiene menos</b> '
                . 'registros —normalmente el que creó el importador con el nombre nuevo—, y que quede el que tiene '
                . 'la historia. El nombre del que queda se cambia después, desde su ficha: unificar no lo toca.</p>';
            return $this->pagina('Unificar equipos', $cuerpo);
        }

        if ($origen === $destino) {
            $cuerpo .= '<div class="err-box">Son el mismo equipo.</div>';
            return $this->pagina('Unificar equipos', $cuerpo);
        }

        $nOrigen  = $this->nombreEquipo($origen);
        $nDestino = $this->nombreEquipo($destino);

        $cols = $this->columnasDeEquipo();

        $total = 0; $choques = []; $conteo = [];
        foreach ($cols as $c) {
            $n = DB::table($c['tabla'])->where($c['columna'], $origen)->count();
            $conteo[] = $c + ['filas' => $n];
            $total += $n;
            if ($n) {
                foreach ($this->choquesAlMover($c['tabla'], $c['columna'], $origen, $destino) as $ch) {
                    $choques[] = $ch + ['tabla' => $c['tabla'], 'columna' => $c['columna']];
                }
            }
        }

        $cuerpo .= '<h2>' . e((string) $nOrigen) . ' <span class="sub">#' . $origen . '</span> → '
            . e((string) $nDestino) . ' <span class="sub">#' . $destino . '</span></h2>';

        // El freno contra el error grave: si los dos jugaron ENTRE SÍ, no son el
        // mismo club. Unificarlos dejaría partidos de un equipo contra sí mismo,
        // y eso no se deshace mirando la base después.
        $entreSi = DB::table('partidos')
            ->where(function ($w) use ($origen, $destino) {
                $w->where(function ($x) use ($origen, $destino) {
                    $x->where('equipol_id', $origen)->where('equipov_id', $destino);
                })->orWhere(function ($x) use ($origen, $destino) {
                    $x->where('equipol_id', $destino)->where('equipov_id', $origen);
                });
            })->count();

        if ($entreSi) {
            $cuerpo .= '<div class="err-box"><b>Estos dos equipos jugaron ' . (int) $entreSi . ' partido(s) '
                . 'entre sí</b>, así que no son el mismo club —o uno de esos partidos está mal cargado—. '
                . 'Unificarlos dejaría partidos de un equipo contra sí mismo. No sigo.</div>';
            return $this->pagina('Unificar equipos', $cuerpo);
        }

        $cuerpo .= '<div class="scroll"><table><thead><tr><th>Tabla</th><th>Columna</th>'
            . '<th class="num">Filas que se mudan</th><th>Cómo se encontró</th></tr></thead><tbody>';
        foreach ($conteo as $c) {
            $cuerpo .= '<tr' . ($c['filas'] ? '' : ' class="sub"') . '><td>' . e($c['tabla']) . '</td>'
                . '<td>' . e($c['columna']) . '</td>'
                . '<td class="num">' . (int) $c['filas'] . '</td>'
                . '<td class="sub">' . ($c['de'] === 'fk' ? 'foreign key' : 'lista (no tiene foreign key)')
                . '</td></tr>';
        }
        $cuerpo .= '</tbody></table></div>';

        // Lo que el esquema no explica solo: columnas que se llaman como para
        // apuntar a un equipo y no están cubiertas.
        $sosp = $this->columnasSospechosas($cols);
        if (!empty($sosp)) {
            $cuerpo .= '<div class="err-box"><b>Estas columnas se llaman como para apuntar a un equipo y '
                . 'NO se van a tocar</b> (no tienen foreign key y no están en la lista verificada). Si alguna es '
                . 'de verdad un equipo, avisá antes de unificar: si no, sus filas quedan apuntando al equipo que '
                . 'se vacía.<br>';
            foreach ($sosp as $s) {
                $n = 0;
                try { $n = DB::table($s['tabla'])->where($s['columna'], $origen)->count(); } catch (\Exception $e) {}
                $cuerpo .= '• <code>' . e($s['tabla']) . '.' . e($s['columna']) . '</code> — ' . (int) $n
                    . ' fila(s) con #' . $origen . '<br>';
            }
            $cuerpo .= '</div>';
        }

        if (!$total) {
            $cuerpo .= '<div class="ok-box">El equipo #' . $origen . ' no tiene ninguna fila colgando: no hay '
                . 'nada que mudar. Si además no lo usás, borralo desde su ficha.</div>';
            return $this->pagina('Unificar equipos', $cuerpo);
        }

        if (!empty($choques)) {
            $cuerpo .= '<div class="err-box"><b>Hay filas que chocarían contra un índice único.</b> Mudarlas '
                . 'así las convierte en duplicados de las que ya tiene el #' . $destino . ', y la base rechaza la '
                . 'operación entera. Hay que resolver esas filas primero —a mano, mirando cuál de las dos es la '
                . 'buena—, y recién después unificar.<br>';
            foreach ($choques as $ch) {
                $cuerpo .= '• <code>' . e($ch['tabla']) . '</code> · índice <code>' . e($ch['indice'])
                    . '</code> (' . e(implode(', ', $ch['columnas'])) . ') — <b>' . (int) $ch['filas']
                    . '</b> fila(s)<br>';
            }
            $cuerpo .= '</div>';
            return $this->pagina('Unificar equipos', $cuerpo);
        }

        if (!$aplicar) {
            $url = route('import_detalles.fusionar_equipos',
                ['origen' => $origen, 'destino' => $destino, 'aplicar' => 1]);
            $cuerpo .= '<div class="ok-box">Se mudan <b>' . $total . '</b> fila(s) y ningún índice único choca. '
                . 'Va todo en una transacción: o entra completo o no entra nada.</div>'
                . '<p class="sub"><b>Qué NO hace:</b> no borra el equipo #' . $origen . ' —queda vacío, para que '
                . 'lo mires y lo borres vos— y no le cambia el nombre al #' . $destino . '. Deshacer no hay: '
                . 'volver atrás es unificar al revés, y las filas que ya estaban mezcladas no se pueden separar.</p>'
                . '<p class="acciones"><a class="boton" href="' . e($url) . '">Unificar: mudar las ' . $total
                . ' filas a #' . $destino . '</a></p>';
            return $this->pagina('Unificar equipos', $cuerpo);
        }

        // ── Aplicar ────────────────────────────────────────────────────────
        $movidas = [];
        try {
            DB::transaction(function () use ($conteo, $origen, $destino, &$movidas) {
                foreach ($conteo as $c) {
                    if (!$c['filas']) continue;
                    $movidas[$c['tabla'] . '.' . $c['columna']] = DB::table($c['tabla'])
                        ->where($c['columna'], $origen)->update([$c['columna'] => $destino]);
                }
            });
        } catch (\Exception $e) {
            $cuerpo .= '<div class="err-box"><b>No se unificó nada.</b> La transacción se cayó y volvió todo '
                . 'atrás: ' . e($e->getMessage()) . '</div>';
            return $this->pagina('Unificar equipos', $cuerpo);
        }

        $cuerpo .= '<div class="ok-box"><b>Unificado.</b> ';
        foreach ($movidas as $donde => $n) $cuerpo .= '<br>• <code>' . e($donde) . '</code> — ' . (int) $n . ' fila(s)';
        $cuerpo .= '</div>';

        // Los partidos del equipo que queda vuelven a la cola: si estaban
        // marcados «los clubes no coinciden» era justamente por esto.
        if ($this->columnaClubesMal()) {
            $ids = DB::table('partidos')
                ->where(function ($w) use ($destino) {
                    $w->where('equipol_id', $destino)->orWhere('equipov_id', $destino);
                })->pluck('id')->all();
            TmDetallePartido::marcarClubesMal($ids, false);
            $cuerpo .= '<p class="sub">Les saqué la marca de «clubes cruzados» a los partidos del #' . $destino
                . ': vuelven a la cola del repaso y ahí se confirma que aparean.</p>';
        }

        $cuerpo .= '<p class="sub">Quedó pendiente, a mano: <b>el nombre</b> del #' . $destino . ' (si el que '
            . 'querés mostrar es el otro, cambiáselo en su ficha) y <b>borrar</b> el #' . $origen . ', que quedó '
            . 'vacío. Y revisá <a href="' . e(route('import_detalles.clubes_tm',
                ['buscar' => (string) $nDestino])) . '">los clubes de TM atados</a>: ahora tienen que apuntar '
            . 'los dos al mismo equipo.</p>';

        return $this->pagina('Unificar equipos', $cuerpo);
    }


    /**
     * Equipos que parecen ser el mismo club.
     *
     * La pantalla de al lado —«Unificar dos equipos»— arregla un club partido
     * en dos, pero hay que saber de antemano CUÁL está partido. Acá aparece la
     * lista sola: los pares de equipos cuyos nombres se parecen tanto que casi
     * seguro son la misma ficha cargada dos veces («Olympiacos Piraeus» y
     * «Olympiakos Piraeus», «Olympique Lyon» y «Olympique Lyonnais»).
     *
     * Dos cosas que conviene entender antes de mirar la lista:
     *
     * 1. **No todo par se arregla unificando.** En la mitad de los casos una de
     *    las dos fichas está VACÍA —el importador la creó, o quedó de una carga
     *    a mano— y ahí unificar no mueve nada: lo que corresponde es borrar la
     *    ficha de más. La columna «Registros» es la que lo dice, y la fila
     *    ofrece el camino que corresponde, no los dos.
     * 2. **La lista no es una sentencia.** Dos clubes distintos del mismo país
     *    se llaman parecido todo el tiempo. Por eso cada fila dice POR QUÉ entró
     *    y muestra las señales (estadio, fundación, escudo, años con partidos,
     *    clubes de TM atados): la decisión es de quien mira.
     *
     * El único descarte automático es el par que **jugó entre sí**: eso no es
     * un puntaje bajo, es la prueba de que son dos clubes. Esos no se listan y
     * se cuentan aparte, para que no parezca que la pantalla no los vio.
     *
     * No escribe nada: es todo de tu base y mirar no gasta ninguna llamada.
     */
    public function equiposRepetidos(Request $request, $aviso = '')
    {
        set_time_limit(0);

        $umbral = (int) $request->get('umbral', \App\Services\DuplicadosEquipos::UMBRAL);
        $umbral = max(50, min(100, $umbral));
        $cruzar = (string) $request->get('cruzar_pais', '0') === '1';
        $buscar = trim((string) $request->get('buscar', ''));
        $ver    = (string) $request->get('ver', '');

        // Los filtros viajan en cada POST para volver a la misma vista.
        $volver = ['umbral' => $umbral, 'buscar' => $buscar, 'cruzar_pais' => $cruzar ? 1 : 0];
        $hayTabla = \App\Services\DuplicadosEquipos::hayTablaDescartados();

        $cuerpo = '<p class="sub"><a href="' . e(route('import_detalles.index')) . '">← Detalle de los partidos</a>'
            . ' · <a href="' . e(route('import_detalles.fusionar_equipos')) . '">Unificar dos equipos</a></p>'
            . '<h1>Equipos que parecen el mismo club</h1>'
            . '<p class="sub">Transfermarkt nombra al mismo club de dos maneras según el partido, y el importador '
            . '—que aparea por nombre— crea un equipo aparte. Desde ahí el club queda <b>partido en dos</b>: la '
            . 'mitad de los partidos cuelga de una ficha y la mitad de la otra, y ninguno de los dos lados se ve '
            . 'entero en el sitio.</p>'
            . '<p class="sub"><b>Fijate primero la columna «Registros».</b> Si una de las dos fichas está vacía no '
            . 'hay nada que unificar: se borra. Unificar es para cuando las dos tienen historia.</p>'
            . '<p class="sub">Un par donde los dos equipos <b>jugaron entre sí</b> no se lista: si se enfrentaron '
            . 'no son el mismo club. <b>No gasta ninguna llamada</b> y mirar no escribe nada.</p>'
            . $aviso;

        // El action explícito no es adorno: después de borrar, la URL es la del
        // POST y un form sin action mandaría el filtro ahí, que no acepta GET.
        $cuerpo .= '<form method="get" class="acciones" action="'
            . e(route('import_detalles.equipos_repetidos')) . '">'
            . '<label class="sub">Umbral</label> '
            . '<input type="number" name="umbral" value="' . $umbral . '" min="50" max="100" size="4"> '
            . '<label class="sub">Buscar</label> '
            . '<input type="text" name="buscar" value="' . e($buscar) . '" size="18" placeholder="parte del nombre"> '
            . '<label class="sub"><input type="checkbox" name="cruzar_pais" value="1"'
            . ($cruzar ? ' checked' : '') . '> incluir los de distinto país</label> '
            . '<button class="boton" type="submit">Ver</button>'
            . '</form>'
            . '<p class="sub">El umbral es qué tan parecidos tienen que ser los nombres: 100 es idéntico, 95 «suena '
            . 'igual», 86 uno adentro del otro, 78 a dos letras de distancia. Después suma o resta lo que dice la '
            . 'ficha: mismo estadio, mismo escudo y misma fundación suman, y jugar torneos en común sin '
            . 'cruzarse resta 15. Bajá el umbral para ver los que quedaron abajo.</p>';

        if (!$hayTabla) {
            $cuerpo .= '<div class="warn-box">Falta la tabla <code>equipo_descartados</code>: hasta que corras '
                . '<code>php artisan migrate</code>, el botón «No son el mismo club» no puede guardar nada y los '
                . 'pares que ya miraste van a volver a salir.</div>';
        }

        $r     = \App\Services\DuplicadosEquipos::pares($umbral, $cruzar);
        $pares = $r['pares'];

        if ($ver === 'descartados') {
            $cuerpo .= '<h2>Pares que marcaste «no son el mismo club»</h2>'
                . '<p class="sub"><a href="' . e(route('import_detalles.equipos_repetidos', $volver))
                . '">← volver a los candidatos</a></p>'
                . $this->equiposDescartadosHtml($volver);
            return $this->pagina('Equipos repetidos', $cuerpo);
        }

        if ($buscar !== '') {
            $b = mb_strtolower($buscar, 'UTF-8');
            $pares = array_values(array_filter($pares, function ($p) use ($b) {
                foreach ($p['equipos'] as $e) {
                    if (mb_strpos(mb_strtolower($e['nombre'], 'UTF-8'), $b) !== false) return true;
                }
                return false;
            }));
        }

        $cuerpo .= '<p class="sub">Mirados <b>' . (int) $r['equipos'] . '</b> equipos · <b>' . count($pares)
            . '</b> par(es) por revisar'
            . ($r['jugaron'] ? ' · <b>' . (int) $r['jugaron'] . '</b> descartado(s) solos porque los dos equipos '
                . 'jugaron entre sí' : '')
            . ($r['tope'] ? ' · <b>la lista se cortó en ' . \App\Services\DuplicadosEquipos::TOPE
                . '</b>: subí el umbral' : '')
            . (!empty($r['marcados']) ? ' · <b>' . (int) $r['marcados'] . '</b> que ya marcaste como '
                . '<a href="' . e(route('import_detalles.equipos_repetidos', $volver + ['ver' => 'descartados']))
                . '">clubes distintos</a>' : '')
            . '.</p>';

        if (!$pares) {
            $cuerpo .= '<div class="ok-box">No hay ningún par de equipos que se parezca tanto'
                . ($buscar !== '' ? ' entre los que tienen «' . e($buscar) . '» en el nombre' : '')
                . ' con umbral ' . $umbral . '.</div>';
            return $this->pagina('Equipos repetidos', $cuerpo);
        }

        // Una ficha: nombre, país, registros, años con partidos y clubes de TM.
        $ficha = function ($id, $par) {
            $e   = $par['equipos'][$id];
            $reg = (int) $par['reg'][$id];
            $an  = $par['anios'][$id];
            $tm  = $par['tm'][$id];

            $txt = '<a href="' . e(route('equipos.ver', ['equipoId' => $id])) . '" target="_blank"><b>'
                . e($e['nombre']) . '</b></a> <span class="sub">#' . $id . '</span>';
            $txt .= '<br><span class="sub">' . e($e['pais_txt'] ?: 'sin país');
            if ($e['estadio'] !== '') $txt .= ' · ' . e($e['estadio']);
            if ($e['fundacion']) $txt .= ' · fund. ' . e($e['fundacion']);
            $txt .= '</span>';
            $txt .= '<br>' . ($reg
                ? '<b>' . $reg . '</b> registro(s)'
                : '<b class="err">ficha vacía</b>');
            if ($an) $txt .= ' <span class="sub">· partidos ' . e($an['desde'])
                . ($an['hasta'] !== $an['desde'] ? '-' . e($an['hasta']) : '') . '</span>';
            foreach ($tm as $t) {
                $txt .= '<br><span class="sub">TM ' . (int) $t->tm_club_id
                    . ($t->nombre_tm ? ' «' . e((string) $t->nombre_tm) . '»' : '') . '</span>';
            }
            return $txt;
        };

        // El botón de borrar. La pregunta viaja por `data-` y no interpolada
        // adentro del string de JavaScript: un apóstrofo en el nombre del club
        // («Newell's») partiría el confirm al medio.
        $borrar = function ($id, $nombre) use ($volver) {
            $campos = '';
            foreach ($volver as $k => $v) {
                $campos .= '<input type="hidden" name="' . $k . '" value="' . e((string) $v) . '">';
            }
            return '<form method="post" style="display:inline" action="'
                . e(route('import_detalles.equipos_repetidos_borrar')) . '"'
                . ' data-pregunta="' . e('Borrar la ficha #' . $id . ' «' . $nombre . '»? No tiene ningún '
                    . 'registro, pero el borrado no se puede deshacer.') . '"'
                . ' onsubmit="return confirm(this.getAttribute(\'data-pregunta\'))">'
                . '<input type="hidden" name="_token" value="' . e(csrf_token()) . '">'
                . '<input type="hidden" name="equipo_id" value="' . (int) $id . '">'
                . $campos
                . '<button class="boton" type="submit">Borrar el #' . (int) $id . '</button></form> ';
        };

        // «No son el mismo club»: la única forma de que un par deje de salir
        // para siempre. Va en TODAS las filas, incluidas las de ficha vacía:
        // una ficha vacía puede ser igual un club distinto que nunca se usó.
        $distintos = function ($x, $y) use ($volver, $hayTabla) {
            if (!$hayTabla) return '';

            $campos = '';
            foreach ($volver as $k => $v) {
                $campos .= '<input type="hidden" name="' . $k . '" value="' . e((string) $v) . '">';
            }
            return '<form method="post" style="display:inline" action="'
                . e(route('import_detalles.equipos_repetidos_marcar')) . '">'
                . '<input type="hidden" name="_token" value="' . e(csrf_token()) . '">'
                . '<input type="hidden" name="equipo_a" value="' . (int) $x . '">'
                . '<input type="hidden" name="equipo_b" value="' . (int) $y . '">'
                . '<input type="text" name="motivo" size="14" placeholder="por qué (opcional)"> '
                . '<button class="boton-sec" type="submit">No son el mismo club</button></form>';
        };

        // «Qué hacer» va ANTES del motivo: es la columna que se usa, y si queda
        // última se la come el ancho de la tabla y el botón no se ve.
        $cuerpo .= '<div class="scroll"><table><thead><tr><th class="num">Puntaje</th><th>Un equipo</th>'
            . '<th>El otro</th><th>Qué hacer</th><th>Por qué aparece</th></tr></thead><tbody>';

        foreach ($pares as $p) {
            $a = $p['a']; $b = $p['b'];

            if ($p['vacia']) {
                $vac   = $p['vacia'];
                $lleno = $vac === $a ? $b : $a;
                $nombreVacia = $p['equipos'][$vac]['nombre'];

                if (!$p['reg'][$a] && !$p['reg'][$b]) {
                    $accion = '<b>Las dos fichas están vacías</b><br><span class="sub">Ninguna se usa en ningún '
                        . 'lado: quedate con la que tenga mejor nombre y borrá la otra.</span>'
                        . $borrar($a, $p['equipos'][$a]['nombre'])
                        . $borrar($b, $p['equipos'][$b]['nombre']);
                } else {
                    $accion = '<span class="sub">No tiene ninguna fila colgando: unificar no movería nada. '
                        . 'Toda la historia está en el #' . $lleno . '.</span>'
                        . $borrar($vac, $nombreVacia)
                        . '<br><a class="boton-sec" href="' . e(route('equipos.index', ['buscarpor' => $nombreVacia]))
                        . '" target="_blank">Verlo en Equipos</a>';
                }
            } else {
                $accion = '<a class="boton" href="' . e(route('import_detalles.fusionar_equipos',
                        ['origen' => $p['origen'], 'destino' => $p['destino']])) . '" target="_blank">'
                    . 'Ver qué se movería</a><br><span class="sub">Se iría el #' . $p['origen'] . ' (el de menos '
                    . 'registros) y quedaría el #' . $p['destino'] . '. Mirar no escribe nada.</span>';
            }

            $clase = $p['comunes'] ? ' class="warn"' : '';

            $cuerpo .= '<tr' . $clase . '><td class="num"><b>' . (int) $p['puntaje'] . '</b></td>'
                . '<td>' . $ficha($a, $p) . '</td>'
                . '<td>' . $ficha($b, $p) . '</td>'
                . '<td class="hacer">' . $accion . '<br>' . $distintos($a, $b) . '</td>'
                . '<td class="sub wrap">' . e(implode(' · ', $p['motivos'])) . '</td></tr>';
        }

        $cuerpo .= '</tbody></table></div>'
            . '<p class="sub">Las filas resaltadas son las que jugaron <b>torneos en común</b> sin enfrentarse: '
            . 'sospechosas de ser dos clubes distintos de verdad, aunque se llamen parecido. Mirá el país y los años '
            . 'antes de tocarlas.</p>';

        return $this->pagina('Equipos repetidos', $cuerpo);
    }

    /**
     * Borra una ficha de equipo que no tiene NADA colgando.
     *
     * Es la otra mitad de «Equipos que parecen el mismo club»: cuando una de
     * las dos fichas está vacía no hay nada que unificar, y mandar al usuario a
     * buscarla al listado de Equipos para apretar Eliminar es hacerle repetir a
     * mano lo que la pantalla ya sabe.
     *
     * Las tres reglas, que son las mismas que el borrado de personas huérfanas:
     *
     * 1. **No se confía en lo que vio el navegador.** El conteo se rehace acá
     *    adentro de la transacción, con la fila de `equipos` tomada con
     *    `lockForUpdate()`. Entre que se dibujó la pantalla y se apretó el
     *    botón pudo entrar una alineación.
     * 2. **Un solo criterio de "vacía".** Las tablas salen de
     *    `DuplicadosEquipos::columnasDeEquipo()`, la misma lista que usa la
     *    pantalla para mostrar «ficha vacía» y la fusión para mudar filas. Con
     *    dos listas aparecería un botón que el servidor rechaza siempre.
     * 3. **Si hay una sola fila, no se borra nada** y se dice dónde está. El
     *    borrado a lo bruto que hacen `JugadorController@destroy` y sus hermanos
     *    —`delete()` sin contar— es justo lo que tira el 500 por foreign key.
     *
     * No tiene vuelta atrás: por eso el botón pregunta antes y el nombre del
     * equipo viaja por `data-`, no interpolado adentro del string de JavaScript
     * (un apóstrofo en el nombre parte el `confirm` al medio).
     */
    public function borrarEquipoVacio(Request $request)
    {
        $id = (int) $request->get('equipo_id', 0);

        $aviso = '';
        if (!$id) {
            $aviso = '<div class="err-box">No vino ningún equipo para borrar.</div>';
            return $this->equiposRepetidos($request, $aviso);
        }

        $nombre = $this->nombreEquipo($id);
        $problema = '';

        try {
            DB::transaction(function () use ($id, &$problema) {
                $eq = DB::table('equipos')->where('id', $id)->lockForUpdate()->first();
                if (!$eq) { $problema = 'El equipo #' . $id . ' ya no está en la base.'; return; }

                foreach (\App\Services\DuplicadosEquipos::columnasDeEquipo() as $c) {
                    $n = DB::table($c['tabla'])->where($c['columna'], $id)->count();
                    if ($n) {
                        $problema = 'El equipo #' . $id . ' tiene ' . $n . ' fila(s) en <code>'
                            . e($c['tabla']) . '.' . e($c['columna']) . '</code>: no está vacío y no se borró '
                            . 'nada. Si de verdad es el mismo club, unificalo en vez de borrarlo.';
                        return;
                    }
                }

                DB::table('equipos')->where('id', $id)->delete();
            });
        } catch (\Exception $e) {
            $problema = 'La base no dejó borrarlo y volvió todo atrás: ' . e($e->getMessage());
        }

        $aviso = $problema
            ? '<div class="err-box">' . $problema . '</div>'
            : '<div class="ok-box"><b>Borrado el equipo #' . $id . '</b> («' . e((string) $nombre) . '»). '
                . 'No tenía ninguna fila colgando.</div>';

        return $this->equiposRepetidos($request, $aviso);
    }

    /**
     * «No son el mismo club» / «volver a mirarlo».
     *
     * El otro final de un par, y el más común de todos: dos clubes que se
     * llaman casi igual y se van a llamar casi igual para siempre (Ferro y
     * Ferro de General Pico, Huracán y Huracán de Tres Arroyos). Sin esto
     * vuelven a salir en cada carga, y una lista que siempre muestra lo mismo
     * deja de mirarse — que es exactamente como se pierden los duplicados de
     * verdad.
     *
     * Es lo único que la pantalla guarda además del borrado, y es una decisión
     * de una persona: por eso se marca de a uno, con su motivo, y se puede
     * volver atrás desde la solapa «Ya marcados» (a diferencia del borrado,
     * que no tiene vuelta).
     */
    public function marcarEquiposDistintos(Request $request)
    {
        $a = (int) $request->get('equipo_a', 0);
        $b = (int) $request->get('equipo_b', 0);
        $accion = (string) $request->get('accion', 'descartar');

        if (!$a || !$b || $a === $b) {
            return $this->equiposRepetidos($request, '<div class="err-box">No vino ningún par.</div>');
        }

        if (!\App\Services\DuplicadosEquipos::hayTablaDescartados()) {
            return $this->equiposRepetidos($request, '<div class="err-box">Falta la tabla '
                . '<code>equipo_descartados</code>: corré <code>php artisan migrate</code> y volvé.</div>');
        }

        $na = $this->nombreEquipo($a);
        $nb = $this->nombreEquipo($b);

        if ($accion === 'reabrir') {
            \App\Services\DuplicadosEquipos::reabrir($a, $b);
            $aviso = '<div class="ok-box">«' . e((string) $na) . '» #' . $a . ' y «' . e((string) $nb) . '» #' . $b
                . ' vuelven a la lista.</div>';
        } else {
            \App\Services\DuplicadosEquipos::descartar($a, $b, trim((string) $request->get('motivo', '')),
                optional($request->user())->id);
            $aviso = '<div class="ok-box">Anotado: «' . e((string) $na) . '» #' . $a . ' y «' . e((string) $nb)
                . '» #' . $b . ' <b>no son el mismo club</b>. No vuelven a aparecer.</div>';
        }

        return $this->equiposRepetidos($request, $aviso);
    }

    /** La solapa de los pares ya marcados, para revisarlos o deshacerlos. */
    private function equiposDescartadosHtml($volver)
    {
        $filas = \App\Services\DuplicadosEquipos::descartados();

        if (!$filas) {
            return '<div class="diag">Todavía no marcaste ningún par como «no son el mismo club».</div>';
        }

        $ids = [];
        foreach ($filas as $d) { $ids[] = (int) $d->equipo_id; $ids[] = (int) $d->equipo2_id; }
        $nombres = DB::table('equipos')->whereIn('id', array_unique($ids))->pluck('nombre', 'id');

        $nombre = function ($id) use ($nombres) {
            return isset($nombres[$id]) ? $nombres[$id] : '(borrado)';
        };

        $out = '<div class="scroll"><table><thead><tr><th>Un equipo</th><th>El otro</th><th>Motivo</th>'
            . '<th>Cuándo</th><th>Qué hacer</th></tr></thead><tbody>';

        foreach ($filas as $d) {
            $a = (int) $d->equipo_id; $b = (int) $d->equipo2_id;
            $campos = '';
            foreach ($volver as $k => $v) {
                $campos .= '<input type="hidden" name="' . $k . '" value="' . e((string) $v) . '">';
            }
            $out .= '<tr><td>' . e((string) $nombre($a)) . ' <span class="sub">#' . $a . '</span></td>'
                . '<td>' . e((string) $nombre($b)) . ' <span class="sub">#' . $b . '</span></td>'
                . '<td class="sub wrap">' . e((string) ($d->motivo ?: '—')) . '</td>'
                . '<td class="sub">' . e(substr((string) $d->created_at, 0, 10)) . '</td>'
                . '<td class="hacer"><form method="post" style="display:inline" action="'
                . e(route('import_detalles.equipos_repetidos_marcar')) . '">'
                . '<input type="hidden" name="_token" value="' . e(csrf_token()) . '">'
                . '<input type="hidden" name="accion" value="reabrir">'
                . '<input type="hidden" name="equipo_a" value="' . $a . '">'
                . '<input type="hidden" name="equipo_b" value="' . $b . '">'
                . $campos
                . '<button class="boton-sec" type="submit">Volver a mirarlo</button></form></td></tr>';
        }

        return $out . '</tbody></table></div>';
    }

    /**
     * Partidos con un equipo vacío.
     *
     * El síntoma que lo destapó: en la tanda de detalles salían seis partidos
     * de Atlético de Madrid 2012 con «Los clubes no coinciden. Base: #0 vs
     * #429 · Transfermarkt: #760 vs #429». Ese **#0 no es de Transfermarkt**:
     * `orientar()` imprime del lado «Base» el `equipol_id`/`equipov_id` del
     * partido, así que un 0 ahí significa que el partido quedó cargado **sin
     * rival**. Ni atar clubes en `equipo_tm` ni unificar equipos lo arregla:
     * hay que escribirle el equipo al partido.
     *
     * De dónde salen: el alta de fecha a mano (`FechaController::store`) guarda
     * `$request->equipol[$item]` sin validar, así que una fila con el select
     * sin elegir entra como 0 y nadie la frena. También entra acá el id que
     * quedó colgando de un equipo borrado — por eso la detección no pregunta
     * por «0» sino por «no está en `equipos`».
     *
     * La propuesta sale de lo que YA está guardado (`import_partidos`: los
     * equipos que resolvió el importador y, si no, los clubes de TM pasados por
     * `equipo_tm`), así que **no gasta ninguna llamada a la API**. Y se aplica
     * de a uno, con el tilde puesto donde hay propuesta pero la decisión del
     * lado del usuario: nada de "aplicar todo lo que reconocí solo".
     */
    public function equiposVacios(Request $request)
    {
        set_time_limit(0);

        $guardando = $request->isMethod('post');
        $escritos  = [];
        $rechazos  = [];

        if ($guardando) {
            list($escritos, $rechazos) = $this->equiposVaciosGuardar($request);
        }

        $total = $this->partidosSinEquipoCount();
        $filas = $this->partidosSinEquipo(300);

        $cuerpo = '<p class="sub"><a href="' . e(route('import_detalles.index')) . '">← Detalle de los partidos</a></p>'
            . '<h1>Partidos con un equipo vacío</h1>'
            . '<p class="sub">Cuando la tanda de detalles dice <b>«Los clubes no coinciden. Base: #0 vs #429»</b>, '
            . 'ese <b>0 no viene de Transfermarkt</b>: el aviso imprime del lado «Base» los equipos del partido tal '
            . 'como están en tu tabla, así que un 0 quiere decir que el partido <b>quedó cargado sin ese equipo</b>. '
            . 'Atar clubes en <a href="' . e(route('import_detalles.clubes_tm')) . '">equipo_tm</a> o '
            . '<a href="' . e(route('import_detalles.fusionar_equipos')) . '">unificar equipos</a> no lo arregla: '
            . 'hay que escribirle el equipo al partido, que es lo que se hace acá.</p>'
            . '<p class="sub">Entran también los partidos cuyo <code>equipol_id</code>/<code>equipov_id</code> apunta '
            . 'a un equipo que <b>ya no existe</b> (lo borraste después de cargarlo). La propuesta sale de lo que ya '
            . 'está guardado en <code>import_partidos</code> —el equipo que resolvió el importador, y si no, el club '
            . 'de TM pasado por <code>equipo_tm</code>—: <b>no gasta ninguna llamada a la API</b>, y mirar no escribe '
            . 'nada.</p>';

        if ($guardando) {
            $cuerpo .= count($escritos)
                ? '<div class="ok-box"><b>Listo: ' . count($escritos) . ' partido(s) con el equipo cargado.</b><br>'
                    . implode('<br>', array_map(function ($t) { return '• ' . $t; }, $escritos))
                    . '<br><span class="sub">Ahora les podés volver a pasar el detalle: el chequeo de clubes tiene '
                    . 'que dar bien.</span></div>'
                : '<div class="diag">No se escribió nada: no viniste con ningún partido tildado.</div>';

            if (!empty($rechazos)) {
                $cuerpo .= '<div class="err-box"><b>' . count($rechazos) . ' no se tocaron:</b><br>'
                    . implode('<br>', array_map(function ($t) { return '• ' . $t; }, $rechazos)) . '</div>';
            }
        }

        $cuerpo .= '<div class="cards">'
            . $this->card($total, 'Partidos con un equipo vacío', $total ? 'warn' : 'ok')
            . '</div>';

        if (!$total) {
            $cuerpo .= '<div class="ok-box">No hay ningún partido con un equipo vacío: los dos lados de todos los '
                . 'partidos apuntan a un equipo que existe.</div>';
            return $this->pagina('Equipos vacíos', $cuerpo);
        }

        // ── Armado de la tabla ──────────────────────────────────────────────
        $opciones = $this->opcionesEquipos();
        $fechas   = $this->mapaFechas(array_map(function ($f) { return (int) $f->id; }, $filas));
        $conProp  = 0;

        $cuerpo .= '<form method="post" action="' . e(route('import_detalles.equipos_vacios')) . '">'
            . '<input type="hidden" name="_token" value="' . e(csrf_token()) . '">';

        $cuerpo .= '<div class="scroll"><table><thead><tr>'
            . '<th></th><th>Fecha</th><th>Local</th><th>Visitante</th><th>Partido</th>'
            . '<th>Qué dice el fixture guardado</th><th></th>'
            . '</tr></thead><tbody>';

        foreach ($filas as $f) {
            $id  = (int) $f->id;
            $pro = $this->propuestaEquipos($id, $f->hay_l !== null, $f->hay_v !== null,
                (int) $f->equipol_id, (int) $f->equipov_id);

            $listo = ($f->hay_l !== null || $pro['l']) && ($f->hay_v !== null || $pro['v']);
            if ($listo) $conProp++;

            $cuerpo .= '<tr>'
                . '<td><input type="checkbox" name="sel[]" value="' . $id . '"' . ($listo ? ' checked' : '') . '></td>'
                . '<td class="num">' . e($f->dia ? substr($f->dia, 0, 10) : '—') . '</td>'
                . '<td>' . $this->celdaEquipo('l', $id, $f->hay_l !== null, (int) $f->equipol_id, $pro['l'], $opciones) . '</td>'
                . '<td>' . $this->celdaEquipo('v', $id, $f->hay_v !== null, (int) $f->equipov_id, $pro['v'], $opciones) . '</td>'
                . '<td class="num"><span class="id">#' . $id . '</span></td>'
                . '<td class="sub">' . ($pro['dice'] !== '' ? $pro['dice'] : '—')
                . ($pro['motivo'] ? '<br><span class="warn">' . e($pro['motivo']) . '</span>' : '') . '</td>'
                . '<td>' . $this->linkIncidencias(isset($fechas[$id]) ? $fechas[$id] : null) . '</td>'
                . '</tr>';
        }

        $cuerpo .= '</tbody></table></div>'
            . '<p class="acciones"><button class="boton" type="submit">Guardar los tildados</button> '
            . '<span class="sub">recién acá se escribe · sólo se toca el lado que está vacío, nunca el que ya '
            . 'tenía equipo</span></p></form>';

        if ($total > count($filas)) {
            $cuerpo .= '<p class="sub">Se muestran ' . count($filas) . ' de ' . $total . '. '
                . 'Guardá estos y volvé a entrar para ver los que siguen.</p>';
        }
        if ($conProp < count($filas)) {
            $cuerpo .= '<p class="sub">Los que vienen sin propuesta salen destildados: o no tienen fixture guardado '
                . '(se cargaron a mano) o el club de TM no está atado a ningún equipo tuyo. Para esos, elegí el '
                . 'equipo en el desplegable o atá el club desde '
                . '<a href="' . e(route('import_detalles.clubes_tm')) . '">Clubes de Transfermarkt</a>.</p>';
        }

        return $this->pagina('Equipos vacíos', $cuerpo);
    }

    /** Una celda de equipo: el nombre si está bien, el desplegable si está vacío. */
    private function celdaEquipo($lado, $partidoId, $hay, $idActual, $propuesto, $opciones)
    {
        if ($hay) {
            return e((string) $this->nombreEquipo($idActual))
                . ' <span class="sub">#' . (int) $idActual . '</span>';
        }

        $campo = $lado . '[' . (int) $partidoId . ']';
        return '<span class="warn">vacío' . ($idActual ? ' (#' . (int) $idActual . ' no existe)' : '') . '</span><br>'
            . '<select name="' . e($campo) . '" class="s2" data-placeholder="elegí el equipo…" style="min-width:200px">'
            . $this->conSeleccion($opciones, (int) $propuesto) . '</select>';
    }

    /** Los partidos cuyo equipo local o visitante no está en `equipos`. */
    private function partidosSinEquipo($limite = 300)
    {
        return DB::table('partidos as p')
            ->leftJoin('equipos as el', 'el.id', '=', 'p.equipol_id')
            ->leftJoin('equipos as ev', 'ev.id', '=', 'p.equipov_id')
            ->where(function ($w) { $w->whereNull('el.id')->orWhereNull('ev.id'); })
            ->select('p.id', 'p.dia', 'p.equipol_id', 'p.equipov_id',
                'el.id as hay_l', 'ev.id as hay_v')
            ->orderBy('p.dia', 'desc')->orderBy('p.id', 'desc')
            ->limit($limite)->get()->all();
    }

    private function partidosSinEquipoCount()
    {
        return (int) DB::table('partidos as p')
            ->leftJoin('equipos as el', 'el.id', '=', 'p.equipol_id')
            ->leftJoin('equipos as ev', 'ev.id', '=', 'p.equipov_id')
            ->where(function ($w) { $w->whereNull('el.id')->orWhereNull('ev.id'); })
            ->count();
    }

    /**
     * Qué equipo debería ir en el lado que falta, sin gastar una llamada.
     *
     * Primero la fila de staging, que ya resolvió los dos equipos cuando bajó
     * el partido (`equipo_id`/`rival_id`, orientados por `local`); si eso no
     * está, los clubes de TM pasados por `equipo_tm`.
     *
     * La orientación se decide con el lado que YA está bien: el equipo cargado
     * tiene que ser uno de los dos que dice el fixture, y el que sobra es el
     * que falta. Si no es ninguno de los dos, no se propone nada y se avisa:
     * ahí el problema no es el equipo vacío sino un gameId ajeno.
     */
    private function propuestaEquipos($partidoId, $hayL, $hayV, $equipolId, $equipovId)
    {
        $out = ['l' => null, 'v' => null, 'dice' => '', 'motivo' => null];

        $fila = DB::table('import_partidos')->where('partido_id', $partidoId)
            ->orderBy('id', 'desc')->first();
        if (!$fila) {
            $out['motivo'] = 'no hay fixture guardado: este partido se cargó a mano';
            return $out;
        }

        // El "club" de la fila es el del DT: de qué lado jugaba lo dice `local`.
        $local = !empty($fila->local);
        $tmL   = $local ? $fila->club_external_id : $fila->rival_external_id;
        $tmV   = $local ? $fila->rival_external_id : $fila->club_external_id;
        $nomL  = $local ? $fila->club_nombre : $fila->rival_nombre;
        $nomV  = $local ? $fila->rival_nombre : $fila->club_nombre;
        $eqL   = (int) ($local ? $fila->equipo_id : $fila->rival_id);
        $eqV   = (int) ($local ? $fila->rival_id : $fila->equipo_id);

        // Rescate: el equipo que la fila no resolvió puede estar en `equipo_tm`.
        $mapa = $this->mapaEquipoTm();
        if (!$eqL && $tmL !== null && isset($mapa[(string) $tmL])) $eqL = (int) $mapa[(string) $tmL];
        if (!$eqV && $tmV !== null && isset($mapa[(string) $tmV])) $eqV = (int) $mapa[(string) $tmV];

        // Un equipo propuesto que ya no existe no sirve de propuesta.
        if ($eqL && !$this->existeEquipo($eqL)) $eqL = 0;
        if ($eqV && !$this->existeEquipo($eqV)) $eqV = 0;

        $out['dice'] = trim(($nomL !== null && $nomL !== '' ? e((string) $nomL) : ($tmL !== null ? 'TM #' . e((string) $tmL) : '?'))
            . ' vs ' . ($nomV !== null && $nomV !== '' ? e((string) $nomV) : ($tmV !== null ? 'TM #' . e((string) $tmV) : '?')));

        // Los dos vacíos: se toma la orientación del fixture tal cual.
        if (!$hayL && !$hayV) {
            if ($eqL && $eqV && $eqL !== $eqV) { $out['l'] = $eqL; $out['v'] = $eqV; }
            else $out['motivo'] = 'el fixture no resuelve los dos equipos: atá los clubes en equipo_tm';
            return $out;
        }

        $ancla = $hayL ? (int) $equipolId : (int) $equipovId;   // el lado que está bien
        $falta = $hayL ? 'v' : 'l';

        if ($ancla === $eqL && $eqV)      $propuesto = $eqV;    // el ancla es el local del fixture
        elseif ($ancla === $eqV && $eqL)  $propuesto = $eqL;    // el partido está con la localía al revés
        else {
            $out['motivo'] = ($eqL || $eqV)
                ? 'el equipo que ya tiene cargado no es ninguno de los dos del fixture: revisá el gameId antes de '
                    . 'completar el que falta'
                : 'el club de Transfermarkt del lado que falta no está atado a ningún equipo tuyo';
            return $out;
        }

        if ($propuesto === $ancla) {
            $out['motivo'] = 'la propuesta sería el mismo equipo que ya está cargado del otro lado';
            return $out;
        }

        $out[$falta] = $propuesto;
        return $out;
    }

    /** tm_club_id -> equipo_id, leído una sola vez por request. */
    private function mapaEquipoTm()
    {
        static $mapa = null;
        if ($mapa !== null) return $mapa;
        $mapa = [];
        foreach (DB::table('equipo_tm')->select('tm_club_id', 'equipo_id')->get() as $r) {
            $mapa[(string) $r->tm_club_id] = (int) $r->equipo_id;
        }
        return $mapa;
    }

    private function existeEquipo($id)
    {
        static $cache = [];
        $id = (int) $id;
        if (!$id) return false;
        if (!isset($cache[$id])) {
            $cache[$id] = DB::table('equipos')->where('id', $id)->exists();
        }
        return $cache[$id];
    }

    // ═══════════════════════════ CLUBES DESAPARECIDOS ═══════════════════════════

    /**
     * Repaso de los equipos que son clubes desaparecidos según Transfermarkt.
     *
     * TM le cuelga el año de cierre al nombre —"(- 2019)" o "(1981-2019)"— y
     * hasta el 18-sep-2026 ese paréntesis entraba tal cual a `equipos.nombre`.
     * Ahora el alta lo separa (`ImportPartidosController::crearEquipo`); esta
     * pantalla hace lo mismo con lo que ya estaba cargado: nombre limpio y el
     * año a `equipos.desaparicion` (1º de enero, que es lo que da TM).
     *
     * Entra un equipo si su NOMBRE trae el paréntesis, o si todos los clubes de
     * TM atados a él lo traen (el caso del equipo que ya se llamaba limpio).
     *
     * Regla de la casa ([[feedback-atar-de-a-uno]]): nada se aplica en bloque.
     * Una lista, lo seguro viene tildado, lo dudoso destildado con el motivo, y
     * sólo el POST con lo tildado escribe. No gasta ninguna llamada a TM.
     *
     * Dudoso = alguna de estas tres:
     *   · otro club de TM atado al mismo equipo NO tiene el paréntesis → es el
     *     verein viejo de una fusión o refundación y el club sigue vivo
     *     ([[clubes-fusionados-tm]]);
     *   · ya hay otro equipo con el nombre limpio → posible duplicado, se unifica
     *     antes de renombrar;
     *   · el equipo tiene partidos cargados DESPUÉS del año de cierre.
     */
    public function clubesDesaparecidos(Request $request)
    {
        if (!Schema::hasColumn('equipos', 'desaparicion')) {
            return $this->pagina('Clubes desaparecidos',
                '<h1>Clubes desaparecidos</h1><div class="err-box">Falta la columna <code>equipos.desaparicion</code>. '
                . 'Corré <code>database/sql/desaparicion_equipos.sql</code> en phpMyAdmin (o la migración '
                . '<code>2026_09_18_100000_add_desaparicion_a_equipos</code>) y volvé a entrar.</div>');
        }

        $guardando = $request->isMethod('post');
        $escritos = []; $rechazos = [];
        if ($guardando) {
            list($escritos, $rechazos) = $this->clubesDesaparecidosGuardar($request);
        }

        $filas = $this->clubesDesaparecidosFilas();

        $cuerpo = '<p class="sub"><a href="' . e(route('import_detalles.index')) . '">← Detalle de los partidos</a></p>'
            . '<h1>Clubes desaparecidos</h1>'
            . '<p class="sub">Transfermarkt marca un club que ya no existe con el año de cierre al final del nombre: '
            . '<b>«Al-Ahli Dubai Club (- 2017)»</b>, <b>«Sarayköy 1926 FK (1981-2019)»</b>. Acá se le saca ese '
            . 'paréntesis al nombre y el año pasa a <b>Desaparición</b> (como 1º de enero: TM no da el día). '
            . 'Mirar no escribe nada ni gasta llamadas a la API; sólo se guardan los tildados.</p>'
            . '<p class="sub">Vienen <b>destildados</b> los dudosos, con el motivo al lado. El más común: un club '
            . 'fusionado o refundado, que en TM tiene un verein viejo «(- AAAA)» y otro vivo atados al mismo equipo '
            . 'tuyo — ése <b>no desapareció</b>.</p>';

        if ($guardando) {
            $cuerpo .= count($escritos)
                ? '<div class="ok-box"><b>Listo: ' . count($escritos) . ' equipo(s) actualizados.</b><br>'
                    . implode('<br>', array_map(function ($t) { return '• ' . $t; }, $escritos)) . '</div>'
                : '<div class="diag">No se escribió nada: no viniste con ningún equipo tildado.</div>';
            if ($rechazos) {
                $cuerpo .= '<div class="err-box"><b>' . count($rechazos) . ' no se tocaron:</b><br>'
                    . implode('<br>', array_map(function ($t) { return '• ' . $t; }, $rechazos)) . '</div>';
            }
        }

        $seguros = count(array_filter($filas, function ($f) { return !$f['dudas']; }));
        $cuerpo .= '<div class="cards">'
            . $this->card(count($filas), 'Para repasar', count($filas) ? 'warn' : 'ok')
            . $this->card($seguros, 'Tildados')
            . $this->card(count($filas) - $seguros, 'Dudosos', (count($filas) - $seguros) ? 'warn' : '')
            . '</div>';

        if (!$filas) {
            $cuerpo .= '<div class="ok-box">No queda ningún equipo con el año de cierre de TM en el nombre ni sin '
                . 'su fecha de desaparición.</div>';
            return $this->pagina('Clubes desaparecidos', $cuerpo);
        }

        $cuerpo .= '<form method="post" action="' . e(route('import_detalles.clubes_desaparecidos')) . '">'
            . '<input type="hidden" name="_token" value="' . e(csrf_token()) . '">'
            . '<div class="scroll"><table><thead><tr>'
            . '<th></th><th>Equipo</th><th>Nombre queda</th><th>Desaparición</th><th>Fundación</th>'
            . '<th>Último partido</th><th>En Transfermarkt</th><th>Motivo para mirar</th>'
            . '</tr></thead><tbody>';

        foreach ($filas as $f) {
            $id = $f['id'];
            $tms = array_map(function ($t) {
                return '<a href="https://www.transfermarkt.es/-/startseite/verein/' . rawurlencode($t->tm_club_id)
                    . '" target="_blank">' . e($t->nombre_tm !== null && $t->nombre_tm !== '' ? $t->nombre_tm : '(sin nombre)')
                    . ' ↗</a> <span class="id">' . e($t->tm_club_id) . '</span>';
            }, $f['tm']);

            $cuerpo .= '<tr' . ($f['dudas'] ? ' class="warn"' : '') . '>'
                . '<td><input type="checkbox" name="sel[]" value="' . $id . '"' . ($f['dudas'] ? '' : ' checked') . '></td>'
                . '<td><a href="' . e(route('equipos.edit', $id)) . '" target="_blank">' . e($f['nombre']) . '</a>'
                . ' <span class="id">#' . $id . '</span></td>'
                . '<td><input type="text" name="nombre[' . $id . ']" value="' . e($f['limpio']) . '" style="min-width:220px"></td>'
                . '<td><input type="date" name="desap[' . $id . ']" value="' . e($f['desap']) . '">'
                . ($f['desap_actual'] ? '<br><span class="sub">cargada: ' . e($f['desap_actual']) . '</span>' : '') . '</td>'
                . '<td class="num">' . e($f['fundacion'] ?: '—')
                . ($f['desde'] ? '<br><span class="sub">TM: ' . (int) $f['desde'] . '</span>' : '')
                . ($f['fundacion'] ? '<br><label class="sub" style="font-weight:normal"><input type="checkbox" name="vaciar_fund['
                    . $id . ']" value="1"' . ($f['fund_despues'] ? ' checked' : '') . '> vaciar</label>' : '')
                . '</td>'
                . '<td class="num">' . e($f['ultimo'] ?: '—') . '</td>'
                . '<td>' . ($tms ? implode('<br>', $tms) : '<span class="gris">sin atar</span>') . '</td>'
                . '<td>' . ($f['dudas'] ? '<span class="warn">' . implode('<br>', $f['dudas']) . '</span>' : '') . '</td>'
                . '</tr>';
        }

        $cuerpo .= '</tbody></table></div>'
            . '<p class="acciones"><button class="boton" type="submit">Guardar los tildados</button> '
            . '<span class="sub">escribe el nombre y la desaparición de cada tildado tal como quedaron en la fila · '
            . 'la fecha vacía no pisa la que ya estaba</span></p></form>';

        return $this->pagina('Clubes desaparecidos', $cuerpo);
    }

    /** Los equipos para repasar, con la propuesta y los motivos de duda. */
    private function clubesDesaparecidosFilas()
    {
        $partir = function ($n) { return \App\Services\ClubDesaparecido::partir($n); };

        // Clubes de TM atados, agrupados por equipo.
        $tmPorEquipo = [];
        foreach (DB::table('equipo_tm')->select('equipo_id', 'tm_club_id', 'nombre_tm')->get() as $t) {
            $tmPorEquipo[(int) $t->equipo_id][] = $t;
        }

        $equipos = DB::table('equipos')->select('id', 'nombre', 'fundacion', 'desaparicion')->get();

        // Nombres ocupados, para avisar de homónimos al renombrar.
        $porNombre = [];
        foreach ($equipos as $e) $porNombre[mb_strtolower(trim($e->nombre))][] = (int) $e->id;

        $filas = [];
        foreach ($equipos as $e) {
            $id  = (int) $e->id;
            $tms = isset($tmPorEquipo[$id]) ? $tmPorEquipo[$id] : [];

            $delNombre = $partir($e->nombre);

            // Clubes de TM atados: cuáles traen el paréntesis y cuáles no.
            $tmCierre = null; $vivos = [];
            foreach ($tms as $t) {
                if ($t->nombre_tm === null || trim($t->nombre_tm) === '') continue;
                $p = $partir($t->nombre_tm);
                if ($p) { if (!$tmCierre || $p['hasta'] > $tmCierre['hasta']) $tmCierre = $p; }
                else $vivos[] = $t->nombre_tm;
            }

            $sinFecha = !$e->desaparicion || substr($e->desaparicion, 0, 4) === '0000';

            // Entra si el nombre trae el paréntesis, o si ya se llama limpio pero
            // falta la fecha y TODO lo atado de TM dice que cerró.
            if ($delNombre) {
                $p = $delNombre;
            } elseif ($sinFecha && $tmCierre && !$vivos) {
                $p = $tmCierre;
            } else {
                continue;
            }

            $dudas = [];
            if ($vivos) {
                $dudas[] = 'También está atado a un club vivo de TM («' . e(implode('», «', $vivos))
                    . '»): parece fusión o refundación, el club sigue';
            }
            $otros = array_diff(isset($porNombre[mb_strtolower($p['nombre'])]) ? $porNombre[mb_strtolower($p['nombre'])] : [], [$id]);
            if ($otros) {
                $dudas[] = 'Ya hay otro equipo llamado «' . e($p['nombre']) . '» (#' . implode(', #', $otros)
                    . '): si es el mismo club, <a href="' . e(route('import_detalles.fusionar_equipos'))
                    . '" target="_blank">unificalos</a> antes';
            }

            // Fundación POSTERIOR al cierre: viene así de TM mismo («Datos y
            // hechos» del verein viejo: Benidorm CF 13/10/2020, Ciudad Murcia
            // 25/10/2010). Una de las dos fechas es falsa. El guardado la
            // rechaza, así que se ofrece vaciarla en la misma fila y la fila sale
            // destildada: la decisión es tuya.
            $fundOk = $e->fundacion && substr($e->fundacion, 0, 4) !== '0000';
            $fechaCierre = $sinFecha ? \App\Services\ClubDesaparecido::fechaDeCierre($p) : substr($e->desaparicion, 0, 10);
            $fundDespues = $fundOk && substr($e->fundacion, 0, 10) > $fechaCierre;
            if ($fundDespues) {
                $dudas[] = 'La fundación cargada (' . e(substr($e->fundacion, 0, 10)) . ') es posterior al cierre: '
                    . 'TM tiene las dos fechas y se contradicen. Para guardar, vaciala (tilde en la columna Fundación) o corregila en la ficha';
            }

            $filas[$id] = [
                'id' => $id, 'nombre' => $e->nombre, 'limpio' => $p['nombre'], 'fund_despues' => $fundDespues,
                'desde' => $p['desde'], 'hasta' => $p['hasta'],
                'desap' => $sinFecha ? \App\Services\ClubDesaparecido::fechaDeCierre($p) : substr($e->desaparicion, 0, 10),
                'desap_actual' => $sinFecha ? '' : substr($e->desaparicion, 0, 10),
                'fundacion' => ($e->fundacion && substr($e->fundacion, 0, 4) !== '0000') ? substr($e->fundacion, 0, 10) : '',
                'tm' => $tms, 'dudas' => $dudas, 'ultimo' => '',
            ];
        }

        if (!$filas) return [];

        // Último partido cargado de cada uno: uno jugado después del cierre
        // quiere decir que el club no desapareció (o que el año está mal).
        $ids = array_keys($filas);
        $ult = DB::query()->fromSub(
            DB::table('partidos')->select('equipol_id as eq', 'dia')->whereIn('equipol_id', $ids)
                ->unionAll(DB::table('partidos')->select('equipov_id as eq', 'dia')->whereIn('equipov_id', $ids)),
            'x')->select('eq', DB::raw('MAX(dia) as ultimo'))->groupBy('eq')->get();

        foreach ($ult as $u) {
            $id = (int) $u->eq;
            if (!isset($filas[$id]) || !$u->ultimo) continue;
            $filas[$id]['ultimo'] = substr($u->ultimo, 0, 10);
            if ((int) substr($u->ultimo, 0, 4) > $filas[$id]['hasta']) {
                $filas[$id]['dudas'][] = 'Tiene partidos cargados después de ' . $filas[$id]['hasta'];
            }
        }

        // Primero los tildados, después los dudosos; dentro, por nombre.
        uasort($filas, function ($a, $b) {
            $d = (count($a['dudas']) ? 1 : 0) - (count($b['dudas']) ? 1 : 0);
            return $d ?: strcasecmp($a['limpio'], $b['limpio']);
        });

        return array_values($filas);
    }

    /** Escribe nombre y desaparición de los tildados. Devuelve [escritos, rechazos]. */
    private function clubesDesaparecidosGuardar(Request $request)
    {
        $sel    = (array) $request->get('sel', []);
        $nombre = (array) $request->get('nombre', []);
        $desap  = (array) $request->get('desap', []);
        $vaciar = (array) $request->get('vaciar_fund', []);

        $escritos = []; $rechazos = [];

        foreach ($sel as $sid) {
            $id = (int) $sid;
            if (!$id) continue;

            $e = DB::table('equipos')->where('id', $id)->first();
            if (!$e) { $rechazos[] = '#' . $id . ': ya no existe'; continue; }

            $nuevo = trim((string) (isset($nombre[$id]) ? $nombre[$id] : ''));
            if ($nuevo === '') { $rechazos[] = e($e->nombre) . ' (#' . $id . '): el nombre quedó vacío'; continue; }

            $fecha = trim((string) (isset($desap[$id]) ? $desap[$id] : ''));

            // «vaciar» la fundación: se da por no sabida ANTES del control de
            // fechas, así la desaparición deja de chocar con ella.
            $vaciarFund = !empty($vaciar[$id]) && $e->fundacion && substr($e->fundacion, 0, 4) !== '0000';
            if ($vaciarFund) $e->fundacion = null;

            if ($fecha !== '') {
                $d = \DateTime::createFromFormat('Y-m-d', $fecha);
                if (!$d || $d->format('Y-m-d') !== $fecha || (int) $d->format('Y') > (int) date('Y')) {
                    $rechazos[] = e($e->nombre) . ' (#' . $id . '): la fecha «' . e($fecha) . '» no es válida';
                    continue;
                }
                if ($e->fundacion && substr($e->fundacion, 0, 4) !== '0000' && $fecha < substr($e->fundacion, 0, 10)) {
                    $rechazos[] = e($e->nombre) . ' (#' . $id . '): la desaparición quedaría antes de la fundación (tildá «vaciar» en la fundación o corregila en la ficha)';
                    continue;
                }
            }

            $cambios = [];
            if ($nuevo !== $e->nombre) $cambios['nombre'] = $nuevo;
            // Vacío no pisa: borrar una fecha cargada se hace en la edición del equipo.
            if ($fecha !== '' && $fecha !== substr((string) $e->desaparicion, 0, 10)) $cambios['desaparicion'] = $fecha;
            if ($vaciarFund) $cambios['fundacion'] = null;

            if (!$cambios) { $rechazos[] = e($e->nombre) . ' (#' . $id . '): no había nada que cambiar'; continue; }

            DB::table('equipos')->where('id', $id)->update($cambios + ['updated_at' => now()]);

            $escritos[] = '<a href="' . e(route('equipos.edit', $id)) . '" target="_blank">' . e($nuevo) . '</a>'
                . (isset($cambios['nombre']) ? ' <span class="sub">(era «' . e($e->nombre) . '»)</span>' : '')
                . (isset($cambios['desaparicion']) ? ' · desaparición ' . e(date('d/m/Y', strtotime($fecha))) : '')
                . ($vaciarFund ? ' · fundación vaciada' : '');
        }

        return [$escritos, $rechazos];
    }

    /**
     * Escribe los equipos elegidos. Los frenos, que son la mitad de esto:
     * sólo se toca el lado que está vacío (el que ya tenía equipo no se pisa
     * nunca, aunque venga en el POST), el equipo tiene que existir, y no puede
     * quedar un partido de un equipo contra sí mismo.
     */
    private function equiposVaciosGuardar(Request $request)
    {
        $sel = (array) $request->get('sel', []);
        $pl  = (array) $request->get('l', []);
        $pv  = (array) $request->get('v', []);

        $escritos = []; $rechazos = [];

        foreach ($sel as $sid) {
            $id = (int) $sid;
            if (!$id) continue;

            $p = \App\Partido::find($id);
            if (!$p) { $rechazos[] = '#' . $id . ': ya no existe'; continue; }

            $hayL = $this->existeEquipo($p->equipol_id);
            $hayV = $this->existeEquipo($p->equipov_id);
            if ($hayL && $hayV) { $rechazos[] = '#' . $id . ': ya tenía los dos equipos, no lo toqué'; continue; }

            $nuevoL = $hayL ? (int) $p->equipol_id : (int) (isset($pl[$id]) ? $pl[$id] : 0);
            $nuevoV = $hayV ? (int) $p->equipov_id : (int) (isset($pv[$id]) ? $pv[$id] : 0);

            if (!$nuevoL || !$nuevoV) { $rechazos[] = '#' . $id . ': no elegiste el equipo que falta'; continue; }
            if ($nuevoL === $nuevoV)  { $rechazos[] = '#' . $id . ': quedaría el mismo equipo de los dos lados'; continue; }
            if (!$hayL && !$this->existeEquipo($nuevoL)) { $rechazos[] = '#' . $id . ': el equipo local elegido no existe'; continue; }
            if (!$hayV && !$this->existeEquipo($nuevoV)) { $rechazos[] = '#' . $id . ': el equipo visitante elegido no existe'; continue; }

            DB::beginTransaction();
            try {
                if (!$hayL) $p->equipol_id = $nuevoL;
                if (!$hayV) $p->equipov_id = $nuevoV;
                $p->save();
                DB::commit();
            } catch (\Exception $e) {
                DB::rollBack();
                $rechazos[] = '#' . $id . ': ' . $e->getMessage();
                continue;
            }

            $escritos[] = '#' . $id . ' — ' . e((string) $this->nombreEquipo($nuevoL))
                . ' vs ' . e((string) $this->nombreEquipo($nuevoV))
                . ' <span class="sub">(se completó el ' . ($hayL ? 'visitante' : 'local') . ')</span>';
        }

        return [$escritos, $rechazos];
    }

    /** El mismo `<option>…` de siempre pero con uno ya elegido. */
    private function conSeleccion($opciones, $id)
    {
        if (!$id) return $opciones;
        return str_replace('<option value="' . (int) $id . '">',
            '<option value="' . (int) $id . '" selected>', $opciones);
    }

    private function pagina($titulo, $cuerpo)
    {
        return view('import.pagina', ['titulo' => $titulo, 'cuerpo' => $cuerpo]);
    }
}

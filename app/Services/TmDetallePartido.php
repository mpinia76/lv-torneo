<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Carbon\Carbon;
use App\Persona;
use App\Jugador;
use App\Arbitro;
use App\Partido;
use App\Alineacion;
use App\Gol;
use App\Tarjeta;
use App\Cambio;
use App\PartidoArbitro;
use App\Penal;
use App\Http\Controllers\JugadorController;

/**
 * Detalle de un partido desde Transfermarkt: alineaciones, goles, tarjetas,
 * cambios y árbitros.
 *
 * Cuesta dos llamadas por partido: una a /game/{gameId} (que trae todo) y,
 * sólo si aparecen jugadores que todavía no conocemos, una a /players?ids[]=
 * con hasta 50 por vez. Un jugador se resuelve una única vez en la vida:
 * después queda atado en `jugador_tm`.
 *
 * Uso:
 *   $r = (new TmDetallePartido)->importar($partidoId, $gameId, ['escribir' => false]);
 *
 * Con escribir=false no toca la base: devuelve el plan de lo que haría, que es
 * lo que muestra la pantalla de detalles. Con escribir=true guarda dentro de
 * una transacción propia.
 *
 * Nada de esto pisa datos cargados a mano: si el partido ya tiene alineación,
 * se sale sin hacer nada salvo que se pase 'forzar' => true.
 */
class TmDetallePartido
{
    const TMAPI = 'https://tmapi.transfermarkt.technology';

    /** Vocabulario real de la base (ver FechaController, import de incidencias). */
    const GOL_JUGADA     = 'Jugada';
    const GOL_PENAL      = 'Penal';
    const GOL_TIROLIBRE  = 'Tiro Libre';
    const GOL_CABEZA     = 'Cabeza';
    const GOL_ENCONTRA   = 'En Contra';
    /** El que entra directo desde el saque de esquina. TM: `actionId` 211. */
    const GOL_OLIMPICO   = 'Olímpico';

    /**
     * `penals` describe UNA acción por protagonista, no un penal por fila.
     * Es el criterio con el que se vienen cargando los partidos a mano:
     *
     *   · lo tiró afuera / al palo  → una fila:  el PATEADOR con «Errado»
     *   · se lo atajaron            → dos filas: el PATEADOR con «Atajado»
     *                                            y el ARQUERO con «Atajó»
     *   · lo convirtió              → el gol va en `gols` (tipo «Penal») y en
     *     `penals` va el ARQUERO con «Convirtieron» (lo hace ControlPenales).
     */
    const PEN_ERRADO      = 'Errado';
    const PEN_ATAJADO     = 'Atajado';
    const PEN_ATAJO       = 'Atajó';
    const PEN_CONVIRTIERON = 'Convirtieron';

    /**
     * Claves reales del JSON de /game/{id} (confirmadas con partidos de verdad).
     * Cada acción viene así:
     *   {"action":"Yellow card","actionId":301,"reason":"Not reported","reasonId":300,
     *    "minute":45,"addedTime":1,"activePlayerId":30795,"passivePlayerId":…,
     *    "activePlayer":{"id":…,"name":…,"shortName":…}}
     *
     * `action` es QUÉ pasó (el tipo de gol, el color de la tarjeta) y `reason`
     * es el CÓMO (la asistencia). Para clasificar miramos `action`, nunca
     * `reason`: si no, un "Not reported" en reason ensucia el match.
     *
     * En los cambios, `activePlayerId` y `passivePlayerId` son los dos jugadores,
     * pero cuál entra y cuál sale no está dicho: se deduce del banco (ver abajo).
     */
    private static $kJugador   = ['activePlayerId', 'playerId', 'player_id', 'scorerId', 'goalScorerId', 'id'];
    private static $kOtro      = ['passivePlayerId', 'assistPlayerId', 'passivePlayer'];
    private static $kMinuto    = ['minute', 'minuto', 'min', 'time', 'gameMinute'];
    private static $kAgregado  = ['addedTime', 'injuryTime', 'extraTime'];
    private static $kDorsal    = ['shirtNumber', 'shirtNo', 'jerseyNumber', 'number', 'dorsal', 'squadNumber'];
    private static $kDescGol   = ['action', 'goalType', 'typeName', 'description', 'actionName'];
    private static $kDescCard  = ['action', 'cardType', 'typeName', 'description', 'actionName'];
    /**
     * En `missedPenalties` el QUÉ pasó está en `reason`, no en `action`:
     * `action` viene "Not reported" y `reason` dice "Saved". Es la excepción a
     * la regla de arriba.
     */
    private static $kMotivoPen = ['reason', 'reasonName', 'description'];

    /**
     * actionId de Transfermarkt. 200 = gol común, 206 = gol en contra,
     * 301 = amarilla, 400 = cambio. Los 2xx que no conocemos igual son goles;
     * los 3xx, tarjetas. Lo que no matchee cae al texto de `action`.
     *
     * El 211 ("direct corner") es el gol olímpico. Apareció en Pereira-Alianza
     * del 17/05/2023 cayendo como Jugada dudosa: hasta el 01/09/2026 el tipo no
     * existía en la base. Los partidos cargados antes de esa fecha lo tienen
     * mal y se corrigen con el relevamiento (`import_detalles.tipos_gol`).
     */
    /*
     * CORREGIDA el 29/09/2026. Antes decía 202 = cabeza, 203 = penal, 204 = tiro
     * libre, y estaba corrida: cruzando la ficha web de TM con el JSON de la
     * fecha 1 de la Premier 13/14 (Man City–Newcastle 2350367, Arsenal–Villa
     * 2350360, Liverpool–Stoke 2350359) da:
     *   201 remate de izquierda · 202 remate de derecha · 203 cabeza ·
     *   204 penal · 205 gol tras penal atajado (rebote) · 207 tiro libre directo
     * (FechaController::importarPartidoProcess_TM ya lo tenía bien.)
     *
     * Con la forma anidada del JSON casi no importaba, porque el tipo sale del
     * texto de `action` y el código es sólo el último recurso. Con la forma
     * PLANA (Premier) no hay texto: el código es lo único.
     *
     * 200 y 206 no se confirmaron con esta prueba (206 = en contra coincide con
     * FechaController); 211 = olímpico se confirmó con texto "direct corner".
     */
    private static $accionGol = [
        200 => self::GOL_JUGADA,
        201 => self::GOL_JUGADA,
        202 => self::GOL_JUGADA,
        203 => self::GOL_CABEZA,
        204 => self::GOL_PENAL,
        205 => self::GOL_JUGADA,
        206 => self::GOL_ENCONTRA,
        207 => self::GOL_TIROLIBRE,
        // Eredivisie 13/14 (29-sep), ficha web × JSON: long distance kick,
        // tap-in, deflected shot y solo run. Ninguno tiene tipo propio en
        // `gols.tipo` (no se agregan valores al enum), así que van como Jugada.
        209 => self::GOL_JUGADA,
        210 => self::GOL_JUGADA,
        211 => self::GOL_OLIMPICO,
        212 => self::GOL_JUGADA,
        213 => self::GOL_JUGADA,
    ];

    /** Avisos y datos sin reconocer que junta la corrida (se muestran en pantalla). */
    private $avisos = [];
    /** Cache de mapeos para no consultar de más dentro de una tanda. */
    private $mapaJugadores = null;
    private $mapaArbitros  = null;
    private $mapaEquipos   = null;
    private $mapaTecnicos  = null;
    /**
     * tm_id => id fantasma, de los mapeos que apuntan a una ficha que ya no
     * existe. Se llenan al leer el mapa y se avisan cuando el partido los usa.
     */
    private $mapeosRotosJugador = [];
    private $mapeosRotosArbitro = [];
    /** En la vista previa los jugadores que se crearían llevan un id negativo. */
    private $nombresPreview = [];
    private $tiposPreview   = [];
    private $cacheTipos     = [];
    private $proximoPreview = -1;
    /** tm_club_id -> equipo_id sacado de la fila de import_partidos del partido. */
    private $mapaStaging = [];
    /**
     * ¿Se puede DEDUCIR a qué equipo corresponde un club de TM sin mapear?
     *
     * Es el «2do rescate» de `orientar()`: si un lado apareó y es uno de los dos
     * equipos del partido, el club que sobra de TM tiene que ser el otro. Eso
     * vale cuando YA se sabe que el gameId es de este partido —lo trajo el
     * staging, lo dejó el sondeo del DT—, y es **circular** cuando lo que se
     * está probando es justamente si el gameId es de este partido: la deducción
     * da por cierto lo que hay que demostrar, y así cualquier partido del mismo
     * club "aparea".
     *
     * Costó el caso #4652 (12-sep-2026): se eligió un candidato equivocado —el
     * partido de Copa Argentina dos días antes—, Godoy Cruz apareó, Sportivo
     * Italiano no estaba mapeado, se dedujo que "era Boca", `orientar()` dijo
     * que los clubes coincidían, y el gameId de la copa quedó atado al partido
     * de liga; de paso `desatarOtras()` le borró el gameId bueno que el sondeo
     * del DT ya había dejado guardado.
     *
     * Quien prueba un gameId todavía sin confirmar pasa `inferir_clubes => false`.
     */
    private $inferirClubes = true;
    /** Bajar la foto de perfil de cada persona nueva (una llamada más por cabeza). */
    private $conFotos = true;
    private $fotosBajadas = 0;
    /** Filas que la base rechazó (índices únicos, etc.). */
    private $fallidas = 0;
    /** Crudo de los árbitros del último partido, para mostrarlo en la vista previa. */
    private $crudoArbitros = null;
    /** Por qué no se pudo sacar el marcador del fixture guardado. */
    private $motivoMarcador = null;

    // ═════════════════════════════════ API ═════════════════════════════════

    /**
     * @param  int    $partidoId  partido nuestro que hay que completar
     * @param  string $gameId     gameId de Transfermarkt
     * @param  array  $opts       ['escribir' => bool, 'forzar' => bool, 'crear_jugadores' => bool]
     * @return array  informe
     */
    /**
     * Crea las filas de `penals` de los penales CONVERTIDOS: el arquero que lo
     * recibió, con tipo «Convirtieron».
     *
     * Es sólo una parte de `penals`. Los penales que no fueron gol —el
     * «Errado» / «Atajado» del pateador y el «Atajó» del arquero— salen de
     * `missedPenalties` y los arma el plan, más arriba. Acá se resuelven los
     * convertidos, que en el JSON figuran como un gol y no dicen quién era el
     * arquero: hay que deducirlo de la alineación, los cambios y las rojas.
     *
     * Nunca pisa un penal ya cargado, ni siquiera cuando se rehace con
     * `forzar`: si le corregiste el arquero a mano, tu corrección sobrevive.
     */
    private function crearPenales(Partido $partido): array
    {
        try {
            $r = app(\App\Services\ControlPenales::class)->aplicarPartido($partido->id);

            if (!empty($r['creados'])) {
                $this->aviso('Le creé ' . $r['creados'] . ' penal(es) convertido(s) con el arquero que '
                    . 'estaba en cancha en ese minuto.');
            }
            if (!empty($r['sin_arquero'])) {
                $this->aviso($r['sin_arquero'] . ' gol(es) de penal quedaron sin su fila en `penals` porque '
                    . 'no se pudo determinar el arquero. Miralos en Controles → Penales sin cargar.');
            }
            return $r;
        } catch (\Exception $e) {
            // Que esto falle no puede tirar abajo un detalle bien importado.
            Log::error('crearPenales partido ' . $partido->id . ': ' . $e->getMessage());
            $this->aviso('No pude crear los penales de este partido: ' . $e->getMessage());
            return ['creados' => 0, 'sin_arquero' => 0, 'restantes' => 0];
        }
    }

    public function importar($partidoId, $gameId, array $opts = [])
    {
        $escribir = !empty($opts['escribir']);
        $forzar   = !empty($opts['forzar']);
        $crear    = array_key_exists('crear_jugadores', $opts) ? (bool) $opts['crear_jugadores'] : true;
        $this->conFotos = array_key_exists('fotos', $opts) ? (bool) $opts['fotos'] : true;
        // Ver `$inferirClubes`: con un gameId sin confirmar la deducción del club
        // que falta es circular y valida cualquier partido del mismo club.
        $this->inferirClubes = array_key_exists('inferir_clubes', $opts)
            ? (bool) $opts['inferir_clubes'] : true;

        $this->avisos = [];
        $this->fotosBajadas = 0;
        $this->fallidas = 0;

        $informe = [
            'ok'          => false,
            'escrito'     => false,
            'error'       => null,
            'partido_id'  => (int) $partidoId,
            'game_id'     => (string) $gameId,
            'avisos'      => [],
            'fallidas'    => 0,
            'plan'        => ['alineacions' => [], 'gols' => [], 'tarjetas' => [], 'cambios' => [],
                'penals' => [], 'arbitros' => [], 'tecnicos' => [], 'plantillas' => []],
            'creados'     => ['jugadores' => [], 'arbitros' => [], 'tecnicos' => []],
            'llamadas'    => 0,
            'crudo'       => null,
            'crudo_arbitros' => null,
        ];

        $partido = Partido::find($partidoId);
        if (!$partido) {
            $informe['error'] = 'No existe el partido #' . (int) $partidoId . '.';
            return $informe;
        }

        // El candado es para ESCRIBIR, no para mirar: la vista previa no toca la
        // base, así que siempre muestra lo que haría, avisando que ya hay datos.
        $yaCargado = Alineacion::where('partido_id', $partido->id)->count();
        if ($yaCargado && !$forzar) {
            if ($escribir) {
                // Aunque no se rehaga el detalle, si el partido está sin
                // marcador se lo completamos: el resultado está en el payload
                // que ya guardó el fixture, así que no cuesta ninguna llamada.
                $puesto = $this->marcadorDesdeStaging($partido);

                $informe['error'] = 'El partido #' . $partido->id . ' ya tiene alineación cargada ('
                    . $yaCargado . ' jugadores). Para reemplazarla usá "Rehacer".'
                    . ($puesto ? ' (Igual le cargué el resultado, que estaba vacío.)' : '');
                $informe['avisos'] = $this->avisos;
                return $informe;
            }
            $this->aviso('Este partido ya tiene detalle cargado (' . $yaCargado . ' en la alineación). '
                . 'Lo de abajo es lo que quedaría si lo rehacés: se borra lo actual y se escribe esto. '
                . 'Los técnicos del partido no se borran nunca.');
        }

        // ── 1) El partido entero, en una sola llamada ──────────────────────
        $json = HttpHelper::getJson(self::TMAPI . '/game/' . rawurlencode($gameId));
        $informe['llamadas']++;
        if (!is_array($json) || empty($json)) {
            $err = method_exists('App\Services\HttpHelper', 'getLastJsonError') ? HttpHelper::getLastJsonError() : null;
            $informe['error'] = 'La API no devolvió el partido ' . $gameId
                . (is_array($err) ? ' — ' . json_encode($err, JSON_UNESCAPED_UNICODE) : '');
            return $informe;
        }
        $game = isset($json['data']) ? $json['data'] : $json;
        $informe['crudo'] = $game;

        // ── 2) Qué lado de Transfermarkt es nuestro local ──────────────────
        // La fila de staging que creó este partido ya trae resueltos los dos
        // clubes (a veces por nombre, sin que hayan quedado en equipo_tm).
        $this->mapaStaging = $this->mapaDesdeStaging($partido->id);
        $lados = $this->orientar($game, $partido, $escribir);
        if ($lados === null) {
            $informe['error'] = $this->ultimoAviso() ?: 'No pude aparear los clubes del partido con los de la base.';
            $informe['avisos'] = $this->avisos;
            return $informe;
        }

        // ── 3) Juntar todos los ids de jugadores que aparecen ──────────────
        $idsTm = [];
        foreach ($lados as $lado) {
            foreach ($this->jugadoresDelLado($game, $lado['clave']) as $p) {
                if ($p['tm_id'] !== null) $idsTm[(string) $p['tm_id']] = true;
            }
            foreach ($this->accionesDelLado($game, $lado['clave']) as $accion) {
                foreach ($accion['ids'] as $id) {
                    if ($id !== null) $idsTm[(string) $id] = true;
                }
            }
        }
        $idsTm = array_keys($idsTm);

        // ── 4) Resolverlos contra jugador_tm; los que faltan, del perfil ───
        $mapa = $this->mapaJugadores();
        $faltan = [];
        foreach ($idsTm as $id) {
            if (!isset($mapa[$id])) $faltan[] = $id;
        }

        // Los que faltan porque su mapeo apuntaba a una ficha borrada no son
        // jugadores nuevos: ya habían estado atados. Se avisa para que no
        // parezca que Transfermarkt trajo gente desconocida.
        foreach (array_intersect_key($this->mapeosRotosJugador, array_flip($faltan)) as $tmId => $fantasma) {
            $this->aviso('El mapeo del jugador TM ' . $tmId . ' apuntaba al jugador #' . $fantasma
                . ', que ya no existe: se lo llevó una fusión de personas o el borrado de huérfanas. '
                . 'Lo apareo de nuevo desde el perfil y dejo la fila apuntando a la ficha que quedó. '
                . 'Los mapeos rotos se limpian todos juntos en "Mapeos rotos".');
        }

        $nuevos = [];
        if (!empty($faltan)) {
            if (!$crear) {
                $informe['error'] = count($faltan) . ' jugador(es) sin mapear y la creación automática está apagada: '
                    . implode(', ', array_slice($faltan, 0, 20));
                $informe['avisos'] = $this->avisos;
                return $informe;
            }
            $perfiles = $this->traerPerfiles($faltan, $informe);
            foreach ($faltan as $id) {
                if (!isset($perfiles[$id])) {
                    $this->aviso('Sin perfil para el jugador TM ' . $id . ': no puedo crearlo.');
                    continue;
                }
                $res = $this->resolverJugador($id, $perfiles[$id], $escribir);
                if ($res['jugador_id']) {
                    $mapa[$id] = (int) $res['jugador_id'];
                    if ($res['creado']) $nuevos[] = $res['descripcion'];
                }
            }
        }

        // Dos ids de TM del MISMO partido sobre la misma ficha = dos personas
        // (mellizos). Ver separarMapeosCruzados().
        $mapa = $this->separarMapeosCruzados($idsTm, $mapa, $escribir, $crear, $informe, $nuevos);

        $informe['creados']['jugadores'] = $nuevos;
        $this->mapaJugadores = $mapa;

        // ── 5) Armar el plan ───────────────────────────────────────────────
        $plan = ['alineacions' => [], 'gols' => [], 'tarjetas' => [], 'cambios' => [],
            'penals' => [], 'arbitros' => [], 'tecnicos' => [], 'plantillas' => []];

        // La plantilla de un equipo se carga UNA sola vez por torneo, en un
        // grupo, aunque después el equipo pase a otro (zona -> fase final). Por
        // eso lo que manda es el torneo; el grupo sólo se usa si hay que crearla.
        $grupoId  = optional($partido->fecha)->grupo_id;
        $torneoId = optional(optional($partido->fecha)->grupo)->torneo_id;

        // Controles que valen para los dos equipos a la vez.
        //   $jugadoresPuestos: nadie puede estar dos veces en la misma alineación.
        //   $dorsalesUsados:   `alineacions` tiene un índice único
        //                      (partido_id, equipo_id, dorsal), así que un dorsal
        //                      repetido en el mismo equipo hace fallar el guardado.
        $jugadoresPuestos = [];
        $dorsalesUsados   = [];

        // Los dorsales que vos cargaste en la plantilla. Son la referencia:
        // Transfermarkt a veces manda el número cambiado o repetido.
        $mapaDorsales = $this->dorsalesDePlantilla($partido, $lados);

        foreach ($lados as $iLado => $lado) {
            $equipoId = $lado['equipo_id'];
            // El rival, para mostrar bien los goles en contra: Transfermarkt los
            // lista en el bloque del club que se beneficia, pero el jugador que
            // lo hizo es del otro equipo.
            $otroNombre = $lados[$iLado === 0 ? 1 : 0]['equipo_nombre'];

            // Quién arrancó y quién estaba en el banco. Es lo que nos deja saber,
            // en cada cambio, cuál de los dos jugadores entra y cuál sale:
            // Transfermarkt los llama "activo" y "pasivo" sin decir la dirección.
            $jugadoresLado = $this->jugadoresDelLado($game, $lado['clave']);
            $banco = []; $titulares = []; $yaEntraron = []; $yaSalieron = [];
            $paresCambio = [];   // pares de jugadores ya cambiados entre sí (ver abajo)
            foreach ($jugadoresLado as $p) {
                if ($p['tm_id'] === null) continue;
                if ($p['tipo'] === 'Suplente') $banco[(string) $p['tm_id']] = true;
                else $titulares[(string) $p['tm_id']] = true;
            }

            // Alineación: titulares primero, después el banco.
            foreach ($jugadoresLado as $p) {
                $jugadorId = isset($mapa[(string) $p['tm_id']]) ? $mapa[(string) $p['tm_id']] : null;
                if (!$jugadorId) {
                    $this->aviso('Alineación: jugador TM ' . $p['tm_id'] . ' sin resolver, lo salteo.');
                    continue;
                }
                $nombre = $this->nombreJugador($jugadorId);

                // Mismo jugador dos veces: casi siempre significa que dos ids de
                // Transfermarkt distintos terminaron apuntando al mismo jugador
                // nuestro. Es un problema de mapeo, no de la alineación.
                if (isset($jugadoresPuestos[$jugadorId])) {
                    $this->aviso('"' . $nombre . '" aparece dos veces en la alineación: los jugadores TM '
                        . $jugadoresPuestos[$jugadorId] . ' y ' . $p['tm_id'] . ' están mapeados al mismo jugador #'
                        . $jugadorId . '. Salteo el segundo — revisá el mapeo en jugador_tm.');
                    continue;
                }
                $jugadoresPuestos[$jugadorId] = $p['tm_id'];

                // ── Dorsal ────────────────────────────────────────────────
                // Por defecto vale el de Transfermarkt, que es el de ESE partido.
                // Si no coincide con el de la plantilla, se avisa. Y si viene
                // repetido dentro del equipo, ahí sí manda la plantilla: es el
                // dato que cargaste vos y encima resuelve el choque.
                $dorsal   = $p['dorsal'];
                $dePlanti = isset($mapaDorsales[$equipoId . '-' . $jugadorId])
                    ? (int) $mapaDorsales[$equipoId . '-' . $jugadorId] : null;
                $fuente   = 'Transfermarkt';

                if ($dePlanti !== null && $dorsal !== null && $dePlanti !== (int) $dorsal) {
                    $this->aviso('Dorsal distinto para "' . $nombre . '" (' . $lado['equipo_nombre'] . '): '
                        . 'Transfermarkt dice ' . $dorsal . ' y la plantilla dice ' . $dePlanti
                        . '. Uso el de Transfermarkt, que es el de este partido.');
                    $fuente = 'TM ' . $dorsal . ' ≠ plantilla ' . $dePlanti;
                }

                if ($dorsal === null && $dePlanti !== null) {
                    $dorsal = $dePlanti;
                    $fuente = 'plantilla (TM no lo trajo)';
                }

                $claveDorsal = $equipoId . '-' . $dorsal;
                if ($dorsal !== null && isset($dorsalesUsados[$claveDorsal])) {
                    $otro = $dorsalesUsados[$claveDorsal];

                    if ($dePlanti !== null && !isset($dorsalesUsados[$equipoId . '-' . $dePlanti])) {
                        $this->aviso('Dorsal ' . $dorsal . ' repetido en ' . $lado['equipo_nombre']
                            . ' (ya lo tiene "' . $otro . '"): para "' . $nombre . '" uso el de la plantilla, '
                            . $dePlanti . '.');
                        $dorsal = $dePlanti;
                        $fuente = 'plantilla (TM lo repetía)';
                    } else {
                        $this->aviso('Dorsal ' . $dorsal . ' repetido en ' . $lado['equipo_nombre']
                            . ': ya lo tiene "' . $otro . '" y "' . $nombre . '" no lo tiene cargado en la plantilla, '
                            . 'así que queda sin dorsal. Cargáselo en la plantilla y rehacé el partido.');
                        $dorsal = null;
                        $fuente = 'sin dorsal (repetido)';
                    }
                }

                if ($dorsal !== null) $dorsalesUsados[$equipoId . '-' . $dorsal] = $nombre;

                $plan['alineacions'][] = [
                    'partido_id' => $partido->id,
                    'jugador_id' => $jugadorId,
                    'equipo_id'  => $equipoId,
                    'dorsal'     => $dorsal,
                    'tipo'       => $p['tipo'],
                    // `orden` no es la posición en la lista: es el PUESTO.
                    // Mismo criterio que FechaController y AlineacionController.
                    'orden'      => $this->ordenPorPuesto($jugadorId),
                    '_nombre'    => $nombre,
                    '_equipo'    => $lado['equipo_nombre'],
                    '_fuente'    => $fuente,
                    '_dudoso'    => ($fuente !== 'Transfermarkt'),
                ];

                // La pantalla de alineaciones arma sus <select> con la PLANTILLA
                // del equipo en ese torneo. Si el jugador no está ahí, el select
                // sale vacío y al guardar revienta. Así que lo sumamos.
                if ($grupoId) {
                    $plan['plantillas'][] = [
                        'torneo_id'  => (int) $torneoId,
                        'grupo_id'   => (int) $grupoId,
                        'equipo_id'  => $equipoId,
                        'jugador_id' => $jugadorId,
                        'dorsal'     => $dorsal,
                        '_nombre'    => $nombre,
                        '_equipo'    => $lado['equipo_nombre'],
                    ];
                }
            }

            // Goles / tarjetas / cambios.
            foreach ($this->accionesDelLado($game, $lado['clave']) as $accion) {
                if ($accion['clase'] === 'gol') {
                    $jugadorId = isset($mapa[(string) $accion['ids'][0]]) ? $mapa[(string) $accion['ids'][0]] : null;
                    if (!$jugadorId) { $this->aviso('Gol de un jugador sin resolver (TM ' . $accion['ids'][0] . ').'); continue; }
                    $tipo = $this->tipoGol($accion['crudo']);
                    $plan['gols'][] = [
                        'partido_id' => $partido->id,
                        'jugador_id' => $jugadorId,
                        'minuto'     => $accion['minuto'],
                        'adicionado' => $accion['adicionado'],
                        'tipo'       => $tipo['tipo'],
                        '_nombre'    => $this->nombreJugador($jugadorId),
                        // En un gol en contra, el goleador juega para el rival.
                        '_equipo'    => $tipo['tipo'] === self::GOL_ENCONTRA
                            ? $otroNombre . ' → ' . $lado['equipo_nombre']
                            : $lado['equipo_nombre'],
                        '_fuente'    => $tipo['fuente'],
                        '_dudoso'    => $tipo['dudoso'],
                    ];
                    if ($tipo['dudoso']) {
                        $this->aviso('Tipo de gol no reconocido: "' . $tipo['fuente'] . '" → lo cargo como Jugada.');
                    }
                } elseif ($accion['clase'] === 'tarjeta') {
                    $jugadorId = isset($mapa[(string) $accion['ids'][0]]) ? $mapa[(string) $accion['ids'][0]] : null;
                    if (!$jugadorId) { $this->aviso('Tarjeta de un jugador sin resolver (TM ' . $accion['ids'][0] . ').'); continue; }
                    $tipo = $this->tipoTarjeta($accion['crudo']);
                    if ($tipo['tipo'] === null) {
                        $this->aviso('Tipo de tarjeta no reconocido: "' . $tipo['fuente'] . '" → la salteo.');
                        continue;
                    }
                    $plan['tarjetas'][] = [
                        'partido_id' => $partido->id,
                        'jugador_id' => $jugadorId,
                        'minuto'     => $accion['minuto'],
                        'adicionado' => $accion['adicionado'],
                        'tipo'       => $tipo['tipo'],
                        '_nombre'    => $this->nombreJugador($jugadorId),
                        '_equipo'    => $lado['equipo_nombre'],
                        '_fuente'    => $tipo['fuente'],
                    ];
                } elseif ($accion['clase'] === 'cambio') {
                    // CAMBIO REPETIDO: TM a veces carga el mismo cambio dos veces
                    // en minutos seguidos (Al-Wehda, partido 59958: Al-Beshe por
                    // Al-Rashidi a los 85 y otra vez a los 86, los dos en el mismo
                    // sentido). Como para el segundo el que "entró" ya está en
                    // cancha y el que "salió" ya está afuera, direccionCambio()
                    // lo deducía al revés: Al-Beshe sale y Al-Rashidi vuelve a
                    // entrar. Un mismo par de jugadores no se cambia dos veces
                    // (sin reingresos en el fútbol), así que el segundo se saltea.
                    $idA = $accion['ids'][0] === null ? null : (string) $accion['ids'][0];
                    $idB = (!isset($accion['ids'][1]) || $accion['ids'][1] === null) ? null : (string) $accion['ids'][1];
                    $clavePar = null;
                    if ($idA !== null && $idB !== null) {
                        $clavePar = strcmp($idA, $idB) < 0 ? $idA . '-' . $idB : $idB . '-' . $idA;
                        if (isset($paresCambio[$clavePar])) {
                            $this->aviso('Minuto ' . MinutoHelper::texto($accion['minuto'], $accion['adicionado'])
                                . ': TM repite el cambio entre TM ' . $idA . ' y TM ' . $idB . ' (ya cargado a los '
                                . $paresCambio[$clavePar] . '). Lo salteo; si fue una reanudación, cargalo a mano.');
                            continue;
                        }
                        $paresCambio[$clavePar] = MinutoHelper::texto($accion['minuto'], $accion['adicionado']);
                    }

                    $dir = $this->direccionCambio($accion['ids'], $banco, $titulares, $yaEntraron, $yaSalieron);

                    // Control de coherencia: nadie sale sin haber estado en cancha,
                    // nadie entra dos veces. Si algo de esto salta, la deducción se
                    // equivocó y hay que mirar ese cambio a mano.
                    if ($dir['sale'] !== null) {
                        $s = (string) $dir['sale'];
                        if (!isset($titulares[$s]) && !isset($yaEntraron[$s])) {
                            $this->aviso('Minuto ' . MinutoHelper::texto($accion['minuto'], $accion['adicionado']) . ': sale el jugador TM ' . $s
                                . ' pero no era titular ni lo vi entrar antes. Revisá ese cambio.');
                            $dir['dudoso'] = true;
                        }
                        if (isset($yaSalieron[$s])) {
                            $this->aviso('Minuto ' . MinutoHelper::texto($accion['minuto'], $accion['adicionado']) . ': el jugador TM ' . $s . ' sale dos veces.');
                            $dir['dudoso'] = true;
                        }
                        $yaSalieron[$s] = true;
                    }
                    if ($dir['entra'] !== null) {
                        $en = (string) $dir['entra'];
                        if (isset($yaEntraron[$en])) {
                            $this->aviso('Minuto ' . MinutoHelper::texto($accion['minuto'], $accion['adicionado']) . ': el jugador TM ' . $en . ' entra dos veces.');
                            $dir['dudoso'] = true;
                        }
                        if (isset($titulares[$en])) {
                            $this->aviso('Minuto ' . MinutoHelper::texto($accion['minuto'], $accion['adicionado']) . ': entra el jugador TM ' . $en
                                . ' pero figura como titular. Revisá ese cambio.');
                            $dir['dudoso'] = true;
                        }
                        $yaEntraron[$en] = true;
                    }

                    foreach ([['Sale', $dir['sale']], ['Entra', $dir['entra']]] as $par) {
                        if ($par[1] === null) continue;   // cambio con un solo jugador informado
                        $jugadorId = isset($mapa[(string) $par[1]]) ? $mapa[(string) $par[1]] : null;
                        if (!$jugadorId) {
                            $this->aviso('Cambio del minuto ' . MinutoHelper::texto($accion['minuto'], $accion['adicionado']) . ': jugador TM ' . $par[1]
                                . ' sin resolver, salteo el "' . $par[0] . '".');
                            continue;
                        }
                        // Entra uno que TM no puso en la alineación: sin fila en
                        // `alineacions` el cambio queda colgado (select vacío en
                        // la pantalla de cambios y el partido cae en "Cambio de
                        // alguien que no jugó"). Va como suplente, y a la
                        // plantilla, igual que los de la alineación.
                        if ($par[0] === 'Entra' && !isset($jugadoresPuestos[$jugadorId])) {
                            $jugadoresPuestos[$jugadorId] = $par[1];
                            $dorsalExtra = isset($mapaDorsales[$equipoId . '-' . $jugadorId])
                                ? (int) $mapaDorsales[$equipoId . '-' . $jugadorId] : null;
                            if ($dorsalExtra !== null && isset($dorsalesUsados[$equipoId . '-' . $dorsalExtra])) {
                                $dorsalExtra = null;
                            }
                            if ($dorsalExtra !== null) $dorsalesUsados[$equipoId . '-' . $dorsalExtra] = $this->nombreJugador($jugadorId);

                            $plan['alineacions'][] = [
                                'partido_id' => $partido->id,
                                'jugador_id' => $jugadorId,
                                'equipo_id'  => $equipoId,
                                'dorsal'     => $dorsalExtra,
                                'tipo'       => 'Suplente',
                                'orden'      => $this->ordenPorPuesto($jugadorId),
                                '_nombre'    => $this->nombreJugador($jugadorId),
                                '_equipo'    => $lado['equipo_nombre'],
                                '_fuente'    => 'sólo en el cambio (no está en la alineación de TM)',
                                '_dudoso'    => true,
                            ];
                            if ($grupoId) {
                                $plan['plantillas'][] = [
                                    'torneo_id'  => (int) $torneoId,
                                    'grupo_id'   => (int) $grupoId,
                                    'equipo_id'  => $equipoId,
                                    'jugador_id' => $jugadorId,
                                    'dorsal'     => $dorsalExtra,
                                    '_nombre'    => $this->nombreJugador($jugadorId),
                                    '_equipo'    => $lado['equipo_nombre'],
                                ];
                            }
                        }

                        $plan['cambios'][] = [
                            'partido_id' => $partido->id,
                            'jugador_id' => $jugadorId,
                            'minuto'     => $accion['minuto'],
                            'adicionado' => $accion['adicionado'],
                            'tipo'       => $par[0],
                            '_nombre'    => $this->nombreJugador($jugadorId),
                            '_equipo'    => $lado['equipo_nombre'],
                            '_fuente'    => $dir['como'],
                            '_dudoso'    => $dir['dudoso'],
                        ];
                    }
                }
            }
        }

        // Penales que NO fueron gol. Van en su propio método porque el pase
        // liviano (`soloPenales`) usa exactamente esto y nada más.
        $plan['penals'] = $this->planPenales($game, $partido, $lados, $mapa);

        // Árbitros: sólo los que ya estén atados en arbitro_tm. Los que no,
        // se listan como aviso — no inventamos personas sin nombre.
        $plan['arbitros'] = $this->planArbitros($game, $partido, $escribir, $informe);
        if ($informe !== null) $informe['crudo_arbitros'] = $this->crudoArbitros;
        $plan['tecnicos'] = $this->planTecnicos($game, $partido, $lados, $escribir, $informe);

        // Antes de mostrarlo y antes de escribirlo: el plan no puede tener dos
        // filas que choquen contra el mismo índice único. Ver depurarPlan().
        $plan = $this->depurarPlan($plan);

        $informe['plan']   = $plan;
        $informe['avisos']   = $this->avisos;
        $informe['ok']       = true;
        $informe['llamadas'] += $this->fotosBajadas;   // cada foto es una llamada más

        // ── 5 bis) El freno: rehacer no puede vaciar lo que TM no publica ──
        //
        // Con `forzar` se borra la alineación entera antes de escribir la que
        // vino. Si la ficha de Transfermarkt dice «no data available» para un
        // lado —el caso para el que existe el botón "Sin datos en TM" de los
        // controles— lo que vino no trae a nadie de ese equipo, y el rehacer
        // deja el partido con media alineación, o sin ninguna. Cargada a mano,
        // esa alineación no se recupera: hay que volver a una copia de la base.
        //
        // Se compara contra lo que YA hay, así que corta sólo cuando TM trae
        // MENOS de lo que tenemos: un partido con un solo lado cargado al que
        // TM le trae los dos pasa sin problema.
        $seVaciarian = $forzar ? $this->ladosQueQuedarianVacios($plan, $partido, $lados) : [];

        if (!empty($seVaciarian)) {
            $queja = 'Transfermarkt no publica la alineación de ' . implode(' ni de ', $seVaciarian)
                . ', y en la base este partido la tiene cargada. Rehacer la borraría y no se puede '
                . 'recuperar, así que no toqué nada. Si en TM el partido está incompleto de verdad, '
                . 'marcalo con "Sin datos en TM" en los controles; si igual querés reemplazar lo que '
                . 'hay, borrale la alineación a mano y rehacelo.';

            if ($escribir) {
                $informe['error']  = $queja;
                $informe['avisos'] = $this->avisos;
                return $informe;
            }

            // En la vista previa no se corta nada: se muestra lo que haría, con
            // el aviso arriba. Es la pantalla donde se mira antes de decidir.
            $this->aviso($queja);
            $informe['avisos'] = $this->avisos;
        }

        // ── 6) Guardar ─────────────────────────────────────────────────────
        if ($escribir) {
            try {
                // Los avisos de un intento que murió a mitad de camino no valen:
                // cada reintento arranca desde los que había antes de escribir.
                $avisosPrevios = $this->avisos;
                $fallidasPrevias = $this->fallidas;

                // 3 intentos: un deadlock (SQLSTATE 40001) no es un error de los
                // datos, es que otra escritura se cruzó. Laravel rehace la
                // transacción entera, que es la única forma de recuperarse: una
                // vez que la transacción murió, reintentar la fila sola no sirve.
                DB::transaction(function () use ($plan, $partido, $forzar, $game, $lados, $avisosPrevios, $fallidasPrevias) {
                    $this->avisos   = $avisosPrevios;
                    $this->fallidas = $fallidasPrevias;

                    if ($forzar) {
                        Alineacion::where('partido_id', $partido->id)->delete();
                        Gol::where('partido_id', $partido->id)->delete();
                        Tarjeta::where('partido_id', $partido->id)->delete();
                        Cambio::where('partido_id', $partido->id)->delete();

                        // De `partido_arbitros` se borran SOLO los roles que
                        // este plan va a escribir.
                        //
                        // Borrar los tres y escribir lo que vino le comía la
                        // terna a todo partido rehecho: **Transfermarkt publica
                        // casi siempre nada más que el principal** (es el motivo
                        // del botón "Terna incompleta en TM" del control), y la Linea 1
                        // y la Linea 2 son carga a mano. Un rehacer en tanda
                        // dejaba cientos de partidos con la terna incompleta que
                        // ya estaba completa, y eso no se recupera: hay que
                        // volver a una copia de la base.
                        //
                        // Mismo criterio que `penals`, acá abajo: lo que este
                        // importador no trae, no lo toca.
                        $rolesQueVienen = [];
                        foreach ($plan['arbitros'] as $filaArbitro) {
                            if (!empty($filaArbitro['tipo'])) $rolesQueVienen[] = $filaArbitro['tipo'];
                        }
                        if (!empty($rolesQueVienen)) {
                            PartidoArbitro::where('partido_id', $partido->id)
                                ->whereIn('tipo', array_values(array_unique($rolesQueVienen)))
                                ->delete();
                        }

                        // De `penals` se borra SOLO lo que escribe este
                        // importador. Los «Convirtieron» quedan: los crea
                        // ControlPenales deduciendo el arquero, y ese arquero se
                        // puede haber corregido a mano. Rehacer no debe pisar eso.
                        Penal::where('partido_id', $partido->id)
                            ->whereIn('tipo', [self::PEN_ERRADO, self::PEN_ATAJADO, self::PEN_ATAJO])
                            ->delete();
                    }
                    // Primero la plantilla: es lo que hace que el jugador exista
                    // para la pantalla de alineaciones del torneo.
                    $this->grabarPlantillas($plan['plantillas']);
                    // Y la plantilla del EQUIPO aunque no venga ningún jugador:
                    // la tabla de posiciones lista a los que tienen plantilla en
                    // el grupo, y sin alineación en TM (amateurs, partidos
                    // viejos) el equipo quedaba afuera de la tabla.
                    // (Dentro del closure no están $grupoId/$torneoId: salen del partido.)
                    $this->asegurarPlantillasEquipos(
                        optional($partido->fecha)->grupo_id,
                        optional(optional($partido->fecha)->grupo)->torneo_id,
                        $lados);

                    $this->grabarFilas(Alineacion::class,    $plan['alineacions'], 'la alineación');
                    $this->grabarFilas(Gol::class,          $plan['gols'],        'un gol');
                    $this->grabarFilas(Tarjeta::class,      $plan['tarjetas'],    'una tarjeta');
                    $this->grabarFilas(Cambio::class,       $plan['cambios'],     'un cambio');
                    $this->grabarArbitros($plan['arbitros']);
                    $this->grabarPenales($plan['penals']);

                    // Si el partido no tenía marcador, se lo ponemos. Primero
                    // con lo que acaba de bajar; si de ahí no sale, con el
                    // fixture que ya estaba guardado. Si igual queda sin
                    // resultado, se avisa: callado no se entiende nunca.
                    if (!$this->completarMarcador($game, $partido, $lados)
                        && !$this->marcadorDesdeStaging($partido)
                        && ($partido->golesl === null || $partido->golesv === null)) {
                        $this->aviso('El partido quedó sin resultado: '
                            . ($this->motivoMarcador ?: 'Transfermarkt todavía no lo da por jugado') . '.');
                    }

                    // La hora: los partidos que entraron por el calendario en
                    // HTML de una fase de grupos/liga llegan a las 00:00 (esa
                    // tabla de TM no tiene columna de hora). Ver completarHora().
                    $this->completarHora($game, $partido, true);

                    // El DT del club dirigido ya lo pudo haber cargado el
                    // importador de partidos: nunca pisamos ni duplicamos, sólo
                    // agregamos el que falte.
                    foreach ($plan['tecnicos'] as $r) {
                        $fila = $this->limpiar($r);
                        $existe = DB::table('partido_tecnicos')
                            ->where('partido_id', $fila['partido_id'])
                            ->where('equipo_id', $fila['equipo_id'])->exists();
                        if (!$existe) \App\PartidoTecnico::create($fila);
                    }
                }, 3);
                $informe['escrito'] = true;

                // Este importador ya lee `missedPenalties`, así que el partido
                // queda revisado y no tiene que salir en el pase de penales.
                self::marcarPenalesRevisados([(int) $partido->id]);

                // Y con el detalle bajado el partido deja de estar «sin detalle»:
                // la marca que le puso el repaso de tipos de gol se borra acá, que
                // es lo único que arregla el caso.
                self::marcarSinDetalle([(int) $partido->id], false);

                // Los penales van FUERA de la transacción de arriba a propósito:
                // el arquero se resuelve leyendo la alineación, los cambios y
                // las rojas recién guardados.
                $informe['penales'] = $this->crearPenales($partido);
            } catch (\Exception $e) {
                $informe['ok']    = false;
                $informe['error'] = 'Error guardando el detalle: ' . $e->getMessage();
                Log::error('TmDetallePartido partido ' . $partido->id . ': ' . $e->getMessage(), []);
            }
        } else {
            $this->completarHora($game, $partido, false);
        }

        $informe['avisos']   = $this->avisos;
        $informe['fallidas'] = $this->fallidas;
        return $informe;
    }

    /**
     * Pase liviano: baja el partido y escribe SOLO los penales fallados.
     *
     * Existe por una razón concreta. Hasta el 31/08/2026 el importador no leía
     * `actions.missedPenalties`, así que hay ~1900 partidos ya cargados a los
     * que les puede faltar un penal errado o atajado. Cuáles, no se puede saber
     * desde la base: el dato sólo está en Transfermarkt, una llamada por
     * partido.
     *
     * Rehacer el detalle completo también los traería, pero cuesta lo mismo y
     * hace mucho más: pisa alineación, goles, tarjetas y cambios —incluidas las
     * correcciones a mano— y puede crear jugadores y bajar fotos. Esto no toca
     * nada de eso: una llamada, las filas de `penals`, y la marca de revisado
     * para no volver a pagarla.
     *
     * Lo único que sí crea son las fichas del pateador y del arquero cuando no
     * están mapeados (1 llamada extra, sólo en ese caso): sin eso el penal se
     * perdería en silencio y el partido quedaría marcado como revisado igual.
     * Las fotos van apagadas — el jugador nuevo sale en "Jugadores por revisar"
     * y ahí se completa.
     */
    public function soloPenales($partidoId, $gameId, array $opts = [])
    {
        $escribir = array_key_exists('escribir', $opts) ? (bool) $opts['escribir'] : true;

        $this->avisos = [];
        $this->fotosBajadas = 0;
        $this->fallidas = 0;
        $this->conFotos = array_key_exists('fotos', $opts) ? (bool) $opts['fotos'] : false;

        $informe = [
            'ok'         => false,
            'escrito'    => false,
            'error'      => null,
            'partido_id' => (int) $partidoId,
            'game_id'    => (string) $gameId,
            'avisos'     => [],
            'fallidas'   => 0,
            'llamadas'   => 0,
            'penals'     => [],
            'creados'    => [],
        ];

        $partido = Partido::find($partidoId);
        if (!$partido) {
            $informe['error'] = 'No existe el partido #' . (int) $partidoId . '.';
            return $informe;
        }

        $json = HttpHelper::getJson(self::TMAPI . '/game/' . rawurlencode($gameId));
        $informe['llamadas']++;
        if (!is_array($json) || empty($json)) {
            $err = method_exists('App\Services\HttpHelper', 'getLastJsonError') ? HttpHelper::getLastJsonError() : null;
            $informe['error'] = 'La API no devolvió el partido ' . $gameId
                . (is_array($err) ? ' — ' . json_encode($err, JSON_UNESCAPED_UNICODE) : '');
            return $informe;
        }
        $game = isset($json['data']) ? $json['data'] : $json;

        // Mismo control que el importador completo: si los clubes no aparean, el
        // gameId no es de este partido y no se escribe nada. Sin esto, un gameId
        // equivocado le metería penales de otro partido.
        $this->mapaStaging = $this->mapaDesdeStaging($partido->id);
        $lados = $this->orientar($game, $partido, false);
        if ($lados === null) {
            $informe['error'] = $this->ultimoAviso() ?: 'No pude aparear los clubes del partido con los de la base.';
            $informe['avisos'] = $this->avisos;
            // Que el que llama lo pueda marcar: este partido no se arregla
            // volviéndolo a pasar, y sin marca vuelve a salir en cada tanda y
            // paga la llamada de nuevo. Ver `marcarClubesMal()`.
            $informe['clubes_mal'] = true;
            return $informe;
        }

        // El pateador o el arquero pueden no estar en `jugador_tm` aunque el
        // partido ya tenga la alineación cargada: pasa cuando el importador
        // viejo no pudo resolverlo, o cuando TM lo lista en las acciones pero
        // no en el once. Si no se los resuelve acá, el penal se pierde en
        // silencio y encima el partido queda marcado como revisado.
        $mapa = $this->resolverProtagonistas($game, $lados, $escribir, $informe);

        $filas = $this->planPenales($game, $partido, $lados, $mapa);
        $informe['penals'] = $filas;
        $informe['ok'] = true;

        if ($escribir) {
            try {
                DB::transaction(function () use ($filas, $partido) {
                    // Se rehacen sólo los tipos que escribe este pase. Los
                    // «Convirtieron» son de ControlPenales y su arquero puede
                    // estar corregido a mano: no se tocan nunca.
                    Penal::where('partido_id', $partido->id)
                        ->whereIn('tipo', [self::PEN_ERRADO, self::PEN_ATAJADO, self::PEN_ATAJO])
                        ->delete();
                    $this->grabarPenales($filas);
                });
                $informe['escrito'] = true;

                // La marca va aunque no haya habido ningún penal: "revisado" es
                // "ya le pregunté a TM", no "tenía penales". Sin esto el partido
                // sin penales volvería a salir en la lista para siempre.
                self::marcarPenalesRevisados([(int) $partido->id]);
            } catch (\Exception $e) {
                $informe['ok']    = false;
                $informe['error'] = 'Error guardando los penales: ' . $e->getMessage();
                Log::error('TmDetallePartido soloPenales partido ' . $partido->id . ': ' . $e->getMessage());
            }
        }

        $informe['avisos']   = $this->avisos;
        $informe['fallidas'] = $this->fallidas;
        $informe['llamadas'] += $this->fotosBajadas;
        return $informe;
    }

    /**
     * Pase liviano: vuelve a leer el partido en Transfermarkt y corrige SÓLO el
     * `tipo` de los goles que ya están cargados.
     *
     * Por qué hace falta: el tipo de gol no se puede deducir de la base. Un gol
     * olímpico y uno de jugada son la misma fila —mismo jugador, mismo minuto—
     * y sólo Transfermarkt sabe cuál fue. Así que para saber qué partidos tienen
     * uno hay que preguntarlos de a uno, a 1 llamada cada uno, y por eso el
     * partido queda marcado en `import_partidos.tipos_gol_revisado_at`: la
     * llamada se paga una sola vez (mismo criterio que los penales fallados).
     *
     * NO crea nada. No toca la alineación, ni los cambios, ni las tarjetas, ni
     * los árbitros; no crea jugadores ni baja fotos; no agrega ni borra goles.
     * Lo único que escribe es `gols.tipo` de una fila que ya existía.
     *
     * **El gol en contra no se pisa nunca.** Cambiar «En Contra» por otra cosa
     * (o al revés) mueve el gol de equipo en los cuadros y en la ficha del
     * partido: si el apareo estuviera mal, el destrozo no se nota. Cuando TM y
     * la base no coinciden en eso, se avisa y se deja para revisar a mano.
     *
     * @return array informe con 'cambios', 'olimpicos', 'dudosos' y los goles
     *               que no se pudieron aparear de un lado o del otro.
     */
    public function soloTiposDeGol($partidoId, $gameId, array $opts = [])
    {
        $escribir = array_key_exists('escribir', $opts) ? (bool) $opts['escribir'] : true;

        $this->avisos = [];
        $this->fotosBajadas = 0;
        $this->fallidas = 0;
        $this->conFotos = false;

        $informe = [
            'ok'          => false,
            'escrito'     => false,
            'error'       => null,
            'partido_id'  => (int) $partidoId,
            'game_id'     => (string) $gameId,
            'avisos'      => [],
            'llamadas'    => 0,
            'goles_tm'    => 0,
            'goles_base'  => 0,
            'cambios'     => [],   // los que hay que corregir (o se corrigieron)
            'olimpicos'   => 0,    // cuántos quedaron como Olímpico
            'dudosos'     => [],   // tipos de gol que el mapeo todavía no conoce
            // Control de TODOS los tipos, no sólo del olímpico: por cada gol
            // apareado, qué decía la base y qué dice TM. Clave 'base||tm'.
            // La diagonal (base == tm) es lo que ya estaba bien.
            'matriz'      => [],
            'sueltos_tm'   => 0,   // goles de TM que no aparearon con ninguno cargado
            'sueltos_base' => 0,   // goles cargados que TM no tiene
            'apareados'    => 0,   // cuántos goles se pudieron cruzar
            // De los goles de TM que no aparearon, cuántos son de un jugador que
            // ni siquiera está en `jugador_tm`. Es la señal de que a este partido
            // nunca se le bajó el detalle: el mapeo lo crea esa bajada.
            'sueltos_sin_mapear' => 0,
            // Los avisos del apareo van APARTE de los otros: cuando no apareó
            // ningún gol, el problema no son los goles sino que a ese partido
            // nunca se le bajó el detalle, y la pantalla dice eso en una línea
            // en vez de escupir uno por gol.
            'avisos_apareo' => [],
            // El repaso de minutos, que va en el mismo viaje: ver repasarMinutos().
            'minutos'       => null,
        ];

        $partido = Partido::find($partidoId);
        if (!$partido) {
            $informe['error'] = 'No existe el partido #' . (int) $partidoId . '.';
            return $informe;
        }

        // Un partido sin NADA cargado no tiene nada que corregir. Se corta
        // ANTES de gastar la llamada.
        //
        // Mira las cuatro tablas, no sólo los goles: desde que el pase también
        // repasa los minutos (ver `repasarMinutos()`), un partido sin goles
        // pero con tarjetas o cambios cargados sí tiene qué corregir. Cortar
        // por los goles solos lo dejaría afuera para siempre.
        $filas = DB::table('gols')->where('partido_id', $partido->id)
            ->orderBy('minuto')->orderBy('adicionado')->orderBy('id')->get();
        $informe['goles_base'] = count($filas);

        $otras = 0;
        foreach (['tarjetas', 'cambios', 'penals'] as $t) {
            $otras += DB::table($t)->where('partido_id', $partido->id)->count();
        }

        if (count($filas) === 0 && $otras === 0) {
            $informe['ok'] = true;
            $informe['escrito'] = true;   // no hay nada que escribir, pero se dio por revisado
            if ($escribir) {
                self::marcarTiposGolRevisados([(int) $partido->id]);
                self::marcarMinutosRevisados([(int) $partido->id]);
            }
            $informe['avisos'] = $this->avisos;
            return $informe;
        }

        $json = HttpHelper::getJson(self::TMAPI . '/game/' . rawurlencode($gameId));
        $informe['llamadas']++;
        if (!is_array($json) || empty($json)) {
            $err = method_exists('App\Services\HttpHelper', 'getLastJsonError') ? HttpHelper::getLastJsonError() : null;
            $informe['error'] = 'La API no devolvió el partido ' . $gameId
                . (is_array($err) ? ' — ' . json_encode($err, JSON_UNESCAPED_UNICODE) : '');
            return $informe;
        }
        $game = isset($json['data']) ? $json['data'] : $json;

        // Mismo control que el importador completo: si los clubes no aparean, el
        // gameId no es de este partido y no se escribe nada.
        $this->mapaStaging = $this->mapaDesdeStaging($partido->id);
        $lados = $this->orientar($game, $partido, false);
        if ($lados === null) {
            $informe['error'] = $this->ultimoAviso() ?: 'No pude aparear los clubes del partido con los de la base.';
            $informe['avisos'] = $this->avisos;
            // Que el que llama lo pueda marcar: este partido no se arregla
            // volviéndolo a pasar, y sin marca vuelve a salir en cada tanda y
            // paga la llamada de nuevo. Ver `marcarClubesMal()`.
            $informe['clubes_mal'] = true;
            return $informe;
        }

        // Los goles según Transfermarkt. Acá NO se crea ningún jugador: si no
        // está mapeado no se puede aparear el gol, y eso se avisa. Crear una
        // ficha nueva en un pase que sólo corrige un enum sería peor el remedio.
        $mapa = $this->mapaJugadores();
        $tmGoles = [];
        foreach ($lados as $lado) {
            foreach ($this->accionesDelLado($game, $lado['clave']) as $accion) {
                if ($accion['clase'] !== 'gol') continue;
                $tmId = $accion['ids'][0];
                $t = $this->tipoGol($accion['crudo']);
                if ($t['dudoso']) $informe['dudosos'][] = $t['fuente'];
                $tmGoles[] = [
                    'tm_id'      => $tmId,
                    'jugador_id' => isset($mapa[(string) $tmId]) ? $mapa[(string) $tmId] : null,
                    'minuto'     => $accion['minuto'],
                    'adicionado' => $accion['adicionado'],
                    'tipo'       => $t['tipo'],
                    'fuente'     => $t['fuente'],
                ];
            }
        }
        $informe['goles_tm'] = count($tmGoles);

        // ── Apareo gol por gol ────────────────────────────────────────────
        // La clave es jugador + minuto. El minuto puede diferir en uno (TM y
        // las crónicas no siempre cuentan igual el descuento), así que hay una
        // segunda pasada con ±1, y una tercera para el caso fácil: el jugador
        // hizo un solo gol en ese partido de los dos lados.
        $libres = [];
        foreach ($filas as $f) $libres[(int) $f->id] = $f;

        $porJugador = [];
        foreach ($filas as $f) {
            $porJugador[(int) $f->jugador_id][] = (int) $f->id;
        }

        $buscar = function ($jugadorId, $minuto, $adicionado, $tolerancia) use (&$libres) {
            foreach ($libres as $id => $f) {
                if ((int) $f->jugador_id !== (int) $jugadorId) continue;
                // Si a uno de los dos le falta el minuto no se puede comparar:
                // ese caso lo levanta la tercera pasada (el gol único del jugador).
                if ($minuto === null || $f->minuto === null) continue;

                // Se compara con `orden()` y contra las formas viejas del minuto:
                // el gol de los 90+6 puede estar cargado como 90 (TM tiraba el
                // descuento) o como 96 (promiedos lo sumaba), y las dos son el
                // mismo gol. Ver MinutoHelper.
                $of = MinutoHelper::orden($f->minuto, isset($f->adicionado) ? $f->adicionado : null);
                $ordenes = [MinutoHelper::orden($minuto, $adicionado)];
                foreach (MinutoHelper::formasViejas($minuto, $adicionado) as $m) {
                    $ordenes[] = MinutoHelper::orden($m, null);
                }
                foreach ($ordenes as $o) {
                    if (abs($of - $o) <= $tolerancia * 100) return $id;
                }
            }
            return null;
        };

        $pares = [];
        $sinAparear = [];
        foreach ([0, 1, null] as $tolerancia) {
            $quedan = [];
            $fuente = ($tolerancia === null) ? $sinAparear : $tmGoles;
            foreach ($fuente as $g) {
                // Sin jugador mapeado no hay con qué aparear: pasa de largo por
                // todas las pasadas y termina en el informe de lo que quedó suelto.
                if ($g['jugador_id'] === null) { $quedan[] = $g; continue; }
                $id = ($tolerancia === null)
                    ? ((isset($porJugador[$g['jugador_id']]) && count($porJugador[$g['jugador_id']]) === 1
                        && isset($libres[$porJugador[$g['jugador_id']][0]]))
                            ? $porJugador[$g['jugador_id']][0] : null)
                    : $buscar($g['jugador_id'], $g['minuto'], $g['adicionado'], $tolerancia);

                if ($id === null) { $quedan[] = $g; continue; }
                $pares[] = ['tm' => $g, 'fila' => $libres[$id], 'como' => $tolerancia];
                unset($libres[$id]);
            }
            $sinAparear = $quedan;
            if ($tolerancia === 0) $tmGoles = $quedan;   // la 2da pasada arranca con lo que sobró
        }

        // ── Qué hay que corregir ──────────────────────────────────────────
        $aEscribir = [];
        foreach ($pares as $p) {
            $de = (string) $p['fila']->tipo;
            $a  = (string) $p['tm']['tipo'];

            // El control va ANTES del corte: la matriz cuenta todos los goles
            // apareados, los que coincidían y los que no.
            $clave = $de . '||' . $a;
            $informe['matriz'][$clave] = (isset($informe['matriz'][$clave]) ? $informe['matriz'][$clave] : 0) + 1;

            if ($a === self::GOL_OLIMPICO) $informe['olimpicos']++;
            if ($de === $a) continue;

            $nombre = $this->nombreJugador((int) $p['fila']->jugador_id);
            $min    = $p['fila']->minuto;
            $minTxt = MinutoHelper::texto($min, isset($p['fila']->adicionado) ? $p['fila']->adicionado : null, 'sin minuto');
            $tmTxt  = MinutoHelper::texto($p['tm']['minuto'], $p['tm']['adicionado'], 'sin minuto');

            // El gol en contra no se pisa: ver el comentario de arriba.
            if ($de === self::GOL_ENCONTRA || $a === self::GOL_ENCONTRA) {
                $this->aviso('Ojo con el gol de ' . $nombre . ($min === null ? '' : ' (' . $minTxt . '\')')
                    . ': la base dice "' . $de . '" y Transfermarkt "' . $a . '". Uno de los dos lo tiene como '
                    . 'gol en contra, y eso cambia de equipo el gol: no lo toco. Revisalo a mano en las incidencias.');
                continue;
            }

            $cambio = [
                'gol_id'     => (int) $p['fila']->id,
                'jugador_id' => (int) $p['fila']->jugador_id,
                'nombre'     => $nombre,
                'minuto'     => $min === null ? null : (int) $min,
                'minuto_texto' => $minTxt,
                'de'         => $de,
                'a'          => $a,
                'fuente'     => $p['tm']['fuente'],
                'flojo'      => ($p['como'] !== 0),
            ];
            $informe['cambios'][] = $cambio;
            $aEscribir[(int) $p['fila']->id] = $a;

            if ($p['como'] !== 0) {
                $this->aviso('El gol de ' . $nombre . ' lo aparejé por ' .
                    ($p['como'] === 1 ? 'minuto aproximado (±1)' : 'ser el único gol suyo en el partido')
                    . ', no por minuto exacto: la base dice ' . $minTxt
                    . ' y Transfermarkt ' . $tmTxt
                    . '. El tipo que le pongo es "' . $a . '" — si el minuto es de otro gol, revisalo.');
            }
        }

        // Lo que quedó suelto de cada lado. No es error del pase: casi siempre
        // es un gol cargado a mano que TM no tiene, o un jugador sin mapear.
        foreach ($sinAparear as $g) {
            if ($g['jugador_id'] === null) $informe['sueltos_sin_mapear']++;
            $quien = $g['jugador_id'] ? $this->nombreJugador((int) $g['jugador_id']) : 'TM ' . $g['tm_id'];
            $informe['avisos_apareo'][] = ('Transfermarkt tiene un gol de ' . $quien
                . ($g['minuto'] === null ? '' : ' (' . MinutoHelper::texto($g['minuto'], $g['adicionado']) . '\')') . ' tipo "' . $g['tipo']
                . '" que no encontré entre los goles cargados de este partido'
                . ($g['jugador_id'] ? '' : ' (ese jugador no está mapeado en jugador_tm)')
                . '. No lo creo: revisá las incidencias.');
        }
        foreach ($libres as $f) {
            $informe['avisos_apareo'][] = ('El gol cargado de ' . $this->nombreJugador((int) $f->jugador_id)
                . ($f->minuto === null ? '' : ' (' . MinutoHelper::texto($f->minuto, isset($f->adicionado) ? $f->adicionado : null) . '\')') . ', tipo "' . $f->tipo
                . '", no aparece en Transfermarkt. Lo dejo como está.');
        }

        $informe['sueltos_tm']   = count($sinAparear);
        $informe['sueltos_base'] = count($libres);
        $informe['apareados']    = count($pares);
        $informe['ok'] = true;

        if ($escribir) {
            try {
                if (!empty($aEscribir)) {
                    DB::transaction(function () use ($aEscribir) {
                        foreach ($aEscribir as $golId => $tipo) {
                            DB::table('gols')->where('id', $golId)->update(['tipo' => $tipo]);
                        }
                    });
                }
                $informe['escrito'] = true;

                // La marca va aunque no haya cambiado nada: "revisado" es "ya le
                // pregunté a TM", no "tenía algo mal". Sin esto, el partido que
                // estaba bien volvería a salir en la lista para siempre.
                self::marcarTiposGolRevisados([(int) $partido->id]);
            } catch (\Exception $e) {
                $informe['ok']    = false;
                $informe['error'] = 'Error guardando los tipos de gol: ' . $e->getMessage();
                Log::error('TmDetallePartido soloTiposDeGol partido ' . $partido->id . ': ' . $e->getMessage());
            }
        }

        // ── El repaso de minutos, en el mismo viaje ───────────────────────
        // El JSON ya está bajado y trae el descuento en la MISMA acción que el
        // tipo de gol: preguntarlo aparte sería pagar dos veces lo mismo. Por
        // eso cuesta 0 llamadas y por eso los dos repasos comparten pantalla.
        //
        // Va en su propio try: un error acá no puede tirar abajo la corrección
        // de tipos, que ya está escrita.
        try {
            $informe['minutos'] = $this->repasarMinutos($partido, $game, $lados, $mapa, $escribir);
            if ($escribir) self::marcarMinutosRevisados([(int) $partido->id]);
        } catch (\Exception $e) {
            $informe['minutos'] = null;
            $this->aviso('No pude repasar los minutos de este partido: ' . $e->getMessage());
            Log::error('TmDetallePartido repasarMinutos partido ' . $partido->id . ': ' . $e->getMessage());
        }

        $informe['avisos'] = $this->avisos;
        return $informe;
    }


    /**
     * Repaso de minutos: le pone el descuento a lo que YA estaba cargado.
     *
     * Va pegado al repaso de tipos de gol y por el mismo motivo: el JSON del
     * partido ya está bajado y pago (1 llamada), y trae el descuento en la
     * misma acción que el tipo. Preguntarlo dos veces sería pagar dos veces lo
     * mismo.
     *
     * Qué repara. Antes del 05/09/2026 el descuento se perdía, y cada fuente lo
     * perdía distinto:
     *   · Transfermarkt: tiraba `addedTime`      → el 90+6 quedó como 90
     *   · promiedos:     sumaba el del 2º tiempo → el 90+6 quedó como 96
     *                    y colapsaba el del 1º   → el 45+2 quedó como 45
     * Por eso el apareo acepta las TRES formas (ver MinutoHelper::formasViejas):
     * la fila vieja no dice el mismo número que TM aunque sea la misma jugada.
     *
     * Toca las cuatro tablas —goles, tarjetas, cambios y penales— porque el
     * descuento se perdía en las cuatro. NO crea ni borra ninguna fila: lo
     * único que escribe es `minuto` y `adicionado` de filas que ya existían.
     * Un evento de TM que no aparea con nada cargado se informa y se deja
     * pasar; una fila cargada que TM no tiene se deja como está.
     *
     * Un cambio y un penal atajado tienen dos protagonistas y una sola hora: el
     * minuto del evento vale para los dos jugadores.
     *
     * Las filas «Convirtieron» de `penals` no aparean contra nada de TM —las
     * crea ControlPenales a partir del gol de penal, no vienen del JSON—, así
     * que se mueven pegadas a su gol: ControlPenales cruza `gols` con `penals`
     * por partido + minuto, y corregir el gol sin corregirlas rompería el cruce.
     *
     * @param bool  $escribir  false = vista previa, no toca la base
     * @return array informe del repaso
     */
    private function repasarMinutos(Partido $partido, array $game, array $lados, array $mapa, $escribir)
    {
        $res = [
            'cambios'      => [],   // qué hay que corregir (o se corrigió)
            'por_tabla'    => [],   // tabla => cuántas filas cambian
            'apareados'    => 0,
            'sueltos_tm'   => 0,    // eventos de TM sin fila cargada
            'sueltos_base' => 0,    // filas cargadas que TM no tiene
            'escrito'      => false,
        ];

        $tablas = [
            'gol'     => ['tabla' => 'gols',     'nombre' => 'gol'],
            'tarjeta' => ['tabla' => 'tarjetas', 'nombre' => 'tarjeta'],
            'cambio'  => ['tabla' => 'cambios',  'nombre' => 'cambio'],
            'penal'   => ['tabla' => 'penals',   'nombre' => 'penal'],
        ];

        // ── Los eventos según Transfermarkt, uno por protagonista ─────────
        $eventos = [];
        foreach ($lados as $lado) {
            foreach ($this->accionesDelLado($game, $lado['clave']) as $accion) {
                if (!isset($tablas[$accion['clase']])) continue;

                // El tipo sólo se usa para desempatar dos filas del mismo
                // jugador que caen en el mismo minuto. En los cambios y los
                // penales no se puede saber sin la alineación, y no hace falta.
                $tipo = null;
                if ($accion['clase'] === 'gol') {
                    $t = $this->tipoGol($accion['crudo']);
                    $tipo = $t['tipo'];
                } elseif ($accion['clase'] === 'tarjeta') {
                    $t = $this->tipoTarjeta($accion['crudo']);
                    $tipo = $t['tipo'];
                }

                foreach (array_values($accion['ids']) as $i => $tmId) {
                    if ($tmId === null) continue;
                    $jid = isset($mapa[(string) $tmId]) ? $mapa[(string) $tmId] : null;
                    if ($jid === null) continue;   // sin mapear no hay con qué aparear

                    $eventos[$accion['clase']][] = [
                        'jugador_id' => (int) $jid,
                        'minuto'     => $accion['minuto'],
                        'adicionado' => $accion['adicionado'],
                        'tipo'       => $tipo,
                        'tm_id'      => $tmId,
                        // El segundo protagonista de un penal es el arquero, y
                        // sólo lleva fila cuando lo atajó: que no aparee es lo
                        // normal, no un evento perdido.
                        'opcional'   => ($accion['clase'] === 'penal' && $i > 0),
                    ];
                }
            }
        }

        $aEscribir = [];

        // Para juntar después la pareja del cambio: las filas de `cambios`
        // del partido y cuáles de ellas apareó TM. Ver CambiosPareja.
        $cambiosFilas = [];
        $cambiosTm    = [];

        foreach ($tablas as $clase => $cfg) {
            $filas = DB::table($cfg['tabla'])->where('partido_id', $partido->id)
                ->orderBy('minuto')->orderBy('adicionado')->orderBy('id')->get();

            $libres = [];
            foreach ($filas as $f) {
                // Ver arriba: las «Convirtieron» viajan con su gol.
                if ($cfg['tabla'] === 'penals' && (string) $f->tipo === self::PEN_CONVIRTIERON) continue;
                $libres[(int) $f->id] = $f;
            }

            // Tres pasadas, de la más exigente a la más floja: minuto
            // compatible, minuto ±1, y el caso fácil —el jugador tiene una sola
            // fila de esa clase en el partido—.
            $pares = [];
            $pendientes = isset($eventos[$clase]) ? $eventos[$clase] : [];
            foreach ([0, 1, null] as $tolerancia) {
                $quedan = [];
                foreach ($pendientes as $ev) {
                    $id = $this->filaParaEvento($ev, $libres, $tolerancia);
                    if ($id === null) { $quedan[] = $ev; continue; }
                    $pares[] = ['ev' => $ev, 'fila' => $libres[$id], 'como' => $tolerancia];
                    unset($libres[$id]);
                }
                $pendientes = $quedan;
            }

            $res['apareados'] += count($pares);
            foreach ($pendientes as $ev) {
                if (empty($ev['opcional'])) $res['sueltos_tm']++;
            }
            $res['sueltos_base'] += count($libres);

            if ($cfg['tabla'] === 'cambios') {
                $cambiosFilas = $filas;
                foreach ($pares as $p) $cambiosTm[] = (int) $p['fila']->id;
            }

            foreach ($pares as $p) {
                $f = $p['fila'];

                $mAct = ($f->minuto === null || $f->minuto === '') ? null : (int) $f->minuto;
                $aAct = (isset($f->adicionado) && $f->adicionado !== null && $f->adicionado !== '')
                    ? (int) $f->adicionado : null;
                $mTm  = $p['ev']['minuto'];
                $aTm  = $p['ev']['adicionado'];

                // Si TM no sabe el minuto, no se pisa lo que haya cargado:
                // un dato que falta nunca gana contra uno que está.
                if ($mTm === null) continue;
                if ($mAct === $mTm && (int) $aAct === (int) $aTm) continue;

                $cambio = [
                    'tabla'      => $cfg['tabla'],
                    'que'        => $cfg['nombre'],
                    'fila_id'    => (int) $f->id,
                    'jugador_id' => (int) $f->jugador_id,
                    'nombre'     => $this->nombreJugador((int) $f->jugador_id),
                    'tipo'       => isset($f->tipo) ? (string) $f->tipo : null,
                    'de'         => MinutoHelper::texto($mAct, $aAct, 'sin minuto'),
                    'a'          => MinutoHelper::texto($mTm, $aTm),
                    'flojo'      => ($p['como'] !== 0),
                ];
                $res['cambios'][] = $cambio;
                $res['por_tabla'][$cfg['tabla']] = (isset($res['por_tabla'][$cfg['tabla']])
                    ? $res['por_tabla'][$cfg['tabla']] : 0) + 1;

                $aEscribir[$cfg['tabla']][(int) $f->id] = ['minuto' => $mTm, 'adicionado' => $aTm];

                if ($p['como'] !== 0) {
                    $this->aviso('El ' . $cfg['nombre'] . ' de ' . $cambio['nombre'] . ' lo aparejé por '
                        . ($p['como'] === 1 ? 'minuto aproximado (±1)' : 'ser el único suyo en el partido')
                        . ', no por minuto exacto: la base dice ' . $cambio['de'] . ' y Transfermarkt '
                        . $cambio['a'] . '. Si es de otra jugada, revisalo.');
                }

                // ── Red para la prórroga ──────────────────────────────────
                // El minuto del reloj es lo único que dice en qué período pasó
                // algo (91-105 es el 1º suplementario, 106-120 el 2º). Que TM
                // mande esos minutos en ABSOLUTO y no reiniciando el reloj en
                // cada tiempo suplementario está asumido, NO verificado contra
                // un JSON crudo de un partido con alargue. Si estuviera al
                // revés, un gol del 105 entraría como minuto 15 y nadie se
                // daría cuenta. Así que cada minuto de prórroga que se escriba
                // sale por pantalla hasta que esto esté confirmado.
                if (MinutoHelper::esProrroga($mTm)) {
                    $this->aviso('PRÓRROGA: el ' . $cfg['nombre'] . ' de ' . $cambio['nombre'] . ' queda en '
                        . MinutoHelper::textoLargo($mTm, $aTm) . ' (la base decía ' . $cambio['de'] . '). '
                        . 'Miralo contra Transfermarkt: es la primera vez que el repaso escribe un minuto '
                        . 'de tiempo suplementario y todavía no está confirmado que TM los mande en '
                        . 'minuto corrido y no reiniciando el reloj en cada suplementario.');
                }

                // Las «Convirtieron» viajan con su gol de penal.
                if ($cfg['tabla'] === 'gols' && (string) $f->tipo === self::GOL_PENAL) {
                    $companeras = DB::table('penals')
                        ->where('partido_id', $partido->id)
                        ->where('tipo', self::PEN_CONVIRTIERON)
                        ->whereRaw('minuto <=> ?', [$mAct])
                        ->whereRaw('adicionado <=> ?', [$aAct])
                        ->pluck('id')->all();

                    if (count($companeras) === 1) {
                        $aEscribir['penals'][(int) $companeras[0]] = ['minuto' => $mTm, 'adicionado' => $aTm];
                        $res['por_tabla']['penals'] = (isset($res['por_tabla']['penals'])
                            ? $res['por_tabla']['penals'] : 0) + 1;
                    } elseif (count($companeras) > 1) {
                        $this->aviso('El gol de penal de ' . $cambio['nombre'] . ' pasa de ' . $cambio['de']
                            . ' a ' . $cambio['a'] . ', pero hay ' . count($companeras) . ' filas «Convirtieron» '
                            . 'en ese mismo minuto y no sé cuál es la suya: movelas a mano o volvé a correr el '
                            . 'control de penales.');
                    }
                }
            }
        }

        // ── La pareja del cambio viaja pegada ─────────────────────────────
        // Un cambio son DOS filas —una «Entra» y una «Sale»— sin ningún
        // vínculo entre sí: lo único que las une es el minuto. Este repaso
        // corrige protagonista por protagonista, así que cuando al compañero
        // no lo puede aparear —no está en `jugador_tm`, o su fila quedó a más
        // de un minuto y el jugador tiene dos filas en el partido— movía una
        // sola y partía la pareja: el control «Entra sin salir» la marcaba
        // después, con razón. Acá se le arrima la otra, y sólo cuando no hay
        // ninguna duda (ver App\Services\CambiosPareja).
        if (!empty($cambiosFilas)) {
            $yaCambios = isset($aEscribir['cambios']) ? $aEscribir['cambios'] : [];
            $pareja    = app(CambiosPareja::class)->plan($cambiosFilas, $cambiosTm, $yaCambios);

            foreach ($pareja['movidas'] as $m) {
                $aEscribir['cambios'][(int) $m['id']] = $pareja['escribir'][(int) $m['id']];

                $res['cambios'][] = [
                    'tabla'      => 'cambios',
                    'que'        => 'cambio',
                    'fila_id'    => (int) $m['id'],
                    'jugador_id' => (int) $m['jugador_id'],
                    'nombre'     => $this->nombreJugador((int) $m['jugador_id']),
                    'tipo'       => $m['tipo'],
                    'de'         => $m['de'],
                    'a'          => $m['a'],
                    'flojo'      => true,   // no lo dijo TM: se dedujo de la pareja
                ];
                $res['por_tabla']['cambios'] = (isset($res['por_tabla']['cambios'])
                    ? $res['por_tabla']['cambios'] : 0) + 1;
                // Esa fila ya no es una fila cargada que TM no tenga: es la
                // pareja de una que sí, y ahora está en el mismo minuto.
                $res['sueltos_base'] = max(0, $res['sueltos_base'] - 1);
            }

            foreach ($pareja['avisos'] as $a) $this->aviso($a);
        }

        if ($escribir && !empty($aEscribir)) {
            DB::transaction(function () use ($aEscribir) {
                foreach ($aEscribir as $tabla => $filas) {
                    foreach ($filas as $id => $vals) {
                        DB::table($tabla)->where('id', $id)->update($vals);
                    }
                }
            });
            $res['escrito'] = true;
        }

        return $res;
    }

    /**
     * Qué fila cargada le corresponde a un evento de Transfermarkt.
     *
     * Se busca SOLO entre las filas del mismo jugador y de la misma tabla, así
     * que el tipo no hace falta para acertar: sirve nada más para desempatar
     * cuando el jugador tiene dos filas que caen igual de cerca.
     *
     * `$tolerancia` en minutos: 0 exige que el minuto coincida, 1 lo afloja a
     * ±1 (las crónicas no siempre cuentan igual el descuento) y `null` es la
     * última pasada, la del caso fácil: el jugador tiene una sola fila.
     *
     * El minuto se compara con `MinutoHelper::orden()`, que ordena bien el 90,
     * el 90+6 y el 91; y se acepta cualquiera de las formas viejas del evento
     * porque la fila cargada puede tener el descuento tirado o sumado.
     */
    private function filaParaEvento(array $ev, array $libres, $tolerancia)
    {
        $candidatos = [];
        foreach ($libres as $id => $f) {
            if ((int) $f->jugador_id !== (int) $ev['jugador_id']) continue;
            $candidatos[$id] = $f;
        }
        if (empty($candidatos)) return null;

        if ($tolerancia === null) {
            if (count($candidatos) !== 1) return null;
            $ids = array_keys($candidatos);
            return $ids[0];
        }

        if ($ev['minuto'] === null) return null;

        // Los valores con los que este evento pudo haber quedado guardado.
        $ordenes = [MinutoHelper::orden($ev['minuto'], $ev['adicionado'])];
        foreach (MinutoHelper::formasViejas($ev['minuto'], $ev['adicionado']) as $m) {
            $ordenes[] = MinutoHelper::orden($m, null);
        }

        $mejor = null;
        $mejorPeso = null;
        foreach ($candidatos as $id => $f) {
            if ($f->minuto === null || $f->minuto === '') continue;
            $of = MinutoHelper::orden($f->minuto, isset($f->adicionado) ? $f->adicionado : null);

            foreach ($ordenes as $o) {
                $d = abs($of - $o);
                if ($d > $tolerancia * 100) continue;
                // A igual distancia gana el del mismo tipo.
                $peso = $d - (($ev['tipo'] !== null && isset($f->tipo) && (string) $f->tipo === (string) $ev['tipo']) ? 1 : 0);
                if ($mejorPeso === null || $peso < $mejorPeso) {
                    $mejor = $id;
                    $mejorPeso = $peso;
                }
            }
        }
        return $mejor;
    }

    /**
     * Resuelve al pateador y al arquero de cada penal fallado, creándolos si no
     * están en la base.
     *
     * Sólo mira los ids que aparecen en `missedPenalties`, no toda la
     * alineación: el pase de penales no está para completar fichas, está para
     * que ningún penal se pierda porque su protagonista no estaba mapeado.
     * Cuesta 1 llamada extra y sólo cuando falta alguien, que es raro.
     *
     * Las fotos van apagadas: el jugador se crea con `revisar = 1` y aparece en
     * "Jugadores por revisar", así que la foto se resuelve ahí y no gastamos una
     * llamada más en un pase que se corre 1900 veces.
     */
    private function resolverProtagonistas(array $game, array $lados, $escribir, array &$informe)
    {
        $mapa = $this->mapaJugadores();

        $faltan = [];
        foreach ($lados as $lado) {
            foreach ($this->accionesDelLado($game, $lado['clave']) as $accion) {
                if ($accion['clase'] !== 'penal') continue;
                foreach ($accion['ids'] as $id) {
                    if ($id === null) continue;
                    if (!isset($mapa[(string) $id])) $faltan[(string) $id] = true;
                }
            }
        }
        $faltan = array_keys($faltan);
        if (empty($faltan)) return $mapa;

        foreach (array_intersect_key($this->mapeosRotosJugador, array_flip($faltan)) as $tmId => $fantasma) {
            $this->aviso('El mapeo del jugador TM ' . $tmId . ' apuntaba al jugador #' . $fantasma
                . ', que ya no existe. Lo apareo de nuevo desde el perfil.');
        }

        $perfiles = $this->traerPerfiles($faltan, $informe);
        foreach ($faltan as $id) {
            if (!isset($perfiles[$id])) {
                $this->aviso('Sin perfil para el jugador TM ' . $id . ': no puedo crearlo, así que ese penal '
                    . 'queda sin cargar. Cargalo a mano en la pantalla de penales del partido.');
                continue;
            }
            $res = $this->resolverJugador($id, $perfiles[$id], $escribir);
            if (!$res['jugador_id']) continue;

            $mapa[$id] = (int) $res['jugador_id'];
            if ($res['creado']) {
                $informe['creados'][] = $res['descripcion'];
                $this->aviso('El protagonista de un penal no estaba en la base: creé a '
                    . $res['descripcion'] . '. Queda en "Jugadores por revisar".');
            }
        }

        $this->mapaJugadores = $mapa;
        return $mapa;
    }

    /**
     * La marca de «a este partido nunca se le bajó el detalle de Transfermarkt».
     *
     * La pone el repaso de tipos de gol, que lo detecta gratis: si ninguno de
     * los goles apareó y de los dos lados había goles, los goles son los que
     * cargaste a mano y el mapeo de jugadores nunca se creó. La saca esta misma
     * clase cuando el detalle se baja de verdad — `$sin = false`.
     *
     * Por qué en la base y no sólo en el informe de la tanda: en el modo
     * continuado (`seguir=1`) el informe se lo lleva la tanda siguiente ocho
     * segundos después y el aviso pasa de largo. Anotada, la lista sobrevive a
     * la cadena y al cierre de la pestaña.
     *
     * Silenciosa si la columna todavía no existe (migración
     * `2026_09_06_100000_add_sin_detalle_a_import_partidos`): eso no es motivo
     * para romper una importación.
     */
    public static function marcarSinDetalle(array $partidoIds, $sin = true)
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $partidoIds))));
        if (empty($ids)) return;
        if (!Schema::hasColumn('import_partidos', 'sin_detalle_at')) return;

        try {
            DB::table('import_partidos')->whereIn('partido_id', $ids)
                ->update(['sin_detalle_at' => $sin ? now() : null]);
        } catch (\Exception $e) {
            Log::error('marcarSinDetalle: ' . $e->getMessage());
        }
    }

    /**
     * Deja anotado que a este partido **no le aparean los clubes** con los que
     * dice Transfermarkt para su `external_id`.
     *
     * Por qué hace falta: los dos pases livianos (`soloTiposDeGol()` y
     * `soloPenales()`) chequean los clubes DESPUÉS de bajar el JSON —no hay
     * forma de saberlo antes— y, cuando no aparean, salen sin escribir y sin
     * marcar el partido como revisado. O sea que el partido vuelve a salir
     * primero en la tanda siguiente y **gasta una llamada por tanda, para
     * siempre**. Nueve partidos rotos alcanzan para que toda tanda arranque
     * tirando errores.
     *
     * La marca los saca de la cola —no de la base— y los junta en una lista
     * propia con el link a `clubes-tm?partido_id=N`, que es la pantalla donde
     * se arregla. La borra sola el primer pase que consigue aparearlos.
     *
     * Silenciosa si la columna todavía no existe (migración
     * `2026_09_11_100000_add_clubes_mal_a_import_partidos`): que falte una
     * migración no es motivo para romper una importación.
     */
    public static function marcarClubesMal(array $partidoIds, $mal = true)
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $partidoIds))));
        if (empty($ids)) return;
        if (!Schema::hasColumn('import_partidos', 'clubes_mal_at')) return;

        try {
            DB::table('import_partidos')->whereIn('partido_id', $ids)
                ->update(['clubes_mal_at' => $mal ? now() : null]);
        } catch (\Exception $e) {
            Log::error('marcarClubesMal: ' . $e->getMessage());
        }
    }

    /**
     * Deja anotado que a estos partidos ya se les preguntaron los penales.
     *
     * Silencioso si la columna todavía no existe: la migración puede no haber
     * corrido y eso no es motivo para que falle una importación entera.
     */
    public static function marcarPenalesRevisados(array $partidoIds)
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $partidoIds))));
        if (empty($ids)) return;
        if (!Schema::hasColumn('import_partidos', 'penales_revisado_at')) return;

        try {
            DB::table('import_partidos')->whereIn('partido_id', $ids)
                ->update(['penales_revisado_at' => now()]);
        } catch (\Exception $e) {
            Log::error('marcarPenalesRevisados: ' . $e->getMessage());
        }
    }

    /**
     * Lo mismo para el relevamiento de tipos de gol. Silencioso si la columna
     * todavía no existe: la migración `2026_09_01_100000_add_gol_olimpico`
     * puede no haber corrido y eso no es motivo para romper una importación.
     */
    public static function marcarTiposGolRevisados(array $partidoIds)
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $partidoIds))));
        if (empty($ids)) return;
        if (!Schema::hasColumn('import_partidos', 'tipos_gol_revisado_at')) return;

        try {
            DB::table('import_partidos')->whereIn('partido_id', $ids)
                ->update(['tipos_gol_revisado_at' => now()]);
        } catch (\Exception $e) {
            Log::error('marcarTiposGolRevisados: ' . $e->getMessage());
        }
    }

    /**
     * Lo mismo para el repaso de minutos (`repasarMinutos()`).
     *
     * La marca es SUYA y no la comparte con `tipos_gol_revisado_at`: los
     * partidos que ya figuraban revisados de tipo lo fueron antes de que el
     * descuento existiera, así que esa marca no dice nada sobre los minutos.
     * Compartirla los daría por repasados sin haberlos mirado nunca.
     */
    public static function marcarMinutosRevisados(array $partidoIds)
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $partidoIds))));
        if (empty($ids)) return;
        if (!Schema::hasColumn('import_partidos', 'minutos_revisado_at')) return;

        try {
            DB::table('import_partidos')->whereIn('partido_id', $ids)
                ->update(['minutos_revisado_at' => now()]);
        } catch (\Exception $e) {
            Log::error('marcarMinutosRevisados: ' . $e->getMessage());
        }
    }

    // ═══════════════════════════ ORIENTACIÓN ═══════════════════════════

    /**
     * Decide qué lado de Transfermarkt (homeClub / awayClub) corresponde a
     * cada equipo nuestro. Si no coinciden, aborta: mejor no cargar nada que
     * cargar la alineación del rival.
     */
    /**
     * Completa el marcador usando el payload que ya está en `import_partidos`,
     * sin llamar a la API. Sirve cuando el partido ya tiene el detalle cargado
     * y por eso `importar()` corta antes de bajar nada.
     */
    private function marcadorDesdeStaging(Partido $partido, $escribir = true)
    {
        $this->motivoMarcador = null;

        if ($partido->golesl !== null && $partido->golesv !== null) {
            $this->motivoMarcador = 'ya tenía resultado';
            return false;
        }

        $fila = DB::table('import_partidos')
            ->where('partido_id', $partido->id)->whereNotNull('payload')
            ->orderBy('id', 'desc')->first();
        if (!$fila) {
            $this->motivoMarcador = 'no hay fixture guardado para este partido';
            return false;
        }

        $g = json_decode($fila->payload, true);
        if (!is_array($g)) {
            $this->motivoMarcador = 'el fixture guardado no se puede leer';
            return false;
        }
        if (empty($g['isFinished'])) {
            $this->motivoMarcador = 'el fixture guardado lo tiene como no jugado: hay que bajar el detalle';
            return false;
        }
        if (!isset($g['score']['home']) || !isset($g['score']['away'])) {
            $this->motivoMarcador = 'el fixture guardado no trae el marcador';
            return false;
        }
        // El `score` del fixture de un partido por penales viene con la tanda
        // sumada (1:1 con penales 4:2 lo publica como 5:3) y el listado no trae
        // los penales pateados, asi que no hay con que separarlo. Se baja el
        // detalle o se carga a mano: lo que no se hace es inventar el marcador.
        if (isset($g['score']['firstLegScore'])) {
            $this->motivoMarcador = 'es la vuelta de una llave: el numero que publica TM no es el '
                . 'marcador de esos 90 minutos (puede ser el global o la tanda). Cargalo a mano';
            return false;
        }
        if (isset($g['score']['additionType']) && $g['score']['additionType'] === 'after_shootout') {
            $this->motivoMarcador = 'se definio por penales: el marcador del fixture viene con la '
                . 'tanda sumada y no se puede separar sin bajar el detalle';
            return false;
        }

        $tmLocal = isset($g['homeClub']['clubId']) ? (string) $g['homeClub']['clubId'] : null;
        if ($tmLocal === null) {
            $this->motivoMarcador = 'el fixture no dice qué club era el local';
            return false;
        }

        $mapaEq = $this->mapaEquipos();
        $equipoTmLocal = isset($mapaEq[$tmLocal]) ? (int) $mapaEq[$tmLocal] : null;
        // Rescate: la fila de staging sabe a qué equipo nuestro corresponde el
        // club, pero `equipo_id` es el club del DT — sólo sirve como local si la
        // fila dice que jugaba de local.
        if (!$equipoTmLocal && $fila->equipo_id && !empty($fila->local)) {
            $equipoTmLocal = (int) $fila->equipo_id;
        }
        if (!$equipoTmLocal) {
            $this->motivoMarcador = 'el club local del fixture no está mapeado a ningún equipo';
            return false;
        }

        $home = (int) $g['score']['home']; $away = (int) $g['score']['away'];
        if ($equipoTmLocal === (int) $partido->equipol_id) {
            $gl = $home; $gv = $away;
        } elseif ($equipoTmLocal === (int) $partido->equipov_id) {
            $gl = $away; $gv = $home;
        } else {
            $this->motivoMarcador = 'el local del fixture no es ninguno de los dos equipos del partido';
            return false;
        }

        if ($escribir) {
            $partido->forceFill(['golesl' => $gl, 'golesv' => $gv])->save();
            $this->aviso('El partido estaba sin resultado: le cargué ' . $gl . ':' . $gv
                . ' desde el fixture que ya estaba guardado (sin gastar llamadas).');
        }
        return ['gl' => $gl, 'gv' => $gv];
    }

    /**
     * Completa el marcador de una tanda de partidos con el payload que ya está
     * guardado en `import_partidos`. **No gasta ninguna llamada a la API.**
     *
     * Es el arreglo para todo lo que se bajó antes de que el detalle escribiera
     * el resultado: esos partidos tienen la alineación cargada, así que
     * `importar()` corta antes de tocar nada.
     */
    public static function marcadoresDesdeStaging(array $partidoIds, $escribir = false)
    {
        $svc = new self();
        $out = ['mirados' => 0, 'con_marcador' => 0, 'escritos' => 0, 'filas' => []];

        foreach (array_unique(array_map('intval', $partidoIds)) as $id) {
            if (!$id) continue;
            $p = Partido::find($id);
            if (!$p) continue;
            if ($p->golesl !== null && $p->golesv !== null) continue;   // ya tiene resultado

            $out['mirados']++;
            $m = $svc->marcadorDesdeStaging($p, $escribir);

            $out['filas'][] = [
                'partido_id' => $id,
                'dia'        => (string) $p->dia,
                'equipol_id' => (int) $p->equipol_id,
                'equipov_id' => (int) $p->equipov_id,
                'gl'         => $m ? $m['gl'] : null,
                'gv'         => $m ? $m['gv'] : null,
                'motivo'     => $m ? null : $svc->motivoMarcador,
            ];
            if ($m) {
                $out['con_marcador']++;
                if ($escribir) $out['escritos']++;
            }
        }

        return $out;
    }

    /**
     * Trae de Transfermarkt SOLO el marcador de un partido. Nada más.
     *
     * Por qué existe, y por qué no alcanzaba con lo que ya había:
     *   · el listado del fixture NO sirve para los partidos definidos por
     *     penales —publica 90' + tanda en un solo número (1:1 con tanda 4:2 lo
     *     publica 5:3) y no trae los penales pateados—, así que
     *     `completarResultados()` y `marcadorDesdeStaging()` los saltean a
     *     propósito: cargar el 5:3 sería inventar un partido.
     *   · `importar()` sí los resuelve (el detalle trae `actions.shootout`),
     *     pero se planta si el partido YA tiene alineación cargada, que es el
     *     caso normal de un partido cargado a mano; y «Rehacer» ahí es un
     *     martillo: borra la alineación y las incidencias que cargaste vos.
     *
     * Esto es el camino del medio: una llamada a `/game/{id}`, se resta la
     * tanda y se escriben ÚNICAMENTE `golesl/golesv` (+ `penalesl/penalesv`).
     * No toca alineación, goles, tarjetas, cambios, árbitros ni técnicos, y
     * nunca pisa un resultado ya cargado.
     */
    public function soloMarcador($partidoId, $gameId = null, $escribir = true)
    {
        $this->avisos = [];
        $this->inferirClubes = true;

        $informe = [
            'ok' => false, 'escrito' => false, 'error' => null,
            'partido_id' => (int) $partidoId, 'game_id' => (string) $gameId,
            'avisos' => [], 'llamadas' => 0, 'marcador' => null, 'tanda' => null,
        ];

        $partido = Partido::find($partidoId);
        if (!$partido) {
            $informe['error'] = 'No existe el partido #' . (int) $partidoId . '.';
            return $informe;
        }

        // El candado de siempre, y acá es el único que hace falta: este método
        // no escribe nada más que el marcador.
        if ($partido->golesl !== null && $partido->golesv !== null) {
            $informe['error'] = 'El partido #' . $partido->id . ' ya tiene resultado ('
                . $partido->golesl . ':' . $partido->golesv . '). Esto nunca pisa un resultado cargado.';
            return $informe;
        }

        $gameId = trim((string) $gameId);
        if ($gameId === '') {
            // Sólo `aplicado`/`duplicado`: una fila en `conflicto` guarda el
            // partido con el que CHOCÓ, no el que es. Ver
            // ImportDetallesController::ESTADOS_ATADOS.
            $fila = DB::table('import_partidos')->where('partido_id', $partido->id)
                ->whereNotNull('external_id')->whereIn('estado', ['aplicado', 'duplicado'])
                ->orderBy('id', 'desc')->first();
            if ($fila) $gameId = (string) $fila->external_id;
        }
        if ($gameId === '') {
            $informe['error'] = 'No sé el gameId de este partido: no hay fila de staging con '
                . '`partido_id=' . $partido->id . '`. Pasalo a mano con `?game_id=`.';
            return $informe;
        }
        $informe['game_id'] = $gameId;

        $json = HttpHelper::getJson(self::TMAPI . '/game/' . rawurlencode($gameId));
        $informe['llamadas']++;
        if (!is_array($json) || empty($json)) {
            $err = method_exists('App\Services\HttpHelper', 'getLastJsonError') ? HttpHelper::getLastJsonError() : null;
            $informe['error'] = 'La API no devolvió el partido ' . $gameId
                . (is_array($err) ? ' — ' . json_encode($err, JSON_UNESCAPED_UNICODE) : '');
            return $informe;
        }
        $game = isset($json['data']) ? $json['data'] : $json;
        $informe['crudo'] = $game;

        // La orientación NO es opcional: `buscarPartido()` empareja en los dos
        // órdenes, así que el local de TM puede ser tu visitante. Sin esto el
        // marcador se carga dado vuelta.
        $this->mapaStaging = $this->mapaDesdeStaging($partido->id);
        $lados = $this->orientar($game, $partido, false);
        if (!$lados) {
            $informe['error'] = 'No pude decidir qué equipo tuyo es cada club de Transfermarkt, '
                . 'así que no cargué nada: el marcador podría quedar dado vuelta.';
            $informe['avisos'] = $this->avisos;
            return $informe;
        }

        if (!$escribir) {
            $informe['ok'] = true;
            $informe['avisos'] = $this->avisos;
            return $informe;
        }

        $puesto = $this->completarMarcador($game, $partido, $lados);
        $informe['ok'] = true;
        $informe['escrito'] = (bool) $puesto;
        if ($puesto) {
            $informe['marcador'] = $partido->golesl . ':' . $partido->golesv;
            if ($partido->penalesl !== null && $partido->penalesv !== null) {
                $informe['tanda'] = $partido->penalesl . '-' . $partido->penalesv;
            }
        }
        $informe['avisos'] = $this->avisos;
        return $informe;
    }

    /**
     * Carga el marcador si el partido está SIN resultado.
     *
     * El detalle traía goles, tarjetas y cambios pero nunca tocaba
     * `partidos.golesl/golesv`: eso sólo lo hacía el fixture al crear el
     * partido. Si el partido lo cargaste vos (Excel) y bajás las incidencias,
     * el resultado tiene que venir con ellas.
     *
     * NUNCA pisa un resultado ya cargado. Y respeta la orientación: `$lados[0]`
     * es el local SEGÚN TM, que no siempre es el local de tu partido (finales
     * en cancha neutral, ver `orientar()`).
     */
    /**
     * ¿El partido ya se jugó, según el JSON de `/game/{id}`?
     *
     * OJO: ese JSON **NO trae `isFinished`** — esa clave es del fixture por
     * competencia. Por pedirla acá, `completarMarcador()` cortaba siempre y el
     * detalle nunca cargaba el resultado la primera vez (costó dos rondas).
     * Lo que sí trae es `baseDetails.isGameReport`: Transfermarkt arma el
     * informe del partido recién cuando terminó.
     *
     * `isWithinLiveTimeframe` marca los que están en curso: ahí el marcador es
     * parcial y no se toca.
     */
    private function jugado(array $game)
    {
        if (!empty($game['isFinished'])) return true;               // forma del fixture
        if (!empty($game['isWithinLiveTimeframe'])) return false;    // en curso
        if (empty($game['baseDetails']['isGameReport'])) return false;

        // Cinturón y tiradores: hay informe y la hora del partido ya pasó.
        $cuando = isset($game['baseDetails']['date']['dateTimeUTC'])
            ? strtotime((string) $game['baseDetails']['date']['dateTimeUTC']) : null;
        return !$cuando || $cuando < time();
    }

    /**
     * Completa la HORA del partido con la del JSON de `/game/{id}`.
     *
     * Por qué existe: el calendario en HTML de Transfermarkt (el camino para
     * las temporadas cerradas) no tiene columna de hora en las fases de grupos
     * o de liga —sí en las eliminatorias—, así que esos partidos entran a las
     * 00:00. Visto en la Europa League 2025/26: la fecha 8 de la fase liga
     * llegó entera a las 00:00 y las semifinales con su hora.
     *
     * Reglas, las mismas que la pantalla usa para la fecha:
     *  - sólo si el partido está a las 00:00:00 (una hora cargada no se pisa);
     *  - sólo si TM da el MISMO DÍA. El día nunca se toca acá: a los partidos
     *    postergados TM les deja la fecha original, y para eso está el aviso
     *    «La fecha no coincide» con su botón;
     *  - sólo si TM tiene la hora definida (`isTimeDefined`).
     *
     * `dateTimeUTC` viene en UTC; `date()` lo pasa al timezone de
     * config/app.php (hora argentina), como diaDesdeJson() del controlador.
     *
     * @param bool $escribir false = vista previa: sólo avisa lo que haría.
     */
    private function completarHora(array $game, Partido $partido, $escribir)
    {
        $actual = (string) $partido->dia;
        if (strlen($actual) < 10) return false;
        if (strlen($actual) >= 19 && substr($actual, 11, 8) !== '00:00:00') return false;

        $fecha = isset($game['baseDetails']['date']) && is_array($game['baseDetails']['date'])
            ? $game['baseDetails']['date'] : [];
        if (empty($fecha['isTimeDefined']) || empty($fecha['dateTimeUTC'])) return false;

        $ts = strtotime((string) $fecha['dateTimeUTC']);
        if (!$ts) return false;

        $tm = date('Y-m-d H:i:s', $ts);
        if (substr($tm, 0, 10) !== substr($actual, 0, 10)) return false;
        if (substr($tm, 11, 8) === '00:00:00') return false;

        if (!$escribir) {
            $this->aviso('Al guardar le completo la hora: ' . substr($tm, 11, 5)
                . ' (hoy está a las 00:00; Transfermarkt la da para el mismo día).');
            return false;
        }

        DB::table('partidos')->where('id', $partido->id)->update(['dia' => $tm]);
        $partido->dia = $tm;
        $partido->syncOriginalAttribute('dia');
        $this->aviso('Le completé la hora: ' . substr($tm, 11, 5) . ' (estaba a las 00:00).');
        return true;
    }

    private function completarMarcador(array $game, Partido $partido, array $lados)
    {
        if ($partido->golesl !== null && $partido->golesv !== null) return false;

        $sc = isset($game['score']) && is_array($game['score']) ? $game['score'] : [];
        if (!isset($sc['home']) || !isset($sc['away'])) return false;
        if (!$this->jugado($game)) return false;   // sin jugar o en curso: no hay marcador

        $golesTmLocal = (int) $sc['home'];
        $golesTmVisit = (int) $sc['away'];

        // OJO CON LOS PENALES: si el partido se definio por tanda, el `score`
        // de TM no es el marcador de los 90' sino 90' + penales convertidos
        // (1:1 con tanda 4:2 lo publica como 5:3). Se separan los penales o no
        // se carga nada: un 5:3 en `golesl/golesv` es un partido que no existio.
        // Vuelta de una llave: el `score` no es el marcador de este partido
        // (comprobado con O'Higgins-Boca 4891294: 1:0 y tanda 3-4, TM publica
        // 3:4). No hay como separarlo, asi que no se carga nada.
        if (isset($sc['firstLegScore'])) {
            $this->aviso('Es la vuelta de una llave: no le cargue el marcador, porque el numero de TM '
                . 'no es el resultado de estos 90 minutos.');
            return false;
        }

        $penTmLocal = null; $penTmVisit = null;
        if (isset($sc['additionType']) && $sc['additionType'] === 'after_shootout') {
            $penTmLocal = $this->penalesConvertidos($game, 'homeClub');
            $penTmVisit = $this->penalesConvertidos($game, 'awayClub');
            if ($penTmLocal === null || $penTmVisit === null) {
                $this->aviso('El partido se definio por penales y el JSON no trae la tanda: no le '
                    . 'cargue el marcador, porque el de TM viene con los penales sumados.');
                return false;
            }
            $golesTmLocal -= $penTmLocal;
            $golesTmVisit -= $penTmVisit;

            // Control cruzado: a una tanda (que no sea la vuelta de una llave,
            // descartada arriba) se llega empatado. Si la resta no da un empate
            // limpio, algo de la tanda se leyó mal y no se carga nada.
            if ($golesTmLocal < 0 || $golesTmVisit < 0 || $golesTmLocal !== $golesTmVisit) {
                $this->aviso('El partido se definio por penales pero al restar la tanda ('
                    . $penTmLocal . '-' . $penTmVisit . ') del ' . (int) $sc['home'] . ':' . (int) $sc['away']
                    . ' de TM no queda un empate: no le cargue el marcador.');
                return false;
            }
        }

        // $lados[0] es el equipo que TM pone de local.
        $equipoTmLocal = (int) $lados[0]['equipo_id'];

        if ($equipoTmLocal === (int) $partido->equipol_id) {
            $gl = $golesTmLocal; $gv = $golesTmVisit;
            $pl = $penTmLocal;   $pv = $penTmVisit;
        } elseif ($equipoTmLocal === (int) $partido->equipov_id) {
            $gl = $golesTmVisit; $gv = $golesTmLocal;
            $pl = $penTmVisit;   $pv = $penTmLocal;
        } else {
            return false;
        }

        $datos = ['golesl' => $gl, 'golesv' => $gv];
        if ($pl !== null && $pv !== null) { $datos['penalesl'] = $pl; $datos['penalesv'] = $pv; }

        $partido->forceFill($datos)->save();
        $this->aviso('El partido estaba sin resultado: le cargue ' . $gl . ':' . $gv
            . ($pl !== null ? ' y la tanda ' . $pl . '-' . $pv : '') . ' segun Transfermarkt.');
        return true;
    }

    /**
     * Penales convertidos por un lado en la tanda. Devuelve **null** si el JSON
     * no trae la tanda (el listado del fixture no la trae), que no es lo mismo
     * que cero: null significa "no se puede separar la tanda".
     *
     * Dos formas, igual que el resto de las acciones:
     *  · anidada: `homeClub.actions.shootout`, con `action: "Scored"`;
     *  · plana (`data.actions`, ver accionesPlanasDelLado()): `type: "SHOOTOUT"`
     *    con `clubId`, sin textos. Confirmado con Sunderland–Huddersfield, EFL
     *    Cup 2025/26 (gameId 4709790, 1:1 y tanda 5-6, TM publica 6:7):
     *    actionId 601 = convertido, 603 = errado (el `score` acumulado de cada
     *    fila sólo sube en los 601). Un actionId que no sea ninguno de los dos
     *    no se adivina: null, y el marcador queda sin cargar.
     */
    private function penalesConvertidos(array $game, $lado)
    {
        if (isset($game[$lado]['actions']['shootout'])
            && is_array($game[$lado]['actions']['shootout'])) {
            $n = 0;
            foreach ($game[$lado]['actions']['shootout'] as $t) {
                if (isset($t['action']) && $t['action'] === 'Scored') $n++;
            }
            return $n;
        }

        if (!isset($game['actions']) || !is_array($game['actions'])) return null;
        $club = $this->valor(isset($game[$lado]) ? $game[$lado] : [], ['id', 'clubId']);
        if ($club === null) return null;

        $hayTanda = false;
        $n = 0;
        foreach ($game['actions'] as $a) {
            if (!is_array($a)) continue;
            $tipo = strtoupper(trim((string) (isset($a['type']) ? $a['type'] : '')));
            if ($tipo !== 'SHOOTOUT') continue;
            $hayTanda = true;   // de cualquiera de los dos: un lado puede no convertir ninguno
            if (!isset($a['clubId']) || (string) $a['clubId'] !== (string) $club) continue;

            $cod = (int) $this->valor($a, ['actionId']);
            if ($cod === 601) {
                $n++;
            } elseif ($cod !== 603) {
                $this->aviso('Penal de la tanda con un código que no conozco (' . $cod . '): no separo '
                    . 'la tanda del marcador. ' . $this->resumenCrudo($a));
                return null;
            }
        }
        return $hayTanda ? $n : null;
    }

    private function orientar(array $game, Partido $partido, $escribir = false)
    {
        $mapaEq = $this->mapaEquipos();

        $tmLocal = $this->valor(isset($game['homeClub']) ? $game['homeClub'] : [], ['id', 'clubId']);
        $tmVisit = $this->valor(isset($game['awayClub']) ? $game['awayClub'] : [], ['id', 'clubId']);

        $idLocal = ($tmLocal !== null && isset($mapaEq[(string) $tmLocal])) ? $mapaEq[(string) $tmLocal] : null;
        $idVisit = ($tmVisit !== null && isset($mapaEq[(string) $tmVisit])) ? $mapaEq[(string) $tmVisit] : null;

        // 1er rescate: la fila de staging ya sabe a qué equipo corresponde cada
        // club de este partido, aunque el mapeo nunca haya llegado a equipo_tm
        // (el importador de partidos también resuelve por nombre).
        //
        // Pero la fila de staging pudo salir de un apareo por NOMBRE, y entonces
        // no confirma nada: si el equipo ya está atado a otro club de TM, es un
        // homónimo y no se usa ni se aprende (así entró 28218 → #3 el 06/11).
        if (!$idLocal && $tmLocal !== null && isset($this->mapaStaging[(string) $tmLocal])) {
            $cand = (int) $this->mapaStaging[(string) $tmLocal];
            if ($this->equipoTieneOtroClub($cand, $tmLocal)) {
                $this->avisoHomonimo($tmLocal, $cand);
            } else {
                $idLocal = $cand;
                $this->aprenderClub($tmLocal, $idLocal, 'staging', $escribir);
            }
        }
        if (!$idVisit && $tmVisit !== null && isset($this->mapaStaging[(string) $tmVisit])) {
            $cand = (int) $this->mapaStaging[(string) $tmVisit];
            if ($this->equipoTieneOtroClub($cand, $tmVisit)) {
                $this->avisoHomonimo($tmVisit, $cand);
            } else {
                $idVisit = $cand;
                $this->aprenderClub($tmVisit, $idVisit, 'staging', $escribir);
            }
        }

        // 2do rescate: si un lado quedó resuelto y coincide con uno de los dos
        // equipos del partido, el otro lado es necesariamente el que sobra.
        //
        // OJO: «necesariamente» sólo si el gameId ya es de este partido. Con un
        // gameId a prueba la deducción es circular y hace aparear cualquier otro
        // partido del mismo club (ver `$inferirClubes` y el caso #4652), así que
        // quien lo está probando la apaga con `inferir_clubes => false` y el
        // apareo tiene que salir de `equipo_tm` o del staging.
        $pl0 = (int) $partido->equipol_id;
        $pv0 = (int) $partido->equipov_id;
        if (!$this->inferirClubes && (!$idLocal || !$idVisit)) {
            $this->aviso('No deduzco a qué equipo tuyo corresponde el club de Transfermarkt que falta: '
                . 'este gameId todavía no está confirmado como de este partido, y deducirlo haría aparear '
                . 'cualquier otro partido del mismo club. Atá el club en equipo_tm y volvé a probar.');
        } elseif ($idLocal && !$idVisit && ($idLocal === $pl0 || $idLocal === $pv0) && $tmVisit !== null
            && !$this->equipoTieneOtroClub(($idLocal === $pl0) ? $pv0 : $pl0, $tmVisit)) {
            $idVisit = ($idLocal === $pl0) ? $pv0 : $pl0;
            $this->aprenderClub($tmVisit, $idVisit, 'inferido', $escribir);
            $this->aviso('Deduje que el club de Transfermarkt #' . $tmVisit . ' es '
                . $this->nombreEquipo($idVisit) . ' (era el único que quedaba en el partido).');
        } elseif ($idVisit && !$idLocal && ($idVisit === $pl0 || $idVisit === $pv0) && $tmLocal !== null
            && !$this->equipoTieneOtroClub(($idVisit === $pl0) ? $pv0 : $pl0, $tmLocal)) {
            $idLocal = ($idVisit === $pl0) ? $pv0 : $pl0;
            $this->aprenderClub($tmLocal, $idLocal, 'inferido', $escribir);
            $this->aviso('Deduje que el club de Transfermarkt #' . $tmLocal . ' es '
                . $this->nombreEquipo($idLocal) . ' (era el único que quedaba en el partido).');
        }

        if (!$idLocal || !$idVisit) {
            $this->aviso('Club de Transfermarkt sin mapear en equipo_tm: '
                . ($idLocal ? '' : 'local #' . $tmLocal . ' ') . ($idVisit ? '' : 'visitante #' . $tmVisit)
                . '. Atalo desde la carga de partidos (el sondeo del DT aprende los mapeos) '
                . 'o insertá la fila a mano en equipo_tm.');
            return null;
        }

        $pl = (int) $partido->equipol_id;
        $pv = (int) $partido->equipov_id;

        if ($idLocal === $pl && $idVisit === $pv) {
            return [
                ['clave' => 'homeClub', 'equipo_id' => $pl, 'equipo_nombre' => $this->nombreEquipo($pl)],
                ['clave' => 'awayClub', 'equipo_id' => $pv, 'equipo_nombre' => $this->nombreEquipo($pv)],
            ];
        }
        if ($idLocal === $pv && $idVisit === $pl) {
            // El partido está cargado con la localía al revés que Transfermarkt
            // (pasa con las finales en cancha neutral). Igual sirve: lo que
            // importa es a qué equipo va cada jugador.
            $this->aviso('Ojo: en la base el local es ' . $this->nombreEquipo($pl)
                . ' y en Transfermarkt es ' . $this->nombreEquipo($pv) . '. Uso el mapeo por club, no por localía.');
            return [
                ['clave' => 'homeClub', 'equipo_id' => $pv, 'equipo_nombre' => $this->nombreEquipo($pv)],
                ['clave' => 'awayClub', 'equipo_id' => $pl, 'equipo_nombre' => $this->nombreEquipo($pl)],
            ];
        }

        $this->aviso('Los clubes no coinciden. Base: #' . $pl . ' vs #' . $pv
            . ' · Transfermarkt: #' . $idLocal . ' vs #' . $idVisit
            . '. Puede ser un gameId equivocado o un mapeo de equipo_tm mal aprendido.');
        return null;
    }

    // ═══════════════════════════ EXTRACCIÓN ═══════════════════════════

    /** Titulares y suplentes de un lado, ya con dorsal, tipo y orden. */
    private function jugadoresDelLado(array $game, $clave)
    {
        $out = [];
        $lineup = isset($game[$clave]['lineup']) && is_array($game[$clave]['lineup']) ? $game[$clave]['lineup'] : [];

        foreach ([['players', 'Titular'], ['substitutes', 'Suplente']] as $par) {
            list($rama, $tipo) = $par;
            if (!isset($lineup[$rama]) || !is_array($lineup[$rama])) continue;
            $orden = 0;
            foreach ($lineup[$rama] as $p) {
                if (!is_array($p)) continue;
                $orden++;
                // OJO: Transfermarkt manda `0` cuando NO sabe el dorsal (pasa
                // seguido en el ascenso brasileño). Un 0 no es un dorsal: si se
                // lo toma como bueno, el primero de la lista se queda con el 0 y
                // todos los demás chocan contra él y caen en "repetido".
                $dorsal = $this->valor($p, self::$kDorsal);
                $out[] = [
                    'tm_id'  => $this->valor($p, self::$kJugador),
                    'dorsal' => ($dorsal === null || $dorsal === '' || (int) $dorsal === 0) ? null : (int) $dorsal,
                    'tipo'   => $tipo,
                    'orden'  => $orden,
                    'crudo'  => $p,
                ];
            }
        }
        return $out;
    }

    /**
     * Goles, tarjetas, cambios y penales fallados de un lado, normalizados a
     * una lista plana.
     *
     * `missedPenalties` está en el bloque del club que PATEÓ: `activePlayerId`
     * es el pateador y `passivePlayerId` el arquero del otro equipo. La rama
     * sólo aparece cuando hubo alguno, por eso el `awayClub` de un partido sin
     * penales fallados no la trae.
     */
    /**
     * La OTRA forma del JSON de /game/{id}: sin `homeClub.actions`, con una
     * lista plana `actions` en la raíz. Aparece en partidos viejos (confirmado
     * con Liverpool–Stoke del 17/08/2013, gameId 2350359, 29-sep-2026):
     *
     *   {"actionId":201,"actionReasonId":202,"minute":37,"addedTime":0,
     *    "type":"GOAL","clubId":"31","activePlayerId":"47082","passivePlayerId":"72047",
     *    "score":{"home":1,"away":0}}
     *
     * No trae `action` ni `reason` en texto: el tipo sale del `actionId`
     * (tipoGol / tipoTarjeta ya caen ahí) y el motivo del penal del
     * `actionReasonId`. Hay filas `PLACEHOLDER` (el 0', el 45', el 90') que no
     * son nada.
     *
     * Hasta este arreglo `accionesDelLado()` sólo miraba `homeClub.actions` y en
     * estos partidos devolvía vacío: la vista previa mostraba la alineación
     * completa y «Goles: Nada», y el control «Goles · No coinciden con el
     * resultado» se llenaba de partidos que en TM sí tienen los goles.
     *
     * Se reparte por `clubId` y se reagrupa con las mismas ramas que la forma
     * vieja, así el resto del servicio no se entera de la diferencia.
     */
    private function accionesPlanasDelLado(array $game, $clave)
    {
        $acc = [];
        if (!isset($game['actions']) || !is_array($game['actions'])) return $acc;

        $club = $this->valor(isset($game[$clave]) ? $game[$clave] : [], ['id', 'clubId']);
        if ($club === null) return $acc;

        $ramas = ['GOAL' => 'goals', 'CARD' => 'cards', 'SUBSTITUTE' => 'substitutes',
                  'MISSED_PENALTY' => 'missedPenalties'];

        foreach ($game['actions'] as $a) {
            if (!is_array($a)) continue;
            $tipo = strtoupper(trim((string) (isset($a['type']) ? $a['type'] : '')));
            if ($tipo === 'PLACEHOLDER') continue;
            // Sanción al DT (actionId 701; Liverpool–Defensor 18/10/2023,
            // coachId en vez de jugador). `tarjetas` es sólo de jugadores y no
            // hay dónde guardarla, así que se saltea sin avisar.
            if ($tipo === 'COACH_SANCTION') continue;
            // La tanda de penales NO va a `penals` (decisión de Piña, 31/08):
            // sólo la lee penalesConvertidos() para separar el marcador.
            if ($tipo === 'SHOOTOUT') continue;
            if (!isset($a['clubId']) || (string) $a['clubId'] !== (string) $club) continue;

            if (isset($ramas[$tipo])) {
                $rama = $ramas[$tipo];
            } elseif ($tipo !== '') {
                // Un `type` que no conocemos (p. ej. la tanda de penales, que
                // NO va a `penals`) se avisa y se saltea: adivinarlo por el
                // actionId podría meter la tanda como penales del partido.
                $this->aviso('Acción de TM de tipo «' . $tipo . '» que no reconozco (la salteo): ' . $this->resumenCrudo($a));
                continue;
            } else {
                // Sin `type`, el rango del actionId: 2xx gol, 3xx tarjeta,
                // 400 cambio, 5xx penal fallado. Lo que no entra en ninguno se
                // avisa en vez de perderse callado.
                $cod = (int) $this->valor($a, ['actionId']);
                if ($cod >= 200 && $cod < 300)      $rama = 'goals';
                elseif ($cod >= 300 && $cod < 400)  $rama = 'cards';
                elseif ($cod === 400)               $rama = 'substitutes';
                elseif ($cod >= 500 && $cod < 600)  $rama = 'missedPenalties';
                else {
                    $this->aviso('Acción de TM que no reconozco (la salteo): ' . $this->resumenCrudo($a));
                    continue;
                }
            }
            $acc[$rama][] = $a;
        }
        return $acc;
    }

    private function accionesDelLado(array $game, $clave)
    {
        $out = [];
        $acc = isset($game[$clave]['actions']) && is_array($game[$clave]['actions']) ? $game[$clave]['actions'] : null;
        if ($acc === null) $acc = $this->accionesPlanasDelLado($game, $clave);

        foreach (['goals' => 'gol', 'cards' => 'tarjeta', 'substitutes' => 'cambio',
                  'missedPenalties' => 'penal'] as $rama => $clase) {
            if (!isset($acc[$rama]) || !is_array($acc[$rama])) continue;
            foreach ($acc[$rama] as $a) {
                if (!is_array($a)) continue;
                $minuto = $this->valor($a, self::$kMinuto);
                $minuto = ($minuto === null || $minuto === '') ? null : (int) $minuto;

                // El descuento va APARTE del minuto del reloj: el 90+6 se guarda
                // como minuto 90 + adicionado 6.
                //
                // Hasta el 05/09/2026 `addedTime` ni se leía —la clave estaba
                // declarada en $kAgregado y nadie la usaba—, así que el 90+6 y el
                // 90+9 entraban los dos como minuto 90: dos goles distintos del
                // mismo jugador quedaban indistinguibles de una carga duplicada, y
                // el control «Goles repetidos» los marcaba como tal.
                //
                // `normalizar()` acomoda lo que manda TM al criterio de la base:
                // descuento 0 → NULL, y un descuento colgado de un minuto que no
                // cierra ningún período se suma. Ver App\Services\MinutoHelper.
                $adicionado = $this->valor($a, self::$kAgregado);
                $adicionado = ($adicionado === null || $adicionado === '') ? null : (int) $adicionado;
                $norm       = MinutoHelper::normalizar($minuto, $adicionado);
                $minuto     = $norm['minuto'];
                $adicionado = $norm['adicionado'];

                $activo  = $this->valor($a, self::$kJugador);
                $pasivo  = $this->valor($a, self::$kOtro);

                if ($clase === 'cambio') {
                    if ($activo === null && $pasivo === null) {
                        $this->aviso('Cambio sin ids de jugador: ' . $this->resumenCrudo($a));
                        continue;
                    }
                    $out[] = ['clase' => 'cambio', 'minuto' => $minuto, 'adicionado' => $adicionado,
                              'ids' => [$activo, $pasivo], 'crudo' => $a];
                } elseif ($clase === 'penal') {
                    // Los dos ids importan: el pateador y el arquero. El arquero
                    // puede faltar (una pelota afuera no la ataja nadie).
                    if ($activo === null) {
                        $this->aviso('Penal fallado sin id del pateador: ' . $this->resumenCrudo($a));
                        continue;
                    }
                    $out[] = ['clase' => 'penal', 'minuto' => $minuto, 'adicionado' => $adicionado,
                              'ids' => [$activo, $pasivo], 'crudo' => $a];
                } else {
                    if ($activo === null) {
                        $this->aviso(ucfirst($clase) . ' sin id de jugador: ' . $this->resumenCrudo($a));
                        continue;
                    }
                    $out[] = ['clase' => $clase, 'minuto' => $minuto, 'adicionado' => $adicionado,
                              'ids' => [$activo], 'crudo' => $a];
                }
            }
        }

        // Orden cronológico. Es IMPRESCINDIBLE para los cambios: para saber si un
        // suplente sale, primero hay que haber visto que entró. Los sin minuto van
        // al final. usort no es estable antes de PHP 8, así que desempatamos por
        // la posición original para no barajar acciones del mismo minuto.
        $i = 0;
        foreach ($out as &$o) { $o['_i'] = $i++; }
        unset($o);
        usort($out, function ($x, $y) {
            // El orden mira minuto Y descuento: el 90 va antes del 90+6, y el
            // 90+6 antes del 90+9. Comparar sólo el minuto del reloj dejaba a
            // todo el descuento empatado en 90 y el desempate quedaba en el
            // orden en que TM los mandó.
            $mx = MinutoHelper::orden($x['minuto'], isset($x['adicionado']) ? $x['adicionado'] : null);
            $my = MinutoHelper::orden($y['minuto'], isset($y['adicionado']) ? $y['adicionado'] : null);
            if ($mx !== $my) return $mx < $my ? -1 : 1;
            return $x['_i'] < $y['_i'] ? -1 : ($x['_i'] > $y['_i'] ? 1 : 0);
        });
        return $out;
    }

    /**
     * Quién entra y quién sale en un cambio.
     *
     * Transfermarkt da `activePlayerId` y `passivePlayerId` sin decir cuál es
     * cuál, así que no nos fiamos del orden: lo resolvemos con la alineación.
     *
     * OJO: "el del banco entra" NO alcanza. Un suplente que entró a los 60 puede
     * salir a los 80, y en ese cambio los DOS son del banco. Por eso llevamos
     * cuenta de quién ya entró y quién ya salió, y por eso las acciones se
     * recorren en orden cronológico (ver el sort en accionesDelLado): sin ese
     * orden, al llegar al cambio de los 80 todavía no sabríamos que el que sale
     * había entrado a los 60.
     *
     * Prioridad:
     *   1. uno del banco y el otro titular  -> caso normal
     *   2. los dos del banco  -> sale el que ya había entrado
     *   2 bis. uno en cancha y el otro no -> sale el de la cancha
     *   3. uno de los dos ya salió de la cancha -> el otro es el que entra
     *   4. nada de lo anterior -> activo=entra, marcado como dudoso
     */
    private function direccionCambio(array $ids, array $banco, array $titulares, array $yaEntraron, array $yaSalieron = [])
    {
        $a = $ids[0] === null ? null : (string) $ids[0];
        $b = (!isset($ids[1]) || $ids[1] === null) ? null : (string) $ids[1];

        // Un solo jugador informado: el banco decide si entró o salió, pero si
        // ya lo habíamos visto entrar, entonces este cambio es su salida.
        if ($a === null || $b === null) {
            $uno = $a !== null ? $a : $b;
            if ($uno === null) return ['entra' => null, 'sale' => null, 'como' => 'sin datos', 'dudoso' => true];
            if (isset($yaEntraron[$uno])) return ['entra' => null, 'sale' => $uno, 'como' => 'ya había entrado', 'dudoso' => false];
            if (isset($banco[$uno]))      return ['entra' => $uno, 'sale' => null, 'como' => 'estaba en el banco', 'dudoso' => false];
            if (isset($titulares[$uno]))  return ['entra' => null, 'sale' => $uno, 'como' => 'era titular', 'dudoso' => false];
            return ['entra' => $uno, 'sale' => null, 'como' => 'un solo jugador, sin alineación', 'dudoso' => true];
        }

        $aBanco = isset($banco[$a]); $bBanco = isset($banco[$b]);
        $aTit   = isset($titulares[$a]); $bTit = isset($titulares[$b]);

        // 1) El caso normal: uno esperaba en el banco, el otro estaba jugando
        // desde el arranque. Pero si el "del banco" ya entró antes, no puede
        // volver a entrar: entonces el que entra es el otro.
        if ($aBanco && $bTit && !isset($yaEntraron[$a])) return ['entra' => $a, 'sale' => $b, 'como' => 'banco/titular', 'dudoso' => false];
        if ($bBanco && $aTit && !isset($yaEntraron[$b])) return ['entra' => $b, 'sale' => $a, 'como' => 'banco/titular', 'dudoso' => false];

        // 2) Los dos salieron del banco: el reemplazado es el que ya había entrado.
        if ($aBanco && $bBanco) {
            if (isset($yaEntraron[$a]) && !isset($yaEntraron[$b])) return ['entra' => $b, 'sale' => $a, 'como' => 'los dos del banco: A ya había entrado', 'dudoso' => false];
            if (isset($yaEntraron[$b]) && !isset($yaEntraron[$a])) return ['entra' => $a, 'sale' => $b, 'como' => 'los dos del banco: B ya había entrado', 'dudoso' => false];
        }

        // 2 bis) Uno está en cancha y el otro no: sale el que está en cancha.
        // Es el caso de un jugador que entra y NO figura en la alineación de
        // TM (pasa: Hákon Atli Hallfredsson entra a los 82 en FH – Alemannia
        // Aachen 2004, pero el banco de TM trae a Emil Hallfredsson, otro id).
        // Antes caía en la regla 4, "entra el primero", y si el primero era el
        // titular quedaba al revés: el titular "entraba" y el desconocido
        // "salía".
        $enCancha = function ($x) use ($titulares, $yaEntraron, $yaSalieron) {
            return (isset($titulares[$x]) || isset($yaEntraron[$x])) && !isset($yaSalieron[$x]);
        };
        $aCancha = $enCancha($a); $bCancha = $enCancha($b);
        if ($aCancha !== $bCancha) {
            $sale  = $aCancha ? $a : $b;
            $entra = $aCancha ? $b : $a;
            $fuera = !isset($banco[$entra]) && !isset($titulares[$entra]);
            if ($fuera) {
                $this->aviso('Cambio entre TM ' . $a . ' y TM ' . $b . ': entra el jugador TM ' . $entra
                    . ', que no figura en la alineación de TM. Lo agrego como suplente — revisá que no sea '
                    . 'otro del banco con el nombre parecido.');
            }
            return ['entra' => $entra, 'sale' => $sale, 'como' => $fuera ? 'entra uno fuera de la alineación' : 'uno estaba en cancha', 'dudoso' => $fuera];
        }

        // 3) Si uno ya salió de la cancha, no puede ser el que sale de nuevo.
        if (isset($yaSalieron[$a]) && !isset($yaSalieron[$b])) return ['entra' => $a, 'sale' => $b, 'como' => 'el otro ya había salido', 'dudoso' => true];
        if (isset($yaSalieron[$b]) && !isset($yaSalieron[$a])) return ['entra' => $b, 'sale' => $a, 'como' => 'el otro ya había salido', 'dudoso' => true];

        // 4) Sin nada en qué apoyarse.
        $this->aviso('Cambio entre TM ' . $a . ' y TM ' . $b . ': no pude deducir quién entra y quién sale '
            . '(ninguno de los dos aparece en la alineación de ese equipo). Asumo que entra el primero — revisalo.');
        return ['entra' => $a, 'sale' => $b, 'como' => 'sin alineación', 'dudoso' => true];
    }

    /**
     * Transfermarkt describe el gol en texto libre. Mapeamos lo que reconocemos
     * y el resto cae en 'Jugada', pero queda marcado como dudoso para que se
     * vea en pantalla y podamos ampliar esta tabla.
     */
    private function tipoGol(array $a)
    {
        $txt = mb_strtolower($this->juntarTexto($a, self::$kDescGol));

        // "Not reported" quiere decir que Transfermarkt no aclaró cómo fue el gol.
        // No es un caso a corregir: va como Jugada y listo.
        if ($txt === '' || mb_strpos($txt, 'not reported') !== false || mb_strpos($txt, 'nicht') !== false) {
            $cod = (int) $this->valor($a, ['actionId', 'typeId']);
            if ($cod && isset(self::$accionGol[$cod])) {
                return ['tipo' => self::$accionGol[$cod], 'fuente' => 'sin detallar (actionId ' . $cod . ')', 'dudoso' => false];
            }
            // Un código que no está en la tabla se marca dudoso: en la forma plana
            // (sin texto) es la única pista, y así se ve en pantalla para sumarlo.
            if ($cod) {
                return ['tipo' => self::GOL_JUGADA, 'fuente' => 'actionId ' . $cod . ' desconocido', 'dudoso' => true];
            }
            return ['tipo' => self::GOL_JUGADA, 'fuente' => 'sin detallar', 'dudoso' => false];
        }

        // ANTES que nada, el rebote. "Penalty rebound" contiene "penalty", así
        // que cualquier regla que busque «penal» se lo lleva puesto — y un gol
        // de rebote NO es un gol de penal: el penal lo atajaron o pegó en el
        // palo y la jugada siguió. Pasó con M. Fernández en Sarmiento (Junín) –
        // Independiente Rivadavia del 03/08/2026 (partido #24548), que quedó
        // cargado como Penal. El scraper de estadísticas manuales ya lo tenía
        // bien ('Rebote de penalti' => 'jugada' en ScraperController); acá
        // faltaba.
        $rebotes = ['rebound', 'rebote', 'nachschuss', 'abpraller', 'abstauber'];
        foreach ($rebotes as $aguja) {
            if (mb_strpos($txt, $aguja) !== false) {
                return ['tipo' => self::GOL_JUGADA, 'fuente' => $txt, 'dudoso' => false];
            }
        }

        // El orden importa: se corta en la primera que matchea. El gol en
        // contra manda sobre todo lo demás (un olimpico en contra sigue siendo
        // en contra), y el olímpico va antes que el tiro libre y que la cabeza
        // porque un córner directo también es una pelota parada.
        //
        // Ojo con 'corner' a secas: en `reason` (la asistencia) aparece en
        // cualquier gol que venga de un córner. Acá leemos sólo `action`, pero
        // igual pedimos que diga DIRECTO, no vaya a ser cosa.
        $reglas = [
            self::GOL_ENCONTRA  => ['own goal', 'own-goal', 'owngoal', 'eigentor', 'en propia', 'propia meta', 'autogol'],
            self::GOL_PENAL     => ['penalty', 'penal', 'elfmeter', 'spot kick', 'pen.'],
            self::GOL_OLIMPICO  => ['direct corner', 'corner directo', 'córner directo', 'saque de esquina',
                                    'olimpico', 'olímpico', 'eckball', 'direkter eckstoss'],
            self::GOL_TIROLIBRE => ['free kick', 'free-kick', 'freekick', 'freistoss', 'freistoß', 'tiro libre', 'direct free'],
            self::GOL_CABEZA    => ['header', 'head', 'kopfball', 'cabeza', 'de cabeza'],
        ];
        foreach ($reglas as $tipo => $agujas) {
            foreach ($agujas as $aguja) {
                if (mb_strpos($txt, $aguja) !== false) {
                    return ['tipo' => $tipo, 'fuente' => $txt, 'dudoso' => false];
                }
            }
        }

        // Descripciones de jugada normal que sí conocemos: no las marcamos dudosas.
        $jugada = ['right-footed shot', 'left-footed shot', 'shot', 'tap-in', 'solo run', 'counter',
            'rechter', 'linker', 'schuss', 'remate', 'derecha', 'izquierda', 'contragolpe', 'combination'];
        foreach ($jugada as $aguja) {
            if (mb_strpos($txt, $aguja) !== false) {
                return ['tipo' => self::GOL_JUGADA, 'fuente' => $txt, 'dudoso' => false];
            }
        }

        // Último recurso: el código numérico de la acción.
        $cod = (int) $this->valor($a, ['actionId', 'typeId']);
        if ($cod && isset(self::$accionGol[$cod])) {
            return ['tipo' => self::$accionGol[$cod], 'fuente' => $txt . ' (actionId ' . $cod . ')', 'dudoso' => false];
        }

        return ['tipo' => self::GOL_JUGADA, 'fuente' => $txt . ($cod ? ' (actionId ' . $cod . ')' : ''), 'dudoso' => true];
    }

    /** Amarilla / Doble Amarilla / Roja. Si no la reconozco, no la cargo. */
    /**
     * Las filas de `penals` de los penales que NO fueron gol.
     *
     * Los convertidos no pasan por acá: vienen como un gol de tipo Penal y su
     * fila —el arquero con «Convirtieron»— la crea `ControlPenales`, que es
     * quien sabe deducir el arquero. Acá TM nos dice quién fue: el pateador en
     * `activePlayerId` y el arquero en `passivePlayerId`.
     *
     * Una fila por protagonista, como se cargan a mano:
     *   · la tiró afuera → pateador «Errado»
     *   · se la atajaron → pateador «Atajado» + arquero «Atajó»
     */
    private function planPenales(array $game, Partido $partido, array $lados, array $mapa)
    {
        $filas = [];

        foreach ($lados as $i => $lado) {
            // El arquero es del otro equipo: `missedPenalties` está en el bloque
            // del club que pateó.
            $otroNombre = $lados[$i === 0 ? 1 : 0]['equipo_nombre'];

            foreach ($this->accionesDelLado($game, $lado['clave']) as $accion) {
                if ($accion['clase'] !== 'penal') continue;

                $pateadorTm = $accion['ids'][0];
                $arqueroTm  = isset($accion['ids'][1]) ? $accion['ids'][1] : null;

                $pateadorId = isset($mapa[(string) $pateadorTm]) ? $mapa[(string) $pateadorTm] : null;
                if (!$pateadorId) {
                    $this->aviso('Penal fallado de un jugador sin resolver (TM ' . $pateadorTm . ').');
                    continue;
                }

                $motivo = $this->motivoPenal($accion['crudo']);
                if ($motivo['dudoso']) {
                    $this->aviso('Penal del minuto ' . MinutoHelper::texto($accion['minuto'], $accion['adicionado']) . ': no reconozco «'
                        . $motivo['fuente'] . '». Lo cargo como Errado; si el arquero lo atajó, '
                        . 'corregilo a mano y avisá para sumar esa palabra al importador.');
                }

                // El pateador siempre lleva fila: Errado si la tiró afuera,
                // Atajado si el arquero la contuvo.
                $filas[] = [
                    'partido_id' => $partido->id,
                    'jugador_id' => $pateadorId,
                    'minuto'     => $accion['minuto'],
                    'adicionado' => $accion['adicionado'],
                    'tipo'       => $motivo['atajado'] ? self::PEN_ATAJADO : self::PEN_ERRADO,
                    '_nombre'    => $this->nombreJugador($pateadorId),
                    '_equipo'    => $lado['equipo_nombre'],
                    '_fuente'    => $motivo['fuente'],
                    '_dudoso'    => $motivo['dudoso'],
                ] + $this->marcaRevisar($motivo['dudoso']);

                // Y el arquero sólo cuando lo atajó: esa es SU acción. Si la
                // tiró afuera, el arquero no hizo nada y no lleva fila.
                if (!$motivo['atajado']) continue;

                $arqueroId = ($arqueroTm !== null && isset($mapa[(string) $arqueroTm]))
                    ? $mapa[(string) $arqueroTm] : null;
                if (!$arqueroId) {
                    $this->aviso('Penal atajado en el minuto ' . MinutoHelper::texto($accion['minuto'], $accion['adicionado']) . ': Transfermarkt no '
                        . 'dice qué arquero lo atajó (o no lo pude resolver), así que cargo sólo el '
                        . '«Atajado» del pateador. El «Atajó» del arquero ponelo a mano.');
                    continue;
                }

                $filas[] = [
                    'partido_id' => $partido->id,
                    'jugador_id' => $arqueroId,
                    'minuto'     => $accion['minuto'],
                    'adicionado' => $accion['adicionado'],
                    'tipo'       => self::PEN_ATAJO,
                    '_nombre'    => $this->nombreJugador($arqueroId),
                    '_equipo'    => $otroNombre,
                    '_fuente'    => $motivo['fuente'],
                    '_dudoso'    => false,
                ] + $this->marcaRevisar(false);
            }
        }

        return $filas;
    }

    /**
     * Las dos columnas de control de un penal fallado (ver la migración
     * 2026_11_29_120000_add_revisar_a_penals). `revisar` = 1 cuando TM no dijo
     * si fue atajado o afuera: el penal entra como «Errado» pero queda en el
     * control «Penales sin confirmar» en vez de perderse con el aviso.
     */
    private function marcaRevisar($dudoso)
    {
        if (!Penal::tieneRevisar()) return [];
        return ['revisar' => $dudoso ? 1 : 0, 'tm_verificado_at' => now()];
    }

    /**
     * ¿El penal fallado se lo atajaron o lo tiró afuera?
     *
     * La diferencia importa porque cambia cuántas filas se cargan: un penal
     * atajado tiene dos protagonistas (el que pateó y el que atajó) y uno
     * tirado afuera tiene uno solo.
     *
     * Acá se mira `reason`, no `action`: en `missedPenalties` el `action` viene
     * "Not reported" y el dato real está en `reason` ("Saved", reasonId 501,
     * confirmado con Independiente Rivadavia–Racing, gameId 4889704).
     */
    private function motivoPenal(array $a)
    {
        $txt = mb_strtolower(trim($this->juntarTexto($a, self::$kMotivoPen)));

        foreach (['saved', 'gehalten', 'atajad', 'goalkeeper', 'keeper'] as $k) {
            if ($txt !== '' && mb_strpos($txt, $k) !== false) {
                return ['atajado' => true, 'fuente' => $txt, 'dudoso' => false];
            }
        }

        // Vocabulario conocido de "la tiró afuera": no hace falta avisar nada.
        foreach (['post', 'crossbar', 'bar', 'wide', 'over', 'missed', 'miss', 'out',
                  'blocked', 'pfosten', 'latte', 'vorbei', 'afuera', 'palo', 'travesa'] as $k) {
            if ($txt !== '' && mb_strpos($txt, $k) !== false) {
                return ['atajado' => false, 'fuente' => $txt, 'dudoso' => false];
            }
        }

        // Sin texto (la forma plana del JSON no lo trae): el código del motivo.
        // 501 = atajado — confirmado con texto en Independiente Rivadavia–Racing
        // (gameId 4889704, "Saved") y sin texto en Liverpool–Stoke 2013
        // (gameId 2350359, Mignolet a Walters). Los otros códigos todavía no
        // los vimos: siguen cayendo abajo como dudosos.
        // 502 = errado ("Missed", confirmado en Ajax–Roda, gameId 2342571).
        // También cuando el texto es "Not reported": ahí el código es la pista.
        $cod = 0;
        if ($txt === '' || mb_strpos($txt, 'not reported') !== false) {
            $cod = (int) $this->valor($a, ['reasonId', 'actionReasonId']);
            // En la forma plana de /game/{id} el motivo puede venir en
            // `actionId` con `actionReasonId: 0`: Instituto–River 2026
            // (gameId 5141375) trae {"actionId":501,"actionReasonId":0,
            // "type":"MISSED_PENALTY"} para el penal que Ledesma le atajó a
            // Almada al 82'. El 500 (Driussi, 17') sigue sin significado
            // confirmado y cae abajo como dudoso.
            if (!$cod) {
                $cod = (int) $this->valor($a, ['actionId']);
            }
            if ($cod === 501) {
                return ['atajado' => true, 'fuente' => 'atajado (reasonId 501)', 'dudoso' => false];
            }
            if ($cod === 502) {
                return ['atajado' => false, 'fuente' => 'errado (reasonId 502)', 'dudoso' => false];
            }
        }

        // Ni una cosa ni la otra: va como Errado —es lo más probable— pero
        // marcado, así el vocabulario nuevo se ve en pantalla y se amplía la
        // lista de arriba en vez de quedar cargado mal en silencio. Se muestra
        // el código que haya venido, para poder sumarlo sin abrir el JSON.
        $fuente = $txt !== '' ? $txt : 'sin detallar';
        if ($cod) $fuente .= ' (reasonId ' . $cod . ')';
        return ['atajado' => false, 'fuente' => $fuente, 'dudoso' => true];
    }

    private function tipoTarjeta(array $a)
    {
        $txt = mb_strtolower($this->juntarTexto($a, self::$kDescCard));

        $dobles = ['second yellow', '2nd yellow', 'yellow/red', 'yellow-red', 'gelb-rot', 'doble amarilla', 'segunda amarilla'];
        foreach ($dobles as $aguja) {
            if (mb_strpos($txt, $aguja) !== false) return ['tipo' => 'Doble Amarilla', 'fuente' => $txt];
        }
        foreach (['red', 'rot', 'roja', 'expulsion', 'expulsión', 'sent off'] as $aguja) {
            if (mb_strpos($txt, $aguja) !== false) return ['tipo' => 'Roja', 'fuente' => $txt];
        }
        foreach (['yellow', 'gelb', 'amarilla'] as $aguja) {
            if (mb_strpos($txt, $aguja) !== false) return ['tipo' => 'Amarilla', 'fuente' => $txt];
        }

        // Si el texto no alcanzó, el código de la acción.
        // 301 = amarilla, 302 = doble amarilla, 303 = roja directa. Confirmados
        // el 29/09/2026 con la forma plana: 302 = Koscielny en Arsenal–Villa
        // (2350360, 301 a los 61' y 302 a los 67'), 303 = S. Taylor en
        // Man City–Newcastle (2350367).
        $cod = (int) $this->valor($a, ['actionId', 'cardTypeId', 'typeId']);
        $mapa = [301 => 'Amarilla', 302 => 'Doble Amarilla', 303 => 'Roja',
            1 => 'Amarilla', 2 => 'Doble Amarilla', 3 => 'Roja'];
        if ($cod && isset($mapa[$cod])) {
            return ['tipo' => $mapa[$cod], 'fuente' => ($txt !== '' ? $txt . ' ' : '') . '(actionId ' . $cod . ')'];
        }

        return ['tipo' => null, 'fuente' => $txt !== '' ? $txt : $this->resumenCrudo($a)];
    }

    /**
     * Árbitros del partido. Sólo se cargan los que ya estén atados en
     * `arbitro_tm`; los desconocidos quedan como aviso con su id, para que
     * los ates a mano una vez (son pocos y se repiten mucho).
     */
    private function planArbitros(array $game, Partido $partido, $escribir = false, array &$informe = null)
    {
        $out  = [];
        $mapa = $this->mapaArbitros();

        // Forma A: lista estructurada con rol.
        $lista = null; $claveLista = null;
        foreach (['referees', 'refereeDetails'] as $k) {
            if (isset($game[$k]) && is_array($game[$k])) { $lista = $game[$k]; $claveLista = $k; break; }
        }

        // Si algo no cierra —entradas sin id, sin rol, o de más— hay que ver el
        // crudo: la estructura de TM puede no ser la lista plana que asumimos.
        // Se guarda tal cual para poder mirarlo en la vista previa: el rol de
        // los árbitros ya nos hizo equivocar tres veces por inferir en vez de leer.
        $this->crudoArbitros = ['clave' => $claveLista, 'lista' => $lista,
            'refereeIds' => isset($game['refereeIds']) ? $game['refereeIds'] : null,
            'refereeId'  => isset($game['refereeId']) ? $game['refereeId'] : null];

        $rarezas = 0;
        if (is_array($lista)) {
            foreach ($lista as $r) {
                if (!is_array($r)) { $rarezas++; continue; }
                if ($this->valor($r, ['id', 'refereeId', 'personId']) === null) $rarezas++;
            }
            if ($rarezas > 0 || count($lista) > count(self::$rolesArbitro)) {
                $this->aviso('Estructura de árbitros rara en `' . $claveLista . '`: ' . count($lista)
                    . ' entradas, ' . $rarezas . ' sin id reconocible. Crudo: '
                    . $this->resumenCrudo($lista, 1500));
            }
        }

        $pares = [];
        if (is_array($lista)) {
            foreach ($lista as $r) {
                if (!is_array($r)) continue;
                $crudo = $this->juntarTexto($r, ['role', 'type', 'position', 'typeName', 'roleName', 'refereeType']);
                $pares[] = [$this->valor($r, ['id', 'refereeId', 'personId']), $this->rolArbitro($crudo), $crudo];
            }
        } elseif (isset($game['refereeIds']) && is_array($game['refereeIds'])) {
            // Forma B: objeto con una clave por rol. La clave ES el rol.
            $fuera = [];
            foreach (self::$clavesArbitroTm as $clave => $rol) {
                if (!array_key_exists($clave, $game['refereeIds'])) continue;
                $id = $game['refereeIds'][$clave];
                if ($id === null || $id === '' || $id === 0 || $id === '0') continue;
                if (is_array($id)) $id = $this->valor($id, ['id', 'refereeId']);
                if ($id === null || $id === '') continue;

                if (!in_array($rol, self::$rolesArbitro, true)) {
                    // Los ignorados a propósito no generan aviso.
                    if (!in_array($rol, self::$rolesArbitroIgnorados, true)) {
                        $fuera[] = $rol . ' (TM ' . $id . ')';
                    }
                    continue;
                }
                $pares[] = [$id, $rol, $clave];
            }

            // Claves que TM mandó y no conocemos: hay que mirarlas, no ignorarlas.
            foreach ($game['refereeIds'] as $clave => $id) {
                if (isset(self::$clavesArbitroTm[$clave])) continue;
                if ($id === null || $id === '' || $id === 0 || $id === '0') continue;
                $this->aviso('Transfermarkt mandó un árbitro en una clave que no conozco: `' . $clave
                    . '` = ' . (is_array($id) ? $this->resumenCrudo($id) : $id) . '. Pasámela y la mapeo.');
            }

            if (!empty($fuera)) {
                $this->aviso('No cargué ' . count($fuera) . ' juez(ces) porque el rol no existe en tu tabla '
                    . '`partido_arbitros` (que admite ' . implode(', ', self::$rolesArbitro) . '): '
                    . implode(' · ', $fuera) . '. Si los querés, hay que agregar ese valor al enum.');
            }
        }

        // A los que no se les reconoció el rol se les da el primer lugar libre
        // (Principal, Linea 1, Linea 2, Cuarto, VAR), que es el orden en que
        // Transfermarkt los lista. Mejor eso que meter cuatro 'Principal'.
        // Los roles son un enum de 5 y no se pueden repetir dentro del partido.
        // Se reparten en dos pasadas: primero los reconocidos (y si dos caen en
        // el mismo rol, el segundo se corre al siguiente libre), después los que
        // no se reconocieron, por orden de aparición.
        $usados = [];
        foreach ($pares as $i => $par) {
            if ($par[1] === null) continue;
            if (!isset($usados[$par[1]])) { $usados[$par[1]] = true; continue; }

            $original = $par[1];
            $pares[$i][1] = null;
            foreach (self::$rolesArbitro as $rol) {
                if (!isset($usados[$rol])) { $pares[$i][1] = $rol; $usados[$rol] = true; break; }
            }
            $this->aviso('Dos árbitros con el rol ' . $original . ' en este partido'
                . ($par[2] !== '' ? ' (TM dice "' . $par[2] . '")' : '') . '. '
                . ($pares[$i][1] !== null
                    ? 'Al segundo lo puse como ' . $pares[$i][1] . '.'
                    : 'No quedaba ningún rol libre, así que lo dejé afuera.'));
        }

        // Sin rol en el texto: se asigna por la POSICIÓN en la lista de TM,
        // usando $ordenArbitroTm. Sólo cuentan las entradas con id: las que no
        // lo tienen no son árbitros y correrían la numeración.
        $pos = 0; $porOrden = [];
        foreach ($pares as $i => $par) {
            if ($par[0] === null || $par[0] === '') continue;
            $esteLugar = $pos++;
            if ($par[1] !== null) continue;

            $rol = isset(self::$ordenArbitroTm[$esteLugar]) ? self::$ordenArbitroTm[$esteLugar] : null;
            if ($rol === null || isset($usados[$rol])) {
                foreach (self::$rolesArbitro as $libre) {
                    if (!isset($usados[$libre])) { $rol = $libre; break; }
                }
            }
            if ($rol === null || isset($usados[$rol])) continue;   // no quedan roles

            $pares[$i][1] = $rol;
            $pares[$i][3] = true;              // marcado: rol inferido, no informado
            $usados[$rol] = true;
            $porOrden[] = 'TM ' . $par[0] . ' → ' . $rol;
        }

        if (!empty($porOrden)) {
            $this->aviso('Transfermarkt no informó el rol de ' . count($porOrden) . ' árbitro(s). '
                . 'Los asigné por el orden en que vienen (' . implode(', ', self::$ordenArbitroTm) . '): '
                . implode(' · ', $porOrden) . '. Es una inferencia por posición: verificalos.');
        }

        $sinLugar = [];
        foreach ($pares as $par) {
            if ($par[1] === null) {
                $sinLugar[] = ($par[0] !== null && $par[0] !== '' ? 'TM ' . $par[0] : 'sin id');
            }
        }
        if (!empty($sinLugar)) {
            $this->aviso('Quedaron afuera ' . count($sinLugar) . ' árbitro(s), sin rol libre donde ponerlos: '
                . implode(' · ', $sinLugar) . '.');
        }

        $pares = array_values(array_filter($pares, function ($x) { return $x[1] !== null; }));

        // Los que todavía no conocemos: los buscamos por perfil, igual que a los
        // jugadores. Si la API no los devuelve, se saltean con un aviso.
        $faltan = [];
        foreach ($pares as $par) {
            if ($par[0] === null || $par[0] === '') continue;
            if (!isset($mapa[(string) $par[0]])) $faltan[] = (string) $par[0];
        }
        foreach (array_intersect_key($this->mapeosRotosArbitro, array_flip($faltan)) as $tmId => $fantasma) {
            $this->aviso('El mapeo del árbitro TM ' . $tmId . ' apuntaba al árbitro #' . $fantasma
                . ', que ya no existe: se lo llevó una fusión o un borrado. Lo apareo de nuevo desde el perfil.');
        }
        if (!empty($faltan)) {
            // OJO: nada de array_merge acá. Las claves son ids numéricos y
            // array_merge los renumera (0, 1, 2…), con lo cual el árbitro que
            // acabamos de resolver deja de encontrarse por su tm_id.
            foreach ($this->resolverArbitros(array_unique($faltan), $escribir, $informe) as $k => $v) {
                $mapa[$k] = $v;
            }
        }

        foreach ($pares as $par) {
            $tmId = $par[0]; $rol = $par[1]; $crudoRol = $par[2];
            $inferido = !empty($par[3]);
            if ($tmId === null || $tmId === '') continue;
            if (!isset($mapa[(string) $tmId])) {
                $this->aviso('Árbitro TM ' . $tmId . ' (' . $rol . '): no lo tengo mapeado y no pude traer su perfil. '
                    . 'Cargalo a mano y atalo en arbitro_tm, o dejalo pasar: el resto del partido se guarda igual.');
                continue;
            }
            $arbitroId = (int) $mapa[(string) $tmId];
            $out[] = [
                'partido_id' => $partido->id,
                'arbitro_id' => $arbitroId,
                'tipo'       => $rol,
                '_nombre'    => $this->nombreArbitro($arbitroId),
                '_fuente'    => $crudoRol !== '' ? $crudoRol : ($inferido ? '(por orden en la lista)' : '(TM no mandó rol)'),
                '_dudoso'    => $inferido || $crudoRol === '',
            ];
        }
        return $out;
    }

    /**
     * Los equipos que quedarían sin un solo jugador si se rehace el partido.
     *
     * Devuelve los NOMBRES de los equipos para los que el plan no trae a nadie
     * y que hoy tienen alineación cargada. Vacío quiere decir que rehacer no
     * pierde nada: o TM trae a los dos lados, o del lado que no trae tampoco
     * teníamos nada.
     *
     * Cuenta contra `alineacions` en vez de confiar en el `$yaCargado` de más
     * arriba porque ahí lo que importa es OTRA cosa: ese cuenta el partido
     * entero para el candado del "ya está cargado", y acá hace falta equipo por
     * equipo — el caso malo es justamente el partido que tiene los dos lados y
     * TM publica uno.
     */
    private function ladosQueQuedarianVacios(array $plan, Partido $partido, array $lados)
    {
        $vienen = [];
        foreach ($plan['alineacions'] as $fila) {
            $equipoId = (int) $fila['equipo_id'];
            $vienen[$equipoId] = true;
        }

        $hay = [];
        foreach (DB::table('alineacions')->where('partido_id', $partido->id)
                     ->select('equipo_id')->distinct()->get() as $fila) {
            $hay[(int) $fila->equipo_id] = true;
        }

        $vacios = [];
        foreach ($lados as $lado) {
            $equipoId = (int) $lado['equipo_id'];
            if (empty($vienen[$equipoId]) && !empty($hay[$equipoId])) {
                $vacios[] = $lado['equipo_nombre'];
            }
        }

        return $vacios;
    }

    /**
     * Los DTs de los dos equipos.
     *
     * A diferencia de jugadores y árbitros, acá no hace falta tabla de mapeo:
     * `tecnicos.transfermarkt_url` ya guarda la URL `.../trainer/{id}` y es la
     * misma que usa el importador de partidos. De ahí sale el vínculo, y a los
     * DTs que creamos les grabamos esa URL, así quedan atados para siempre y
     * además aparecen solos en la lista de "Carga de partidos".
     *
     * El importador de partidos ya carga el DT del club que estás recorriendo;
     * lo que agrega esto es el DT rival, que hasta ahora quedaba vacío.
     */
    private function planTecnicos(array $game, Partido $partido, array $lados, $escribir = false, array &$informe = null)
    {
        $out = [];
        $mapa = $this->mapaTecnicos();

        // Qué id de DT le corresponde a cada lado.
        $porLado = [];
        foreach ($lados as $lado) {
            $id = $this->coachDelLado($game, $lado['clave']);
            if ($id !== null) $porLado[$lado['clave']] = (string) $id;
        }

        if (empty($porLado)) {
            if (isset($game['coaches'])) {
                $this->aviso('No reconocí a los DTs dentro de "coaches": ' . $this->resumenCrudo($game['coaches']));
            }
            return $out;
        }

        $faltan = [];
        foreach ($porLado as $id) { if (!isset($mapa[$id])) $faltan[] = $id; }
        if (!empty($faltan)) {
            foreach ($this->resolverTecnicos(array_unique($faltan), $escribir, $informe) as $k => $v) {
                $mapa[$k] = $v;
            }
        }

        foreach ($lados as $lado) {
            if (!isset($porLado[$lado['clave']])) continue;
            $tmId = $porLado[$lado['clave']];

            if (!isset($mapa[$tmId])) {
                $this->aviso('DT de ' . $lado['equipo_nombre'] . ' (TM ' . $tmId . '): no lo tengo y no pude traer su perfil.');
                continue;
            }

            $yaEsta = DB::table('partido_tecnicos')
                ->where('partido_id', $partido->id)->where('equipo_id', $lado['equipo_id'])->exists();

            $out[] = [
                'partido_id' => $partido->id,
                'equipo_id'  => $lado['equipo_id'],
                'tecnico_id' => (int) $mapa[$tmId],
                '_nombre'    => $this->nombreTecnico($mapa[$tmId]),
                '_equipo'    => $lado['equipo_nombre'],
                '_estado'    => $yaEsta ? 'ya estaba cargado' : 'se agrega',
            ];
        }
        return $out;
    }

    /** Busca el id del DT de un lado, probando dónde puede venir en el JSON. */
    private function coachDelLado(array $game, $clave)
    {
        $club = isset($game[$clave]) && is_array($game[$clave]) ? $game[$clave] : [];

        // a) colgando del club
        $id = $this->valor($club, ['coachId', 'trainerId', 'managerId', 'coach', 'trainer']);
        if ($id !== null) return $id;
        if (isset($club['coaches']) && is_array($club['coaches']) && isset($club['coaches'][0])) {
            $id = $this->valor($club['coaches'][0], ['id', 'coachId', 'trainerId']);
            if ($id !== null) return $id;
        }

        if (!isset($game['coaches']) || !is_array($game['coaches'])) return null;
        $coaches = $game['coaches'];

        // b) mapa por lado: {"homeClub": …, "awayClub": …} o {"home": …}
        $corto = $clave === 'homeClub' ? 'home' : 'away';
        foreach ([$clave, $corto] as $k) {
            if (!isset($coaches[$k])) continue;
            if (is_array($coaches[$k])) {
                $id = $this->valor($coaches[$k], ['id', 'coachId', 'trainerId']);
                if ($id !== null) return $id;
                // Partidos viejos: «coachId» viene null y el DT está en
                // «headCoachIds» (lista). KNVB Beker 2000/01:
                // {"home":{"coachId":null,"headCoachIds":["3924"]}, …}.
                // Lista vacía = TM no sabe quién dirigió ese lado.
                if (!empty($coaches[$k]['headCoachIds']) && is_array($coaches[$k]['headCoachIds'])) {
                    $primero = reset($coaches[$k]['headCoachIds']);
                    if ($primero !== '' && $primero !== null) return $primero;
                }
            } elseif ($coaches[$k] !== '' && $coaches[$k] !== null) {
                return $coaches[$k];
            }
        }

        // c) lista, emparejando por el clubId
        $clubId = $this->valor($club, ['id', 'clubId']);
        foreach ($coaches as $c) {
            if (!is_array($c)) continue;
            $cid = $this->valor($c, ['clubId', 'teamId']);
            if ($clubId !== null && $cid !== null && (string) $cid === (string) $clubId) {
                $id = $this->valor($c, ['id', 'coachId', 'trainerId', 'personId']);
                if ($id !== null) return $id;
            }
        }

        return null;
    }

    /** tm_trainer_id -> tecnico_id, leído de tecnicos.transfermarkt_url. */
    private function mapaTecnicos()
    {
        if ($this->mapaTecnicos !== null) return $this->mapaTecnicos;
        $mapa = [];
        $filas = DB::table('tecnicos')
            ->whereNotNull('transfermarkt_url')->where('transfermarkt_url', '!=', '')
            ->select('id', 'transfermarkt_url')->get();
        foreach ($filas as $f) {
            if (preg_match('#/trainer/(\d+)#', (string) $f->transfermarkt_url, $m)) {
                $mapa[$m[1]] = (int) $f->id;
            }
        }
        return $this->mapaTecnicos = $mapa;
    }

    /** Trae los perfiles de los DTs que no conocemos y los ata (o los crea). */
    private function resolverTecnicos(array $ids, $escribir, array &$informe = null)
    {
        $out = [];
        $perfiles = [];

        $qs = implode('&', array_map(function ($id) { return 'ids[]=' . urlencode($id); }, $ids));
        foreach (['/coaches?' . $qs, '/trainers?' . $qs, '/managers?' . $qs] as $ruta) {
            $json = HttpHelper::getJson(self::TMAPI . $ruta);
            if ($informe !== null) $informe['llamadas']++;
            if (!is_array($json) || empty($json)) continue;
            $data = isset($json['data']) ? $json['data'] : $json;
            foreach (['coaches', 'trainers', 'managers'] as $rama) {
                if (isset($data[$rama]) && is_array($data[$rama])) { $data = $data[$rama]; break; }
            }
            foreach ($data as $clave => $perfil) {
                if (!is_array($perfil)) continue;
                $id = $this->valor($perfil, ['id', 'coachId', 'trainerId']);
                if ($id === null && !is_int($clave)) $id = $clave;
                if ($id !== null) $perfiles[(string) $id] = $perfil;
            }
            if (!empty($perfiles)) break;
        }

        if (empty($perfiles)) {
            $this->aviso('No pude traer el perfil de ' . count($ids) . ' DT(s) desde la API.');
            return $out;
        }

        foreach ($ids as $tmId) {
            if (!isset($perfiles[(string) $tmId])) continue;
            $datos = $this->personaDesdePerfil($perfiles[(string) $tmId]);
            if ($datos['apellido'] === '') continue;

            $existente = $this->buscarPersonaRol('tecnicos', $datos);
            if ($existente) {
                $out[(string) $tmId] = (int) $existente['id'];
                // Le grabamos la URL para que el vínculo quede guardado.
                if ($escribir) $this->grabarUrlTecnico($existente['id'], $tmId);
                if ($existente['revisar']) {
                    $this->aviso('Aparejé al DT ' . $datos['apellido'] . ', ' . $datos['nombre']
                        . ' con "' . $existente['base'] . '" (#' . $existente['id'] . '). Confirmalo.');
                }
                continue;
            }

            // No está como DT, pero la PERSONA puede existir ya con otro rol:
            // el DT que antes fue jugador es la misma fila de `personas`.
            // Ver personaExistenteSinRol(); sin esto Persona::create() choca
            // contra el índice único (nombre, apellido, nacimiento) y el
            // partido se queda sin DT.
            $libre = $this->personaExistenteSinRol($datos);

            if (!$escribir) {
                $ficticio = $this->proximoPreview--;
                $this->nombresPreview[$ficticio] = $datos['name'] . ($libre ? ' · DT (rol nuevo)' : ' · DT nuevo');
                $out[(string) $tmId] = $ficticio;
                if ($informe !== null) $informe['creados']['tecnicos'][] = $datos['apellido'] . ', ' . $datos['nombre']
                    . ' (TM ' . $tmId . ')' . ($libre
                        ? ' — YA EXISTE como persona #' . $libre['id'] . ' (' . $libre['base'] . '): se le AGREGARÍA el rol de DT'
                        : ' — SE CREARÍA');
                continue;
            }

            try {
                if ($libre) {
                    $persona = Persona::findOrFail($libre['id']);
                } else {
                    $foto = $this->descargarFoto($datos['portrait'], $datos['name']);
                    if ($foto) $datos['persona']['foto'] = $foto;
                    $persona = Persona::create($datos['persona']);
                }

                $tecnico = $persona->tecnico;
                if ($tecnico) {
                    $this->grabarUrlTecnico($tecnico->id, $tmId);
                } else {
                    $tecnico = $persona->tecnico()->create([
                        'transfermarkt_url' => 'https://www.transfermarkt.es/-/profil/trainer/' . $tmId,
                    ]);
                }
                $out[(string) $tmId] = (int) $tecnico->id;
                if ($this->mapaTecnicos !== null) $this->mapaTecnicos[(string) $tmId] = (int) $tecnico->id;
                if ($libre) {
                    $this->aviso('El DT ' . $datos['apellido'] . ', ' . $datos['nombre'] . ' (TM ' . $tmId . ') ya estaba '
                        . 'cargado como persona #' . $libre['id'] . ' (' . $libre['base'] . ', ' . $libre['como'] . '): '
                        . 'le agregué el rol de DT (#' . $tecnico->id . ') en vez de duplicarlo. Confirmalo.');
                }
                if ($informe !== null) $informe['creados']['tecnicos'][] = $datos['apellido'] . ', ' . $datos['nombre']
                    . ' (TM ' . $tmId . ')' . ($libre ? ' — rol de DT agregado a la persona #' . $libre['id'] : ' — creado')
                    . ' #' . $tecnico->id;
                if (!$libre) $this->avisarApellidoParecido($datos, 'tecnico', (int) $persona->id);
            } catch (\Exception $e) {
                $this->aviso('No pude crear al DT TM ' . $tmId . ': ' . $e->getMessage());
            }
        }

        return $out;
    }

    private function grabarUrlTecnico($tecnicoId, $tmId)
    {
        $actual = DB::table('tecnicos')->where('id', $tecnicoId)->value('transfermarkt_url');
        if ($actual) return;   // ya tiene una: no la pisamos
        DB::table('tecnicos')->where('id', $tecnicoId)->update([
            'transfermarkt_url' => 'https://www.transfermarkt.es/-/profil/trainer/' . $tmId,
            'updated_at' => now(),
        ]);
        if ($this->mapaTecnicos !== null) $this->mapaTecnicos[(string) $tmId] = (int) $tecnicoId;
    }

    private function nombreTecnico($id)
    {
        if ($id < 0) return isset($this->nombresPreview[$id]) ? $this->nombresPreview[$id] : 'DT nuevo';
        $t = DB::table('tecnicos')->join('personas', 'personas.id', '=', 'tecnicos.persona_id')
            ->where('tecnicos.id', $id)->select('personas.name')->first();
        return $t ? $t->name : ('DT #' . $id);
    }

    /**
     * Trae los perfiles de los árbitros que no conocemos y los ata (o los crea).
     * Se prueban los dos endpoints posibles; si ninguno responde, devolvemos
     * vacío y el partido se guarda igual, sin árbitro.
     */
    /**
     * Diagnóstico: qué devuelve tmapi para una persona y qué saca de ahí el
     * parser. Existe porque `personaDesdePerfil()` se escribió mirando el JSON
     * de JUGADORES, y árbitros y DTs pueden traer otra forma: sin ver el crudo
     * no se arregla sin adivinar (que es lo que salió mal la primera vez).
     *
     * Conviene mirar un jugador además del árbitro/DT: ese es el JSON que el
     * parser SÍ entiende, y sirve de referencia para ver qué clave cambió.
     *
     * @param  string $tmId
     * @param  string $tipo  'arbitro' | 'tecnico' | 'jugador'
     * @return array
     */
    public static function diagnosticarPersonaTm($tmId, $tipo = 'arbitro')
    {
        $svc = new self();
        $svc->avisos = [];

        $qs = 'ids[]=' . urlencode($tmId);
        $config = [
            'arbitro' => [
                'rutas'  => ['/referees?' . $qs, '/officials?' . $qs, '/referee/' . urlencode($tmId)],
                'ramas'  => ['referees', 'officials'],
                'claves' => ['id', 'refereeId'],
            ],
            'tecnico' => [
                'rutas'  => ['/coaches?' . $qs, '/trainers?' . $qs, '/managers?' . $qs, '/coach/' . urlencode($tmId)],
                'ramas'  => ['coaches', 'trainers', 'managers'],
                'claves' => ['id', 'coachId', 'trainerId'],
            ],
            'jugador' => [
                'rutas'  => ['/players?' . $qs, '/player/' . urlencode($tmId)],
                'ramas'  => ['players'],
                'claves' => ['id', 'playerId'],
            ],
            // Los clubes no pasan por personaDesdePerfil: acá sólo interesa
            // ver el crudo, para saber qué campos hay (escudo, fundación,
            // estadio, país, socios) antes de escribir el importador.
            'equipo' => [
                'rutas'  => ['/clubs?' . $qs, '/club/' . urlencode($tmId)],
                'ramas'  => ['clubs'],
                'claves' => ['id', 'clubId'],
            ],
        ];
        if (!isset($config[$tipo])) $tipo = 'arbitro';
        $cfg = $config[$tipo];

        $out = ['tipo' => $tipo, 'rutas' => [], 'datos' => null, 'perfil' => null,
            'llamadas' => 0, 'avisos' => []];

        foreach ($cfg['rutas'] as $ruta) {
            $json = HttpHelper::getJson(self::TMAPI . $ruta);
            $out['llamadas']++;
            $out['rutas'][$ruta] = $json;

            if ($out['perfil'] !== null || !is_array($json) || empty($json)) continue;

            $data = isset($json['data']) ? $json['data'] : $json;
            foreach ($cfg['ramas'] as $rama) {
                if (isset($data[$rama]) && is_array($data[$rama])) { $data = $data[$rama]; break; }
            }
            foreach ($data as $clave => $perfil) {
                if (!is_array($perfil)) continue;
                $id = $svc->valor($perfil, $cfg['claves']);
                if ($id === null && !is_int($clave)) $id = $clave;
                if ((string) $id === (string) $tmId) { $out['perfil'] = $perfil; break; }
            }
            // Ruta de un solo registro: el perfil puede venir suelto.
            if ($out['perfil'] === null && isset($data['name'])) $out['perfil'] = $data;
        }

        // Un club no es una persona: el parser de personas no aplica.
        if (is_array($out['perfil']) && $tipo !== 'equipo') {
            $out['datos'] = $svc->personaDesdePerfil($out['perfil']);
        }
        $out['avisos'] = $svc->avisos;
        return $out;
    }

    /**
     * Diagnóstico exploratorio: buscar una ruta que devuelva la LISTA DE
     * PARTIDOS de una competencia. Es lo único que falta para cargar un torneo
     * en curso: con el `gameId` de cada partido, `importar()` hace el resto.
     *
     * No interesan tablas ni resultados: las tablas las arma el usuario con sus
     * propios partidos, y los resultados vienen con las incidencias.
     *
     * Dos familias de candidatas:
     *  a) TM llama `gameDay` a la fecha en su propio JSON (`gameDayCount`,
     *     `closestGameDay`), así que probamos ESA palabra — no "round" ni
     *     "matchday", que ya dieron 404.
     *  b) El único endpoint que sabemos que devuelve partidos es
     *     `/coach/{id}/performance-game`. Si el club tiene su equivalente,
     *     el fixture se arma club por club.
     *
     * Cada ruta es 1 crédito.
     */
    public static function diagnosticarCompetencia($compId, $seasonId = null, $ronda = null, $clubId = null)
    {
        $c = rawurlencode($compId);
        $s = ($seasonId !== null && $seasonId !== '') ? rawurlencode($seasonId) : null;
        $r = ($ronda !== null && $ronda !== '') ? rawurlencode($ronda) : null;
        $k = ($clubId !== null && $clubId !== '') ? rawurlencode($clubId) : null;

        $rutas = [];

        // (a) Competencia, con el vocabulario propio de TM.
        if ($c !== '') {
            $rutas[] = '/competition/' . $c . '/gamedays';
            $rutas[] = '/competition/' . $c . '/fixtures';
            $rutas[] = '/competition/' . $c . '/schedule';
            $rutas[] = '/competition/' . $c . '/clubs';
            if ($r !== null) {
                $rutas[] = '/competition/' . $c . '/gameday/' . $r;
                $rutas[] = '/competition/' . $c . '/games?gameDay=' . $r;
            }
            if ($s !== null && $r !== null) {
                $rutas[] = '/competition/' . $c . '/season/' . $s . '/gameday/' . $r;
                $rutas[] = '/competition/' . $c . '/games?seasonId=' . $s . '&gameDay=' . $r;
            }
        }

        // (b) Club: espejo de /coach/{id}/performance-game.
        if ($k !== null) {
            $rutas[] = '/club/' . $k . '/performance-game';
            $rutas[] = '/club/' . $k . '/games';
            $rutas[] = '/club/' . $k . '/fixtures';
        }

        // (c) LA PREGUNTA QUE IMPORTA (sep-2026): ¿hay alguna forma de pedirle
        // a la API una temporada PASADA? El sitio la tiene —
        // transfermarkt.es/cd-riestra/spielplan/verein/19775/saison_id/2024
        // lista el Clausura 2025 entero — pero la API contesta siempre la
        // temporada en curso: `/competition/{c}/fixtures?seasonId=2024`
        // devolvió el Clausura 2026. De la ruta del CLUB con temporada nunca se
        // probó ninguna forma, y es la que decide si los partidos viejos se
        // pueden traer solos o hay que cargarlos a mano uno por uno.
        if ($k !== null && $s !== null) {
            $rutas[] = '/club/' . $k . '/fixtures?seasonId=' . $s;
            $rutas[] = '/club/' . $k . '/fixtures/' . $s;
            $rutas[] = '/club/' . $k . '/fixtures?saison_id=' . $s;
            $rutas[] = '/club/' . $k . '/games?seasonId=' . $s;
            $rutas[] = '/club/' . $k . '/season/' . $s . '/games';
            $rutas[] = '/club/' . $k . '/season/' . $s . '/fixtures';
        }

        if ($c !== '' && $s !== null) {
            $rutas[] = '/competition/' . $c . '/fixtures/' . $s;
            $rutas[] = '/competition/' . $c . '/season/' . $s . '/fixtures';
        }

        // Repetir una ruta es pagarla dos veces.
        $rutas = array_values(array_unique($rutas));

        $out = ['rutas' => [], 'llamadas' => 0];

        foreach ($rutas as $ruta) {
            $json = HttpHelper::getJson(self::TMAPI . $ruta);
            $out['llamadas']++;

            $info = ['ok' => false, 'claves' => [], 'items' => 0, 'rama' => null,
                'temporadas' => [], 'periodo' => null, 'json' => $json];
            if (is_array($json) && !empty($json)) {
                $exito = !array_key_exists('success', $json) || !empty($json['success']);
                $data  = array_key_exists('data', $json) ? $json['data'] : $json;
                $info['ok'] = $exito && !empty($data);

                if (is_array($data)) {
                    $info['claves'] = array_slice(array_keys($data), 0, 30);
                    if (isset($data[0])) {
                        $info['items'] = count($data);
                        $info['rama'] = '(raíz)';
                    } else {
                        // La lista puede colgar de una rama: performance, games, etc.
                        foreach ($data as $clave => $valor) {
                            if (is_array($valor) && isset($valor[0])) {
                                $info['items'] = count($valor);
                                $info['rama'] = $clave;
                                break;
                            }
                        }
                    }
                }
            }
            // Cuántos items trae no alcanza para decidir: hay que ver DE QUÉ
            // TEMPORADA son. Una ruta que contesta 240 partidos del año que
            // viene no sirve para el partido de hace diez meses. El barrido es
            // recursivo a propósito: cada ruta tiene su propia forma y acá
            // justamente no sabemos cuál es.
            if (is_array($json)) {
                $temporadas = [];
                $fechas     = [];

                array_walk_recursive($json, function ($v, $clave) use (&$temporadas, &$fechas) {
                    if ($clave === 'seasonId' && $v !== null && $v !== '') {
                        $temporadas[(string) $v] = true;
                    }

                    if (($clave === 'dateTimeUTC' || $clave === 'dateTime') && $v && !is_array($v)) {
                        $ts = strtotime((string) $v);
                        if ($ts) $fechas[] = date('Y-m-d', $ts);
                    }
                });

                ksort($temporadas);
                $info['temporadas'] = array_keys($temporadas);

                if ($fechas) {
                    $info['periodo'] = min($fechas) . ' → ' . max($fechas);
                }
            }

            $out['rutas'][$ruta] = $info;
        }

        return $out;
    }

    private function resolverArbitros(array $ids, $escribir, array &$informe = null)
    {
        $out = [];
        $perfiles = [];

        $qs = implode('&', array_map(function ($id) { return 'ids[]=' . urlencode($id); }, $ids));
        foreach (['/referees?' . $qs, '/officials?' . $qs] as $ruta) {
            $json = HttpHelper::getJson(self::TMAPI . $ruta);
            if ($informe !== null) $informe['llamadas']++;
            if (!is_array($json) || empty($json)) continue;
            $data = isset($json['data']) ? $json['data'] : $json;
            if (isset($data['referees']) && is_array($data['referees'])) $data = $data['referees'];
            foreach ($data as $clave => $perfil) {
                if (!is_array($perfil)) continue;
                $id = $this->valor($perfil, ['id', 'refereeId']);
                if ($id === null && !is_int($clave)) $id = $clave;
                if ($id !== null) $perfiles[(string) $id] = $perfil;
            }
            if (!empty($perfiles)) break;
        }

        if (empty($perfiles)) return $out;

        foreach ($ids as $tmId) {
            if (!isset($perfiles[(string) $tmId])) continue;
            $datos = $this->personaDesdePerfil($perfiles[(string) $tmId]);
            if ($datos['apellido'] === '') continue;

            // ¿Ya lo tenemos? Los árbitros casi nunca tienen fecha de nacimiento
            // cargada, así que comparamos las palabras del nombre completo
            // (mismo criterio que con los jugadores, ver tokensNombre).
            $existente = $this->buscarPersonaRol('arbitros', $datos);
            if ($existente) {
                $out[(string) $tmId] = (int) $existente['id'];
                if ($escribir) $this->guardarMapeoArbitro($tmId, $existente['id'], $datos['name'], 'auto', $existente['revisar']);
                if ($existente['revisar']) {
                    $this->aviso('Aparejé al árbitro ' . $datos['apellido'] . ', ' . $datos['nombre']
                        . ' con "' . $existente['base'] . '" (#' . $existente['id'] . '). Confirmalo en '
                        . '"Jugadores y árbitros por revisar" — si no es la misma persona, ahí está el botón '
                        . '"Está mal", que corta el apareo para que Rehacer lo cargue bien.');
                }
                continue;
            }

            // La persona puede existir sin el rol de árbitro (ver
            // personaExistenteSinRol): ahí le agregamos el rol en vez de
            // chocar contra el índice único de `personas`.
            $libre = $this->personaExistenteSinRol($datos);

            if (!$escribir) {
                $ficticio = $this->proximoPreview--;
                $this->nombresPreview[$ficticio] = $datos['name'] . ' · árbitro nuevo';
                $out[(string) $tmId] = $ficticio;
                $this->aviso($libre
                    ? 'El árbitro ' . $datos['apellido'] . ', ' . $datos['nombre'] . ' (TM ' . $tmId . ') ya existe como '
                        . 'persona #' . $libre['id'] . ' (' . $libre['base'] . '): se le agregaría el rol de árbitro.'
                    : 'Se crearía el árbitro ' . $datos['apellido'] . ', ' . $datos['nombre'] . ' (TM ' . $tmId . ').');
                continue;
            }

            try {
                if ($libre) {
                    $persona = Persona::findOrFail($libre['id']);
                } else {
                    $foto = $this->descargarFoto($datos['portrait'], $datos['name']);
                    if ($foto) $datos['persona']['foto'] = $foto;
                    $persona = Persona::create($datos['persona']);
                }

                $arbitro = $persona->arbitro ?: $persona->arbitro()->create([]);
                $this->guardarMapeoArbitro($tmId, $arbitro->id, $datos['name'], 'auto', true);
                $out[(string) $tmId] = (int) $arbitro->id;
                if ($libre) {
                    $this->aviso('El árbitro ' . $datos['apellido'] . ', ' . $datos['nombre'] . ' (TM ' . $tmId . ') ya estaba '
                        . 'cargado como persona #' . $libre['id'] . ' (' . $libre['base'] . ', ' . $libre['como'] . '): le agregué '
                        . 'el rol de árbitro (#' . $arbitro->id . ') en vez de duplicarlo. Confirmalo en "Jugadores y árbitros por revisar".');
                }
                if ($informe !== null) $informe['creados']['arbitros'][] = $datos['apellido'] . ', ' . $datos['nombre'] . ' (TM ' . $tmId . ')'
                    . ($libre ? ' — rol agregado a la persona #' . $libre['id'] : '');
                if (!$libre) $this->avisarApellidoParecido($datos, 'arbitro', (int) $persona->id);
            } catch (\Exception $e) {
                $this->aviso('No pude crear al árbitro TM ' . $tmId . ': ' . $e->getMessage());
            }
        }

        return $out;
    }

    /**
     * Avisa cuando la persona que se acaba de crear tiene un apellido a una o
     * dos letras de una que YA estaba en la base.
     *
     * OJO (sep-2026): corre DESPUÉS de `Persona::create()`, así que la ficha
     * recién creada también está en la tabla y matchea consigo misma (mismo
     * apellido, mismo nombre, misma fecha). Por eso hay que pasarle `$idNuevo`
     * y saltearla: si no, el aviso dice "ya había una ficha muy parecida" y
     * muestra la que se acaba de crear, con los datos idénticos.
     *
     * El caso real: Transfermarkt trae al árbitro **Aliende** e Iván **Alliende**
     * ya estaba cargado. El apareo automático compara los apellidos letra por
     * letra (ver `apellidosSeTocan`), así que no los junta, crea una ficha nueva
     * y el duplicado recién se descubre después, en la pantalla de repetidos.
     * Con este aviso el importador lo dice en el momento, al lado de la
     * creación.
     *
     * No apareja solo a propósito: **un apareo equivocado es peor que un
     * duplicado**. Alliende y Aliende pueden ser dos personas distintas; quien
     * decide es el usuario, en Verificar personas.
     *
     * El criterio de "parecido" es `DuplicadosPersonas::casiIgual()`, el mismo
     * que usa esa pantalla — no una regla nueva que se desincronice. La consulta
     * va acotada con sus dos condiciones previas (misma inicial, largo a ±3),
     * así se comparan unas pocas fichas y no la tabla entera.
     */
    private function avisarApellidoParecido(array $datos, $rol, $idNuevo = null)
    {
        $tablas = ['jugador' => 'jugadors', 'arbitro' => 'arbitros', 'tecnico' => 'tecnicos'];
        if (!isset($tablas[$rol])) return;

        $apellido = trim((string) (isset($datos['apellido']) ? $datos['apellido'] : ''));
        $nombre   = trim((string) (isset($datos['nombre']) ? $datos['nombre'] : ''));
        $nac      = (string) (isset($datos['nacimiento']) ? $datos['nacimiento'] : '');
        if ($apellido === '') return;
        if (!class_exists('App\Services\DuplicadosPersonas')) return;

        $norm  = \App\Services\DuplicadosPersonas::normalizar($apellido);
        $largo = mb_strlen($norm);
        if ($largo < 4) return;   // casiIgual() no compara nada más corto

        $tokensNombre = array_values(array_filter(
            preg_split('/\s+/', \App\Services\DuplicadosPersonas::normalizar($nombre)),
            function ($t) { return mb_strlen($t) >= 3; }
        ));

        try {
            $tabla = $tablas[$rol];
            $filas = DB::table('personas')
                ->join($tabla, $tabla . '.persona_id', '=', 'personas.id')
                ->where('personas.apellido', 'like', mb_substr($norm, 0, 1) . '%')
                ->where(function ($q) use ($largo, $apellido) {
                    // O es de largo parecido (una letra de más, un acento), o uno
                    // de los dos es el apellido compuesto del otro
                    // ("Hoyos" / "Hoyos Marchisio").
                    $q->whereRaw('CHAR_LENGTH(personas.apellido) BETWEEN ? AND ?', [$largo - 3, $largo + 3])
                      ->orWhere('personas.apellido', 'like', $apellido . ' %')
                      ->orWhereRaw("? LIKE CONCAT(personas.apellido, ' %')", [$apellido]);
                })
                ->select('personas.id', 'personas.apellido', 'personas.nombre', 'personas.nacimiento')
                ->limit(400)->get();
        } catch (\Exception $e) {
            return;   // un aviso de más nunca puede romper una importación
        }

        $parecidos = []; $porFecha = false;
        $huboContenido = false; $huboCasi = false; $huboSinFecha = false;
        foreach ($filas as $f) {
            // La persona ya está creada cuando corre este aviso, así que su
            // propia fila entra en $filas y matchearía con todo igual: apellido,
            // nombre y fecha. Sin este filtro el aviso se avisa a sí mismo.
            if ($idNuevo !== null && (int) $f->id === (int) $idNuevo) continue;

            $otro = \App\Services\DuplicadosPersonas::normalizar((string) $f->apellido);
            if ($otro === '') continue;

            $igual     = ($otro === $norm);
            $contenido = !$igual && (mb_strpos($otro . ' ', $norm . ' ') === 0
                                     || mb_strpos($norm . ' ', $otro . ' ') === 0);
            $casi      = !$igual && !$contenido && \App\Services\DuplicadosPersonas::casiIgual($norm, $otro);
            if (!$igual && !$contenido && !$casi) continue;

            $suNac  = substr((string) $f->nacimiento, 0, 10);
            $mismaF = ($nac !== '' && $suNac !== '' && $suNac === $nac);
            $mismoAnio = ($nac !== '' && $suNac !== '' && substr($suNac, 0, 4) === substr($nac, 0, 4));

            // Con el apellido idéntico o contenido hace falta una segunda señal:
            // si no, cada "González" nuevo listaría medio padrón. Con el apellido
            // apenas distinto ya alcanza, que es raro de por sí.
            if ($igual || $contenido) {
                $comparte = false;
                foreach ($tokensNombre as $t) {
                    if (mb_strpos(' ' . \App\Services\DuplicadosPersonas::normalizar((string) $f->nombre) . ' ',
                            ' ' . $t . ' ') !== false) { $comparte = true; break; }
                }
                if (!$comparte && !$mismaF && !$mismoAnio) continue;
            }

            // "Fecha distinta" sólo si las DOS fechas existen. Un árbitro o un DT
            // sin fecha cargada no es un problema de fechas: ahí la causa es el
            // apellido (era el caso Aliende/Alliende, que avisaba mal).
            if ($nac !== '' && $suNac !== '' && !$mismaF) $porFecha = true;
            if ($nac === '' || $suNac === '')             $huboSinFecha = true;
            if ($contenido)   $huboContenido = true;
            elseif ($casi)    $huboCasi = true;
            $parecidos[] = $f->apellido . ', ' . $f->nombre . ' (persona #' . (int) $f->id . ''
                . ($suNac !== '' ? ', ' . $suNac : ', sin fecha') . ')';
        }
        if (empty($parecidos)) return;

        // Por qué el apareo no lo encontró. El orden importa: la fecha distinta
        // es la causa más fuerte, y "escrito distinto" sólo vale cuando el
        // apellido de verdad difiere en alguna letra ($casi).
        // El apareo por fecha es el de jugadores: árbitros y DTs se aparean
        // comparando las palabras del nombre completo (ver apellidosSeTocan),
        // así que para ellos la fecha nunca es la explicación.
        if ($porFecha && $rol === 'jugador') {
            $porQue = 'El apareo automático exige apellido Y fecha de nacimiento iguales, así que con la fecha '
                . 'distinta no lo encuentra y crea una ficha nueva. Fijate cuál de las dos fechas es la buena.';
        } elseif ($huboCasi) {
            $porQue = 'El apellido está escrito distinto y el apareo lo compara letra por letra, por eso no lo encontró.';
        } elseif ($huboContenido) {
            $porQue = 'Uno de los dos apellidos es compuesto y el otro no, y el apareo exige el apellido entero igual, '
                . 'por eso no lo encontró.';
        } elseif ($huboSinFecha && $rol === 'jugador') {
            $porQue = 'Una de las dos fichas no tiene fecha de nacimiento cargada y el apareo de jugadores exige '
                . 'apellido Y fecha, por eso no lo encontró.';
        } else {
            // Sólo quedaron matches con el apellido normalizado idéntico: la
            // diferencia está en los acentos, los espacios o la puntuación, que
            // normalizar() borra y el apareo no.
            $porQue = 'El apellido es el mismo salvo acentos, espacios o puntuación, y el apareo lo compara letra por '
                . 'letra, por eso no lo encontró.';
        }

        $comoSeLlama = ['jugador' => 'jugador', 'arbitro' => 'árbitro', 'tecnico' => 'DT'];
        $this->aviso('Creé al ' . $comoSeLlama[$rol] . ' ' . $apellido . ', ' . $nombre
            . ($nac !== '' ? ' (' . $nac . ')' : ' (sin fecha)')
            . ' — pero OJO: ya había ' . (count($parecidos) === 1 ? 'una ficha muy parecida' : count($parecidos) . ' fichas muy parecidas')
            . ': ' . implode(' · ', array_slice($parecidos, 0, 5))
            . (count($parecidos) > 5 ? ' y ' . (count($parecidos) - 5) . ' más' : '') . '. '
            . $porQue
            . ' Si es la misma persona, fusionalas en Verificar personas; si no, ignorá este aviso.');
    }

    /**
     * Igual que buscarJugadorExistente, pero para árbitros y DTs, que casi nunca
     * tienen la fecha de nacimiento cargada. Sirve para las dos tablas porque el
     * criterio es el mismo: comparar las palabras del nombre completo.
     *
     * OJO — acá NO alcanza con contar palabras en común (ago-2026):
     * en jugadores, las "2 o más palabras" van SIEMPRE atadas a la misma fecha
     * de nacimiento, y eso es lo que sostiene el apareo. Árbitros y DTs no
     * tienen fecha, así que dos palabras sueltas son casi siempre dos nombres
     * de pila: "Belatti, Juan Pablo" comparte juan+pablo con "González, Juan
     * Pablo" y quedaban aparejados como la misma persona.
     *
     * Entonces exigimos además que se toquen los APELLIDOS, en las dos
     * direcciones: alguna palabra del apellido de TM tiene que aparecer en el
     * nombre completo de la base, y alguna del apellido de la base en el
     * nombre completo de TM. Se compara contra el nombre COMPLETO —no campo
     * contra campo— porque cada fuente parte los apellidos compuestos en un
     * lugar distinto (TM "Venturino" / base "Biskupovic Venturino").
     *
     * @param string $tabla 'arbitros' o 'tecnicos'
     */
    private function buscarPersonaRol($tabla, array $datos)
    {
        $tokensTm = $this->tokensNombre($datos['apellido'] . ' ' . $datos['nombre']);
        if (count($tokensTm) < 2) return null;

        $apeTm = $this->tokensNombre($datos['apellido']);

        $cands = $this->candidatosPorNombre($tabla, $datos);

        $mejor = null; $puntaje = 0; $empatados = 0;
        $vueltaMejor = false; $fechaMejor = null;
        foreach ($cands as $c) {
            $vuelta = false;
            if (!empty($datos['nacimiento']) && !empty($c->nacimiento)
                && substr((string) $c->nacimiento, 0, 10) !== $datos['nacimiento']) {
                // Puede ser la misma fecha con el día y el mes cambiados de
                // lugar (ver fechaDadaVuelta): eso no es otra persona, es un
                // dato mal cargado. No lo descartamos, pero queda para revisar.
                $vuelta = ($this->fechaDadaVuelta($datos['nacimiento']) === substr((string) $c->nacimiento, 0, 10));
                if (!$vuelta) continue;   // fechas distintas: no es él
            }

            $tokensBase = $this->tokensNombre($c->apellido . ' ' . $c->nombre);
            $apeBase    = $this->tokensNombre($c->apellido);

            if (!$this->apellidosSeTocan($apeTm, $tokensTm, $apeBase, $tokensBase)) continue;
            // Hermanos con el mismo apellido (y, si hay, la misma fecha).
            if ($this->nombresDePilaChocan($datos['nombre'], $tokensTm, $c->nombre, $tokensBase)) continue;

            $p = count(array_intersect($tokensTm, $tokensBase));
            if ($p > $puntaje) {
                $puntaje = $p; $mejor = $c; $empatados = 1;
                $vueltaMejor = $vuelta; $fechaMejor = $c->nacimiento;
            }
            elseif ($p === $puntaje && $p > 0) { $empatados++; }
        }

        if (!$mejor || $puntaje < 2) return null;

        if ($vueltaMejor) {
            $this->aviso('Fecha de nacimiento dada vuelta: "' . trim($mejor->apellido . ', ' . $mejor->nombre)
                . '" (#' . $mejor->id . ') está en la base como ' . substr((string) $fechaMejor, 0, 10)
                . ' y Transfermarkt dice ' . $datos['nacimiento'] . ' — el mismo día y mes cambiados de lugar. '
                . 'Lo tomo como la misma persona para no duplicarlo; la fecha corregila a mano.');
        }

        return ['id' => (int) $mejor->id, 'base' => trim($mejor->apellido . ', ' . $mejor->nombre),
            'revisar' => ($vueltaMejor || $empatados > 1 || $puntaje < count($tokensTm))];
    }

    /**
     * ¿Los apellidos de las dos fichas se tocan? Ver buscarPersonaRol.
     *
     * Si de algún lado no sale apellido (TM a veces manda todo junto en el
     * nombre), no inventamos: pedimos que el nombre completo sea exactamente
     * el mismo conjunto de palabras.
     */
    private function apellidosSeTocan(array $apeTm, array $tokensTm, array $apeBase, array $tokensBase)
    {
        if (empty($apeTm) || empty($apeBase)) {
            $a = $tokensTm;   sort($a);
            $b = $tokensBase; sort($b);
            return $a === $b;
        }

        return count(array_intersect($apeTm, $tokensBase)) > 0
            && count(array_intersect($apeBase, $tokensTm)) > 0;
    }

    /**
     * ¿La PERSONA ya está en la base, aunque sin el rol que estamos cargando?
     *
     * Una persona = una fila de `personas` con uno o más roles (`jugadors`,
     * `tecnicos`, `arbitros`). buscarPersonaRol() mira SOLO la tabla del rol,
     * así que a un DT que ya estaba cargado como jugador no lo encontraba y se
     * intentaba crear la persona de nuevo, contra el índice único
     * (nombre, apellido, nacimiento). La base rechaza el INSERT con un 1062:
     *
     *   Duplicate entry 'Juan Luciano-Pajuelo Chávez-1974-09-23' (TM 62171)
     *
     * y el partido se quedaba sin DT. Acá buscamos la persona y después se le
     * AGREGA el rol que falta.
     *
     * El criterio es más estricto que en buscarPersonaRol() porque el candidato
     * puede ser cualquiera de las 30.000+ personas, y un apareo equivocado le
     * pega la carrera de uno a la ficha del otro:
     *
     *   1. La MISMA clave que rechaza la base (nombre + apellido + nacimiento).
     *      Si para la base son la misma fila, son la misma persona.
     *   2. Misma fecha de nacimiento + apellidos que se tocan + 2 o más
     *      palabras del nombre en común (el mismo listón de
     *      buscarJugadorExistente, que es seguro porque va atado a la fecha).
     *
     * SIN fecha de nacimiento no aparejamos nada: ahí el nombre solo no alcanza
     * (ver el caso Belatti/González) y, además, sin fecha el índice único ni
     * siquiera choca — crear la persona nueva no rompe nada y el duplicado se
     * ve después en /admin/verificarPersonas.
     *
     * @return array|null  ['id' => persona_id, 'base' => 'Apellido, Nombre', 'como' => motivo]
     */
    private function personaExistenteSinRol(array $datos)
    {
        if (empty($datos['nacimiento'])) return null;
        $nac = $datos['nacimiento'];

        $nombre   = isset($datos['persona']['nombre'])   ? trim((string) $datos['persona']['nombre'])   : '';
        $apellido = isset($datos['persona']['apellido']) ? trim((string) $datos['persona']['apellido']) : '';

        // 1) La clave exacta del índice único.
        if ($nombre !== '' && $apellido !== '') {
            $exacta = DB::table('personas')
                ->where('nombre', $nombre)
                ->where('apellido', $apellido)
                ->where('nacimiento', $nac)
                ->select('id', 'nombre', 'apellido')->first();
            if ($exacta) {
                return ['id' => (int) $exacta->id,
                    'base' => trim($exacta->apellido . ', ' . $exacta->nombre),
                    'como' => 'misma clave nombre + apellido + fecha de nacimiento'];
            }

            // Mismo nombre y apellido exactos, con la fecha dada vuelta: es la
            // misma persona con el dato mal cargado, no una nueva.
            $alReves = $this->fechaDadaVuelta($nac);
            if ($alReves) {
                $vuelta = DB::table('personas')
                    ->where('nombre', $nombre)
                    ->where('apellido', $apellido)
                    ->where('nacimiento', $alReves)
                    ->select('id', 'nombre', 'apellido')->first();
                if ($vuelta) {
                    $this->aviso('Fecha de nacimiento dada vuelta: "' . trim($vuelta->apellido . ', ' . $vuelta->nombre)
                        . '" (persona #' . $vuelta->id . ') está en la base como ' . $alReves
                        . ' y Transfermarkt dice ' . $nac . ' — el mismo día y mes cambiados de lugar. '
                        . 'Uso esa persona para no duplicarla; la fecha corregila a mano.');
                    return ['id' => (int) $vuelta->id,
                        'base' => trim($vuelta->apellido . ', ' . $vuelta->nombre),
                        'como' => 'mismo nombre y apellido, con la fecha de nacimiento dada vuelta'];
                }
            }
        }

        // 2) Misma fecha + apellidos que se tocan + 2 palabras en común.
        $tokensTm = $this->tokensNombre($datos['apellido'] . ' ' . $datos['nombre']);
        if (count($tokensTm) < 2) return null;
        $apeTm = $this->tokensNombre($datos['apellido']);

        $cands = DB::table('personas')
            ->where('nacimiento', $nac)
            ->select('id', 'nombre', 'apellido')->limit(50)->get();

        $mejor = null; $puntaje = 0; $empatados = 0;
        foreach ($cands as $c) {
            $tokensBase = $this->tokensNombre($c->apellido . ' ' . $c->nombre);
            $apeBase    = $this->tokensNombre($c->apellido);
            if (!$this->apellidosSeTocan($apeTm, $tokensTm, $apeBase, $tokensBase)) continue;
            // Mellizos: mismo apellido y fecha, otro nombre de pila.
            if ($this->nombresDePilaChocan($datos['nombre'], $tokensTm, $c->nombre, $tokensBase)) continue;

            $p = count(array_intersect($tokensTm, $tokensBase));
            if ($p > $puntaje) { $puntaje = $p; $mejor = $c; $empatados = 1; }
            elseif ($p === $puntaje && $p > 0) { $empatados++; }
        }

        if (!$mejor || $puntaje < 2) return null;

        if ($empatados > 1) {
            $this->aviso('Hay ' . $empatados . ' personas nacidas el ' . $nac . ' que se parecen a '
                . $datos['apellido'] . ', ' . $datos['nombre'] . '. Uso la #' . $mejor->id . ' pero revisalo.');
        }

        return ['id' => (int) $mejor->id,
            'base' => trim($mejor->apellido . ', ' . $mejor->nombre),
            'como' => 'misma fecha de nacimiento y ' . $puntaje . ' palabras del nombre en común'];
    }

    private function guardarMapeoArbitro($tmId, $arbitroId, $nombre, $origen, $revisar)
    {
        DB::table('arbitro_tm')->updateOrInsert(
            ['tm_referee_id' => (string) $tmId],
            ['arbitro_id' => (int) $arbitroId, 'nombre_tm' => $nombre, 'origen' => $origen,
                'revisar' => $revisar ? 1 : 0, 'updated_at' => now(), 'created_at' => now()]
        );
        if ($this->mapaArbitros !== null) $this->mapaArbitros[(string) $tmId] = (int) $arbitroId;
    }

    /**
     * Rol del árbitro. Devuelve un valor del enum de `partido_arbitros`:
     * 'Principal', 'Linea 1', 'Linea 2', 'Cuarto', 'VAR'  — SIN acento, y no
     * existe 'Desconocido'. Cualquier otra cosa la rechaza la base.
     *
     * Devuelve null si no reconoce el texto: ahí `planArbitros` asigna por
     * posición en vez de inventar un rol. Antes caía todo a 'Principal' y
     * podías terminar con cuatro principales en el mismo partido.
     */
    private function rolArbitro($txt)
    {
        $t = mb_strtolower(trim((string) $txt));
        if ($t === '') return null;

        // VAR primero: "video assistant referee" contiene "assistant".
        if (mb_strpos($t, 'var') !== false || mb_strpos($t, 'video') !== false) return 'VAR';

        if (mb_strpos($t, 'fourth') !== false || mb_strpos($t, '4th') !== false
            || mb_strpos($t, 'cuarto') !== false || mb_strpos($t, 'vierter') !== false) return 'Cuarto';

        if (mb_strpos($t, 'assistant') !== false || mb_strpos($t, 'asistente') !== false
            || mb_strpos($t, 'linesman') !== false || mb_strpos($t, 'línea') !== false
            || mb_strpos($t, 'linea') !== false || mb_strpos($t, 'assistent') !== false) {
            if (mb_strpos($t, '2') !== false || mb_strpos($t, 'second') !== false
                || mb_strpos($t, 'segundo') !== false || mb_strpos($t, 'zweiter') !== false) return 'Linea 2';
            return 'Linea 1';
        }

        if (mb_strpos($t, 'referee') !== false || mb_strpos($t, 'árbitro') !== false
            || mb_strpos($t, 'arbitro') !== false || mb_strpos($t, 'main') !== false
            || mb_strpos($t, 'principal') !== false || mb_strpos($t, 'schiedsrichter') !== false) {
            return 'Principal';
        }

        return null;
    }

    /** Los roles válidos de `partido_arbitros.tipo`. */
    private static $rolesArbitro = ['Principal', 'Linea 1', 'Linea 2', 'Cuarto', 'VAR'];

    /**
     * `refereeIds` de tmapi NO es una lista: es un objeto donde CADA CLAVE dice
     * el rol. Confirmado en Aldosivi-Unión (fecha 6, Clausura 2026):
     *
     *   refereeId 54272 (Amiconi) · secondRefereeAssistantId 69495 (Viglietti)
     *   firstVideoAssistantId 21416 · secondVideoAssistantId 65524
     *
     * y coincide con livefutbol: Amiconi principal, Viglietti asistente 2.
     * Los que TM no tiene vienen en null (acá faltaba el asistente 1, Castelli).
     *
     * OJO: iterar esto con foreach sobre los VALORES tira las claves, que son
     * el dato. Fue exactamente el bug que puso a Viglietti como VAR.
     *
     * 'AVAR' y los jueces de gol no existen en el enum de `partido_arbitros`.
     */
    private static $clavesArbitroTm = [
        'refereeId'                => 'Principal',
        'firstRefereeAssistantId'  => 'Linea 1',
        'secondRefereeAssistantId' => 'Linea 2',
        'fourthOfficialId'         => 'Cuarto',
        'firstVideoAssistantId'    => 'VAR',
        'secondVideoAssistantId'   => 'AVAR',
        'firstGoalJudgeId'         => 'Juez de gol 1',
        'secondGoalJudgeId'        => 'Juez de gol 2',
    ];

    /**
     * Roles que Transfermarkt manda, no entran en el enum, y encima se quieren
     * silenciar. Vacío a propósito: el usuario prefiere que le avise siempre
     * (ago-2026), aunque el AVAR no lo vaya a cargar — sirve para saber que el
     * dato existía. Si algún aviso se vuelve puro ruido, sumar el rol acá.
     */
    private static $rolesArbitroIgnorados = [];

    /**
     * Orden en que Transfermarkt lista la terna cuando NO manda el rol.
     * Observado en Aldosivi-Unión (fecha 6, Clausura 2026) y confirmado contra
     * livefutbol: Amiconi principal, Viglietti asistente 2 — cae en la posición
     * 4 con este orden, no con el del enum.
     *
     * Es una inferencia por posición, no un dato: si TM omite a alguien o
     * cambia el orden, se corre todo. Por eso lo cargado así va marcado como
     * dudoso y con aviso.
     */
    private static $ordenArbitroTm = ['Principal', 'VAR', 'Linea 1', 'Linea 2', 'Cuarto'];

    // ═══════════════════════ JUGADORES: RESOLVER Y CREAR ═══════════════════

    /**
     * Baja los perfiles de a 50 con /players?ids[]=
     *
     * Público porque la reparación de nombres los necesita sin bajar ningún
     * partido: `$avisos` es una propiedad con valor inicial, así que se puede
     * usar una instancia suelta sólo para esto.
     */
    public function traerPerfiles(array $ids, array &$informe)
    {
        $out = [];
        foreach (array_chunk(array_values($ids), 50) as $tanda) {
            $qs = implode('&', array_map(function ($id) { return 'ids[]=' . urlencode($id); }, $tanda));
            $json = HttpHelper::getJson(self::TMAPI . '/players?' . $qs);
            $informe['llamadas']++;
            if (!is_array($json) || empty($json)) {
                $this->aviso('No pude bajar los perfiles de ' . count($tanda) . ' jugador(es).');
                continue;
            }
            $data = isset($json['data']) ? $json['data'] : $json;

            // La API devuelve o bien una lista, o bien un mapa id => perfil.
            if (isset($data['players']) && is_array($data['players'])) $data = $data['players'];
            foreach ($data as $clave => $perfil) {
                if (!is_array($perfil)) continue;
                $id = $this->valor($perfil, ['id', 'playerId']);
                if ($id === null && !is_int($clave)) $id = $clave;
                if ($id === null) continue;
                $out[(string) $id] = $perfil;
            }
        }
        return $out;
    }

    /**
     * Devuelve el jugador_id para un tm_player_id. Si el jugador no existe en
     * la base, lo crea (persona + jugadors) con los datos del perfil y lo deja
     * marcado para revisar.
     */
    private function resolverJugador($tmId, array $perfil, $escribir)
    {
        $datos = $this->personaDesdePerfil($perfil);
        $etiqueta = trim($datos['apellido'] . ', ' . $datos['nombre']) . ' (TM ' . $tmId . ')';

        // ¿Ya lo tenemos, aunque sin mapear?
        $existente = $this->buscarJugadorExistente($datos, $tmId);
        if ($existente) {
            if ($escribir) {
                $this->guardarMapeoJugador($tmId, $existente['jugador_id'], $datos['name'], 'auto', $existente['revisar']);
            }
            if ($existente['revisar']) {
                $this->aviso('Aparejé a ' . $etiqueta . ' con el jugador #' . $existente['jugador_id']
                    . ' (' . $existente['base'] . ') por ' . $existente['como'] . '. Confirmalo en "jugadores por revisar".');
            }
            return ['jugador_id' => (int) $existente['jugador_id'], 'creado' => false,
                'descripcion' => $etiqueta . ' — ya existía como "' . $existente['base'] . '" (' . $existente['como'] . ')'];
        }

        if (!$escribir) {
            // Vista previa: no creamos nada, pero le damos un id negativo para
            // que igual aparezca en la alineación y en las incidencias.
            $ficticio = $this->proximoPreview--;
            $this->nombresPreview[$ficticio] = ($datos['name'] !== '' ? $datos['name'] : $datos['apellido']) . ' · nuevo';
            $this->tiposPreview[$ficticio] = isset($datos['jugador']['tipoJugador']) ? $datos['jugador']['tipoJugador'] : '';
            return ['jugador_id' => $ficticio, 'creado' => true, 'descripcion' => $etiqueta . ' — SE CREARÍA'
                . ($datos['nacimiento'] ? ' · ' . $datos['nacimiento'] : ' · sin fecha de nacimiento')
                . ($datos['nacionalidad'] ? ' · ' . $datos['nacionalidad'] : ' · sin nacionalidad')
                . ($datos['portrait'] ? ' · con foto' : ' · sin foto')];
        }

        if ($datos['name'] === '' || $datos['apellido'] === '') {
            $this->aviso('Perfil TM ' . $tmId . ' sin nombre utilizable: no lo creo.');
            return ['jugador_id' => null, 'creado' => false, 'descripcion' => $etiqueta];
        }

        try {
            // La persona puede estar cargada con otro rol (un DT o un árbitro
            // que también jugó). Ver personaExistenteSinRol().
            $libre = $this->personaExistenteSinRol($datos);
            if ($libre) {
                $persona = Persona::findOrFail($libre['id']);
                // La persona ya tiene ficha de jugador y esa ficha es de OTRO id
                // de TM: es otra persona (Raúl / Sergio Domínguez Carral, mismos
                // apellidos y misma fecha). No se reusa: se crea una nueva.
                if ($persona->jugador && $this->fichaDeOtroTm((int) $persona->jugador->id, $tmId)) {
                    $this->aviso('"' . $libre['base'] . '" (persona #' . $libre['id'] . ') se parece a ' . $etiqueta
                        . ', pero su ficha de jugador ya es de otro id de TM: creo una persona nueva.');
                    $libre = null;
                }
            }
            if ($libre) {
                // (persona ya cargada con otro rol)
            } else {
                $foto = $this->descargarFoto($datos['portrait'], $etiqueta);
                if ($foto) $datos['persona']['foto'] = $foto;
                $persona = Persona::create($datos['persona']);
            }

            $jugador = $persona->jugador ?: $persona->jugador()->create($datos['jugador']);
            $this->guardarMapeoJugador($tmId, $jugador->id, $datos['name'], 'auto', true);
            if ($libre) {
                $this->aviso($etiqueta . ' ya estaba cargado como persona #' . $libre['id'] . ' (' . $libre['base'] . ', '
                    . $libre['como'] . '): le agregué el rol de jugador (#' . $jugador->id . ') en vez de duplicarlo. '
                    . 'Confirmalo en "jugadores por revisar".');
            }
            if (!$libre) $this->avisarApellidoParecido($datos, 'jugador', (int) $persona->id);

            return ['jugador_id' => (int) $jugador->id, 'creado' => true, 'descripcion' => $etiqueta
                . ($libre ? ' — rol de jugador agregado a la persona #' . $libre['id'] : ' — creado') . ' #' . $jugador->id];
        } catch (\Exception $e) {
            $this->aviso('No pude crear al jugador ' . $etiqueta . ': ' . $e->getMessage());
            return ['jugador_id' => null, 'creado' => false, 'descripcion' => $etiqueta];
        }
    }

    /**
     * Busca en la base a un jugador que ya tengamos cargado, sin depender de
     * que el nombre esté partido igual que en Transfermarkt.
     *
     * El problema real: los apellidos compuestos se reparten distinto en cada
     * fuente. Marko Biskupović figura en la base como apellido
     * "Biskupovic Venturino" / nombre "Marko Andrés", y en Transfermarkt como
     * apellido "Venturino" / nombre "Marko Andrés Biskupović". Comparando el
     * apellido tal cual, no matchean, y el jugador se duplica.
     *
     * Entonces no comparamos campo contra campo: juntamos nombre y apellido,
     * los partimos en palabras, les sacamos acentos y diacríticos (Biskupović
     * -> biskupovic) y contamos cuántas palabras comparten.
     *
     *   fecha de nacimiento igual + 2 o más palabras en común -> es él, seguro
     *   fecha de nacimiento igual + 1 palabra                 -> probablemente,
     *                                                            queda para revisar
     *   sin fecha en la base + nombre completo idéntico       -> probablemente,
     *                                                            queda para revisar
     *
     * Devuelve null si no hay nada parecido: ahí sí se crea.
     */
    private function buscarJugadorExistente(array $datos, $tmId = null)
    {
        $tokensTm = $this->tokensNombre($datos['apellido'] . ' ' . $datos['nombre']);
        if (count($tokensTm) < 2) return null;

        // ── 1) Mismo día de nacimiento ────────────────────────────────────
        if (!empty($datos['nacimiento'])) {
            $r = $this->mejorJugadorPorFecha($datos['nacimiento'], $tokensTm, $datos['nombre'], $datos['apellido'], $tmId);
            $mejor = $r['mejor']; $puntaje = $r['puntaje']; $empatados = $r['empatados'];
            $this->avisarMellizos($datos, $r['mellizos']);

            // Hacen falta DOS palabras en común. Con una sola no alcanza: dos
            // personas distintas pueden haber nacido el mismo día y llamarse
            // las dos "José". Un apareo equivocado le pega los partidos de uno
            // a la ficha del otro — es mucho peor que un duplicado, que se ve
            // en "jugadores por revisar" y se arregla.
            if ($mejor && $puntaje >= 2) {
                $base = trim($mejor->apellido . ', ' . $mejor->nombre);
                if ($empatados > 1) {
                    $this->aviso('Hay ' . $empatados . ' jugadores nacidos el ' . $datos['nacimiento']
                        . ' que se parecen a ' . $datos['apellido'] . ', ' . $datos['nombre']
                        . '. Uso el primero (#' . $mejor->id . ') pero revisalo.');
                }
                return ['jugador_id' => (int) $mejor->id, 'base' => $base,
                    'revisar' => ($empatados > 1),
                    'como' => 'misma fecha de nacimiento y ' . $puntaje . ' palabras del nombre en común'];
            }

            if ($mejor && $puntaje === 1) {
                $this->aviso('Ojo: ' . trim($mejor->apellido . ', ' . $mejor->nombre) . ' (#' . $mejor->id
                    . ') nació el mismo día que ' . $datos['apellido'] . ', ' . $datos['nombre']
                    . ' pero sólo comparten una palabra del nombre. NO los uní: si son la misma persona, '
                    . 'unificalos a mano.');
            }

            // ── 1b) La misma fecha con el día y el mes al revés ────────────
            // Facundo Sava (TM 3709): TM dice 1974-03-07 y la base lo tiene
            // en 1974-07-03. Es la misma fecha con los dos números cambiados
            // de lugar — la firma de una carga vieja donde un d/m/Y se parseó
            // como m/d/Y. Sin esto la ficha no se encuentra y el importador
            // ofrece CREARLA de nuevo, con foto y todo.
            //
            // Acá la fecha ya no sostiene el apareo como en (1), así que se
            // pide además que los apellidos se toquen y que no haya empate.
            // Siempre queda para revisar, y la fecha NO se corrige sola: la
            // que está mal puede ser la nuestra o la de Transfermarkt (a los
            // partidos postergados TM también les deja el dato viejo).
            $alReves = $this->fechaDadaVuelta($datos['nacimiento']);
            if ($alReves) {
                $r = $this->mejorJugadorPorFecha($alReves, $tokensTm, $datos['nombre'], $datos['apellido'], $tmId);
                $apeTm = $this->tokensNombre($datos['apellido']);
                if ($r['mejor'] && $r['puntaje'] >= 2 && $r['empatados'] === 1
                    && $this->apellidosSeTocan($apeTm, $tokensTm,
                        $this->tokensNombre($r['mejor']->apellido),
                        $this->tokensNombre($r['mejor']->apellido . ' ' . $r['mejor']->nombre))) {
                    $base = trim($r['mejor']->apellido . ', ' . $r['mejor']->nombre);
                    $this->aviso('Fecha de nacimiento dada vuelta: "' . $base . '" (#' . $r['mejor']->id
                        . ') está en la base como ' . $alReves . ' y Transfermarkt dice ' . $datos['nacimiento']
                        . ' — el mismo día y mes cambiados de lugar. Lo tomo como la misma persona para no '
                        . 'duplicarlo, pero la fecha no la toco: corregila a mano si la que está bien es la de '
                        . 'Transfermarkt. Confirmalo en "jugadores por revisar".');
                    return ['jugador_id' => (int) $r['mejor']->id, 'base' => $base, 'revisar' => true,
                        'como' => 'mismo nombre y la fecha de nacimiento con el día y el mes cambiados de lugar'];
                }
            }
        }

        // ── 2) En la base no tiene fecha cargada ──────────────────────────
        // Sólo aceptamos si el nombre completo es exactamente el mismo conjunto
        // de palabras. Y queda marcado para revisar igual.
        foreach ($this->candidatosPorNombre('jugadors', $datos) as $c) {
            if (!empty($c->nacimiento)) continue;   // si tiene fecha y no matcheó arriba, no es él
            if ($this->fichaDeOtroTm((int) $c->id, $tmId)) continue;
            $tokensBase = $this->tokensNombre($c->apellido . ' ' . $c->nombre);
            sort($tokensBase);
            $tm = $tokensTm; sort($tm);
            if ($tokensBase === $tm) {
                return ['jugador_id' => (int) $c->id, 'base' => trim($c->apellido . ', ' . $c->nombre),
                    'revisar' => true, 'como' => 'mismo nombre completo, sin fecha de nacimiento en la base'];
            }
        }

        return null;
    }

    /**
     * El jugador de la base nacido en $fecha que más palabras del nombre
     * comparte con $tokensTm. Quién es quién lo decide el que llama: acá sólo
     * se cuenta.
     *
     * Los que comparten el apellido pero tienen OTRO nombre de pila no
     * compiten: son mellizos (ver nombresDePilaChocan) y vuelven aparte en
     * 'mellizos' para avisar.
     *
     * Y al revés (oct-2026): los que NO comparten ningún apellido tampoco
     * compiten, aunque coincidan en dos palabras. Jesse González (TM 263770,
     * "José Luis | González Gudina") y José Gayà ("José Luis | Gayà Peña")
     * nacieron los dos el 25/05/1995: "jose" + "luis" sumaban 2 palabras en
     * común, el apareo los daba por la misma persona sin marcarlo para
     * revisar, y los partidos del arquero de Dallas se le cargaban a Gayà.
     * Dos palabras del nombre de pila no prueban nada. Mismo criterio que
     * buscarPersonaRol() (apellidosSeTocan).
     *
     * @return array ['mejor' => fila|null, 'puntaje' => int, 'empatados' => int, 'mellizos' => fila[]]
     */
    private function mejorJugadorPorFecha($fecha, array $tokensTm, $nombreTm = null, $apellidoTm = null, $tmId = null)
    {
        $apeTm = $apellidoTm !== null ? $this->tokensNombre($apellidoTm) : null;

        $cands = DB::table('jugadors')
            ->join('personas', 'personas.id', '=', 'jugadors.persona_id')
            ->where('personas.nacimiento', $fecha)
            ->select('jugadors.id', 'personas.apellido', 'personas.nombre')
            ->limit(50)->get();

        $mejor = null; $puntaje = 0; $empatados = 0; $mellizos = [];
        foreach ($cands as $c) {
            // La ficha ya es de OTRO jugador de TM: no puede ser éste. Ver
            // fichaDeOtroTm() (mellizos Quina).
            if ($this->fichaDeOtroTm((int) $c->id, $tmId)) {
                $tokensBase = $this->tokensNombre($c->apellido . ' ' . $c->nombre);
                if (count(array_intersect($tokensTm, $tokensBase)) >= 2) {
                    $this->aviso('La ficha "' . trim($c->apellido . ', ' . $c->nombre) . '" (#' . $c->id . ') nació el '
                        . 'mismo día y se parece a TM ' . $tmId . ', pero ya está atada a otro jugador de TM: no la uso.');
                }
                continue;
            }
            $tokensBase = $this->tokensNombre($c->apellido . ' ' . $c->nombre);
            if ($apeTm !== null
                && !$this->apellidosSeTocan($apeTm, $tokensTm, $this->tokensNombre($c->apellido), $tokensBase)) {
                continue;   // ningún apellido en común: es otra persona
            }
            $p = count(array_intersect($tokensTm, $tokensBase));
            if ($p > 0 && $nombreTm !== null
                && $this->nombresDePilaChocan($nombreTm, $tokensTm, $c->nombre, $tokensBase)) {
                $mellizos[] = $c;
                continue;
            }
            if ($p > $puntaje) { $puntaje = $p; $mejor = $c; $empatados = 1; }
            elseif ($p === $puntaje && $p > 0) { $empatados++; }
        }

        return ['mejor' => $mejor, 'puntaje' => $puntaje, 'empatados' => $empatados, 'mellizos' => $mellizos];
    }

    /**
     * ¿Los nombres de pila dicen que son DOS personas? (sep-2026)
     *
     * Mellizos: Miguel y Javier Flaño (Osasuna) nacieron el mismo día y se
     * llaman los dos "Flaño Bezunartea". El apareo por fecha + 2 palabras en
     * común los daba por la misma persona — las dos palabras eran el
     * apellido —, el id de TM de Javier quedaba atado a la ficha de Miguel y
     * en cada partido que jugaron juntos Javier desaparecía de la alineación
     * y su "Entra" se le pegaba a Miguel (control "Titular que entra").
     *
     * Chocan cuando NINGUNA palabra del nombre de pila de un lado aparece en
     * el nombre completo del otro, en las dos direcciones. Se mira contra el
     * nombre completo, no nombre contra nombre, porque TM a veces manda un
     * apellido dentro del nombre (Biskupović: "Marko Andrés Biskupović") y
     * ahí "marko" igual aparece del otro lado.
     *
     * Si de algún lado no hay nombre de pila, no se puede decir nada: false.
     * Un apodo cargado como nombre ("Kun" / "Sergio") también choca y termina
     * en una ficha nueva — un duplicado se ve y se fusiona; un apareo
     * equivocado le pega la carrera de uno al otro en silencio.
     */
    private function nombresDePilaChocan($nombreTm, array $tokensTm, $nombreBase, array $tokensBase)
    {
        $pilaTm   = $this->tokensNombre($nombreTm);
        $pilaBase = $this->tokensNombre($nombreBase);
        if (empty($pilaTm) || empty($pilaBase)) return false;

        return count(array_intersect($pilaTm, $tokensBase)) === 0
            && count(array_intersect($pilaBase, $tokensTm)) === 0;
    }

    /**
     * ¿La ficha ya está atada a OTRO id de Transfermarkt? (oct-2026)
     *
     * Un id de TM es una persona y una ficha es una persona: si la ficha ya
     * tiene su id, otro id no puede caer ahí. Mellizos Quina: Nelinho (TM
     * 82584, "Nelinho Minzún Quina Asín") y Minzum (TM 104415, "Minzum Nelinho
     * Quina Asín") nacieron el mismo día, en Lima, y tienen los mismos nombres
     * al revés. Ningún freno por nombre los separa: por fecha + palabras en
     * común, Minzum caía en la ficha de Nelinho, y en cada partido de Ayacucho
     * se cargaba Nelinho con el 20.
     *
     * Mira `jugador_tm` y `jugadors.transfermarkt_url`. Sin $tmId (llamadas
     * viejas) no frena nada. Si TM tuviera dos perfiles de la misma persona,
     * esto termina en una ficha duplicada: se ve y se fusiona, que es mejor
     * que pegarle la carrera de uno al otro.
     */
    private function fichaDeOtroTm($jugadorId, $tmId)
    {
        if ($tmId === null || $tmId === '') return false;
        $tmId = (string) $tmId;

        if (!isset($this->duenoTmDeFicha[$jugadorId])) {
            $ids = DB::table('jugador_tm')->where('jugador_id', $jugadorId)
                ->pluck('tm_player_id')->map(function ($x) { return (string) $x; })->all();
            $url = DB::table('jugadors')->where('id', $jugadorId)->value('transfermarkt_url');
            if ($url && preg_match('~/spieler/(\d+)~', $url, $m)) $ids[] = $m[1];
            $this->duenoTmDeFicha[$jugadorId] = array_values(array_unique($ids));
        }

        foreach ($this->duenoTmDeFicha[$jugadorId] as $otro) {
            if ($otro !== $tmId) return true;
        }
        return false;
    }

    /** Cache de fichaDeOtroTm(): jugador_id => ids de TM atados. */
    private $duenoTmDeFicha = [];

    /** Avisa, una vez, que hay un posible mellizo al que NO se aparejó. */
    private function avisarMellizos(array $datos, array $mellizos)
    {
        foreach ($mellizos as $c) {
            $this->aviso('Posibles mellizos: ' . trim($datos['apellido'] . ', ' . $datos['nombre'])
                . ' nació el mismo día (' . $datos['nacimiento'] . ') y comparte apellido con "'
                . trim($c->apellido . ', ' . $c->nombre) . '" (#' . $c->id . '), pero el nombre de pila es otro. '
                . 'Los trato como DOS personas. Si en realidad es el mismo, fusionalos en Verificar personas.');
        }
    }

    /**
     * Dos ids de Transfermarkt que juegan el MISMO partido no pueden ser la
     * misma persona. Si están atados a la misma ficha, uno de los dos mapeos
     * está mal (caso Flaño: mellizos; ver nombresDePilaChocan).
     *
     * Antes la alineación se quedaba con el primero y salteaba al segundo; sus
     * cambios, goles y tarjetas igual se cargaban, pero sobre la ficha del
     * otro. Ahora se decide quién es el dueño de la ficha:
     *
     *   1. el id que figura en `jugadors.transfermarkt_url` de la ficha;
     *   2. si no, el único nacido el mismo día que dice la ficha;
     *   3. si no, el único cuyo nombre de pila no choca con el de la ficha;
     *   4. si no, el único cuyo PRIMER nombre de pila es el de la ficha.
     *
     * El 2 se agregó en oct-2026 por los Quina (Universitario–Ayacucho, partido
     * 52204): la ficha #15590 es "Quina Asín, Nelinho Minzúm" y el otro se
     * llama "Minzum Quina". Los nombres de pila de los DOS aparecen en la
     * ficha, así que el paso 3 no podía elegir y el de Ayacucho quedaba afuera.
     * La fecha sí los separa (Nelinho es de 1987). Con mellizos —misma fecha—
     * el paso 2 no decide y se sigue con el 3, como antes.
     *
     * Los demás se sueltan de la ficha (se borra su fila de `jugador_tm`) y se
     * aparejan de nuevo desde el perfil — con el freno de mellizos puesto, eso
     * termina en su propia ficha. Si no se puede decidir, sólo se avisa y queda
     * como antes.
     *
     * Lo que ya estaba cargado de partidos viejos NO se mueve: queda en la
     * ficha del dueño y se pasa con Mover registros.
     */
    private function separarMapeosCruzados(array $idsTm, array $mapa, $escribir, $crear, array &$informe, array &$nuevos)
    {
        $porFicha = [];
        foreach ($idsTm as $id) {
            $id = (string) $id;
            if (isset($mapa[$id]) && (int) $mapa[$id] > 0) $porFicha[(int) $mapa[$id]][] = $id;
        }
        $porFicha = array_filter($porFicha, function ($ids) { return count($ids) > 1; });
        if (empty($porFicha)) return $mapa;

        $fichas = DB::table('jugadors')
            ->join('personas', 'personas.id', '=', 'jugadors.persona_id')
            ->whereIn('jugadors.id', array_keys($porFicha))
            ->select('jugadors.id', 'jugadors.transfermarkt_url', 'personas.apellido', 'personas.nombre',
                'personas.nacimiento')
            ->get()->keyBy('id');

        $perfiles = null;
        foreach ($porFicha as $jid => $ids) {
            $f = isset($fichas[$jid]) ? $fichas[$jid] : null;
            if (!$f) continue;
            $base = trim($f->apellido . ', ' . $f->nombre);

            // Los perfiles de TM (también hacen falta para resolver a los que se sueltan).
            if ($perfiles === null) {
                $todos = [];
                foreach ($porFicha as $lista) foreach ($lista as $x) $todos[] = $x;
                $perfiles = $this->traerPerfiles($todos, $informe);
            }
            $datosDe = [];
            foreach ($ids as $id) {
                if (isset($perfiles[$id])) $datosDe[$id] = $this->personaDesdePerfil($perfiles[$id]);
            }
            $dueno = $this->duenoDeFicha($f, $ids, $datosDe)['dueno'];

            if ($dueno === null) {
                $this->aviso('Los jugadores TM ' . implode(' y ', $ids) . ' juegan este partido y están atados a la '
                    . 'misma ficha #' . $jid . ' ("' . $base . '"): son personas distintas, pero no pude decidir cuál '
                    . 'es el dueño de la ficha. Cargo sólo al primero; corregí el mapeo en Jugadores por revisar.');
                continue;
            }

            foreach ($ids as $id) {
                if ($id === $dueno) continue;
                $quien = isset($datosDe[$id]) ? trim($datosDe[$id]['apellido'] . ', ' . $datosDe[$id]['nombre']) : 'TM ' . $id;

                if (!isset($perfiles[$id]) || !$crear) {
                    $this->aviso('"' . $quien . '" (TM ' . $id . ') está atado a la ficha de "' . $base . '" (#' . $jid
                        . ', TM ' . $dueno . ') y los dos juegan este partido: son dos personas. '
                        . (!$crear ? 'La creación automática está apagada, ' : 'No pude bajar su perfil, ')
                        . 'así que no lo separo: queda afuera de la alineación.');
                    continue;
                }

                unset($mapa[$id]);
                if ($escribir) {
                    DB::table('jugador_tm')->where('tm_player_id', $id)->where('jugador_id', $jid)->delete();
                    if ($this->mapaJugadores !== null) unset($this->mapaJugadores[$id]);
                }

                $res = $this->resolverJugador($id, $perfiles[$id], $escribir);
                if (!$res['jugador_id'] || (int) $res['jugador_id'] === (int) $jid) {
                    $this->aviso('No pude separar a "' . $quien . '" (TM ' . $id . ') de la ficha #' . $jid
                        . ' ("' . $base . '"): queda afuera de la alineación. Crealo a mano.');
                    continue;
                }
                $mapa[$id] = (int) $res['jugador_id'];
                if ($res['creado']) $nuevos[] = $res['descripcion'];

                $this->aviso('Mellizos / mapeo cruzado: "' . $quien . '" (TM ' . $id . ') estaba atado a la ficha #'
                    . $jid . ' ("' . $base . '", que es TM ' . $dueno . ') y los dos juegan este partido. '
                    . ($escribir ? 'Lo solté de esa ficha y quedó en: ' : 'Al guardar lo suelto de esa ficha: ')
                    . $res['descripcion'] . '. Sus partidos anteriores siguen en la ficha #' . $jid
                    . ': pasalos con Mover registros.');
            }
        }

        return $mapa;
    }

    /**
     * Entre varios ids de TM atados a la misma ficha, ¿cuál es el dueño?
     *
     *   1. el id que figura en `jugadors.transfermarkt_url` de la ficha;
     *   2. si no, el único nacido el día que dice la ficha;
     *   3. si no, el único cuyo nombre de pila no choca con el de la ficha;
     *   4. si no, el único cuyo PRIMER nombre de pila es el de la ficha
     *      (mellizos Quina: "Nelinho Minzún" / "Minzum Nelinho");
     *   5. si no, el único con el nombre completo idéntico al de la ficha.
     *
     * Los pasos 2-4 sólo deciden si están los perfiles de TODOS los ids.
     *
     * @param  object $f        fila con transfermarkt_url, apellido, nombre, nacimiento
     * @param  string[] $ids    ids de TM (string)
     * @param  array  $datosDe  id => personaDesdePerfil()
     * @return array ['dueno' => string|null, 'motivo' => string]
     */
    private function duenoDeFicha($f, array $ids, array $datosDe)
    {
        if ($f->transfermarkt_url && preg_match('~/spieler/(\d+)~', $f->transfermarkt_url, $m)
            && in_array($m[1], $ids, true)) {
            return ['dueno' => $m[1], 'motivo' => 'es el id guardado en la ficha'];
        }
        if (count($datosDe) !== count($ids)) {
            return ['dueno' => null, 'motivo' => 'falta el perfil de TM de alguno'];
        }

        $nacFicha = !empty($f->nacimiento) ? substr((string) $f->nacimiento, 0, 10) : '';
        if ($nacFicha !== '' && $nacFicha !== '0000-00-00') {
            $mismaFecha = [];
            foreach ($datosDe as $id => $d) {
                if (!empty($d['nacimiento']) && substr((string) $d['nacimiento'], 0, 10) === $nacFicha) $mismaFecha[] = (string) $id;
            }
            if (count($mismaFecha) === 1) return ['dueno' => $mismaFecha[0], 'motivo' => 'el único nacido el día de la ficha'];
        }

        $tokensBase = $this->tokensNombre($f->apellido . ' ' . $f->nombre);
        $cuadran = [];
        foreach ($datosDe as $id => $d) {
            $tokensTm = $this->tokensNombre($d['apellido'] . ' ' . $d['nombre']);
            if (!$this->nombresDePilaChocan($d['nombre'], $tokensTm, $f->nombre, $tokensBase)) $cuadran[] = (string) $id;
        }
        if (count($cuadran) === 1) return ['dueno' => $cuadran[0], 'motivo' => 'el único con el nombre de pila de la ficha'];

        $pilaFicha = $this->tokensNombre($f->nombre);
        $primero = $pilaFicha ? reset($pilaFicha) : null;
        if ($primero !== null) {
            $coinciden = [];
            foreach ($datosDe as $id => $d) {
                $pila = $this->tokensNombre($d['nombre']);
                if ($pila && reset($pila) === $primero) $coinciden[] = (string) $id;
            }
            if (count($coinciden) === 1) return ['dueno' => $coinciden[0], 'motivo' => 'el único con el primer nombre de la ficha'];
        }

        // 5) El único con el nombre completo IDÉNTICO al de la ficha (mismas
        // palabras, sin importar el orden ni cómo se partió apellido/nombre).
        // «Álvarez, Juan Pablo» contra «Mosquera Álvarez, Juan Alberto»: el
        // «juan» compartido hacía que los dos pasaran el paso 3.
        $ficha = $tokensBase; sort($ficha);
        $iguales = [];
        foreach ($datosDe as $id => $d) {
            $t = $this->tokensNombre($d['apellido'] . ' ' . $d['nombre']); sort($t);
            if ($t === $ficha) $iguales[] = (string) $id;
        }
        if (count($iguales) === 1) return ['dueno' => $iguales[0], 'motivo' => 'el único con el nombre completo de la ficha'];

        return ['dueno' => null, 'motivo' => 'ningún dato distingue cuál es el de la ficha'];
    }

    /**
     * Clasifica las fichas con más de un id de TM (pantalla Fichas mezcladas).
     * Una llamada cada 50 ids. No escribe nada.
     *
     *   'misma'  : los perfiles son la misma persona (TM la tiene duplicada):
     *              misma fecha, mismos nombres de pila y apellidos parecidos
     *              (Guruceaga / Guruzeaga, los dos «Yomar Rocha»).
     *   'dos'    : personas distintas y se sabe cuál es el dueño de la ficha;
     *              'separar' son los demás ids.
     *   'dudosa' : no se puede decidir solo.
     *
     * @param  object[] $filas  jugador_id, tm_player_id, nombre_tm, transfermarkt_url, apellido, nombre, nacimiento
     * @return array jugador_id => ['tipo', 'motivo', 'dueno', 'separar' => string[], 'tm' => [id => datos], 'ficha' => obj]
     */
    public function clasificarFichasMezcladas(array $filas, array &$informe)
    {
        $porFicha = []; $fichas = []; $todos = [];
        foreach ($filas as $r) {
            $porFicha[(int) $r->jugador_id][] = (string) $r->tm_player_id;
            $fichas[(int) $r->jugador_id] = $r;
            $todos[(string) $r->tm_player_id] = true;
        }
        $perfiles = $todos ? $this->traerPerfiles(array_keys($todos), $informe) : [];

        $out = [];
        foreach ($porFicha as $jid => $ids) {
            $ids = array_values(array_unique($ids));
            $f = $fichas[$jid];
            $datosDe = [];
            foreach ($ids as $id) {
                if (isset($perfiles[$id])) $datosDe[$id] = $this->personaDesdePerfil($perfiles[$id]);
            }
            $res = ['tipo' => 'dudosa', 'motivo' => '', 'dueno' => null, 'separar' => [], 'tm' => [], 'ficha' => $f];
            foreach ($datosDe as $id => $d) {
                $res['tm'][(string) $id] = ['apellido' => $d['apellido'], 'nombre' => $d['nombre'],
                    'nacimiento' => $d['nacimiento']];
            }

            if (count($datosDe) !== count($ids)) {
                $res['motivo'] = 'no pude bajar el perfil de TM de alguno';
                $out[$jid] = $res;
                continue;
            }

            // A uno le falta la fecha en TM y el primer nombre coincide: puede
            // ser la misma persona con un perfil incompleto (Bautista Fuentes:
            // «Fuentes, Marco» sin fecha / «Bautista Fuentes, Marco Antonio»).
            // Ni «misma» ni «dos»: se mira a mano.
            $sinFecha = false; $primeros = [];
            foreach ($datosDe as $id => $d) {
                if (empty($d['nacimiento'])) $sinFecha = true;
                $pila = $this->tokensNombre($d['nombre']);
                $primeros[$pila ? reset($pila) : ''] = true;
            }
            if ($sinFecha && count($primeros) === 1) {
                $res['motivo'] = 'a uno le falta la fecha en TM y tienen el mismo nombre: puede ser la misma persona';
                $out[$jid] = $res;
                continue;
            }

            // ¿La misma persona con dos perfiles?
            $misma = true; $ref = null;
            foreach ($datosDe as $id => $d) {
                if ($ref === null) { $ref = $d; continue; }
                // En ORDEN: los Quina tienen los mismos nombres al revés.
                $pilaA = $this->tokensNombre($ref['nombre']);
                $pilaB = $this->tokensNombre($d['nombre']);
                if (empty($ref['nacimiento']) || $ref['nacimiento'] !== $d['nacimiento']
                    || $pilaA !== $pilaB
                    || $this->parecidoApellidos($ref['apellido'], $ref['nombre'], $d['apellido'], $d['nombre']) < 80) {
                    $misma = false;
                    break;
                }
            }
            if ($misma) {
                $res['tipo'] = 'misma';
                $res['motivo'] = 'misma fecha, mismos nombres de pila y apellido igual o casi igual';
                $out[$jid] = $res;
                continue;
            }

            $d = $this->duenoDeFicha($f, $ids, $datosDe);
            $res['motivo'] = $d['motivo'];
            if ($d['dueno'] !== null) {
                $res['tipo'] = 'dos';
                $res['dueno'] = $d['dueno'];
                foreach ($ids as $id) if ($id !== $d['dueno']) $res['separar'][] = $id;
            }
            $out[$jid] = $res;
        }
        return $out;
    }

    /**
     * La misma fecha con el día y el mes cambiados de lugar (1974-03-07 ->
     * 1974-07-03), o null si no puede estar dada vuelta.
     *
     * Devuelve null cuando el día es mayor que 12 (no hay mes 13: la fecha no
     * es ambigua y darla vuelta daría una fecha inexistente) y cuando día y
     * mes son iguales (dada vuelta es la misma fecha, no hay nada que buscar).
     *
     * @param  string $fecha  'Y-m-d'
     * @return string|null
     */
    private function fechaDadaVuelta($fecha)
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})/', (string) $fecha, $m)) return null;

        $mes = (int) $m[2]; $dia = (int) $m[3];
        if ($dia < 1 || $dia > 12 || $mes < 1 || $dia === $mes) return null;

        return $m[1] . '-' . $m[3] . '-' . $m[2];
    }

    /**
     * Trae de la base los candidatos que comparten alguna palabra del nombre.
     *
     * Ojo con dos cosas que ya me mordieron:
     *
     *  1. No alcanza con buscar UNA palabra (la más larga). Héctor Santiago
     *     Tapia Urdile: la más larga es "santiago", que es un nombre de pila y
     *     puede no estar donde uno lo busca. Buscamos con varias, y primero con
     *     las del APELLIDO, que es lo que de verdad identifica.
     *  2. Hay que mirar las TRES columnas —apellido, nombre y name—, porque cada
     *     fuente parte el nombre en un lugar distinto: lo que en Transfermarkt
     *     es apellido, en la base puede estar en el nombre.
     *
     * El filtro es sólo para no traer la tabla entera; quién es quién lo decide
     * después la comparación de palabras.
     */
    private function candidatosPorNombre($tabla, array $datos)
    {
        $anclas = [];
        foreach (array_merge($this->tokensNombre($datos['apellido']),
                             $this->tokensNombre($datos['nombre'])) as $t) {
            if (mb_strlen($t) >= 4 && !in_array($t, $anclas, true)) $anclas[] = $t;
        }
        $anclas = array_slice($anclas, 0, 4);
        if (empty($anclas)) return collect();

        return DB::table($tabla)
            ->join('personas', 'personas.id', '=', $tabla . '.persona_id')
            ->where(function ($q) use ($anclas) {
                foreach ($anclas as $a) {
                    $q->orWhere('personas.apellido', 'like', '%' . $a . '%')
                      ->orWhere('personas.nombre', 'like', '%' . $a . '%')
                      ->orWhere('personas.name', 'like', '%' . $a . '%');
                }
            })
            ->select($tabla . '.id', 'personas.apellido', 'personas.nombre', 'personas.nacimiento')
            ->limit(300)->get();
    }

    /**
     * Palabras de un nombre, normalizadas: minúsculas, sin acentos ni
     * diacríticos (Biskupović -> biskupovic, Müller -> muller), sin partículas
     * (de, da, van…) ni palabras de una sola letra.
     */
    private function tokensNombre($texto)
    {
        $s = mb_strtolower(trim((string) $texto), 'UTF-8');
        $s = strtr($s, [
            'á'=>'a','à'=>'a','ä'=>'a','â'=>'a','ã'=>'a','å'=>'a','ā'=>'a','ă'=>'a','ą'=>'a',
            'é'=>'e','è'=>'e','ë'=>'e','ê'=>'e','ē'=>'e','ę'=>'e','ě'=>'e',
            'í'=>'i','ì'=>'i','ï'=>'i','î'=>'i','ī'=>'i','į'=>'i',
            'ó'=>'o','ò'=>'o','ö'=>'o','ô'=>'o','õ'=>'o','ø'=>'o','ō'=>'o','ő'=>'o',
            'ú'=>'u','ù'=>'u','ü'=>'u','û'=>'u','ū'=>'u','ů'=>'u','ű'=>'u',
            'ñ'=>'n','ń'=>'n','ň'=>'n',
            'ç'=>'c','ć'=>'c','č'=>'c',
            'š'=>'s','ś'=>'s','ş'=>'s',
            'ž'=>'z','ź'=>'z','ż'=>'z',
            'đ'=>'d','ď'=>'d','ð'=>'d',
            'ý'=>'y','ÿ'=>'y','ř'=>'r','ł'=>'l','ť'=>'t','ğ'=>'g','ß'=>'ss','þ'=>'t',
        ]);
        $s = preg_replace('/[^a-z0-9 ]+/u', ' ', $s);

        $particulas = ['de','da','do','dos','das','del','della','di','la','las','los','el',
            'van','von','der','den','du','le','bin','al','y','e','junior','jr'];

        $out = [];
        foreach (preg_split('/\s+/', trim($s)) as $t) {
            if ($t === '' || mb_strlen($t) < 2) continue;
            if (in_array($t, $particulas, true)) continue;
            $out[$t] = true;
        }
        return array_keys($out);
    }

    /**
     * Graba las filas de a una, aguantando que alguna falle.
     *
     * La base tiene índices únicos propios —por ejemplo (partido_id, equipo_id,
     * dorsal) en `alineacions`— y Transfermarkt manda lo que manda. Si una fila
     * choca contra uno, no tiene sentido perder el partido entero: se saltea
     * esa, queda el aviso, y el resto se guarda.
     *
     * En InnoDB una sentencia fallida no aborta la transacción, sólo se deshace
     * ella, así que se puede seguir.
     */
    /**
     * Graba los penales fallados sin repetir los que ya estén.
     *
     * A diferencia de goles o tarjetas, `penals` puede tener filas puestas a
     * mano y filas creadas por ControlPenales, así que no se borra todo y se
     * reescribe: se inserta sólo lo que no está. La identidad de una fila es
     * partido + jugador + minuto + descuento + tipo (`<=>` porque los dos
     * minutos pueden ser NULL).
     *
     * El descuento entra en la identidad: dos penales del mismo jugador a los
     * 90+2 y a los 90+8 son dos penales, no una carga repetida.
     */
    private function grabarPenales(array $filas)
    {
        if (empty($filas)) return;

        $nuevas = [];
        foreach ($filas as $r) {
            $f = $this->limpiar($r);
            $ya = DB::table('penals')
                ->where('partido_id', $f['partido_id'])
                ->where('jugador_id', $f['jugador_id'])
                ->where('tipo', $f['tipo'])
                ->whereRaw('minuto <=> ?', [$f['minuto']])
                ->whereRaw('adicionado <=> ?', [isset($f['adicionado']) ? $f['adicionado'] : null])
                ->exists();
            if ($ya) continue;
            $nuevas[] = $r;
        }

        $this->grabarFilas(Penal::class, $nuevas, 'un penal');
    }

    /**
     * Saca del plan las filas que van a chocar contra un índice único.
     *
     * La base tiene tres candados que el plan puede violar solo:
     *   · `alineacions.partido_id_jugador_id`        — un jugador, una fila
     *   · `alineacions.partido_id_equipo_id_dorsal`  — un dorsal por equipo
     *   · `partido_arbitros.partido_id_arbitro_id`   — un juez, una fila
     *
     * Hasta ahora las filas repetidas se mandaban igual y la base las rechazaba
     * una por una: el partido quedaba cargado a medias y la pantalla escupía
     * diez líneas de SQLSTATE[23000] que no dicen nada. Peor todavía, si en el
     * camino aparece un deadlock la transacción se cae con la mitad escrita.
     *
     * **Una fila repetida no es un problema de la base: es un mapeo duplicado.**
     * Dos ids de Transfermarkt que apuntan a la misma ficha (típico después de
     * fusionar dos personas: la fusión une las fichas y en `jugador_tm` quedan
     * los dos ids) hacen que el mismo jugador entre dos veces en el plan. Por
     * eso acá se saca la fila Y se avisa qué revisar, en castellano.
     */
    private function depurarPlan(array $plan)
    {
        // ── Alineación ────────────────────────────────────────────────────
        $porJugador = []; $porDorsal = []; $limpias = [];
        foreach ((isset($plan['alineacions']) ? $plan['alineacions'] : []) as $r) {
            $jid    = (int) $r['jugador_id'];
            $nombre = isset($r['_nombre']) ? $r['_nombre'] : ('jugador #' . $jid);

            if (isset($porJugador[$jid])) {
                $this->aviso('"' . $nombre . '" (jugador #' . $jid . ') aparecía DOS veces en la alineación de este '
                    . 'partido, así que la segunda no la cargo. Casi siempre es que dos ids de Transfermarkt apuntan '
                    . 'a la misma ficha en `jugador_tm` —queda así después de fusionar dos personas—, o que TM lo '
                    . 'lista en el once y en el banco. Si el que falta es OTRO jugador, el mapeo está mal: revisalo '
                    . 'en Jugadores por revisar.');
                continue;
            }
            $porJugador[$jid] = true;

            $d = isset($r['dorsal']) ? $r['dorsal'] : null;
            if ($d !== null && $d !== '' && (int) $d !== 0) {
                $clave = $r['equipo_id'] . '-' . $d;
                if (isset($porDorsal[$clave])) {
                    $this->aviso('El dorsal ' . $d . ' de ' . (isset($r['_equipo']) ? $r['_equipo'] : 'ese equipo')
                        . ' le tocaba a dos jugadores en este partido ("' . $porDorsal[$clave] . '" y "' . $nombre
                        . '"). Dejo a "' . $nombre . '" sin dorsal en la alineación para no perder la fila: '
                        . 'corregilo a mano si te importa el número.');
                    $r['dorsal'] = null;
                } else {
                    $porDorsal[$clave] = $nombre;
                }
            }

            $limpias[] = $r;
        }
        $plan['alineacions'] = $limpias;

        // ── Árbitros ──────────────────────────────────────────────────────
        $porArbitro = []; $jueces = [];
        foreach ((isset($plan['arbitros']) ? $plan['arbitros'] : []) as $r) {
            $aid    = (int) $r['arbitro_id'];
            $nombre = isset($r['_nombre']) ? $r['_nombre'] : ('árbitro #' . $aid);

            if (isset($porArbitro[$aid])) {
                $this->aviso('"' . $nombre . '" (árbitro #' . $aid . ') venía dos veces en la terna, como '
                    . $porArbitro[$aid] . ' y como ' . (isset($r['tipo']) ? $r['tipo'] : 'otro rol')
                    . '. Me quedo con el primero. Si en realidad son dos jueces distintos, hay dos ids de '
                    . 'Transfermarkt atados al mismo árbitro en `arbitro_tm`: usá el botón "Está mal" en '
                    . 'Jugadores y árbitros por revisar.');
                continue;
            }
            $porArbitro[$aid] = isset($r['tipo']) ? $r['tipo'] : 'un rol';
            $jueces[] = $r;
        }
        $plan['arbitros'] = $jueces;

        return $plan;
    }

    /**
     * Graba los árbitros sin chocar contra lo que ya está en `partido_arbitros`.
     *
     * El plan ya viene sin repetidos (depurarPlan), pero la base puede tener
     * al juez cargado de antes: a mano, por otro importador, o con un rol que
     * este plan no trae —con `forzar` sólo se borran los roles que vienen, así
     * que un "Desconocido" o un "Línea 1" viejo del mismo juez queda—. Mandarlo
     * igual daba el SQLSTATE 1062 de `partido_id_arbitro_id`.
     *
     * Criterio, el mismo de penals: lo que ya está no se pisa.
     *   · mismo juez, mismo rol   → ya estaba, se saltea callado.
     *   · mismo juez, otro rol    → se deja el de la base y se avisa.
     *   · el rol lo tiene OTRO juez (sólo pasa sin forzar) → no se agrega un
     *     segundo con ese rol; se avisa para mirarlo a mano.
     */
    private function grabarArbitros(array $filas)
    {
        if (empty($filas)) return;

        $nuevas = [];
        foreach ($filas as $r) {
            $f = $this->limpiar($r);
            $nombre = isset($r['_nombre']) ? $r['_nombre'] : ('árbitro #' . $f['arbitro_id']);

            $ya = DB::table('partido_arbitros')
                ->where('partido_id', $f['partido_id'])
                ->where('arbitro_id', $f['arbitro_id'])
                ->value('tipo');
            if ($ya !== null) {
                if ($ya !== $f['tipo']) {
                    $this->aviso('"' . $nombre . '" ya estaba cargado en este partido como ' . $ya
                        . ' y Transfermarkt lo da como ' . $f['tipo'] . '. Lo dejé como estaba; '
                        . 'si el rol correcto es el de TM, cambialo a mano.');
                }
                continue;
            }

            if ($f['tipo'] !== 'Desconocido') {
                $otro = DB::table('partido_arbitros')
                    ->where('partido_id', $f['partido_id'])
                    ->where('tipo', $f['tipo'])
                    ->value('arbitro_id');
                if ($otro !== null) {
                    $this->aviso('No cargué a "' . $nombre . '" como ' . $f['tipo'] . ': ese rol ya lo tiene '
                        . 'el árbitro #' . $otro . ' en este partido. Revisá cuál de los dos es.');
                    continue;
                }
            }

            $nuevas[] = $r;
        }

        $this->grabarFilas(PartidoArbitro::class, $nuevas, 'un árbitro');
    }

    private function grabarFilas($clase, array $filas, $que)
    {
        foreach ($filas as $r) {
            try {
                $clase::create($this->limpiar($r));
            } catch (\Exception $e) {
                $this->fallidas++;
                $quien = isset($r['_nombre']) ? ' — ' . $r['_nombre'] : '';
                $this->aviso('No se pudo guardar ' . $que . $quien . ': ' . $this->mensajeCorto($e));
            }
        }
    }

    /**
     * Los dorsales cargados en la plantilla, para los dos equipos del partido.
     *
     * Se miran TODOS los grupos del torneo, igual que hace `AlineacionController`
     * al armar sus desplegables: la plantilla puede estar cargada en otro grupo
     * del mismo torneo (zona, fase final) y sigue valiendo.
     *
     * Devuelve "equipoId-jugadorId" => dorsal.
     */
    private function dorsalesDePlantilla(Partido $partido, array $lados)
    {
        $mapa = [];
        $torneoId = optional(optional($partido->fecha)->grupo)->torneo_id;
        if (!$torneoId) return $mapa;

        $equipos = [];
        foreach ($lados as $l) $equipos[] = $l['equipo_id'];

        $filas = DB::table('plantilla_jugadors')
            ->join('plantillas', 'plantillas.id', '=', 'plantilla_jugadors.plantilla_id')
            ->join('grupos', 'grupos.id', '=', 'plantillas.grupo_id')
            ->where('grupos.torneo_id', $torneoId)
            ->whereIn('plantillas.equipo_id', $equipos)
            ->whereNotNull('plantilla_jugadors.dorsal')
            ->where('plantilla_jugadors.dorsal', '!=', 0)
            ->select('plantillas.equipo_id', 'plantilla_jugadors.jugador_id', 'plantilla_jugadors.dorsal')
            ->get();

        foreach ($filas as $f) {
            $mapa[$f->equipo_id . '-' . $f->jugador_id] = $f->dorsal;
        }
        return $mapa;
    }

    /**
     * Rearma las plantillas de partidos que YA tienen la alineación cargada,
     * sin gastar una sola llamada a Transfermarkt.
     *
     * Los partidos que se importaron antes de que el detalle empezara a escribir
     * `plantilla_jugadors` quedaron con la alineación completa pero fuera de la
     * plantilla del torneo: se ven bien en la ficha, pero `/admin/alineaciones`
     * no los ofrece en los desplegables. Como la alineación ya está guardada,
     * la plantilla se reconstruye desde la base misma.
     *
     * @param  array $partidoIds
     * @param  bool  $escribir   false = sólo informa qué faltaría
     * @return array
     */
    public static function plantillasDesdeAlineaciones(array $partidoIds, $escribir = false)
    {
        $out = ['alineaciones' => 0, 'partidos' => 0, 'faltantes' => [], 'agregados' => 0,
            'plantillas_nuevas' => 0, 'fallidas' => 0, 'avisos' => []];

        $partidoIds = array_values(array_unique(array_filter(array_map('intval', $partidoIds))));
        if (empty($partidoIds)) return $out;

        // Alineaciones ya cargadas, con el torneo y el grupo de cada partido.
        $filas = [];
        foreach (array_chunk($partidoIds, 500) as $trozo) {
            $rows = DB::table('alineacions')
                ->join('partidos', 'partidos.id', '=', 'alineacions.partido_id')
                ->join('fechas', 'fechas.id', '=', 'partidos.fecha_id')
                ->join('grupos', 'grupos.id', '=', 'fechas.grupo_id')
                ->whereIn('alineacions.partido_id', $trozo)
                ->whereNotNull('alineacions.jugador_id')
                ->whereNotNull('alineacions.equipo_id')
                ->select('alineacions.partido_id', 'alineacions.jugador_id', 'alineacions.equipo_id',
                    'alineacions.dorsal', 'grupos.id AS grupo_id', 'grupos.torneo_id')
                ->get();
            foreach ($rows as $r) $filas[] = $r;
        }
        $out['alineaciones'] = count($filas);
        if (empty($filas)) return $out;

        $porPartido = [];
        $torneos = []; $equipos = [];
        foreach ($filas as $r) {
            $porPartido[(int) $r->partido_id] = true;
            $torneos[(int) $r->torneo_id] = true;
            $equipos[(int) $r->equipo_id] = true;
        }
        $out['partidos'] = count($porPartido);

        // Una plantilla por equipo y por torneo, esté en el grupo que esté
        // (mismo criterio que grabarPlantillas y que AlineacionController).
        $plantillaDe = [];
        foreach (DB::table('plantillas')
                     ->join('grupos', 'grupos.id', '=', 'plantillas.grupo_id')
                     ->whereIn('grupos.torneo_id', array_keys($torneos))
                     ->whereIn('plantillas.equipo_id', array_keys($equipos))
                     ->orderBy('plantillas.id')
                     ->select('grupos.torneo_id', 'plantillas.equipo_id', 'plantillas.id')
                     ->get() as $p) {
            $k = (int) $p->torneo_id . '-' . (int) $p->equipo_id;
            if (!isset($plantillaDe[$k])) $plantillaDe[$k] = (int) $p->id;
        }

        $yaEsta = [];
        if (!empty($plantillaDe)) {
            foreach (array_chunk(array_values($plantillaDe), 500) as $trozo) {
                foreach (DB::table('plantilla_jugadors')->whereIn('plantilla_id', $trozo)
                             ->select('plantilla_id', 'jugador_id')->get() as $pj) {
                    $yaEsta[(int) $pj->plantilla_id . '-' . (int) $pj->jugador_id] = true;
                }
            }
        }

        $vistos = []; $pendientes = []; $nuevas = [];
        foreach ($filas as $r) {
            $clave = (int) $r->torneo_id . '-' . (int) $r->equipo_id;
            $k = $clave . '-' . (int) $r->jugador_id;
            if (isset($vistos[$k])) continue;
            $vistos[$k] = true;

            $pl = isset($plantillaDe[$clave]) ? $plantillaDe[$clave] : null;
            if ($pl && isset($yaEsta[$pl . '-' . (int) $r->jugador_id])) continue;
            if (!$pl) $nuevas[$clave] = true;

            $pendientes[] = [
                'torneo_id'  => (int) $r->torneo_id,
                'grupo_id'   => (int) $r->grupo_id,
                'equipo_id'  => (int) $r->equipo_id,
                'jugador_id' => (int) $r->jugador_id,
                'dorsal'     => $r->dorsal,
                'partido_id' => (int) $r->partido_id,
                '_plantilla' => $pl,
            ];
        }

        if (empty($pendientes)) return $out;

        // Nombres, sólo para los que hay que mostrar.
        $ids = []; $eqs = [];
        foreach ($pendientes as $p) { $ids[$p['jugador_id']] = true; $eqs[$p['equipo_id']] = true; }
        $nombres = [];
        foreach (DB::table('jugadors')->join('personas', 'personas.id', '=', 'jugadors.persona_id')
                     ->whereIn('jugadors.id', array_keys($ids))
                     ->select('jugadors.id', 'personas.name')->get() as $j) {
            $nombres[(int) $j->id] = $j->name;
        }
        $nomEquipo = [];
        foreach (DB::table('equipos')->whereIn('id', array_keys($eqs))->select('id', 'nombre')->get() as $e) {
            $nomEquipo[(int) $e->id] = $e->nombre;
        }
        $nomTorneo = [];
        foreach (DB::table('torneos')->whereIn('id', array_keys($torneos))->select('id', 'nombre', 'year')->get() as $t) {
            $nomTorneo[(int) $t->id] = trim($t->nombre . ' ' . $t->year);
        }
        foreach ($pendientes as $i => $p) {
            $pendientes[$i]['_nombre'] = isset($nombres[$p['jugador_id']]) ? $nombres[$p['jugador_id']] : ('#' . $p['jugador_id']);
            $pendientes[$i]['_equipo'] = isset($nomEquipo[$p['equipo_id']]) ? $nomEquipo[$p['equipo_id']] : ('#' . $p['equipo_id']);
            $pendientes[$i]['_torneo'] = isset($nomTorneo[$p['torneo_id']]) ? $nomTorneo[$p['torneo_id']] : ('#' . $p['torneo_id']);
        }

        $out['faltantes'] = $pendientes;
        $out['plantillas_nuevas'] = count($nuevas);

        if ($escribir) {
            $svc = new self();
            $svc->avisos   = [];
            $svc->fallidas = 0;
            $svc->grabarPlantillas($pendientes);
            $out['avisos']    = $svc->avisos;
            $out['fallidas']  = $svc->fallidas;
            $out['agregados'] = count($pendientes) - $svc->fallidas;
        }

        return $out;
    }

    /**
     * Suma los jugadores a la plantilla del equipo en ese grupo.
     *
     * Sin esto el detalle "se ve" en la ficha del partido pero la pantalla de
     * `/admin/alineaciones` queda inservible: sus <select> se arman con
     * `plantilla_jugadors`, así que un jugador que no está en la plantilla sale
     * como opción vacía y, al guardar, manda jugador_id nulo.
     *
     * Nunca pisa un dorsal ya cargado: si el jugador ya estaba en la plantilla
     * se lo deja como está, y sólo se le completa el dorsal si estaba vacío.
     */
    private function grabarPlantillas(array $filas)
    {
        if (empty($filas)) return;

        // Última red: un jugador_id que ya no existe no puede quedarse con el
        // dorsal de nadie. El INSERT iba a fallar igual por foreign key, pero
        // para entonces al jugador de verdad ya le habíamos borrado el número,
        // y ese dato no vuelve solo. Se verifica antes de tocar nada.
        $pedidos = [];
        foreach ($filas as $f) {
            if (!empty($f['jugador_id']) && (int) $f['jugador_id'] > 0) $pedidos[(int) $f['jugador_id']] = true;
        }
        $vivos = [];
        if ($pedidos) {
            foreach (DB::table('jugadors')->whereIn('id', array_keys($pedidos))->pluck('id') as $id) {
                $vivos[(int) $id] = true;
            }
        }

        $plantillas = [];   // "torneo-equipo" => plantilla_id
        foreach ($filas as $f) {
            if (!isset($vivos[(int) $f['jugador_id']])) {
                $this->fallidas++;
                $this->aviso('No sumé a la plantilla a "' . $f['_nombre'] . '": el jugador #' . (int) $f['jugador_id']
                    . ' no existe en la base (mapeo viejo de jugador_tm). No le toqué el dorsal a nadie.');
                continue;
            }
            $clave = $f['torneo_id'] . '-' . $f['equipo_id'];
            try {
                if (!isset($plantillas[$clave])) {
                    // Un equipo tiene UNA plantilla por torneo, esté en el grupo
                    // que esté. Si ya existe en cualquier grupo del torneo, se
                    // usa esa; recién si no hay ninguna se crea, en el grupo de
                    // este partido.
                    $existente = null;
                    if ($f['torneo_id']) {
                        $existente = DB::table('plantillas')
                            ->join('grupos', 'grupos.id', '=', 'plantillas.grupo_id')
                            ->where('grupos.torneo_id', $f['torneo_id'])
                            ->where('plantillas.equipo_id', $f['equipo_id'])
                            ->orderBy('plantillas.id')
                            ->value('plantillas.id');
                    }
                    if (!$existente) {
                        $p = \App\Plantilla::firstOrCreate(
                            ['grupo_id' => $f['grupo_id'], 'equipo_id' => $f['equipo_id']]
                        );
                        $existente = $p->id;

                        // LA PLANTILLA NACE EN EL GRUPO DEL PARTIDO, y la tabla de
                        // posiciones lista a los equipos que tienen plantilla EN EL
                        // GRUPO QUE SE MIRA (`GrupoController@posiciones`: el EXISTS
                        // contra `p2.grupo_id`). Entonces, si el primer partido con
                        // detalle de un torneo es una llave —el caso normal cuando el
                        // DT agarró el equipo a mitad de camino y sólo dirigió los
                        // playoffs—, la plantilla queda en el grupo de playoffs y la
                        // tabla de la fase de grupos se queda sin el equipo, sin que
                        // nada lo diga.
                        //
                        // A qué grupo va no se puede adivinar (puede haber varias
                        // zonas y la fase de grupos puede no estar cargada todavía),
                        // así que se avisa y se deja el link para reasignarla.
                        if (!empty($f['torneo_id']) && !$this->grupoSuma($f['grupo_id'])
                            && $this->torneoTieneTabla($f['torneo_id'])) {
                            $this->aviso('Creé la plantilla de ' . $this->nombreEquipo($f['equipo_id'])
                                . ' en el grupo del partido, que no arma tabla de posiciones. Este torneo sí tiene '
                                . 'grupos con tabla: si el equipo juega ahí, reasignale el grupo a la plantilla o no '
                                . 'va a aparecer en las posiciones. [[plantilla:' . (int) $existente . ']]');
                        }
                    }
                    $plantillas[$clave] = $existente;
                }

                // El dorsal es único por plantilla (índice `plantilla_id_dorsal`).
                // Si ya lo tiene OTRO jugador, gana el que dice Transfermarkt:
                // al que estaba se le borra el número —sigue en la plantilla,
                // solo pierde el dorsal— y se avisa para que lo revises.
                if ($f['dorsal'] !== null && $f['dorsal'] !== '' && (int) $f['dorsal'] !== 0) {
                    $ocupa = \App\PlantillaJugador::where('plantilla_id', $plantillas[$clave])
                        ->where('dorsal', $f['dorsal'])
                        ->where('jugador_id', '!=', $f['jugador_id'])->first();
                    if ($ocupa) {
                        $ocupa->update(['dorsal' => null]);

                        // Los DOS ids van en el aviso. Sin ellos, el caso más
                        // común queda escrito como "se lo saqué a J. Movillo y se
                        // lo di a J. Movillo", que parece un bug y no lo es: son
                        // dos FICHAS distintas con el mismo nombre peleándose el
                        // dorsal en la misma plantilla, o sea la misma persona
                        // cargada dos veces. Eso no se arregla con el dorsal:
                        // hay que fusionar las fichas.
                        $otroId     = (int) $ocupa->jugador_id;
                        $otroNombre = $this->nombreJugador($otroId);
                        $mismoNombre = mb_strtolower(trim($otroNombre)) === mb_strtolower(trim((string) $f['_nombre']));

                        // El token [[plantilla:N]] lo convierte en link la pantalla
                        // que muestra los avisos, DESPUÉS de escapar el texto.
                        $this->aviso('Dorsal ' . $f['dorsal'] . ' en ' . $f['_equipo'] . ': se lo saqué a "'
                            . $otroNombre . '" (jugador #' . $otroId . ') y se lo di a "' . $f['_nombre']
                            . '" (jugador #' . (int) $f['jugador_id'] . '), que es lo que dice Transfermarkt. '
                            . ($mismoNombre
                                ? 'Ojo: son dos fichas DISTINTAS con el mismo nombre en la misma plantilla, '
                                  . 'casi seguro la misma persona cargada dos veces. Mientras estén las dos, el '
                                  . 'dorsal se lo van a seguir sacando entre ellas: lo que hay que hacer es '
                                  . 'fusionarlas. [[repetidos]]'
                                : 'El otro quedó sin dorsal: revisalo.')
                            . ' [[plantilla:' . (int) $plantillas[$clave] . ']]');
                    }
                }

                $pj = \App\PlantillaJugador::where('plantilla_id', $plantillas[$clave])
                    ->where('jugador_id', $f['jugador_id'])->first();

                if (!$pj) {
                    \App\PlantillaJugador::create([
                        'plantilla_id' => $plantillas[$clave],
                        'jugador_id'   => $f['jugador_id'],
                        'dorsal'       => $f['dorsal'],
                    ]);
                } elseif (($pj->dorsal === null || $pj->dorsal === '')
                    && $f['dorsal'] !== null && (int) $f['dorsal'] !== 0) {
                    $pj->update(['dorsal' => $f['dorsal']]);
                }
            } catch (\Exception $e) {
                $this->fallidas++;
                $this->aviso('No se pudo sumar a la plantilla — ' . $f['_nombre'] . ': ' . $this->mensajeCorto($e));
            }
        }
    }

    /**
     * `alineacions.orden` guarda el PUESTO, no la posición en la lista.
     * Es la convención de toda la base (ver FechaController y AlineacionController):
     * arquero 0, defensor 1, medio 2, delantero 3, y lo desconocido va como 3.
     */
    private function ordenPorPuesto($jugadorId)
    {
        $tipo = $jugadorId < 0
            ? (isset($this->tiposPreview[$jugadorId]) ? $this->tiposPreview[$jugadorId] : '')
            : $this->tipoJugador($jugadorId);

        switch ($tipo) {
            case 'Arquero':   return 0;
            case 'Defensor':  return 1;
            case 'Medio':     return 2;
            case 'Delantero': return 3;
            default:          return 3;
        }
    }

    private function tipoJugador($id)
    {
        if (!isset($this->cacheTipos[$id])) {
            $this->cacheTipos[$id] = (string) DB::table('jugadors')->where('id', $id)->value('tipoJugador');
        }
        return $this->cacheTipos[$id];
    }

    /** El mensaje de la excepción sin el SQL entero pegado atrás. */
    private function mensajeCorto(\Exception $e)
    {
        $m = $e->getMessage();
        $corte = strpos($m, ' (SQL:');
        if ($corte !== false) $m = substr($m, 0, $corte);
        return mb_substr(trim($m), 0, 300);
    }

    /**
     * Baja la foto de perfil y devuelve el nombre del archivo para `personas.foto`.
     *
     * Mismo camino que el importador de jugadores: los hosts de imágenes de
     * Transfermarkt están geo-bloqueados para el server (dan 502/504 aunque en
     * el navegador se vean), así que se sale por ScraperAPI con getBinary.
     *
     * Es UNA llamada más por persona nueva, y sólo la primera vez que aparece.
     * Que falle nunca aborta nada: la persona se crea igual, sin foto.
     */
    private function descargarFoto($url, $quien)
    {
        if (!$this->conFotos || empty($url)) return null;

        try {
            $img = HttpHelper::getBinary($url);
            $this->fotosBajadas++;

            if (empty($img['ok'])) {
                $this->aviso('Sin foto para ' . $quien . ' — HTTP ' . (isset($img['http']) ? $img['http'] : '?')
                    . (empty($img['error']) ? '' : ' (' . $img['error'] . ')'));
                return null;
            }

            $ruta      = parse_url($url, PHP_URL_PATH);
            $info      = pathinfo((string) $ruta);
            $archivo   = isset($info['filename']) ? $info['filename'] : '';
            $extension = isset($info['extension']) && $info['extension'] !== '' ? $info['extension'] : 'jpg';
            $archivo   = rtrim($archivo, '.');
            if ($archivo === '') return null;

            $nombre = $archivo . '.' . $extension;
            file_put_contents(public_path('images/') . $nombre, $img['body']);
            return $nombre;
        } catch (\Exception $e) {
            $this->aviso('Sin foto para ' . $quien . ': ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Rescata el primer apellido cuando quedó del lado de los nombres de pila.
     *
     * `NombreHelper::separarTM` se ancla en el shortName para saber dónde
     * empieza el apellido. Si Transfermarkt muestra a la persona por su SEGUNDO
     * apellido, el ancla cae demasiado a la derecha y el primero se va a los
     * nombres:
     *
     *   Roberto Ariel Pereyra Legallais  ->  nombre "Roberto Ariel Pereyra"
     *                                        apellido "Legallais"          (mal)
     *                                    ->  nombre "Roberto Ariel"
     *                                        apellido "Pereyra Legallais"  (bien)
     *
     * La pista es la forma: en el mundo hispano los nombres de pila son uno o
     * dos, y los apellidos dos. Si quedaron tres nombres y un solo apellido, el
     * último "nombre" en realidad es el primer apellido.
     *
     * Sólo se aplica a nacionalidades donde rige esa costumbre. Un brasileño
     * llamado "Carlos Alberto Silva" tiene tres nombres y un apellido de verdad,
     * y ahí la regla rompería en vez de arreglar.
     *
     * Nota: esto vive acá y NO en NombreHelper a propósito. NombreHelper lo usan
     * los otros importadores y no conoce la nacionalidad; tocarlo cambiaría
     * cómo se cargan nombres en flujos que hoy andan bien.
     */
    private function rescatarPrimerApellido(array $n, $nacionalidad)
    {
        if (!$this->esHispana($nacionalidad)) return $n;

        $nombres   = preg_split('/\s+/', trim($n['nombre']));
        $apellidos = preg_split('/\s+/', trim($n['apellido']));
        $nombres   = array_values(array_filter($nombres, 'strlen'));
        $apellidos = array_values(array_filter($apellidos, 'strlen'));

        if (count($nombres) < 3 || count($apellidos) !== 1) return $n;

        // Las partículas se arrastran con el apellido: "…de la Cruz Pérez".
        $particulas = ['de','da','do','dos','das','del','della','di','la','las','los','van','von','der','den','du','le'];
        $mover = [array_pop($nombres)];
        while (!empty($nombres) && count($nombres) >= 2
            && in_array(mb_strtolower(end($nombres)), $particulas, true)) {
            array_unshift($mover, array_pop($nombres));
        }

        $n['nombre']   = implode(' ', $nombres);
        $n['apellido'] = implode(' ', $mover) . ' ' . $n['apellido'];
        return $n;
    }

    /**
     * Nacionalidades donde la costumbre son DOS apellidos. La usan las dos
     * reglas de reparto de nombre de acá abajo.
     */
    private function esHispana($nacionalidad)
    {
        static $dosApellidos = ['Argentina', 'Bolivia', 'Chile', 'Colombia', 'Costa Rica', 'Cuba',
            'Ecuador', 'El Salvador', 'España', 'Guatemala', 'Guinea Ecuatorial', 'Honduras',
            'México', 'Nicaragua', 'Panamá', 'Paraguay', 'Perú', 'Puerto Rico',
            'República Dominicana', 'Uruguay', 'Venezuela'];

        return $nacionalidad !== null && in_array($nacionalidad, $dosApellidos, true);
    }

    /**
     * Segundo apellido cuando Transfermarkt no manda NINGÚN ancla.
     *
     * El JSON de árbitros (`/referees`) viene pelado: sólo `name`, sin
     * shortName, sin passportName y sin displayName (confirmado con el
     * diagnóstico del árbitro 28495, ago-2026). Sin ancla,
     * `NombreHelper::separarTM` cae al fallback "la última palabra es el
     * apellido", y TODO árbitro con apellido doble entra partido mal:
     *
     *   "Yael Falcón Pérez"  ->  nombre "Yael Falcón" / apellido "Pérez"   (mal)
     *                        ->  nombre "Yael"        / apellido "Falcón Pérez"
     *
     * Por la FORMA no se puede decidir: "Yael | Falcón Pérez" y "Jorge Daniel |
     * Baliño" son las dos "tres palabras, argentino". Cualquier regla del tipo
     * "las dos últimas son apellidos" arregla al primero y rompe al segundo.
     *
     * Entonces no inventamos la regla: le preguntamos a la base, que ya tiene
     * miles de personas cargadas a mano. Ver `tokenEsApellido()`.
     *
     * Sólo corre cuando el perfil NO trajo shortName. Si TM mandó ancla, esa
     * manda: no le discutimos a un dato por una estadística.
     */
    private function apellidoDobleSinAncla(array $n, $nacionalidad, array $perfil)
    {
        if (!empty($perfil['shortName'])) return $n;
        if (!$this->esHispana($nacionalidad)) return $n;

        $nombres   = array_values(array_filter(preg_split('/\s+/', trim($n['nombre'])), 'strlen'));
        $apellidos = array_values(array_filter(preg_split('/\s+/', trim($n['apellido'])), 'strlen'));

        // Con tres o más nombres ya trabajó rescatarPrimerApellido. El caso que
        // queda es el de tres palabras: dos "nombres" y un apellido.
        if (count($nombres) !== 2 || count($apellidos) !== 1) return $n;

        $palabra   = end($nombres);
        $veredicto = $this->tokenEsApellido($palabra);

        if ($veredicto === true || $veredicto === 'probable') {
            array_pop($nombres);
            $n['nombre']   = implode(' ', $nombres);
            $n['apellido'] = $palabra . ' ' . $n['apellido'];
            if ($veredicto === 'probable') {
                $this->aviso('"' . trim($n['name']) . '": tomé "' . $palabra . '" como primer apellido porque '
                    . 'nadie en la base lo tiene como nombre de pila. Quedó "' . $n['apellido'] . ', '
                    . $n['nombre'] . '" — si está mal, corregilo en la ficha.');
            }
            return $n;
        }

        if ($veredicto === null) {
            $this->aviso('No sé cómo se parte "' . trim($n['name']) . '": Transfermarkt no manda el apellido '
                . 'aparte y "' . $palabra . '" no aparece claro en la base ni como nombre ni como apellido. '
                . 'Quedó como "' . trim($n['apellido']) . ', ' . trim($n['nombre']) . '" — si está mal, '
                . 'corregilo en la ficha.');
        }

        return $n;
    }

    /**
     * ¿"falcón" es apellido o nombre de pila? Lo decide el índice invertido
     * `persona_tokens` (el que arma `DuplicadosPersonas`), contando cuántas
     * personas distintas lo tienen en cada campo: 'a' apellido, 'n' nombre.
     *
     *   true  = es apellido
     *   false = es nombre de pila
     *   'probable' = nadie lo tiene como nombre de pila -> se trata como apellido, con aviso
     *   null  = no sé (o la tabla no está)
     *
     * Se exige una diferencia clara —el doble y al menos 3 fichas— porque hay
     * palabras que son las dos cosas ("Martín", "Nicolás"). Ante la duda
     * devuelve null y el nombre queda como vino: un apellido mal partido se
     * corrige en dos clics, uno mal "corregido" no se nota nunca.
     *
     * OJO: `tokensDe()` indexa los nombres TAMBIÉN como apellido cuando la
     * ficha tiene el apellido vacío, así que hay algo de ruido en el campo 'a'.
     * Por eso el umbral pide el doble y no un simple "más que".
     */
    private function tokenEsApellido($palabra)
    {
        static $cache = [];

        $tokens = DuplicadosPersonas::tokenizar($palabra);
        $tok    = $tokens ? $tokens[0] : '';
        if ($tok === '') return null;
        if (array_key_exists($tok, $cache)) return $cache[$tok];

        try {
            if (!Schema::hasTable('persona_tokens')) return $cache[$tok] = null;

            $conteo = DB::table('persona_tokens')
                ->select('campo', DB::raw('COUNT(DISTINCT persona_id) as n'))
                ->where('token', $tok)
                ->groupBy('campo')
                ->pluck('n', 'campo')
                ->all();
        } catch (\Exception $e) {
            return $cache[$tok] = null;
        }

        $comoApellido = isset($conteo['a']) ? (int) $conteo['a'] : 0;
        $comoNombre   = isset($conteo['n']) ? (int) $conteo['n'] : 0;

        if ($comoApellido >= 3 && $comoApellido >= 2 * $comoNombre) return $cache[$tok] = true;
        if ($comoNombre   >= 3 && $comoNombre   >= 2 * $comoApellido) return $cache[$tok] = false;

        // Apellidos poco comunes ("Carbajales", "Escriche", "Etayo", "Becerril")
        // no llegan nunca a las 3 fichas y caían siempre en "no sé", o sea en el
        // split malo. Pero los nombres de pila se repiten muchísimo: si en toda
        // la base NADIE lo tiene como nombre, casi seguro no es un segundo
        // nombre. Se marca 'probable' para que el llamador avise (2026-09-16).
        if ($comoNombre === 0) return $cache[$tok] = 'probable';

        return $cache[$tok] = null;
    }

    /** Traduce el perfil de la API a nuestros campos (mismo criterio que el import de jugadores). */
    private function personaDesdePerfil(array $p)
    {
        $n = NombreHelper::separarTM($p);

        // ── Dos formas conviven en tmapi ────────────────────────────────────
        // Jugadores y DTs (/players, /coaches) vienen ANIDADOS:
        //     lifeDates.dateOfBirth · birthPlaceDetails.placeOfBirth
        //     nationalityDetails.nationalities.nationalityId
        // Los árbitros (/referees) vienen PLANOS, colgando de la raíz:
        //     dateOfBirth · nationalities.nationalityId
        // Hay que leer las dos. Leyendo solo la anidada, todo árbitro quedaba
        // sin fecha y sin país — y como `personas.nacionalidad` tiene DEFAULT
        // 'Argentina' en la base, salían estampados como argentinos.
        $aFecha = function ($raw) {
            if (!$raw) return null;
            try { return Carbon::parse($raw)->format('Y-m-d'); } catch (\Exception $e) { return null; }
        };

        $nacimiento = $aFecha(isset($p['lifeDates']['dateOfBirth'])
            ? $p['lifeDates']['dateOfBirth']
            : (isset($p['dateOfBirth']) ? $p['dateOfBirth'] : null));

        $fallecimiento = $aFecha(isset($p['lifeDates']['dateOfDeath'])
            ? $p['lifeDates']['dateOfDeath']
            : (isset($p['dateOfDeath']) ? $p['dateOfDeath'] : null));

        $ciudad = trim((string) (isset($p['birthPlaceDetails']['placeOfBirth'])
            ? $p['birthPlaceDetails']['placeOfBirth']
            : (isset($p['placeOfBirth']) ? $p['placeOfBirth'] : '')));
        $ciudad = $ciudad !== '' ? $ciudad : null;

        $nacId = 0;
        $candidatos = [
            isset($p['nationalityDetails']['nationalities']['nationalityId']) ? $p['nationalityDetails']['nationalities']['nationalityId'] : null,
            isset($p['nationalityDetails']['nationalities'][0]['nationalityId']) ? $p['nationalityDetails']['nationalities'][0]['nationalityId'] : null,
            isset($p['nationalities']['nationalityId']) ? $p['nationalities']['nationalityId'] : null,
            isset($p['nationalities'][0]['nationalityId']) ? $p['nationalities'][0]['nationalityId'] : null,
            isset($p['nationalityId']) ? $p['nationalityId'] : null,
        ];
        foreach ($candidatos as $cand) {
            if ((int) $cand > 0) { $nacId = (int) $cand; break; }
        }

        $nacionalidad = null;
        if ($nacId) {
            $paises = JugadorController::paisesTM();
            $nacionalidad = isset($paises[$nacId]) ? $paises[$nacId] : null;
            if ($nacionalidad === null) {
                $this->aviso('Código de país de Transfermarkt sin mapear: ' . $nacId . ' (' . $n['name'] . ').');
            }
        } else {
            // No podemos dejarlo pasar en silencio: la base le pone Argentina.
            $this->aviso('Transfermarkt no trajo nacionalidad para "' . $n['name'] . '". '
                . 'Ojo que la base le va a poner Argentina por default: revisalo a mano.');
        }

        $altura = isset($p['attributes']['height']) ? $p['attributes']['height'] : null;
        $altura = ($altura !== null && is_numeric($altura)) ? (float) $altura : null;

        $grupo = strtoupper((string) (isset($p['attributes']['positionGroup']) ? $p['attributes']['positionGroup'] : ''));
        $tipo = null;
        if ($grupo === 'GOALKEEPER') $tipo = 'Arquero';
        elseif ($grupo === 'DEFENDER') $tipo = 'Defensor';
        elseif ($grupo === 'MIDFIELD' || $grupo === 'MIDFIELDER') $tipo = 'Medio';
        elseif ($grupo === 'FORWARD' || $grupo === 'STRIKER' || $grupo === 'ATTACK') $tipo = 'Delantero';

        $pieRaw = trim((string) (isset($p['attributes']['preferredFoot']['name']) ? $p['attributes']['preferredFoot']['name'] : ''));
        $pie = null;
        if ($pieRaw === 'Derecho') $pie = 'Derecha';
        elseif ($pieRaw === 'Izquierdo') $pie = 'Izquierda';
        elseif ($pieRaw === 'Ambidiestro') $pie = 'Ambas';

        $n = $this->rescatarPrimerApellido($n, $nacionalidad);
        $n = $this->apellidoDobleSinAncla($n, $nacionalidad, $p);

        // Recién ACÁ se sabe el apellido de verdad: las dos funciones de arriba
        // son las que descubren el apellido doble que TM no manda separado. El
        // campo mostrado viene de `separarTM()`, o sea de ANTES, así que hay que
        // recalcularlo o queda con el apellido viejo ("N. Schelotto" mientras la
        // ficha decía "Barros Schelotto").
        $n['name'] = NombreHelper::completarApellido($n['name'], $n['apellido']);

        $persona = ['name' => trim($n['name']), 'nombre' => trim($n['nombre']), 'apellido' => trim($n['apellido'])];
        if ($ciudad)        $persona['ciudad'] = $ciudad;
        if ($nacionalidad)  $persona['nacionalidad'] = $nacionalidad;
        if ($nacimiento)    $persona['nacimiento'] = $nacimiento;
        if ($fallecimiento) $persona['fallecimiento'] = $fallecimiento;
        if ($altura)        $persona['altura'] = $altura;

        $jugador = [];
        if ($tipo) $jugador['tipoJugador'] = $tipo;
        if ($pie)  $jugador['pie'] = $pie;
        $tmId = $this->valor($p, ['id', 'playerId']);
        if ($tmId) $jugador['transfermarkt_url'] = 'https://www.transfermarkt.es/-/profil/spieler/' . $tmId;

        // Los nombres tal cual los mandó Transfermarkt. Sirven para entender por
        // qué NombreHelper partió el nombre donde lo partió cuando el apellido
        // sale mal (pasa con los apellidos compuestos: si el shortName usa el
        // segundo apellido, el primero se va al nombre de pila).
        // Foto de perfil. La URL se guarda acá y la imagen se baja recién al
        // crear a la persona: en la vista previa no gastamos llamadas.
        $portrait = trim((string) (isset($p['portraitUrl']) ? $p['portraitUrl'] : ''));
        if ($portrait !== '' && (!filter_var($portrait, FILTER_VALIDATE_URL) || strpos($portrait, 'default.jpg') !== false)) {
            $portrait = '';
        }

        $crudos = [];
        foreach (['name' => 'name', 'shortName' => 'short', 'displayName' => 'display'] as $k => $et) {
            if (!empty($p[$k])) $crudos[] = $et . '="' . $p[$k] . '"';
        }
        if (!empty($p['nationalityDetails']['passportName'])) {
            $crudos[] = 'pasaporte="' . $p['nationalityDetails']['passportName'] . '"';
        }

        return [
            'name'         => trim($n['name']),
            'nombre'       => trim($n['nombre']),
            'apellido'     => trim($n['apellido']),
            'nacimiento'   => $nacimiento,
            'nacionalidad' => $nacionalidad,
            'tm_nombres'   => implode(' · ', $crudos),
            'portrait'     => $portrait !== '' ? $portrait : null,
            'persona'      => $persona,
            'jugador'      => $jugador,
        ];
    }

    // ═══════════════════════════ MAPEOS ═══════════════════════════

    /**
     * tm_player_id -> jugador_id, SÓLO con las fichas que todavía existen.
     *
     * `jugador_tm` no tiene foreign key contra `jugadors`, y hasta ago-2026 ni
     * la fusión de personas ni el borrado de huérfanas la repuntaban: al
     * unificar dos fichas, el mapeo seguía apuntando a la que se borró. Ese id
     * fantasma después viajaba entero hasta el INSERT y reventaba con el 1452
     * de MySQL —pero recién DESPUÉS de haberle sacado el dorsal al jugador de
     * verdad, que es como se perdió el 16 de Atenas de San Carlos—.
     *
     * Un mapeo que apunta a la nada no es un dato, es basura: se saltea y el
     * tm_id vuelve a la bolsa de "sin mapear", para que resolverJugador() lo
     * aparee de nuevo y de paso deje la fila apuntando bien.
     */
    private function mapaJugadores()
    {
        if ($this->mapaJugadores !== null) return $this->mapaJugadores;
        $mapa = [];
        $rotos = [];
        $filas = DB::table('jugador_tm')
            ->leftJoin('jugadors', 'jugadors.id', '=', 'jugador_tm.jugador_id')
            ->select('jugador_tm.tm_player_id', 'jugador_tm.jugador_id', 'jugadors.id as vive')
            ->get();
        foreach ($filas as $r) {
            if ($r->vive === null) {
                $rotos[(string) $r->tm_player_id] = (int) $r->jugador_id;
                continue;
            }
            $mapa[(string) $r->tm_player_id] = (int) $r->jugador_id;
        }
        $this->mapeosRotosJugador = $rotos;
        return $this->mapaJugadores = $mapa;
    }

    /**
     * Los mapeos rotos que hay hoy en la base, sin filtrar por partido. Lo usa
     * la pantalla de reparación (`import_detalles.mapeos`), que los borra: la
     * próxima bajada los vuelve a crear apuntando a la ficha correcta.
     *
     * @return array ['jugador' => [...], 'arbitro' => [...]]
     */
    public static function mapeosRotos()
    {
        $out = ['jugador' => [], 'arbitro' => []];

        if (Schema::hasTable('jugador_tm')) {
            $out['jugador'] = DB::table('jugador_tm')
                ->leftJoin('jugadors', 'jugadors.id', '=', 'jugador_tm.jugador_id')
                ->whereNull('jugadors.id')
                ->select('jugador_tm.id', 'jugador_tm.tm_player_id as tm_id', 'jugador_tm.jugador_id as ficha_id',
                    'jugador_tm.nombre_tm', 'jugador_tm.origen', 'jugador_tm.created_at')
                ->orderBy('jugador_tm.id')->get()->all();
        }

        if (Schema::hasTable('arbitro_tm')) {
            $out['arbitro'] = DB::table('arbitro_tm')
                ->leftJoin('arbitros', 'arbitros.id', '=', 'arbitro_tm.arbitro_id')
                ->whereNull('arbitros.id')
                ->select('arbitro_tm.id', 'arbitro_tm.tm_referee_id as tm_id', 'arbitro_tm.arbitro_id as ficha_id',
                    'arbitro_tm.nombre_tm', 'arbitro_tm.origen', 'arbitro_tm.created_at')
                ->orderBy('arbitro_tm.id')->get()->all();
        }

        return $out;
    }

    /**
     * Cuántos mapeos rotos hay, sin traerlos. El index del importador lo pinta
     * en cada carga y `jugador_tm` va camino a las decenas de miles de filas:
     * un COUNT por tabla, no la lista entera.
     */
    public static function contarMapeosRotos()
    {
        $n = 0;

        if (Schema::hasTable('jugador_tm')) {
            $n += DB::table('jugador_tm')
                ->leftJoin('jugadors', 'jugadors.id', '=', 'jugador_tm.jugador_id')
                ->whereNull('jugadors.id')->count();
        }

        if (Schema::hasTable('arbitro_tm')) {
            $n += DB::table('arbitro_tm')
                ->leftJoin('arbitros', 'arbitros.id', '=', 'arbitro_tm.arbitro_id')
                ->whereNull('arbitros.id')->count();
        }

        return $n;
    }

    /** Borra las filas de mapeo que apuntan a fichas inexistentes. */
    public static function limpiarMapeosRotos()
    {
        $rotos = self::mapeosRotos();
        $out = ['jugador' => 0, 'arbitro' => 0];

        foreach (['jugador' => 'jugador_tm', 'arbitro' => 'arbitro_tm'] as $rol => $tabla) {
            $ids = [];
            foreach ($rotos[$rol] as $r) $ids[] = (int) $r->id;
            if ($ids) $out[$rol] = DB::table($tabla)->whereIn('id', $ids)->delete();
        }

        return $out;
    }

    // ═══════ MAPEOS DUDOSOS: atados sólo por el nombre de pila (oct-2026) ═══════
    //
    // Hasta oct-2026 buscarJugadorExistente() unía por «misma fecha + 2 palabras
    // en común» aunque las dos fueran el nombre de pila: Jesse González (TM
    // 263770, "José Luis | González Gudina") quedó atado a la ficha de José Gayà
    // ("José Luis | Gayà Peña"), los dos nacidos el 25/05/1995, y los partidos
    // del arquero de Dallas se le cargaron a Gayà. El criterio ya se corrigió
    // (ver mejorJugadorPorFecha), pero los mapeos hechos antes siguen en
    // `jugador_tm` y el importador los usa sin volver a comparar nada.

    /**
     * Filtro grueso y SIN llamadas a la API: mapeos automáticos donde la última
     * palabra del nombre que trajo TM ("J. González" → "González") no aparece
     * en ningún lado del nombre completo de la ficha. Deja pasar apodos,
     * transliteraciones y errores de tipeo; quién está mal atado de verdad lo
     * decide verificarMapeosDudosos() contra el perfil de TM.
     */
    public static function candidatosMapeoDudoso()
    {
        return DB::table('jugador_tm as jt')
            ->join('jugadors as j', 'j.id', '=', 'jt.jugador_id')
            ->join('personas as p', 'p.id', '=', 'j.persona_id')
            ->where('jt.origen', 'auto')
            ->where('jt.nombre_tm', 'like', '% %')
            ->where('p.nombre', 'like', '% %')
            ->whereRaw("REPLACE(CONCAT(p.apellido, ' ', p.nombre), '-', ' ') NOT LIKE "
                . "CONCAT('%', SUBSTRING_INDEX(REPLACE(jt.nombre_tm, '-', ' '), ' ', -1), '%')")
            ->orderBy('p.apellido')
            ->get(['jt.id', 'jt.tm_player_id', 'jt.nombre_tm', 'jt.created_at', 'j.id as jugador_id',
                'p.apellido', 'p.nombre', 'p.nacimiento'])
            ->all();
    }

    /**
     * Baja el perfil de TM de cada candidato (de a 50) y le pasa el criterio
     * de HOY: ¿se tocan los apellidos? 'mal' = el importador actual NO los
     * uniría. No escribe nada.
     *
     * 'mal' no es «seguro son dos personas»: un apellido con una letra cambiada
     * (Cagigas/Gagigas) o transliterado (Ahmad/Ahmed) también da 'mal'. Por eso
     * la pantalla muestra los dos nombres y las dos fechas, y desatar es fila
     * por fila.
     *
     * @return array [['fila' => obj, 'estado' => 'ok'|'mal'|'sin_perfil', 'tm' => array|null], ...]
     */
    public function verificarMapeosDudosos(array $filas, array &$informe)
    {
        $ids = [];
        foreach ($filas as $f) $ids[(string) $f->tm_player_id] = true;
        $perfiles = $ids ? $this->traerPerfiles(array_keys($ids), $informe) : [];

        $out = [];
        foreach ($filas as $f) {
            $r = ['fila' => $f, 'estado' => 'sin_perfil', 'tm' => null];
            $clave = (string) $f->tm_player_id;
            if (isset($perfiles[$clave])) {
                $d = $this->personaDesdePerfil($perfiles[$clave]);
                $tokensTm   = $this->tokensNombre($d['apellido'] . ' ' . $d['nombre']);
                $tokensBase = $this->tokensNombre($f->apellido . ' ' . $f->nombre);
                $seTocan = $this->apellidosSeTocan($this->tokensNombre($d['apellido']), $tokensTm,
                    $this->tokensNombre($f->apellido), $tokensBase);
                $r['estado'] = $seTocan ? 'ok' : 'mal';
                $r['tm'] = ['apellido' => $d['apellido'], 'nombre' => $d['nombre'],
                    'nacimiento' => $d['nacimiento']];
            }
            $out[] = $r;
        }
        return $out;
    }

    /**
     * Borra el mapeo de un id de TM y devuelve la ficha a la que apuntaba (o
     * null si no había). No toca alineaciones, goles ni plantillas: eso se
     * arregla rehaciendo los partidos, que con el mapeo borrado resuelven a la
     * persona de nuevo con el criterio actual.
     */
    /**
     * Qué tanto se parecen los apellidos de TM y de la ficha, 0-100: el mejor
     * similar_text() entre una palabra del apellido de un lado y cualquier
     * palabra del nombre completo del otro, en las dos direcciones.
     *
     * Sirve para separar, entre los que el criterio de hoy no uniría, el
     * apellido mal escrito (Alesandria / Alessandria ≈ 95, Castillo /
     * Castrillo ≈ 94: la misma persona) del apellido que no tiene nada que ver
     * (Gayà / González: dos personas). Es una ayuda para ordenar la pantalla,
     * no decide nada solo.
     */
    public function parecidoApellidos($apeTm, $nomTm, $apeBase, $nomBase)
    {
        $aTm = $this->tokensNombre($apeTm);
        $aBa = $this->tokensNombre($apeBase);
        $tTm = $this->tokensNombre($apeTm . ' ' . $nomTm);
        $tBa = $this->tokensNombre($apeBase . ' ' . $nomBase);

        $mejor = 0;
        foreach ([[$aTm, $tBa], [$aBa, $tTm]] as $par) {
            foreach ($par[0] as $x) {
                foreach ($par[1] as $y) {
                    similar_text($x, $y, $pct);
                    if ($pct > $mejor) $mejor = $pct;
                }
            }
        }
        return (int) round($mejor);
    }

    /**
     * Desata un mapeo mal hecho y le da al jugador de TM su propia ficha.
     *
     * 1 llamada a la API (el perfil). Borra la fila de `jugador_tm` y resuelve
     * al jugador de nuevo con el criterio actual (resolverJugador): si ya
     * existe en la base con su nombre real, se ata a esa ficha; si no, se crea
     * (con foto, marcada para revisar). NO mueve ningún registro: eso lo hace
     * después MoverRegistros, eligiendo el club (pantalla personas/mover).
     *
     * Si algo sale mal, el mapeo viejo se vuelve a dejar como estaba.
     *
     * @return array ['ok' => bool, 'mensaje' => string, 'viejo' => int, 'nuevo' => int,
     *                'creado' => bool, 'descripcion' => string, 'avisos' => string[]]
     */
    public function separarMapeoJugador($tmId, array &$informe)
    {
        $fila = DB::table('jugador_tm')->where('tm_player_id', (string) $tmId)->first();
        if (!$fila) return ['ok' => false, 'mensaje' => 'El id ' . $tmId . ' no tiene mapeo: no hay nada que separar.'];

        $perfiles = $this->traerPerfiles([(string) $tmId], $informe);
        if (empty($perfiles[(string) $tmId])) {
            return ['ok' => false, 'mensaje' => 'No pude bajar el perfil de TM ' . $tmId . '. No toqué nada.'];
        }

        $restaurar = function () use ($fila) {
            DB::table('jugador_tm')->updateOrInsert(['tm_player_id' => $fila->tm_player_id], (array) $fila);
        };

        DB::table('jugador_tm')->where('id', $fila->id)->delete();
        $this->mapaJugadores = null;

        try {
            $r = $this->resolverJugador((string) $tmId, $perfiles[(string) $tmId], true);
        } catch (\Exception $e) {
            $restaurar();
            return ['ok' => false, 'mensaje' => 'Falló al crear la ficha: ' . $e->getMessage() . '. Dejé el mapeo como estaba.'];
        }

        if (empty($r['jugador_id'])) {
            $restaurar();
            return ['ok' => false, 'mensaje' => 'No pude resolver al jugador (' . $r['descripcion'] . '). Dejé el mapeo como estaba.',
                'avisos' => $this->avisos];
        }
        if ((int) $r['jugador_id'] === (int) $fila->jugador_id) {
            $restaurar();
            return ['ok' => false, 'mensaje' => 'Con el criterio actual vuelve a caer en la misma ficha #' . $fila->jugador_id
                . ': no es un caso de nombre de pila. Dejé el mapeo como estaba.', 'avisos' => $this->avisos];
        }

        return ['ok' => true, 'mensaje' => '', 'viejo' => (int) $fila->jugador_id, 'nuevo' => (int) $r['jugador_id'],
            'creado' => !empty($r['creado']), 'descripcion' => $r['descripcion'], 'avisos' => $this->avisos];
    }

    /**
     * «Es el mismo»: el usuario miró el mapeo y confirmó que la ficha es la
     * persona de TM (apellido mal escrito, transliterado, apodo como El
     * Debes). Pasa a origen 'confirmado', que candidatosMapeoDudoso() ya no
     * levanta (sólo mira 'auto'), así no vuelve a aparecer en cada
     * verificación. No toca la ficha ni ningún partido.
     */
    public static function confirmarMapeoJugador($tmId)
    {
        return DB::table('jugador_tm')->where('tm_player_id', (string) $tmId)
            ->update(['origen' => 'confirmado', 'revisar' => 0, 'updated_at' => now()]);
    }

    public static function desatarMapeoJugador($tmId)
    {
        $fila = DB::table('jugador_tm')->where('tm_player_id', (string) $tmId)->first();
        if (!$fila) return null;
        DB::table('jugador_tm')->where('id', $fila->id)->delete();
        return (int) $fila->jugador_id;
    }

    /** Igual que mapaJugadores(): un arbitro_id que ya no existe no es un mapeo. Ver allá el porqué. */
    private function mapaArbitros()
    {
        if ($this->mapaArbitros !== null) return $this->mapaArbitros;
        $mapa = [];
        $rotos = [];
        $filas = DB::table('arbitro_tm')
            ->leftJoin('arbitros', 'arbitros.id', '=', 'arbitro_tm.arbitro_id')
            ->select('arbitro_tm.tm_referee_id', 'arbitro_tm.arbitro_id', 'arbitros.id as vive')
            ->get();
        foreach ($filas as $r) {
            if ($r->vive === null) {
                $rotos[(string) $r->tm_referee_id] = (int) $r->arbitro_id;
                continue;
            }
            $mapa[(string) $r->tm_referee_id] = (int) $r->arbitro_id;
        }
        $this->mapeosRotosArbitro = $rotos;
        return $this->mapaArbitros = $mapa;
    }

    private function mapaEquipos()
    {
        if ($this->mapaEquipos !== null) return $this->mapaEquipos;
        $mapa = [];
        foreach (DB::table('equipo_tm')->select('tm_club_id', 'equipo_id')->get() as $r) {
            $mapa[(string) $r->tm_club_id] = (int) $r->equipo_id;
        }
        return $this->mapaEquipos = $mapa;
    }

    /**
     * ¿El equipo ya está atado en `equipo_tm` a un club de TM distinto de éste?
     * Entonces no puede ser este club: es un homónimo (o el partido se creó con
     * el rival equivocado) y deducirlo dejaría el error aprendido para siempre.
     */
    private function equipoTieneOtroClub($equipoId, $tmClubId)
    {
        foreach ($this->mapaEquipos() as $tm => $eq) {
            if ($eq === (int) $equipoId && (string) $tm !== (string) $tmClubId) return true;
        }
        return false;
    }

    private function avisoHomonimo($tmClubId, $equipoId)
    {
        $this->aviso('No até el club de Transfermarkt #' . $tmClubId . ' a ' . $this->nombreEquipo($equipoId)
            . ' #' . (int) $equipoId . ': ese equipo ya está atado a otro club de TM, así que es un homónimo. '
            . 'Si el partido se creó con ese equipo, está mal creado: revisalo antes de bajar el detalle.');
    }

    /**
     * tm_club_id -> equipo_id según la fila de `import_partidos` que originó
     * este partido. El importador de partidos resuelve los clubes por clubId
     * *o por nombre*, y en el segundo caso el mapeo nunca queda guardado en
     * `equipo_tm`. Acá lo recuperamos de la fila y lo aprendemos.
     */
    private function mapaDesdeStaging($partidoId)
    {
        $mapa = [];
        $filas = DB::table('import_partidos')->where('partido_id', (int) $partidoId)
            ->select('club_external_id', 'equipo_id', 'rival_external_id', 'rival_id')->get();
        foreach ($filas as $f) {
            if ($f->club_external_id && $f->equipo_id)   $mapa[(string) $f->club_external_id]  = (int) $f->equipo_id;
            if ($f->rival_external_id && $f->rival_id)   $mapa[(string) $f->rival_external_id] = (int) $f->rival_id;
        }
        return $mapa;
    }

    /** Deja el club atado en equipo_tm (sólo cuando estamos escribiendo de verdad). */
    private function aprenderClub($tmClubId, $equipoId, $origen, $escribir)
    {
        if ($this->mapaEquipos !== null) $this->mapaEquipos[(string) $tmClubId] = (int) $equipoId;
        if (!$escribir) return;
        try {
            DB::table('equipo_tm')->updateOrInsert(
                ['tm_club_id' => (string) $tmClubId],
                ['equipo_id' => (int) $equipoId, 'nombre_tm' => $this->nombreEquipo($equipoId),
                    'origen' => $origen, 'updated_at' => now(), 'created_at' => now()]
            );
        } catch (\Exception $e) {
            $this->aviso('No pude guardar el mapeo del club ' . $tmClubId . ': ' . $e->getMessage());
        }
    }

    public function guardarMapeoJugador($tmId, $jugadorId, $nombre, $origen, $revisar)
    {
        DB::table('jugador_tm')->updateOrInsert(
            ['tm_player_id' => (string) $tmId],
            ['jugador_id' => (int) $jugadorId, 'nombre_tm' => $nombre, 'origen' => $origen,
                'revisar' => $revisar ? 1 : 0, 'updated_at' => now(), 'created_at' => now()]
        );
        if ($this->mapaJugadores !== null) $this->mapaJugadores[(string) $tmId] = (int) $jugadorId;
    }

    /**
     * Expresión SQL que saca el `NNN` de `.../spieler/NNN` (aguanta que después
     * venga `/saison/2020` o un `?query=`). Sirve para cruzar
     * `jugadors.transfermarkt_url` contra `jugador_tm.tm_player_id` sin traerse
     * las dos tablas enteras a PHP.
     */
    const SQL_TM_ID_DE_URL = "SUBSTRING_INDEX(SUBSTRING_INDEX(SUBSTRING_INDEX(j.transfermarkt_url, '/spieler/', -1), '/', 1), '?', 1)";

    /**
     * Los dos números que mira el index del importador:
     *   pendientes = URLs de Transfermarkt cuyo id todavía NO tiene fila en
     *                `jugador_tm`. Es lo único que la siembra puede crear.
     *   conflictos = URLs cuyo id YA está en `jugador_tm` pero atado a otra
     *                ficha que también existe. La siembra no las toca (pisar el
     *                mapeo sería peor): casi siempre es la misma persona
     *                cargada dos veces.
     *
     * OJO con la cuenta vieja: hasta ago-2026 el index calculaba los pendientes
     * como `URLs - filas con origen='url'`. Esa resta miente, porque el mapeo lo
     * crea también el importador con `origen='api'`. Resultado: jugadores ya
     * atados seguían contándose como pendientes, el cartel rojo no se iba nunca
     * y la siembra contestaba "0 nuevos / N ya estaban" por más veces que la
     * apretaras. Cualquier cuenta nueva se hace contra la tabla, no por origen.
     */
    public static function estadoSiembra()
    {
        if (!Schema::hasTable('jugador_tm')) return ['pendientes' => 0, 'conflictos' => 0];

        $base = function () {
            return DB::table('jugadors as j')
                ->leftJoin('jugador_tm as t', function ($join) {
                    $join->on('t.tm_player_id', '=', DB::raw(self::SQL_TM_ID_DE_URL));
                })
                ->whereNotNull('j.transfermarkt_url')
                ->where('j.transfermarkt_url', 'like', '%/spieler/%');
        };

        return [
            'pendientes' => $base()->whereNull('t.id')->count(),
            'conflictos' => $base()->whereNotNull('t.id')
                ->join('jugadors as v', 'v.id', '=', 't.jugador_id')
                ->whereColumn('t.jugador_id', '!=', 'j.id')->count(),
        ];
    }

    /**
     * Siembra `jugador_tm` con los jugadores que ya tenías cargados y tienen
     * la URL de Transfermarkt. Es lo que evita que el importador cree de nuevo
     * a alguien que ya está en la base.
     *
     * Cuatro finales por jugador, y los cuatro se informan:
     *   creados     = no había mapeo para ese id de TM: se crea.
     *   ya_estaban  = ya estaba atado a esta misma ficha. No hay nada que hacer.
     *   repuntados  = el mapeo apuntaba a una ficha que ya no existe (se la
     *                 llevó una fusión o el borrado de huérfanas): se lo repunta
     *                 al jugador que tiene la URL, en vez de dejar basura.
     *   conflictos  = el mapeo apunta a OTRA ficha que sí existe. No se toca: si
     *                 lo pisáramos, los partidos ya cargados con ese id quedarían
     *                 colgados de la ficha equivocada. Se listan para que los
     *                 mires a mano — suelen ser personas duplicadas.
     */
    public static function sembrarDesdeUrls()
    {
        $creados = 0; $yaEstaban = 0; $sinId = 0; $repuntados = 0;
        $conflictos = []; $nConflictos = 0;

        // tm_player_id -> ['fila' => id de jugador_tm, 'jugador' => a quién apunta]
        $existentes = [];
        foreach (DB::table('jugador_tm')->select('id', 'tm_player_id', 'jugador_id')->get() as $r) {
            $existentes[(string) $r->tm_player_id] = ['fila' => (int) $r->id, 'jugador' => (int) $r->jugador_id];
        }

        // Fichas que todavía existen: `jugador_tm` no tiene foreign key, así que
        // un mapeo puede estar apuntando a un id que ya no está en la base.
        $vivos = [];
        foreach (DB::table('jugadors')->select('id')->get() as $r) $vivos[(int) $r->id] = true;

        DB::table('jugadors')
            ->whereNotNull('transfermarkt_url')->where('transfermarkt_url', '!=', '')
            ->select('id', 'transfermarkt_url')
            ->orderBy('id')
            ->chunk(500, function ($filas) use (&$creados, &$yaEstaban, &$sinId, &$repuntados,
                &$conflictos, &$nConflictos, &$existentes, &$vivos) {
                $insert = [];
                foreach ($filas as $f) {
                    if (!preg_match('#/spieler/(\d+)#', (string) $f->transfermarkt_url, $m)) { $sinId++; continue; }
                    $tm = $m[1];
                    $ficha = (int) $f->id;

                    if (!isset($existentes[$tm])) {
                        $existentes[$tm] = ['fila' => 0, 'jugador' => $ficha];
                        $insert[] = ['tm_player_id' => $tm, 'jugador_id' => $ficha, 'nombre_tm' => null,
                            'origen' => 'url', 'revisar' => 0, 'created_at' => now(), 'updated_at' => now()];
                        $creados++;
                        continue;
                    }

                    $atado = $existentes[$tm]['jugador'];
                    if ($atado === $ficha) { $yaEstaban++; continue; }

                    if (!isset($vivos[$atado])) {
                        DB::table('jugador_tm')->where('id', $existentes[$tm]['fila'])
                            ->update(['jugador_id' => $ficha, 'origen' => 'url', 'updated_at' => now()]);
                        $existentes[$tm]['jugador'] = $ficha;
                        $repuntados++;
                        continue;
                    }

                    $nConflictos++;
                    if (count($conflictos) < 300) {
                        $conflictos[] = ['tm' => $tm, 'ficha_url' => $ficha, 'ficha_mapeo' => $atado];
                    }
                }
                if (!empty($insert)) DB::table('jugador_tm')->insert($insert);
            });

        return ['creados' => $creados, 'ya_estaban' => $yaEstaban, 'sin_id' => $sinId,
            'repuntados' => $repuntados, 'n_conflictos' => $nConflictos, 'conflictos' => $conflictos];
    }

    // ═══════════════════════════ UTILIDADES ═══════════════════════════

    private function valor($arr, array $claves)
    {
        if (!is_array($arr)) return null;
        foreach ($claves as $k) {
            if (array_key_exists($k, $arr) && $arr[$k] !== null && $arr[$k] !== '' && !is_array($arr[$k])) {
                return $arr[$k];
            }
        }
        // Algunas veces el valor viene anidado: {"player": {"id": 123}}
        foreach ($claves as $k) {
            if (isset($arr[$k]) && is_array($arr[$k]) && isset($arr[$k]['id'])) return $arr[$k]['id'];
        }
        return null;
    }

    /** Junta en un solo string todos los campos de texto candidatos. */
    private function juntarTexto(array $a, array $claves)
    {
        $partes = [];
        foreach ($claves as $k) {
            if (!isset($a[$k])) continue;
            if (is_string($a[$k]) || is_numeric($a[$k])) $partes[] = (string) $a[$k];
            elseif (is_array($a[$k]) && isset($a[$k]['name'])) $partes[] = (string) $a[$k]['name'];
        }
        return trim(implode(' | ', $partes));
    }

    private function resumenCrudo($a, $largo = 200)
    {
        return mb_substr(json_encode($a, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, $largo);
    }

    /** Saca las claves auxiliares (_nombre, _equipo…) antes de insertar. */
    private function limpiar(array $r)
    {
        foreach (array_keys($r) as $k) {
            if (strpos($k, '_') === 0) unset($r[$k]);
        }
        return $r;
    }

    private function nombreJugador($id)
    {
        if (!$id) return '—';
        if ($id < 0) return isset($this->nombresPreview[$id]) ? $this->nombresPreview[$id] : 'jugador nuevo';
        $j = DB::table('jugadors')->join('personas', 'personas.id', '=', 'jugadors.persona_id')
            ->where('jugadors.id', $id)->select('personas.name', 'personas.apellido')->first();
        return $j ? ($j->name ?: $j->apellido) : ('jugador #' . $id);
    }

    private function nombreArbitro($id)
    {
        if ($id < 0) return isset($this->nombresPreview[$id]) ? $this->nombresPreview[$id] : 'árbitro nuevo';
        $a = DB::table('arbitros')->join('personas', 'personas.id', '=', 'arbitros.persona_id')
            ->where('arbitros.id', $id)->select('personas.name')->first();
        return $a ? $a->name : ('árbitro #' . $id);
    }

    private function nombreEquipo($id)
    {
        $e = DB::table('equipos')->where('id', $id)->select('nombre')->first();
        return $e ? $e->nombre : ('equipo #' . $id);
    }

    /**
     * Plantilla (vacía si hace falta) para cada equipo del partido.
     *
     * Mismo criterio que grabarPlantillas(): UNA plantilla por equipo y
     * torneo. Si ya tiene en cualquier grupo del torneo, no se toca; si no,
     * se crea en el grupo de este partido. KNVB Beker 2000/01: TM no tiene
     * alineaciones de los partidos de amateurs, así que nunca se creaba
     * ninguna y los grupos salían vacíos en la tabla de posiciones.
     */
    private function asegurarPlantillasEquipos($grupoId, $torneoId, array $lados)
    {
        if (!$grupoId || !$torneoId) return;
        foreach ($lados as $lado) {
            $equipoId = (int) (isset($lado['equipo_id']) ? $lado['equipo_id'] : 0);
            if (!$equipoId) continue;
            $existentes = DB::table('plantillas')
                ->join('grupos', 'grupos.id', '=', 'plantillas.grupo_id')
                ->where('grupos.torneo_id', $torneoId)
                ->where('plantillas.equipo_id', $equipoId)
                ->orderBy('plantillas.id')
                ->get(['plantillas.id', 'plantillas.grupo_id', 'grupos.posiciones']);
            if ($existentes->isNotEmpty()) {
                // Partido de un grupo con tabla y el equipo tiene su plantilla
                // sólo en grupos sin tabla (Playoffs / primera ronda, porque ese
                // detalle se importó antes): se muda acá, si no el equipo no
                // aparece en las posiciones. Los grupos sin tabla no la usan.
                if ($this->grupoSuma($grupoId)
                    && !$existentes->contains(function ($e) { return (int) $e->posiciones === 1; })) {
                    $mover = $existentes->first();
                    DB::table('plantillas')->where('id', $mover->id)->update(['grupo_id' => (int) $grupoId]);
                    $this->aviso('Pasé la plantilla de ' . $this->nombreEquipo($equipoId)
                        . ' al grupo de este partido (estaba en uno sin tabla de posiciones). [[plantilla:'
                        . (int) $mover->id . ']]');
                }
                continue;
            }
            $p = \App\Plantilla::firstOrCreate(['grupo_id' => (int) $grupoId, 'equipo_id' => $equipoId]);
            if (!$this->grupoSuma($grupoId) && $this->torneoTieneTabla($torneoId)) {
                $this->aviso('Creé la plantilla de ' . $this->nombreEquipo($equipoId)
                    . ' en el grupo del partido, que no arma tabla de posiciones. Este torneo sí tiene '
                    . 'grupos con tabla: si el equipo juega ahí, reasignale el grupo a la plantilla o no '
                    . 'va a aparecer en las posiciones. [[plantilla:' . (int) $p->id . ']]');
            }
        }
    }

    /** ¿Este grupo arma tabla de posiciones? (`grupos.posiciones`) */
    private function grupoSuma($grupoId)
    {
        static $cache = [];
        $grupoId = (int) $grupoId;
        if (!$grupoId) return false;
        if (!isset($cache[$grupoId])) {
            $cache[$grupoId] = (int) DB::table('grupos')->where('id', $grupoId)->value('posiciones') === 1;
        }
        return $cache[$grupoId];
    }

    /** ¿El torneo tiene algún grupo con tabla de posiciones? */
    private function torneoTieneTabla($torneoId)
    {
        static $cache = [];
        $torneoId = (int) $torneoId;
        if (!$torneoId) return false;
        if (!isset($cache[$torneoId])) {
            $cache[$torneoId] = DB::table('grupos')->where('torneo_id', $torneoId)
                ->where('posiciones', 1)->exists();
        }
        return $cache[$torneoId];
    }

    private function aviso($txt)
    {
        if (!in_array($txt, $this->avisos, true)) $this->avisos[] = $txt;
    }

    private function ultimoAviso()
    {
        return empty($this->avisos) ? null : end($this->avisos);
    }

    // ═════════════════ PUENTE PARA OTRAS FUENTES (LiveFutbol) ═════════════════
    //
    // El importador de LiveFutbol (App\Services\LivefutbolDetalle) arma el MISMO
    // plan que `importar()` —alineacions, gols, tarjetas, cambios, penals,
    // arbitros, tecnicos, plantillas— pero con sus propias personas. Para que
    // guarde exactamente igual que el de Transfermarkt (plantillas primero,
    // filas de a una con try/catch, rehacer que no borra la terna ni los
    // «Convirtieron», el DT que falte sin pisar el que está, los penales
    // convertidos al final) usa estos métodos en vez de copiar la lógica.

    /** Ver depurarPlan(). */
    public function depurarPlanAjeno(array $plan)
    {
        return $this->depurarPlan($plan);
    }

    /** Ver ordenPorPuesto(). Para un id de vista previa (negativo) da 3. */
    public function puestoDe($jugadorId)
    {
        return $this->ordenPorPuesto((int) $jugadorId);
    }

    /** Ver dorsalesDePlantilla(): "equipoId-jugadorId" => dorsal. */
    public function dorsalesPlantilla(Partido $partido, array $lados)
    {
        return $this->dorsalesDePlantilla($partido, $lados);
    }

    /** Ver ladosQueQuedarianVacios(). */
    public function ladosVacios(array $plan, Partido $partido, array $lados)
    {
        return $this->ladosQueQuedarianVacios($plan, $partido, $lados);
    }

    /** Ver rolArbitro(): 'Principal' | 'Linea 1' | 'Linea 2' | 'Cuarto' | 'VAR' | null. */
    public function rolArbitroDe($texto)
    {
        return $this->rolArbitro($texto);
    }

    /**
     * Ver personaExistenteSinRol(): la persona que ya está en `personas` con la
     * misma clave (nombre + apellido + fecha) o la misma fecha y 2 palabras del
     * nombre, tenga o no el rol. Devuelve los avisos que deje.
     */
    public function personaExistente($nombre, $apellido, $nacimiento, array &$avisos = [])
    {
        $antes = $this->avisos;
        $this->avisos = [];
        $r = $this->personaExistenteSinRol([
            'nacimiento' => $nacimiento,
            'persona' => ['nombre' => $nombre, 'apellido' => $apellido],
            'nombre' => $nombre, 'apellido' => $apellido,
        ]);
        $avisos = $this->avisos;
        $this->avisos = $antes;
        return $r;
    }

    /**
     * Un nombre completo suelto, sin ancla («Juan Manuel Sánchez Falcón»), partido
     * con las MISMAS reglas de apellido doble que un perfil de TM sin shortName.
     * Para LiveFutbol: su ficha trae el nombre entero en «Nombre» y nada en
     * «Apellidos». Con el fallback pelado de separarTM() quedaría
     * «Falcón, Juan Manuel Sánchez».
     *
     * `$apodo` es el nombre con el que se lo muestra («Aizkorreta», «Pintado»).
     * Si es UNA palabra que aparece dentro del nombre completo y no es la
     * primera, ahí arranca el apellido: es el mismo ancla que el shortName de
     * TM. Sin eso, «Jorge Aizkorreta Jurado» quedaba «Jurado, Jorge Aizkorreta».
     * Si el apodo es el nombre de pila («Abel») o no está («Juanma»), no ancla
     * nada y sigue como antes.
     */
    public function separarNombreCompleto($completo, $nacionalidad, array &$avisos = [], $apodo = null)
    {
        $antes = $this->avisos;
        $this->avisos = [];
        $datos = ['name' => trim((string) $completo)];
        // Sólo cuando desde el apodo quedan EXACTAMENTE dos apellidos (sin contar
        // partículas): «Aizkorreta Jurado», «Pintado del Molino». Si quedan tres o
        // uno, el apodo es un segundo nombre de pila o el último apellido
        // («Alexandre Ludovic Ribeiro Pereira», «José Miguel Figueira Domínguez»,
        // «José Manuel Monteiro da Veiga») y anclar ahí lo parte mal.
        $apodo = mb_strtolower(trim((string) $apodo));
        if ($apodo !== '' && !preg_match('/\s/u', $apodo)) {
            $pal = preg_split('/\s+/u', $datos['name'], -1, PREG_SPLIT_NO_EMPTY);
            $particulas = ['de','da','do','dos','das','del','della','di','la','las','los','van','von','der','den','du','le'];
            foreach ($pal as $i => $w) {
                if ($i === 0 || mb_strtolower($w) !== $apodo) continue;
                $resto = array_filter(array_slice($pal, $i), function ($x) use ($particulas) {
                    return !in_array(mb_strtolower($x), $particulas, true);
                });
                if (count($resto) === 2) $datos['shortName'] = $w;
                break;
            }
        }
        $n = NombreHelper::separarTM($datos);
        $n = $this->rescatarPrimerApellido($n, $nacionalidad);
        $n = $this->apellidoDobleSinAncla($n, $nacionalidad, []);
        $avisos = $this->avisos;
        $this->avisos = $antes;
        return $n;
    }

    /**
     * Nombre y apellido desde un perfil crudo de tmapi, con las mismas reglas
     * que usa el alta (separarTM + apellido doble hispano). Para corregir
     * fichas ya creadas sin tener que volver a importar el partido.
     */
    public function nombreDesdePerfil(array $perfil, $nacionalidad, array &$avisos = [])
    {
        // 1) Si TM manda firstName + lastName, son el dato más firme. El
        //    apellido se toma del nombre de pasaporte cuando éste arranca con el
        //    nombre de pila («Noah Mbamba-Muanda» vs lastName «Mbamba»).
        $first = trim((string) ($perfil['firstName'] ?? ''));
        $last  = trim((string) ($perfil['lastName'] ?? ''));
        if ($first !== '' && $last !== '') {
            $pas = trim((string) ($perfil['nationalityDetails']['passportName'] ?? ''));
            $ape = $last;
            if ($pas !== '' && mb_stripos($pas, $first . ' ') === 0 && preg_match('/\p{Latin}/u', $pas)) {
                $ape = trim(mb_substr($pas, mb_strlen($first) + 1));
            }
            return ['nombre' => $first, 'apellido' => $ape, 'name' => $perfil['shortName'] ?? ($perfil['name'] ?? '')];
        }

        // 2) Si no, como el alta. Pero un shortName de UNA palabra («Marcelino»,
        //    «Míchel») no es un ancla: hace que apellidoDobleSinAncla no corra y
        //    «Marcelino García Toral» quede «Toral, Marcelino García».
        $sh = trim((string) ($perfil['shortName'] ?? ''));
        if ($sh !== '' && !preg_match('/\s/u', $sh)) unset($perfil['shortName']);

        $antes = $this->avisos;
        $this->avisos = [];
        $n = NombreHelper::separarTM($perfil);
        $n = $this->rescatarPrimerApellido($n, $nacionalidad);
        $n = $this->apellidoDobleSinAncla($n, $nacionalidad, $perfil);
        $avisos = $this->avisos;
        $this->avisos = $antes;
        return $n;
    }

    /** Ver tokensNombre(). */
    public function palabras($texto)
    {
        return $this->tokensNombre($texto);
    }

    /** Ver apellidosSeTocan(). */
    public function apellidosCoinciden(array $apeA, array $tokensA, array $apeB, array $tokensB)
    {
        return $this->apellidosSeTocan($apeA, $tokensA, $apeB, $tokensB);
    }

    /** Ver avisarApellidoParecido(). Devuelve los avisos que haya dejado. */
    public function avisosApellidoParecido(array $datos, $rol, $idNuevo)
    {
        $antes = $this->avisos;
        $this->avisos = [];
        $this->avisarApellidoParecido($datos, $rol, $idNuevo);
        $nuevos = $this->avisos;
        $this->avisos = $antes;
        return $nuevos;
    }

    /**
     * Guarda un plan armado por otra fuente, con el mismo criterio que el paso
     * 6 de `importar()`.
     *
     * `$lados` = [['equipo_id' => …, 'equipo_nombre' => …], …].
     * `$marcador` se corre DENTRO de la transacción (recibe el Partido), para
     * que el resultado se escriba junto con el detalle o no se escriba.
     *
     * No marca los penales como revisados: eso dice que se leyeron los penales
     * fallados de Transfermarkt, y otra fuente no los leyó.
     *
     * @return array ['escrito' => bool, 'error' => ?string, 'avisos' => [], 'fallidas' => int, 'penales' => ?array]
     */
    public function grabarPlanAjeno(Partido $partido, array $plan, array $lados, $forzar, callable $marcador = null)
    {
        $this->avisos   = [];
        $this->fallidas = 0;
        $out = ['escrito' => false, 'error' => null, 'avisos' => [], 'fallidas' => 0, 'penales' => null];

        try {
            DB::transaction(function () use ($plan, $partido, $forzar, $lados, $marcador) {
                $this->avisos   = [];
                $this->fallidas = 0;

                if ($forzar) {
                    Alineacion::where('partido_id', $partido->id)->delete();
                    Gol::where('partido_id', $partido->id)->delete();
                    Tarjeta::where('partido_id', $partido->id)->delete();
                    Cambio::where('partido_id', $partido->id)->delete();

                    // Sólo los roles de árbitro que vienen (ver importar()).
                    $roles = [];
                    foreach ($plan['arbitros'] as $f) {
                        if (!empty($f['tipo'])) $roles[] = $f['tipo'];
                    }
                    if ($roles) {
                        PartidoArbitro::where('partido_id', $partido->id)
                            ->whereIn('tipo', array_values(array_unique($roles)))->delete();
                    }

                    // Los penales que escribe un importador; los «Convirtieron» quedan.
                    Penal::where('partido_id', $partido->id)
                        ->whereIn('tipo', [self::PEN_ERRADO, self::PEN_ATAJADO, self::PEN_ATAJO])
                        ->delete();
                }

                $this->grabarPlantillas($plan['plantillas']);
                $this->asegurarPlantillasEquipos(
                    optional($partido->fecha)->grupo_id,
                    optional(optional($partido->fecha)->grupo)->torneo_id,
                    $lados);

                $this->grabarFilas(Alineacion::class, $plan['alineacions'], 'la alineación');
                $this->grabarFilas(Gol::class,        $plan['gols'],        'un gol');
                $this->grabarFilas(Tarjeta::class,    $plan['tarjetas'],    'una tarjeta');
                $this->grabarFilas(Cambio::class,     $plan['cambios'],     'un cambio');
                $this->grabarArbitros($plan['arbitros']);
                $this->grabarPenales($plan['penals']);

                if ($marcador) {
                    $marcador($partido);
                }

                // El DT: sólo el que falte, nunca se pisa el que está.
                foreach ($plan['tecnicos'] as $r) {
                    $fila = $this->limpiar($r);
                    $existe = DB::table('partido_tecnicos')
                        ->where('partido_id', $fila['partido_id'])
                        ->where('equipo_id', $fila['equipo_id'])->exists();
                    if (!$existe) \App\PartidoTecnico::create($fila);
                }
            }, 3);

            $out['escrito'] = true;
            self::marcarSinDetalle([(int) $partido->id], false);
            // Fuera de la transacción, igual que en importar(): el arquero se
            // deduce leyendo lo recién guardado.
            $out['penales'] = $this->crearPenales($partido);
        } catch (\Exception $e) {
            $out['error'] = 'Error guardando el detalle: ' . $e->getMessage();
            Log::error('grabarPlanAjeno partido ' . $partido->id . ': ' . $e->getMessage());
        }

        $out['avisos']   = $this->avisos;
        $out['fallidas'] = $this->fallidas;
        return $out;
    }
}

<?php

namespace App\Http\Controllers;

use App\Equipo;
use App\Fecha;
use App\Incidencia;
use App\Partido;
use App\PlantillaJugador;
use App\Plantilla;
use App\Torneo;
use Illuminate\Http\Request;
use App\Grupo;

use DB;
use App\Services\DesempateDirecto;
use App\Services\ZonasTabla;
use Illuminate\Support\Facades\Log;


class GrupoController extends Controller
{

    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct()
    {
        //$this->middleware('auth');
        $this->middleware('auth')->except(['posicionesPublic','goleadoresPublic','tarjetasPublic', 'arqueros','jugadores','tecnicos']);
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        //
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        $this->validate($request,[ 'nombre'=>'required', 'torneo_id'=>'required', 'equipos'=>'required']);

        Grupo::create($request->all());
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show($id)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function edit($id)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, $id)
    {
        //
    }


    public function posiciones(Request $request)
    {
        $grupo_id= $request->query('grupoId');
        $grupo=Grupo::findOrFail($grupo_id);
        $arrMetodo = array();

        $sql='SELECT foto, equipo,
       count(*) jugados,
       count(case when golesl > golesv then 1 end) ganados,
       count(case when golesv > golesl then 1 end) perdidos,
       count(case when golesl = golesv then 1 end) empatados,
       sum(golesl) golesl,
       sum(golesv) golesv,
       sum(golesl) - sum(golesv) diferencia,
       sum(
             case when golesl > golesv then 3 else 0 end
           + case when golesl = golesv then 1 else 0 end
       ) puntaje
from (
       select  DISTINCT equipos.nombre equipo, golesl, golesv, equipos.escudo foto, fechas.id
		 from partidos
		 INNER JOIN equipos ON partidos.equipol_id = equipos.id
		 INNER JOIN plantillas ON plantillas.equipo_id = equipos.id
		 INNER JOIN fechas ON partidos.fecha_id = fechas.id
		 INNER JOIN grupos ON fechas.grupo_id = grupos.id AND grupos.posiciones = 1 AND grupos.torneo_id = '.$grupo->torneo->id.' AND grupos.agrupacion = '.$grupo->agrupacion.'
		 WHERE golesl is not null AND golesv is not null AND EXISTS (SELECT p2.id FROM plantillas p2 WHERE plantillas.equipo_id = p2.equipo_id AND p2.grupo_id = '.$grupo_id.')
     union all
       select DISTINCT equipos.nombre equipo, golesv, golesl, equipos.escudo foto, fechas.id
		 from partidos
		 INNER JOIN equipos ON partidos.equipov_id = equipos.id
		 INNER JOIN plantillas ON plantillas.equipo_id = equipos.id
		 INNER JOIN fechas ON partidos.fecha_id = fechas.id
		 INNER JOIN grupos ON fechas.grupo_id = grupos.id AND grupos.posiciones = 1 AND grupos.torneo_id = '.$grupo->torneo->id.' AND grupos.agrupacion = '.$grupo->agrupacion.'
		 WHERE golesl is not null AND golesv is not null AND EXISTS (SELECT p2.id FROM plantillas p2 WHERE plantillas.equipo_id = p2.equipo_id AND p2.grupo_id = '.$grupo_id.')
) a
group by equipo, foto

order by puntaje desc, diferencia DESC, golesl DESC, equipo ASC';

        $posiciones = DB::select($sql);



        //dd($posiciones);
        //echo $sql;
        $i=1;
        return view('grupos.posiciones', compact('grupo','posiciones','i'));
    }

    public function posicionesPublic(Request $request)
    {
        $torneo_id = (int) $request->query('torneoId');
        $torneo=Torneo::findOrFail($torneo_id);

        $grupos = Grupo::where('torneo_id', '=',$torneo_id)->get();

        $arrPosiciones = array();

        foreach ($grupos as $grupo){
            if ($grupo->posiciones){
                // Empate con tanda de penales CARGADA (fase de grupos de la Leagues
                // Cup): 2 puntos al que gana la tanda y 1 al que la pierde. Sin
                // tanda, empate normal. No depende del tilde «Penales» del grupo:
                // ese tilde marca el grupo de LLAVES en todo el importador, y
                // prenderlo en una zona con tabla la confundía con los playoffs.
                $pk = 1;
                $sql='SELECT
    foto,
    equipo,
    pais,
    COUNT(CASE WHEN fecha_id IS NOT NULL THEN 1 END) AS jugados,
    COUNT(CASE WHEN fecha_id IS NOT NULL AND golesl > golesv THEN 1 END) AS ganados,
    COUNT(CASE WHEN fecha_id IS NOT NULL AND golesv > golesl THEN 1 END) AS perdidos,
    COUNT(CASE WHEN fecha_id IS NOT NULL AND golesl = golesv THEN 1 END) AS empatados,
    SUM(golesl) AS golesl,
    SUM(golesv) AS golesv,
    SUM(golesl) - SUM(golesv) AS diferencia,
    SUM(
        CASE
            WHEN fecha_id IS NOT NULL AND golesl > golesv AND fecha_id IS NOT NULL THEN 3
            WHEN fecha_id IS NOT NULL AND golesl = golesv AND '.$pk.' = 1
                 AND pl IS NOT NULL AND pv IS NOT NULL AND pl > pv THEN 2
            WHEN fecha_id IS NOT NULL AND golesl = golesv AND fecha_id IS NOT NULL THEN 1
            ELSE 0
        END
    ) + SUM(puntos) AS puntaje,
    equipo_id
FROM (
    SELECT
        DISTINCT equipos.nombre AS equipo,
        equipos.pais AS pais,
        golesl,
        golesv,
        equipos.escudo AS foto,
        fechas.id AS fecha_id,
        equipos.id AS equipo_id,
        0 AS puntos,
        partidos.penalesl AS pl,
        partidos.penalesv AS pv
    FROM partidos
    INNER JOIN equipos ON partidos.equipol_id = equipos.id
    INNER JOIN plantillas ON plantillas.equipo_id = equipos.id
    INNER JOIN fechas ON partidos.fecha_id = fechas.id
    INNER JOIN grupos ON fechas.grupo_id = grupos.id
                      AND grupos.posiciones = 1
                      AND grupos.torneo_id = '.$grupo->torneo->id.'
                      AND grupos.agrupacion = '.$grupo->agrupacion.'
    WHERE golesl IS NOT NULL
      AND golesv IS NOT NULL
      AND EXISTS (
          SELECT p2.id
          FROM plantillas p2
          WHERE plantillas.equipo_id = p2.equipo_id
            AND p2.grupo_id = '.$grupo->id.'
      )
    UNION ALL
    SELECT
        DISTINCT equipos.nombre AS equipo,
        equipos.pais AS pais,
        golesv AS golesl,
        golesl AS golesv,
        equipos.escudo AS foto,
        fechas.id AS fecha_id,
        equipos.id AS equipo_id,
        0 AS puntos,
        partidos.penalesv AS pl,
        partidos.penalesl AS pv
    FROM partidos
    INNER JOIN equipos ON partidos.equipov_id = equipos.id
    INNER JOIN plantillas ON plantillas.equipo_id = equipos.id
    INNER JOIN fechas ON partidos.fecha_id = fechas.id
    INNER JOIN grupos ON fechas.grupo_id = grupos.id
                      AND grupos.posiciones = 1
                      AND grupos.torneo_id = '.$grupo->torneo->id.'
                      AND grupos.agrupacion = '.$grupo->agrupacion.'
    WHERE golesl IS NOT NULL
      AND golesv IS NOT NULL
      AND EXISTS (
          SELECT p2.id
          FROM plantillas p2
          WHERE plantillas.equipo_id = p2.equipo_id
            AND p2.grupo_id = '.$grupo->id.'
      )
    UNION ALL
    SELECT
        equipos.nombre AS equipo,
        equipos.pais AS pais,
        0 AS golesv,
        0 AS golesl,
        equipos.escudo AS foto,
        NULL AS fecha_id,
        equipos.id AS equipo_id,
        SUM(puntos) AS puntos,
        NULL AS pl,
        NULL AS pv
    FROM incidencias
    INNER JOIN equipos ON incidencias.equipo_id = equipos.id
    WHERE incidencias.torneo_id = '.$grupo->torneo->id.'
    GROUP BY equipo, pais, foto, equipos.id, incidencias.puntos
) a
GROUP BY equipo, pais, foto, equipo_id
ORDER BY puntaje DESC, diferencia DESC, golesl DESC, equipo ASC;
';

                $posiciones = DB::select($sql);

                // Desempate según el torneo (enfrentamiento directo, ganados...): ver DesempateDirecto.
                $posiciones = DesempateDirecto::ordenar($torneo, $posiciones,
                    Grupo::where('torneo_id', $torneo->id)->where('posiciones', 1)
                        ->where('agrupacion', $grupo->agrupacion)->pluck('id')->all());

                // Agregamos la cantidad de clasificados por grupo
                $numClasificados = $grupo->clasificados ?? 0;

                $arrPosiciones[$grupo->nombre] = [
                    'equipos' => $posiciones,
                    'clasificados' => $numClasificados,
                ];
            }

        }


        // Ligas de tabla única: copas y descenso con la misma config que el Acumulado.
        $leyendaZonas = [];
        if (count($arrPosiciones) === 1 && ZonasTabla::aplica($torneo)) {
            $clave = array_key_first($arrPosiciones);
            $leyendaZonas = ZonasTabla::marcar($torneo, $arrPosiciones[$clave]['equipos']);
        }

        $incidencias=Incidencia::where('torneo_id',$torneo_id)->whereNotNull('equipo_id')->paginate()->withQueryString();




        // ?debug=1 logueado (no pasa por el caché de páginas): avisos de los
        // cupos del campeón de otro torneo que no se pudieron resolver.
        $avisosZonas = (request()->query('debug') && auth()->check()) ? ZonasTabla::$avisos : [];

        return view('grupos.posicionesPublic', compact('torneo','arrPosiciones','incidencias','leyendaZonas','avisosZonas'));
    }

    public function goleadores(Request $request)
    {
        $torneo_id = (int) $request->query('torneoId');
        $torneo=Torneo::findOrFail($torneo_id);

        $grupos = Grupo::where('torneo_id', '=',$torneo_id)->get();
        $arrgrupos='';
        foreach ($grupos as $grupo){
            $arrgrupos .=$grupo->id.',';
        }
        $arrgrupos = substr($arrgrupos, 0, -1);//quito última coma

        $fechas = Fecha::wherein('grupo_id',explode(',', $arrgrupos))->get();

        $arrfechas='';
        foreach ($fechas as $fecha){
            $arrfechas .=$fecha->id.',';
        }
        $arrfechas = substr($arrfechas, 0, -1);//quito última coma

        $partidos = Partido::wherein('fecha_id',explode(',', $arrfechas))->get();

        $arrpartidos='';
        foreach ($partidos as $partido){
            $arrpartidos .=$partido->id.',';
        }
        $arrpartidos = substr($arrpartidos, 0, -1);//quito última coma

        $sql = 'SELECT jugadors.id, personas.name as jugador, CONCAT(personas.apellido,\', \',personas.nombre) completo, COUNT(gols.id) goles, count( case when tipo=\'Jugada\' then 1 else NULL end) as  Jugada, "" as foto
, count( case when tipo=\'Cabeza\' then 1 else NULL end) as  Cabeza, count( case when tipo=\'Penal\' then 1 else NULL end) as  Penal, count( case when tipo=\'Tiro Libre\' then 1 else NULL end) as  Tiro_Libre, count( case when tipo=\'Olímpico\' then 1 else NULL end) as  Olimpico
FROM gols
INNER JOIN jugadors ON gols.jugador_id = jugadors.id
INNER JOIN personas ON jugadors.persona_id = personas.id
INNER JOIN partidos ON gols.partido_id = partidos.id
INNER JOIN fechas ON partidos.fecha_id = fechas.id
INNER JOIN grupos ON grupos.id = fechas.grupo_id

WHERE gols.tipo <> \'En contra\' AND grupos.torneo_id='.$torneo_id.' AND grupos.id IN ('.$arrgrupos.')
GROUP BY jugadors.id,jugador
ORDER BY goles DESC, jugador ASC';




        $goleadores = DB::select($sql);



        $page = $request->query('page', 1);

        $paginate = 15;

        $offSet = ($page * $paginate) - $paginate;

        $itemsForCurrentPage = array_slice($goleadores, $offSet, $paginate, true);



        $goleadores = new \Illuminate\Pagination\LengthAwarePaginator($itemsForCurrentPage, count($goleadores), $paginate, $page);


        foreach ($goleadores as $goleador){

            $sql2='SELECT DISTINCT escudo
FROM equipos
INNER JOIN alineacions ON equipos.id = alineacions.equipo_id
INNER JOIN partidos ON partidos.id = alineacions.partido_id
WHERE alineacions.jugador_id = '.$goleador->id.' AND alineacions.partido_id IN ('.$arrpartidos.')
 ORDER BY partidos.dia ASC';



            $escudos = DB::select($sql2);


            foreach ($escudos as $escudo){

                $goleador->foto .= $escudo->escudo.',';
            }

        }

        $goleadores->setPath(route('grupos.goleadoresPublic',  array('torneoId' => $torneo->id)));



        $i=$offSet+1;


        return view('grupos.goleadores', compact('torneo','goleadores','i'));
    }

    public function goleadoresPublic(Request $request)
    {
        $torneo_id = (int) $request->query('torneoId');
        $torneo=Torneo::findOrFail($torneo_id);

        // El campo de orden va derecho al ORDER BY, que no admite bindings: la
        // unica defensa posible es lista blanca. Las claves son las mismas que
        // ofrece la vista grupos/goleadoresPublic (las columnas clickeables).
        $orderRaw = (string) $request->query('order', '');
        $order = in_array($orderRaw, ['goles', 'Jugada', 'Cabeza', 'Penal', 'Tiro_Libre', 'Olimpico', 'jugados'], true)
            ? $orderRaw
            : 'goles';
        $tipoOrder = strtoupper((string) $request->query('tipoOrder')) === 'ASC' ? 'ASC' : 'DESC';

        $grupos = Grupo::where('torneo_id', '=',$torneo_id)->get();
        $arrgrupos='';
        foreach ($grupos as $grupo){
            $arrgrupos .=$grupo->id.',';
        }
        $arrgrupos = substr($arrgrupos, 0, -1);//quito última coma

        $fechas = Fecha::wherein('grupo_id',explode(',', $arrgrupos))->get();

        $arrfechas='';
        foreach ($fechas as $fecha){
            $arrfechas .=$fecha->id.',';
        }
        $arrfechas = substr($arrfechas, 0, -1);//quito última coma

        $partidos = Partido::wherein('fecha_id',explode(',', $arrfechas))->get();

        $arrpartidos='';
        foreach ($partidos as $partido){
            $arrpartidos .=$partido->id.',';
        }
        $arrpartidos = substr($arrpartidos, 0, -1);//quito última coma
        if ($request->has('buscarpor')){
            $nombre = $request->get('buscarpor');

            $request->session()->put('nombre_filtro_jugador', $request->get('buscarpor'));

        }
        else{
            $nombre = $request->session()->get('nombre_filtro_jugador');

        }
        $nombreFiltro='';

        if ($nombre) {
            // $nombre viene de la URL y este fragmento se pega DENTRO de un literal
            // del SQL, a veces mas de una vez en la misma consulta. Un binding con
            // nombre no sirve aca: PDO sin emulacion no permite repetir el mismo
            // placeholder. Se escapa con el quote() del driver, que ya devuelve el
            // valor entre comillas.
            $nombreLike = DB::connection()->getPdo()->quote('%'.$nombre.'%');
            $nombreFiltro = " AND (personas.apellido LIKE $nombreLike OR personas.nombre LIKE $nombreLike) ";

        }
        $sql = 'SELECT jugadors.id, personas.name as jugador, CONCAT(personas.apellido,\', \',personas.nombre) completo, COUNT(gols.id) goles, count( case when tipo=\'Jugada\' then 1 else NULL end) as  Jugada, "" as escudo, personas.foto, personas.nacionalidad, "0" as jugados
, count( case when tipo=\'Cabeza\' then 1 else NULL end) as  Cabeza, count( case when tipo=\'Penal\' then 1 else NULL end) as  Penal, count( case when tipo=\'Tiro Libre\' then 1 else NULL end) as  Tiro_Libre, count( case when tipo=\'Olímpico\' then 1 else NULL end) as  Olimpico
FROM gols
INNER JOIN jugadors ON gols.jugador_id = jugadors.id
INNER JOIN personas ON jugadors.persona_id = personas.id
INNER JOIN partidos ON gols.partido_id = partidos.id
INNER JOIN fechas ON partidos.fecha_id = fechas.id
INNER JOIN grupos ON grupos.id = fechas.grupo_id

WHERE gols.tipo <> \'En contra\' AND grupos.torneo_id='.$torneo_id.' AND grupos.id IN ('.$arrgrupos.')'.$nombreFiltro.'
AND NOT EXISTS (SELECT 1 FROM incidencias i WHERE i.partido_id = gols.partido_id AND i.tipo IN (\'escritorio\', \'no_jugado\'))
GROUP BY jugadors.id,jugador, nacionalidad, foto
ORDER BY '.$order.' '.$tipoOrder.', jugador ASC';




        $goleadores = DB::select($sql);



        $page = $request->query('page', 1);

        $paginate = 15;

        $offSet = ($page * $paginate) - $paginate;

        $itemsForCurrentPage = array_slice($goleadores, $offSet, $paginate, true);



        $goleadores = new \Illuminate\Pagination\LengthAwarePaginator($itemsForCurrentPage, count($goleadores), $paginate, $page);


        foreach ($goleadores as $goleador){

            $sql2='SELECT DISTINCT escudo, equipo_id
FROM equipos
INNER JOIN alineacions ON equipos.id = alineacions.equipo_id
INNER JOIN partidos ON partidos.id = alineacions.partido_id
WHERE alineacions.jugador_id = '.$goleador->id.' AND alineacions.partido_id IN ('.$arrpartidos.') ORDER BY partidos.dia ASC';



            $escudos = DB::select($sql2);


            foreach ($escudos as $escudo){

                $goleador->escudo .= $escudo->escudo.'_'.$escudo->equipo_id.',';
            }

            $sql3="SELECT alineacions.jugador_id, COUNT(alineacions.jugador_id) as jugados
FROM torneos t2 INNER JOIN grupos g2 ON t2.id = g2.torneo_id
INNER JOIN fechas ON fechas.grupo_id = g2.id
INNER JOIN partidos ON partidos.fecha_id = fechas.id
INNER JOIN alineacions ON alineacions.partido_id = partidos.id
INNER JOIN grupos ON grupos.id = fechas.grupo_id
WHERE alineacions.tipo = 'Titular' AND grupos.torneo_id=".$torneo_id." AND grupos.id IN (".$arrgrupos.") AND alineacions.jugador_id = ".$goleador->id. " GROUP BY alineacions.jugador_id";

            //echo $sql3;

            $jugados = DB::select($sql3);


            foreach ($jugados as $jugado){

                $goleador->jugados += $jugado->jugados;
            }

            $sql4="SELECT cambios.jugador_id, COUNT(cambios.jugador_id)  as jugados
FROM torneos t2 INNER JOIN grupos g2 ON t2.id = g2.torneo_id
INNER JOIN fechas ON fechas.grupo_id = g2.id
INNER JOIN partidos ON partidos.fecha_id = fechas.id
INNER JOIN cambios ON cambios.partido_id = partidos.id
INNER JOIN grupos ON grupos.id = fechas.grupo_id
WHERE cambios.tipo = 'Entra' AND grupos.torneo_id=".$torneo_id." AND grupos.id IN (".$arrgrupos.") AND cambios.jugador_id = ".$goleador->id. " GROUP BY cambios.jugador_id";



            $jugados = DB::select($sql4);


            foreach ($jugados as $jugado){

                $goleador->jugados += $jugado->jugados;
            }

        }

        $goleadores->setPath(route('grupos.goleadoresPublic',  array('torneoId' => $torneo->id,'order'=>$order,'tipoOrder'=>$tipoOrder)));



        $i=$offSet+1;


        return view('grupos.goleadoresPublic', compact('torneo','goleadores','i','order','tipoOrder'));
    }

    public function tarjetas(Request $request)
    {
        $torneo_id = (int) $request->query('torneoId');
        $torneo=Torneo::findOrFail($torneo_id);

        $grupos = Grupo::where('torneo_id', '=',$torneo_id)->get();
        $arrgrupos='';
        foreach ($grupos as $grupo){
            $arrgrupos .=$grupo->id.',';
        }
        $arrgrupos = substr($arrgrupos, 0, -1);//quito última coma

        $fechas = Fecha::wherein('grupo_id',explode(',', $arrgrupos))->get();

        $arrfechas='';
        foreach ($fechas as $fecha){
            $arrfechas .=$fecha->id.',';
        }
        $arrfechas = substr($arrfechas, 0, -1);//quito última coma

        $partidos = Partido::wherein('fecha_id',explode(',', $arrfechas))->get();

        $arrpartidos='';
        foreach ($partidos as $partido){
            $arrpartidos .=$partido->id.',';
        }
        $arrpartidos = substr($arrpartidos, 0, -1);//quito última coma
        if ($request->has('buscarpor')){
            $nombre = $request->get('buscarpor');

            $request->session()->put('nombre_filtro_jugador', $request->get('buscarpor'));

        }
        else{
            $nombre = $request->session()->get('nombre_filtro_jugador');

        }
        $nombreFiltro='';

        if ($nombre) {
            // $nombre viene de la URL y este fragmento se pega DENTRO de un literal
            // del SQL, a veces mas de una vez en la misma consulta. Un binding con
            // nombre no sirve aca: PDO sin emulacion no permite repetir el mismo
            // placeholder. Se escapa con el quote() del driver, que ya devuelve el
            // valor entre comillas.
            $nombreLike = DB::connection()->getPdo()->quote('%'.$nombre.'%');
            $nombreFiltro = " AND (personas.apellido LIKE $nombreLike OR personas.nombre LIKE $nombreLike) ";

        }
        $tarjetas = DB::select('SELECT jugadors.id, personas.name as jugador, CONCAT(personas.apellido,\', \',personas.nombre) completo, count( case when tipo=\'Amarilla\' then 1 else NULL end) as  amarillas
, count( case when tipo=\'Roja\' or tipo=\'Doble Amarilla\' then 1 else NULL end) as  rojas, "" foto
FROM tarjetas
INNER JOIN jugadors ON tarjetas.jugador_id = jugadors.id
INNER JOIN personas ON jugadors.persona_id = personas.id
INNER JOIN partidos ON tarjetas.partido_id = partidos.id
INNER JOIN fechas ON partidos.fecha_id = fechas.id
INNER JOIN grupos ON grupos.id = fechas.grupo_id

WHERE  grupos.torneo_id='.$torneo_id.' AND grupos.id IN ('.$arrgrupos.')
GROUP BY jugadors.id, jugador
ORDER BY rojas DESC, amarillas DESC, jugador ASC');


        $page = $request->query('page', 1);

        $paginate = 15;

        $offSet = ($page * $paginate) - $paginate;

        $itemsForCurrentPage = array_slice($tarjetas, $offSet, $paginate, true);

        $tarjetas = new \Illuminate\Pagination\LengthAwarePaginator($itemsForCurrentPage, count($tarjetas), $paginate, $page);


        foreach ($tarjetas as $tarjeta){

            $sql2='SELECT DISTINCT escudo
FROM equipos
INNER JOIN alineacions ON equipos.id = alineacions.equipo_id
INNER JOIN partidos ON partidos.id = alineacions.partido_id
WHERE alineacions.jugador_id = '.$tarjeta->id.' AND alineacions.partido_id IN ('.$arrpartidos.') ORDER BY partidos.dia ASC';



            $escudos = DB::select($sql2);


            foreach ($escudos as $escudo){

                $tarjeta->foto .= $escudo->escudo.',';
            }


        }

        $tarjetas->setPath(route('grupos.tarjetas',  array('torneoId' => $torneo->id)));

        //dd($tarjetas);

        $i=$offSet+1;
        return view('grupos.tarjetas', compact('torneo','tarjetas','i'));
    }

    public function tarjetasPublic(Request $request)
    {

        // El campo de orden va derecho al ORDER BY, que no admite bindings: la
        // unica defensa posible es lista blanca. Las claves son las mismas que
        // ofrece la vista grupos/tarjetasPublic (las columnas clickeables).
        $orderRaw = (string) $request->query('order', '');
        $order = in_array($orderRaw, ['amarillas', 'rojas', 'jugados', 'prom_amarillas', 'prom_rojas'], true)
            ? $orderRaw
            : 'rojas';
        $tipoOrder = strtoupper((string) $request->query('tipoOrder')) === 'ASC' ? 'ASC' : 'DESC';

        $torneo_id = (int) $request->query('torneoId');
        $torneo=Torneo::findOrFail($torneo_id);

        $grupos = Grupo::where('torneo_id', '=',$torneo_id)->get();
        $arrgrupos='';
        foreach ($grupos as $grupo){
            $arrgrupos .=$grupo->id.',';
        }
        $arrgrupos = substr($arrgrupos, 0, -1);//quito última coma

        $fechas = Fecha::wherein('grupo_id',explode(',', $arrgrupos))->get();

        $arrfechas='';
        foreach ($fechas as $fecha){
            $arrfechas .=$fecha->id.',';
        }
        $arrfechas = substr($arrfechas, 0, -1);//quito última coma

        $partidos = Partido::wherein('fecha_id',explode(',', $arrfechas))->get();

        $arrpartidos='';
        foreach ($partidos as $partido){
            $arrpartidos .=$partido->id.',';
        }
        $arrpartidos = substr($arrpartidos, 0, -1);//quito última coma
        if ($request->has('buscarpor')){
            $nombre = $request->get('buscarpor');

            $request->session()->put('nombre_filtro_jugador', $request->get('buscarpor'));

        }
        else{
            $nombre = $request->session()->get('nombre_filtro_jugador');

        }
        $nombreFiltro='';

        if ($nombre) {
            // $nombre viene de la URL y este fragmento se pega DENTRO de un literal
            // del SQL, a veces mas de una vez en la misma consulta. Un binding con
            // nombre no sirve aca: PDO sin emulacion no permite repetir el mismo
            // placeholder. Se escapa con el quote() del driver, que ya devuelve el
            // valor entre comillas.
            $nombreLike = DB::connection()->getPdo()->quote('%'.$nombre.'%');
            $nombreFiltro = " AND (personas.apellido LIKE $nombreLike OR personas.nombre LIKE $nombreLike) ";

        }

        $tarjetas = DB::select('SELECT jugadors.id, personas.name as jugador, CONCAT(personas.apellido,\', \',personas.nombre) completo, count( case when tipo=\'Amarilla\' then 1 else NULL end) as  amarillas
, count( case when tipo=\'Roja\' or tipo=\'Doble Amarilla\' then 1 else NULL end) as  rojas, "" escudo, personas.foto, personas.nacionalidad, "0" as jugados
FROM tarjetas
INNER JOIN jugadors ON tarjetas.jugador_id = jugadors.id
INNER JOIN personas ON jugadors.persona_id = personas.id
INNER JOIN partidos ON tarjetas.partido_id = partidos.id
INNER JOIN fechas ON partidos.fecha_id = fechas.id
INNER JOIN grupos ON grupos.id = fechas.grupo_id

WHERE  grupos.torneo_id='.$torneo_id.' AND grupos.id IN ('.$arrgrupos.')'.$nombreFiltro.'
GROUP BY jugadors.id, jugador, nacionalidad, foto

        ORDER BY '.$order.' '.$tipoOrder.', amarillas DESC, jugador ASC');

        $page = $request->query('page', 1);

        $paginate = 15;

        $offSet = ($page * $paginate) - $paginate;

        $itemsForCurrentPage = array_slice($tarjetas, $offSet, $paginate, true);

        $tarjetas = new \Illuminate\Pagination\LengthAwarePaginator($itemsForCurrentPage, count($tarjetas), $paginate, $page);


        foreach ($tarjetas as $tarjeta){

            $sql2='SELECT DISTINCT escudo, equipo_id
FROM equipos
INNER JOIN alineacions ON equipos.id = alineacions.equipo_id
INNER JOIN partidos ON partidos.id = alineacions.partido_id
WHERE alineacions.jugador_id = '.$tarjeta->id.' AND alineacions.partido_id IN ('.$arrpartidos.') ORDER BY partidos.dia ASC';



            $escudos = DB::select($sql2);


            foreach ($escudos as $escudo){

                $tarjeta->escudo .= $escudo->escudo.'_'.$escudo->equipo_id.',';
            }
            $sql3="SELECT alineacions.jugador_id, COUNT(alineacions.jugador_id) as jugados
FROM torneos t2 INNER JOIN grupos g2 ON t2.id = g2.torneo_id
INNER JOIN fechas ON fechas.grupo_id = g2.id
INNER JOIN partidos ON partidos.fecha_id = fechas.id
INNER JOIN alineacions ON alineacions.partido_id = partidos.id
INNER JOIN grupos ON grupos.id = fechas.grupo_id
WHERE alineacions.tipo = 'Titular' AND grupos.torneo_id=".$torneo_id." AND grupos.id IN (".$arrgrupos.") AND alineacions.jugador_id = ".$tarjeta->id. " GROUP BY alineacions.jugador_id";

            //echo $sql3;

            $jugados = DB::select($sql3);


            foreach ($jugados as $jugado){

                $tarjeta->jugados += $jugado->jugados;
            }

            $sql4="SELECT cambios.jugador_id, COUNT(cambios.jugador_id)  as jugados
FROM torneos t2 INNER JOIN grupos g2 ON t2.id = g2.torneo_id
INNER JOIN fechas ON fechas.grupo_id = g2.id
INNER JOIN partidos ON partidos.fecha_id = fechas.id
INNER JOIN cambios ON cambios.partido_id = partidos.id
INNER JOIN grupos ON grupos.id = fechas.grupo_id
WHERE cambios.tipo = 'Entra' AND grupos.torneo_id=".$torneo_id." AND grupos.id IN (".$arrgrupos.") AND cambios.jugador_id = ".$tarjeta->id. " GROUP BY cambios.jugador_id";



            $jugados = DB::select($sql4);


            foreach ($jugados as $jugado){

                $tarjeta->jugados += $jugado->jugados;
            }
        }

        $tarjetas->setPath(route('grupos.tarjetasPublic',  array('torneoId' => $torneo->id,'order'=>$order,'tipoOrder'=>$tipoOrder)));

        //dd($tarjetas);

        $i=$offSet+1;
        return view('grupos.tarjetasPublic', compact('torneo','tarjetas','i','order','tipoOrder'));
    }

    public function arqueros(Request $request)
    {
        $torneo_id = (int) $request->query('torneoId');
        $torneo=Torneo::findOrFail($torneo_id);
        // El campo de orden va derecho al ORDER BY, que no admite bindings: la
        // unica defensa posible es lista blanca. Las claves son las mismas que
        // ofrece la vista grupos/arqueros (las columnas clickeables).
        $orderRaw = (string) $request->query('order', '');
        $order = in_array($orderRaw, ['jugados', 'recibidos', 'invictas'], true)
            ? $orderRaw
            : 'jugados';
        $tipoOrder = strtoupper((string) $request->query('tipoOrder')) === 'ASC' ? 'ASC' : 'DESC';
        $grupos = Grupo::where('torneo_id', '=',$torneo_id)->get();
        $arrgrupos='';
        foreach ($grupos as $grupo){
            $arrgrupos .=$grupo->id.',';
        }
        $arrgrupos = substr($arrgrupos, 0, -1);//quito última coma

        $fechas = Fecha::wherein('grupo_id',explode(',', $arrgrupos))->get();

        $arrfechas='';
        foreach ($fechas as $fecha){
            $arrfechas .=$fecha->id.',';
        }
        $arrfechas = substr($arrfechas, 0, -1);//quito última coma

        $partidos = Partido::wherein('fecha_id',explode(',', $arrfechas))->get();

        $arrpartidos='';
        foreach ($partidos as $partido){
            $arrpartidos .=$partido->id.',';
        }
        $arrpartidos = substr($arrpartidos, 0, -1);//quito última coma
        if ($request->has('buscarpor')){
            $nombre = $request->get('buscarpor');

            $request->session()->put('nombre_filtro_jugador', $request->get('buscarpor'));

        }
        else{
            $nombre = $request->session()->get('nombre_filtro_jugador');

        }
        $nombreFiltro='';

        if ($nombre) {
            // $nombre viene de la URL y este fragmento se pega DENTRO de un literal
            // del SQL, a veces mas de una vez en la misma consulta. Un binding con
            // nombre no sirve aca: PDO sin emulacion no permite repetir el mismo
            // placeholder. Se escapa con el quote() del driver, que ya devuelve el
            // valor entre comillas.
            $nombreLike = DB::connection()->getPdo()->quote('%'.$nombre.'%');
            $nombreFiltro = " AND (personas.apellido LIKE $nombreLike OR personas.nombre LIKE $nombreLike) ";

        }

        $arqueros = DB::select('SELECT jugadors.id, personas.name as jugador, CONCAT(personas.apellido,\', \',personas.nombre) completo, COUNT(jugadors.id) as jugados,
sum(case when alineacions.equipo_id=partidos.equipol_id then partidos.golesv else partidos.golesl END) AS recibidos,
sum(case when alineacions.equipo_id=partidos.equipol_id and partidos.golesv = 0 then 1 else CASE when alineacions.equipo_id=partidos.equipov_id and partidos.golesl = 0 THEN 1 ELSE 0 END END) AS invictas, personas.foto, "" escudo, personas.nacionalidad
FROM alineacions
INNER JOIN jugadors ON alineacions.jugador_id = jugadors.id AND jugadors.tipoJugador = \'Arquero\'
INNER JOIN personas ON jugadors.persona_id = personas.id
INNER JOIN partidos ON alineacions.partido_id = partidos.id
INNER JOIN fechas ON partidos.fecha_id = fechas.id
INNER JOIN grupos ON grupos.id = fechas.grupo_id
LEFT JOIN cambios ON alineacions.partido_id = cambios.partido_id AND cambios.jugador_id = jugadors.id
WHERE  (alineacions.tipo = \'Titular\' OR cambios.tipo = \'Entra\')  AND grupos.torneo_id='.$torneo_id.' AND grupos.id IN ('.$arrgrupos.')'.$nombreFiltro.'
GROUP BY jugadors.id, jugador, nacionalidad, foto
ORDER BY '.$order.' '.$tipoOrder.', jugados DESC, recibidos ASC');


        $page = $request->query('page', 1);

        $paginate = 15;

        $offSet = ($page * $paginate) - $paginate;

        $itemsForCurrentPage = array_slice($arqueros, $offSet, $paginate, true);

        $arqueros = new \Illuminate\Pagination\LengthAwarePaginator($itemsForCurrentPage, count($arqueros), $paginate, $page);


        foreach ($arqueros as $arquero){

            $sql2='SELECT DISTINCT escudo, equipo_id
FROM equipos
INNER JOIN alineacions ON equipos.id = alineacions.equipo_id
INNER JOIN partidos ON partidos.id = alineacions.partido_id
WHERE alineacions.jugador_id = '.$arquero->id.' AND alineacions.partido_id IN ('.$arrpartidos.') ORDER BY partidos.dia ASC';



            $escudos = DB::select($sql2);


            foreach ($escudos as $escudo){

                $arquero->escudo .= $escudo->escudo.'_'.$escudo->equipo_id.',';
            }

        }



        $arqueros->setPath(route('grupos.arqueros',  array('torneoId' => $torneo->id,'order'=>$order,'tipoOrder'=>$tipoOrder)));

        //dd($tarjetas);

        $i=$offSet+1;
        return view('grupos.arqueros', compact('torneo','arqueros','i','order','tipoOrder'));
    }

    public function metodo(Request $request)
    {
        $torneo_id = (int) $request->query('torneoId');
        $torneo=Torneo::findOrFail($torneo_id);

        $grupos = Grupo::where('torneo_id', '=',$torneo_id)->get();

        $arrPosiciones = array();
        $arrFaltantes = array();
        $arrPrimeros = array();

        $arrgrupos='';
        foreach ($grupos as $grupo){
            $arrgrupos .=$grupo->id.',';
        }

        $fechaNumero = $request->query('fechaNumero');
        // Entra a cuatro consultas dentro de un literal. No se castea a int
        // porque fechas.numero puede venir como '01' o con letras: se acota a
        // caracteres que no pueden cerrar la comilla ni escapar nada.
        $fechaNumero = preg_replace('/[^0-9A-Za-z ]/', '', (string) $fechaNumero);

        if (empty($fechaNumero)){
            //$fechaNumero = '01';
            $ultimaFecha=Fecha::wherein('grupo_id',explode(',', $arrgrupos))->orderBy('numero','desc')->get();
            $fechaNumero = $ultimaFecha[0]->numero;
        }

        $fechas=Fecha::wherein('grupo_id',explode(',', $arrgrupos))->where('numero','=',$fechaNumero)->get();
        $arrfechas='';
        foreach ($fechas as $fecha){
            $arrfechas .=$fecha->id.',';
        }

        $fechas=Fecha::select('numero')->distinct()->wherein('grupo_id',explode(',', $arrgrupos))->orderBy('numero','ASC')->get();



        foreach ($grupos as $grupo){
            if ($grupo->posiciones){
                $sql="SELECT foto, equipo,
       count(*) jugados,
       count(case when golesl > golesv then 1 end) ganados,
       count(case when golesv > golesl then 1 end) perdidos,
       count(case when golesl = golesv then 1 end) empatados,
       sum(golesl) golesl,
       sum(golesv) golesv,
       sum(golesl) - sum(golesv) diferencia,
       sum(
             case when golesl > golesv then 3 else 0 end
           + case when golesl = golesv then 1 else 0 end
       ) puntaje, equipo_id, '' puntos
from (
       select  DISTINCT equipos.nombre equipo, golesl, golesv, equipos.escudo foto, fechas.id fecha_id, equipos.id equipo_id
		 from partidos
		 INNER JOIN equipos ON partidos.equipol_id = equipos.id
		 INNER JOIN plantillas ON plantillas.equipo_id = equipos.id
		 INNER JOIN fechas ON partidos.fecha_id = fechas.id
		 INNER JOIN grupos ON fechas.grupo_id = grupos.id AND grupos.posiciones = 1 AND grupos.torneo_id = ".$grupo->torneo->id." AND grupos.agrupacion = ".$grupo->agrupacion."
		 WHERE fechas.numero <= '".$fechaNumero."' AND golesl is not null AND golesv is not null AND EXISTS (SELECT p2.id FROM plantillas p2 WHERE plantillas.equipo_id = p2.equipo_id AND p2.grupo_id = ".$grupo->id.")
     union all
       select DISTINCT equipos.nombre equipo, golesv, golesl, equipos.escudo foto, fechas.id fecha_id, equipos.id equipo_id
		 from partidos
		 INNER JOIN equipos ON partidos.equipov_id = equipos.id
		 INNER JOIN plantillas ON plantillas.equipo_id = equipos.id
		 INNER JOIN fechas ON partidos.fecha_id = fechas.id
		 INNER JOIN grupos ON fechas.grupo_id = grupos.id AND grupos.posiciones = 1 AND grupos.torneo_id = ".$grupo->torneo->id." AND grupos.agrupacion = ".$grupo->agrupacion."
		 WHERE fechas.numero <= '".$fechaNumero."' AND golesl is not null AND golesv is not null AND EXISTS (SELECT p2.id FROM plantillas p2 WHERE plantillas.equipo_id = p2.equipo_id AND p2.grupo_id = ".$grupo->id.")
) a
group by equipo, foto, equipo_id

order by puntaje desc, diferencia DESC, golesl DESC, equipo ASC";

                $posiciones = DB::select($sql);
                for ($j = 0; $j <= 4; $j++) {
                    //dd($posiciones[$j]);
                    $totalPuntos = 0;
                    $arrPrimeros[$posiciones[$j]->equipo_id]=$posiciones[$j];
                    $sql1 = "SELECT e2.nombre, e2.id
FROM equipos e2
LEFT JOIN plantillas ON e2.id = plantillas.equipo_id
WHERE plantillas.grupo_id = ".$grupo->id." AND e2.id!=".$posiciones[$j]->equipo_id." and e2.id NOT IN (
SELECT locales.id
FROM fechas
LEFT JOIN partidos ON fechas.id = partidos.fecha_id
LEFT JOIN equipos locales ON partidos.equipol_id = locales.id

WHERE fechas.numero <= '".$fechaNumero."' AND fechas.grupo_id = ".$grupo->id." AND partidos.golesl IS not NULL AND partidos.golesv IS not NULL
AND partidos.equipov_id = ".$posiciones[$j]->equipo_id."
UNION ALL
SELECT visitantes.id
FROM fechas
LEFT JOIN partidos ON fechas.id = partidos.fecha_id
LEFT JOIN equipos visitantes ON partidos.equipov_id = visitantes.id

WHERE fechas.numero <= '".$fechaNumero."' AND fechas.grupo_id = ".$grupo->id." AND partidos.golesl IS not NULL AND partidos.golesv IS not NULL
AND partidos.equipol_id = ".$posiciones[$j]->equipo_id.")";
                    $faltantes = DB::select($sql1);
                    foreach ($faltantes as $faltante){
                        foreach ($posiciones as $equipo){
                            if($faltante->id == $equipo->equipo_id){
                                Log::info($posiciones[$j]->equipo.': '.$equipo->equipo.' -> '.$equipo->puntaje);
                                $totalPuntos += $equipo->puntaje;
                                break;
                            }

                        }
                    }

                    //$arrFaltantes[$posiciones[$j]->equipo_id]=$faltantes;
                    $arrPrimeros[$posiciones[$j]->equipo_id]->puntos = $totalPuntos;
                }
                foreach ($arrPrimeros as $key => $row)
                {
                    $count[$key] = $row->puntos;
                }
                array_multisort($count, SORT_ASC, $arrPrimeros);
                //dd($arrFaltantes);

                $arrPosiciones[$grupo->nombre]=$posiciones;
            }

        }





        return view('grupos.metodo', compact('torneo','arrPosiciones','arrPrimeros','fechas','fecha'));
    }

    public function jugadores(Request $request)
    {
        $torneo_id = (int) $request->query('torneoId');
        $torneo=Torneo::findOrFail($torneo_id);

        // El campo de orden va derecho al ORDER BY, que no admite bindings: la
        // unica defensa posible es lista blanca. Las claves son las mismas que
        // ofrece la vista grupos/jugadores (las columnas clickeables).
        $orderRaw = (string) $request->query('order', '');
        $order = in_array($orderRaw, ['jugados', 'Goles', 'amarillas', 'rojas', 'errados', 'atajos', 'recibidos', 'invictas'], true)
            ? $orderRaw
            : 'jugados';
        $tipoOrder = strtoupper((string) $request->query('tipoOrder')) === 'ASC' ? 'ASC' : 'DESC';

        $grupos = Grupo::where('torneo_id', '=',$torneo_id)->get();
        $arrgrupos='';
        foreach ($grupos as $grupo){
            $arrgrupos .=$grupo->id.',';
        }
        $arrgrupos = substr($arrgrupos, 0, -1);//quito última coma

        $fechas = Fecha::wherein('grupo_id',explode(',', $arrgrupos))->get();

        $arrfechas='';
        foreach ($fechas as $fecha){
            $arrfechas .=$fecha->id.',';
        }
        $arrfechas = substr($arrfechas, 0, -1);//quito última coma

        $partidos = Partido::wherein('fecha_id',explode(',', $arrfechas))->get();

        $arrpartidos='';
        foreach ($partidos as $partido){
            $arrpartidos .=$partido->id.',';
        }
        $arrpartidos = substr($arrpartidos, 0, -1);//quito última coma

        if ($request->has('buscarpor')){
            $nombre = $request->get('buscarpor');

            $request->session()->put('nombre_filtro_jugador', $request->get('buscarpor'));

        }
        else{
            $nombre = $request->session()->get('nombre_filtro_jugador');

        }
        $nombreFiltro='';

        if ($nombre) {
            // $nombre viene de la URL y este fragmento se pega DENTRO de un literal
            // del SQL, a veces mas de una vez en la misma consulta. Un binding con
            // nombre no sirve aca: PDO sin emulacion no permite repetir el mismo
            // placeholder. Se escapa con el quote() del driver, que ya devuelve el
            // valor entre comillas.
            $nombreLike = DB::connection()->getPdo()->quote('%'.$nombre.'%');
            $nombreFiltro = " AND (personas.name LIKE $nombreLike) ";

        }


        $sql = 'SELECT jugador_id, "" escudo, foto, nacionalidad, jugador,
       sum(jugados) jugados,

       sum(goles) goles,
       sum(rojas) rojas,
       sum(amarillas) amarillas,
       sum(errados) errados,

       sum(recibidos) recibidos,
       sum(invictas) invictas,
       sum(atajos) atajos

from

(SELECT jugadors.id AS jugador_id, personas.foto, personas.nacionalidad,"0" as jugados, personas.name as jugador, CONCAT(personas.apellido,\', \',personas.nombre) completo, "1" as goles, "0" as  amarillas
, "0" as  rojas, "0" as  recibidos, "0" as  invictas, "0" as  errados, "0" as  atajos
FROM gols
INNER JOIN jugadors ON gols.jugador_id = jugadors.id
INNER JOIN personas ON jugadors.persona_id = personas.id
INNER JOIN partidos ON gols.partido_id = partidos.id
INNER JOIN fechas ON partidos.fecha_id = fechas.id
INNER JOIN grupos ON grupos.id = fechas.grupo_id

WHERE gols.tipo <> \'En contra\' AND grupos.torneo_id='.$torneo_id.' AND grupos.id IN ('.$arrgrupos.')'.$nombreFiltro.'

 UNION ALL
 SELECT jugadors.id AS jugador_id, personas.foto, personas.nacionalidad,"0" as jugados, personas.name as jugador, CONCAT(personas.apellido,\', \',personas.nombre) completo, "0" AS goles, ( case when tipo=\'Amarilla\' then 1 else NULL end) as  amarillas
, ( case when tipo=\'Roja\' or tipo=\'Doble Amarilla\' then 1 else NULL end) as  rojas, "0" as  recibidos, "0" as  invictas, "0" as  errados, "0" as  atajos
FROM tarjetas
INNER JOIN jugadors ON tarjetas.jugador_id = jugadors.id
INNER JOIN personas ON jugadors.persona_id = personas.id
LEFT JOIN partidos ON tarjetas.partido_id = partidos.id
INNER JOIN fechas ON partidos.fecha_id = fechas.id
INNER JOIN grupos ON grupos.id = fechas.grupo_id

WHERE  grupos.torneo_id='.$torneo_id.' AND grupos.id IN ('.$arrgrupos.')'.$nombreFiltro.'

UNION ALL
 SELECT jugadors.id AS jugador_id, personas.foto, personas.nacionalidad,"0" as jugados, personas.name as jugador, CONCAT(personas.apellido,\', \',personas.nombre) completo, "0" AS goles, "0" as  amarillas, "0" as  rojas, "0" as  recibidos, "0" as  invictas, ( case when tipo=\'Errado\' or tipo=\'Atajado\' then 1 else NULL end) as  errados
, ( case when tipo=\'Atajo\' then 1 else NULL end) as  atajos
FROM penals
INNER JOIN jugadors ON penals.jugador_id = jugadors.id
INNER JOIN personas ON jugadors.persona_id = personas.id
LEFT JOIN partidos ON penals.partido_id = partidos.id
INNER JOIN fechas ON partidos.fecha_id = fechas.id
INNER JOIN grupos ON grupos.id = fechas.grupo_id

WHERE  grupos.torneo_id='.$torneo_id.' AND grupos.id IN ('.$arrgrupos.')'.$nombreFiltro.'

UNION ALL
 SELECT jugadors.id AS jugador_id, personas.foto, personas.nacionalidad,"1" as jugados, personas.name as jugador, CONCAT(personas.apellido,\', \',personas.nombre) completo, "0" AS goles, "0" as  amarillas
, "0" as  rojas, (case when alineacions.equipo_id=partidos.equipol_id then partidos.golesv else partidos.golesl END) AS recibidos,
(case when alineacions.equipo_id=partidos.equipol_id and partidos.golesv = 0 then 1 else CASE when alineacions.equipo_id=partidos.equipov_id and partidos.golesl = 0 THEN 1 ELSE 0 END END) AS invictas, "0" as  errados, "0" as  atajos
FROM alineacions
INNER JOIN jugadors ON alineacions.jugador_id = jugadors.id AND jugadors.tipoJugador = \'Arquero\'
INNER JOIN personas ON jugadors.persona_id = personas.id
INNER JOIN partidos ON alineacions.partido_id = partidos.id
INNER JOIN fechas ON partidos.fecha_id = fechas.id
INNER JOIN grupos ON grupos.id = fechas.grupo_id

WHERE  alineacions.tipo = \'Titular\'  AND grupos.torneo_id='.$torneo_id.' AND grupos.id IN ('.$arrgrupos.')'.$nombreFiltro.'

UNION ALL
 SELECT jugadors.id AS jugador_id, personas.foto, personas.nacionalidad,"1" as jugados, personas.name as jugador, CONCAT(personas.apellido,\', \',personas.nombre) completo, "0" AS goles, "0" as  amarillas
, "0" as  rojas, "0" AS recibidos,
"0" AS invictas, "0" as  errados, "0" as  atajos
FROM alineacions
INNER JOIN jugadors ON alineacions.jugador_id = jugadors.id AND jugadors.tipoJugador != \'Arquero\'
INNER JOIN personas ON jugadors.persona_id = personas.id
INNER JOIN partidos ON alineacions.partido_id = partidos.id
INNER JOIN fechas ON partidos.fecha_id = fechas.id
INNER JOIN grupos ON grupos.id = fechas.grupo_id
LEFT JOIN cambios ON alineacions.partido_id = cambios.partido_id AND cambios.jugador_id = jugadors.id
WHERE  (alineacions.tipo = \'Titular\' OR cambios.tipo = \'Entra\')  AND grupos.torneo_id='.$torneo_id.' AND grupos.id IN ('.$arrgrupos.')'.$nombreFiltro.'

UNION ALL
SELECT jugadors.id AS jugador_id, personas.foto, personas.nacionalidad,"1" as jugados, personas.name as jugador, CONCAT(personas.apellido,\', \',personas.nombre) completo, "0" AS goles, "0" as  amarillas
, "0" as  rojas, "0" AS recibidos,
"0" AS invictas, "0" as  errados, "0" as  atajos
FROM alineacions
INNER JOIN jugadors ON alineacions.jugador_id = jugadors.id AND jugadors.tipoJugador = \'Arquero\'
INNER JOIN personas ON jugadors.persona_id = personas.id
INNER JOIN partidos ON alineacions.partido_id = partidos.id
INNER JOIN fechas ON partidos.fecha_id = fechas.id
INNER JOIN grupos ON grupos.id = fechas.grupo_id
LEFT JOIN cambios ON alineacions.partido_id = cambios.partido_id AND cambios.jugador_id = jugadors.id
WHERE  (cambios.tipo = \'Entra\') AND grupos.torneo_id='.$torneo_id.' AND grupos.id IN ('.$arrgrupos.')'.$nombreFiltro.'
) a

group by jugador_id,jugador, nacionalidad, foto
ORDER BY '.$order.' '.$tipoOrder.', jugador ASC';

        $jugadores = DB::select($sql);



        $page = $request->query('page', 1);

        $paginate = 15;

        $offSet = ($page * $paginate) - $paginate;

        $itemsForCurrentPage = array_slice($jugadores, $offSet, $paginate, true);



        $jugadores = new \Illuminate\Pagination\LengthAwarePaginator($itemsForCurrentPage, count($jugadores), $paginate, $page);


        foreach ($jugadores as $jugador){

            $sql2='SELECT DISTINCT escudo, equipo_id
FROM equipos
INNER JOIN alineacions ON equipos.id = alineacions.equipo_id
INNER JOIN partidos ON partidos.id = alineacions.partido_id
WHERE alineacions.jugador_id = '.$jugador->jugador_id.' AND alineacions.partido_id IN ('.$arrpartidos.') ORDER BY partidos.dia ASC';



            $escudos = DB::select($sql2);


            foreach ($escudos as $escudo){

                $jugador->escudo .= $escudo->escudo.'_'.$escudo->equipo_id.',';
            }



        }

        $jugadores->setPath(route('grupos.jugadores',  array('torneoId' => $torneo->id,'order'=>$order,'tipoOrder'=>$tipoOrder)));



        $i=$offSet+1;


        return view('grupos.jugadores', compact('torneo','jugadores','i','order','tipoOrder'));
    }

    public function tecnicos(Request $request)
    {

        $torneo_id = (int) $request->query('torneoId');
        $torneo=Torneo::findOrFail($torneo_id);

        // El campo de orden va derecho al ORDER BY, que no admite bindings: la
        // unica defensa posible es lista blanca. Las claves son las mismas que
        // ofrece la vista grupos/tecnicos (las columnas clickeables).
        $orderRaw = (string) $request->query('order', '');
        $order = in_array($orderRaw, ['puntaje', 'Jugados', 'Ganados', 'Empatados', 'Perdidos', 'golesl', 'golesv', 'diferencia', 'prom'], true)
            ? $orderRaw
            : 'puntaje';
        $tipoOrder = strtoupper((string) $request->query('tipoOrder')) === 'ASC' ? 'ASC' : 'DESC';

        if ($request->has('buscarpor')){
            $nombre = $request->get('buscarpor');

            $request->session()->put('nombre_filtro_jugador', $request->get('buscarpor'));

        }
        else{
            $nombre = $request->session()->get('nombre_filtro_jugador');

        }
        $nombreFiltro='';

        if ($nombre) {
            // $nombre viene de la URL y este fragmento se pega DENTRO de un literal
            // del SQL, a veces mas de una vez en la misma consulta. Un binding con
            // nombre no sirve aca: PDO sin emulacion no permite repetir el mismo
            // placeholder. Se escapa con el quote() del driver, que ya devuelve el
            // valor entre comillas.
            $nombreLike = DB::connection()->getPdo()->quote('%'.$nombre.'%');
            $nombreFiltro = " AND (personas.apellido LIKE $nombreLike OR personas.nombre LIKE $nombreLike) ";

        }


        $sql = 'SELECT tecnico, fotoTecnico, nacionalidadTecnico, tecnico_id,
       count(*) jugados,
       count(case when golesl > golesv then 1 end) ganados,
       count(case when golesv > golesl then 1 end) perdidos,
       count(case when golesl = golesv then 1 end) empatados,
       sum(golesl) golesl,
       sum(golesv) golesv,
       sum(golesl) - sum(golesv) diferencia,
       sum(
             case when golesl > golesv then 3 else 0 end
           + case when golesl = golesv then 1 else 0 end
       ) puntaje, CONCAT(
    ROUND(
      (  sum(
             case when golesl > golesv then 3 else 0 end
           + case when golesl = golesv then 1 else 0 end
       ) * 100/(COUNT(*)*3) ),
      2
    ), \'%\') porcentaje,
    ROUND(
      (  sum(
             case when golesl > golesv then 3 else 0 end
           + case when golesl = golesv then 1 else 0 end
       ) /COUNT(*) ),
      2
    ) prom, "" escudo, "" AS jugando, "" AS titulos
from (
       select  DISTINCT personas.name as tecnico, CONCAT(personas.apellido,\', \',personas.nombre) completo, personas.foto fotoTecnico, personas.nacionalidad nacionalidadTecnico, tecnicos.id tecnico_id, golesl, golesv, equipos.escudo foto, fechas.id fecha_id
		 from partidos
		 INNER JOIN equipos ON partidos.equipol_id = equipos.id
		 INNER JOIN plantillas ON plantillas.equipo_id = equipos.id
		 INNER JOIN fechas ON partidos.fecha_id = fechas.id
		 INNER JOIN grupos ON fechas.grupo_id = grupos.id
		 INNER JOIN partido_tecnicos ON partidos.id = partido_tecnicos.partido_id AND equipos.id = partido_tecnicos.equipo_id
		 INNER JOIN tecnicos ON tecnicos.id = partido_tecnicos.tecnico_id
		 INNER JOIN personas ON personas.id = tecnicos.persona_id
		 WHERE golesl is not null AND golesv is not null AND grupos.torneo_id = '.$torneo_id.$nombreFiltro;


        $sql .=' union all
       select DISTINCT personas.name as tecnico, CONCAT(personas.apellido,\', \',personas.nombre) completo, personas.foto fotoTecnico, personas.nacionalidad nacionalidadTecnico, tecnicos.id tecnico_id, golesv, golesl, equipos.escudo foto, fechas.id fecha_id
		 from partidos
		 INNER JOIN equipos ON partidos.equipov_id = equipos.id
		 INNER JOIN plantillas ON plantillas.equipo_id = equipos.id
		 INNER JOIN fechas ON partidos.fecha_id = fechas.id
		 INNER JOIN grupos ON fechas.grupo_id = grupos.id
		 INNER JOIN partido_tecnicos ON partidos.id = partido_tecnicos.partido_id AND equipos.id = partido_tecnicos.equipo_id
		 INNER JOIN tecnicos ON tecnicos.id = partido_tecnicos.tecnico_id
		 INNER JOIN personas ON personas.id = tecnicos.persona_id
		 WHERE golesl is not null AND golesv is not null AND grupos.torneo_id = '.$torneo_id.$nombreFiltro;

        $sql .=' ) a
group by tecnico, fotoTecnico, nacionalidadTecnico, tecnico_id



        ORDER BY '.$order.' '.$tipoOrder.', diferencia DESC, golesl DESC, jugados DESC, tecnico ASC';

//echo $sql;

        $goleadores = DB::select($sql);



        $page = $request->query('page', 1);

        $paginate = 15;

        $offSet = ($page * $paginate) - $paginate;

        $itemsForCurrentPage = array_slice($goleadores, $offSet, $paginate, true);



        $goleadores = new \Illuminate\Pagination\LengthAwarePaginator($itemsForCurrentPage, count($goleadores), $paginate, $page);


        foreach ($goleadores as $goleador){






            //print_r($titulosTecnicoLigaEquipo);



            $sql2='SELECT equipo, escudo, equipo_id,
       count(*) jugados,
       count(case when golesl > golesv then 1 end) ganados,
       count(case when golesv > golesl then 1 end) perdidos,
       count(case when golesl = golesv then 1 end) empatados,
       sum(golesl) golesl,
       sum(golesv) golesv,
       sum(golesl) - sum(golesv) diferencia,
       sum(
             case when golesl > golesv then 3 else 0 end
           + case when golesl = golesv then 1 else 0 end
       ) puntaje, CONCAT(
    ROUND(
      (  sum(
             case when golesl > golesv then 3 else 0 end
           + case when golesl = golesv then 1 else 0 end
       ) * 100/(COUNT(*)*3) ),
      2
    ), \'%\') porcentaje
from (
       select   equipos.nombre equipo, equipos.id equipo_id, golesl, golesv, equipos.escudo
		 from partidos
		 INNER JOIN equipos ON partidos.equipol_id = equipos.id
        INNER JOIN fechas ON partidos.fecha_id = fechas.id
		 INNER JOIN grupos ON fechas.grupo_id = grupos.id
		 INNER JOIN partido_tecnicos ON partidos.id = partido_tecnicos.partido_id AND equipos.id = partido_tecnicos.equipo_id
		 INNER JOIN tecnicos ON tecnicos.id = partido_tecnicos.tecnico_id
		 WHERE golesl is not null AND golesv is not NULL AND tecnicos.id = '.$goleador->tecnico_id.' AND grupos.torneo_id = '.$torneo_id.'
     union all
       select equipos.nombre equipo, equipos.id equipo_id, golesv, golesl, equipos.escudo
		 from partidos
		 INNER JOIN equipos ON partidos.equipov_id = equipos.id
         INNER JOIN fechas ON partidos.fecha_id = fechas.id
		 INNER JOIN grupos ON fechas.grupo_id = grupos.id
		 INNER JOIN partido_tecnicos ON partidos.id = partido_tecnicos.partido_id AND equipos.id = partido_tecnicos.equipo_id
		 INNER JOIN tecnicos ON tecnicos.id = partido_tecnicos.tecnico_id
		 WHERE golesl is not null AND golesv is not NULL AND tecnicos.id = '.$goleador->tecnico_id.' AND grupos.torneo_id = '.$torneo_id.'
) a
group by equipo, escudo, equipo_id

order by puntaje desc, diferencia DESC, golesl DESC';



            $escudos = DB::select($sql2);

            foreach ($escudos as $escudo){

                    $goleador->escudo .= $escudo->escudo.'_'.$escudo->equipo_id.'_'.$escudo->puntaje.'_'.$escudo->porcentaje.'_'.$escudo->equipo.',';



            }


        }

        $goleadores->setPath(route('grupos.tecnicos',array('order'=>$order,'tipoOrder'=>$tipoOrder,'torneoId'=>$torneo_id)));


        $i=$offSet+1;


        return view('grupos.tecnicos', compact('goleadores','i','order','tipoOrder','torneo_id','torneo'));
    }
}

{{--
    Los botones de cada fila.

    Los primeros los declara cada chequeo en `Controles::definiciones()` y
    llevan a la pantalla donde se corrige a mano. Los dos últimos valen para
    cualquier chequeo, porque la fila siempre es un partido:

      TM       - la ficha DEL PARTIDO en Transfermarkt. Sale solo cuando
                 tenemos el gameId, porque es lo único que arma esa URL. Se
                 probó llenar el hueco con el calendario del club o con la
                 búsqueda del equipo y no sirve: un botón que dice TM tiene que
                 abrir el partido, no un lugar desde donde buscarlo.
      Rehacer  - vuelve a bajar el detalle desde TM, y está en TODAS las filas
                 de todos los controles. Siempre va a la vista previa del
                 importador, que muestra qué va a escribir antes de tocar nada.
                 Si el partido no tiene gameId, la vista previa lo busca sola en
                 TM (fixture de los clubes + partidos de los DTs) y lo deja
                 anotado; recién si no lo encuentra pide la URL a mano.
      LF       - la ficha DEL PARTIDO en livefutbol. Está en todas las filas:
                 si ya tenemos el id va directo; si no, pasa por
                 `controles.livefutbol`, que lo busca en el calendario de los
                 clubes, lo anota y redirige. Si no lo encuentra, pide la URL
                 (nunca abre el calendario ni una búsqueda, misma regla que TM).

      Rehacer LF - lo mismo que Rehacer pero desde livefutbol (pegando lo
                 que copia el favorito), para cuando TM viene incompleto.

    Todos abren en otra pestaña: la idea es no perder el lugar en la lista.
--}}
@php
    $partido = $fila->id;
    $mapa = [
        'alineaciones' => ['Alineaciones', 'ctrl-b-verde', route('alineaciones.index', ['partidoId' => $partido])],
        'goles'        => ['Goles',        'ctrl-b-azul',  route('goles.index', ['partidoId' => $partido, 'totalGoles' => (int) $fila->golesl + (int) $fila->golesv])],
        'tarjetas'     => ['Tarjetas',     'ctrl-b-azul',  route('tarjetas.index', ['partidoId' => $partido])],
        'cambios'      => ['Cambios',      'ctrl-b-azul',  route('cambios.index', ['partidoId' => $partido])],
        'penales'      => ['Penales',      'ctrl-b-azul',  route('penales.index', ['partidoId' => $partido])],
        // Vuelve a preguntarle a TM SÓLO los penales fallados de este partido
        // (1 llamada) y reescribe Errado/Atajado/Atajó. No toca nada más.
        'penales_tm'   => ['Penales TM',   'ctrl-b-verde', route('import_detalles.penales', ['partido_id' => $partido, 'correr' => 1])],
        // Rehace SOLO el resultado desde el detalle de TM, separando la tanda.
        // Va con `forzar=1` porque el partido ya tiene marcador cargado (mal) y
        // sin eso `soloMarcador()` no lo pisa. No toca alineación ni incidencias.
        'marcador'     => ['Marcador',     'ctrl-b-verde', route('import_detalles.marcador', ['partido_id' => $partido, 'forzar' => 1])],
        'jueces'       => ['Jueces',       'ctrl-b-azul',  route('partidos.arbitros', ['partidoId' => $partido])],
        // Los dos del control "Sin resultado".
        //
        // `resultado` abre la fecha entera: ahí se tipea el marcador a mano y,
        // si el partido se postergó, se corrige el día —que es el otro motivo
        // por el que un partido aparece en ese control.
        //
        // `marcador_vacio` es el mismo «Marcador» de arriba pero SIN `forzar`:
        // acá el partido no tiene resultado cargado, así que no hay nada que
        // pisar. Con `forzar` la pantalla lo blanquea ANTES de llamar a TM, y
        // eso en un partido vacío no aporta nada y puede dejarlo peor.
        'resultado'      => ['Resultado', 'ctrl-b-verde', route('fechas.edit', $fila->fecha_id)],
        'marcador_vacio' => ['Marcador',  'ctrl-b-verde', route('import_detalles.marcador', ['partido_id' => $partido])],
        // Marcar el partido como excepción: con incidencia deja de aparecer
        // en los controles.
        'incidencia'   => ['Incidencia',   'ctrl-b-gris',  route('incidencias.create', ['torneoId' => $fila->torneo_id, 'partidoId' => $partido])],
    ];

    $gameId = $fila->tm_game_id ?? null;
@endphp

@foreach($def['acciones'] as $accion)
    @if(isset($mapa[$accion]))
        <a href="{{ $mapa[$accion][2] }}" class="{{ $mapa[$accion][1] }}">{{ $mapa[$accion][0] }}</a>
    @endif
@endforeach

@if($gameId)
    <a href="{{ \App\Services\Controles::TM_PARTIDO . $gameId }}" target="_blank" rel="noopener"
       class="ctrl-b-tm" title="Ver el partido en Transfermarkt (gameId {{ $gameId }})">TM</a>
@endif

@php $lfId = $fila->lf_match_id ?? null; @endphp
<a href="{{ $lfId ? \App\Services\LivefutbolPartido::url($lfId) : route('controles.livefutbol', $partido) }}" target="_blank" rel="noopener"
   class="ctrl-b-lf"
   title="{{ $lfId ? 'Ver el partido en livefutbol' : 'Ver el partido en livefutbol (la primera vez lo busca en el calendario de los clubes; puede tardar unos segundos)' }}">LF</a>
@if($lfId)
    {{-- Si la URL guardada está mal (pegada a mano o encontrada mal), acá se cambia o se borra. --}}
    <a href="{{ route('controles.livefutbol', ['partido' => $partido, 'corregir' => 1]) }}" target="_blank" rel="noopener"
       class="ctrl-b-lf-fix" title="Corregir el partido de livefutbol">✎</a>
@endif

<a href="{{ route('import_detalles.ver', ['partido_id' => $partido]) }}" target="_blank" rel="noopener"
   class="ctrl-b-rehacer"
   title="Vuelve a bajar alineación, goles, tarjetas, cambios y árbitros desde Transfermarkt. Si el partido no tiene gameId, lo busca solo por los clubes y la fecha. Primero muestra qué va a escribir.">Rehacer</a>

{{-- El mismo Rehacer pero con lo que trae livefutbol, para cuando TM viene
     incompleto. livefutbol no se puede bajar desde el servidor (Cloudflare):
     abre la pantalla donde se pega lo que copia el favorito «LF → La Planilla»,
     ya con este partido elegido. Ver LivefutbolDetalleController. --}}
<a href="{{ route('import_detalles.livefutbol', ['partido_id' => $partido]) }}" target="_blank" rel="noopener"
   class="ctrl-b-rehacer-lf"
   title="Cargar alineación, goles, tarjetas, cambios y árbitros desde livefutbol: abrí el partido con LF, tocá el favorito «LF → La Planilla» y pegalo en la pantalla que abre este botón. Primero muestra qué va a escribir.">Rehacer LF</a>

{{--
    El botón "no se puede arreglar": la incidencia de un click.

    Hay partidos que no tienen arreglo posible —la ficha de TM dice "no data
    available" para uno de los dos equipos— y Rehacer no cambia nada. Este
    botón carga la incidencia con equipo y puntos vacíos (así no se publica en
    el front ni toca las posiciones) con el tipo del control, y el partido sale
    de ese control y de los que el tipo tape (`Incidencia::TAPA`), no de todos.

    Sale solo en los chequeos marcados con `sin_datos` en `definiciones()`:
    marcar la excepción POR FALTA DE DATOS tiene sentido donde el error puede
    venir del origen, no en un gol repetido (ahí lo que sobra es una fila
    nuestra, y TM no tiene nada que ver). El link gris "Incidencia" sí está en
    todos los controles: ese abre el formulario y lo escribe una persona.

    Es un POST, no un link: la pantalla no escribe sola, igual que los penales.
--}}
@if(!empty($def['sin_datos']))
    @php
        // El texto del botón y el de la incidencia dependen del control que se
        // está mirando: los arma `Controles::motivoSinDatos()` y los manda el
        // controlador en $sinDatos. El `??` es por si algún día se incluye
        // esta partial desde otra pantalla.
        $sinDatos = $sinDatos ?? ['boton' => 'Sin datos en TM', 'texto' => ''];
    @endphp
    {{-- El motivo viaja por `data-motivo` y NO interpolado dentro del confirm:
         metido en el string de JS, una comilla en el texto lo parte al medio. --}}
    <form method="POST" action="{{ route('controles.sinDatos') }}" class="ctrl-form-inline"
          data-motivo="{{ $sinDatos['texto'] }}"
          onsubmit="return confirm('Se va a cargar esta incidencia:\n\n' + this.dataset.motivo + '\n\nEl partido deja de aparecer en TODOS los controles. ¿Seguro?')">
        @csrf
        <input type="hidden" name="partido_id" value="{{ $partido }}">
        <input type="hidden" name="check" value="{{ $def['clave'] ?? '' }}">
        <button type="submit" class="ctrl-b-sindatos"
                title="{{ $sinDatos['texto'] }} Se carga como incidencia y el partido sale de los controles.">{{ $sinDatos['boton'] }}</button>
    </form>
@endif

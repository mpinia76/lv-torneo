@extends('layouts.app')

@section('pageTitle', 'Puestos de LF')

@section('content')
    @php
        $cssControles = public_path('css/controles.css');
        $cssVersion   = is_file($cssControles) ? filemtime($cssControles) : null;
        $nombre = function ($f) { return trim($f['apellido'] . ', ' . $f['nombre'], ', '); };
    @endphp
    <link href="{{ asset('css/controles.css').($cssVersion ? '?v='.$cssVersion : '') }}" rel="stylesheet">
    <style>
        .plf-num { text-align: center; white-space: nowrap; }
        .plf-equipo { margin: 1.2em 0; padding: .8em 1em; border: 1px solid #ddd; border-radius: 4px; }
        .plf-equipo h4 { margin-top: 0; }
        .plf-sug { color: #2e7d32; font-size: .85em; }
        .plf-lista { columns: 3; font-size: .9em; }
    </style>

    <div class="container-fluid ctrl">
        <p><a href="{{ route('controles.index') }}">← Controles de carga</a></p>
        <h1 class="display-6">Puestos de LF</h1>
        <p class="ctrl-intro">
            Fichas creadas desde livefutbol que quedaron como <b>Arquero</b> porque la ficha de LF no traía el puesto
            (la base ponía el primer valor de la lista), y fichas nuevas que se crearon <b>sin puesto</b> (quedan
            como {{ $sinPuesto }} hasta que se confirman acá). Sin arreglar, el control de penales elige cualquiera de ellas
            como el arquero del partido.
            El puesto se deduce del <b>orden de la alineación de LF</b>, que lista primero al arquero: sólo se miran
            alineaciones escritas desde el {{ \Carbon\Carbon::parse($desde)->format('d/m/Y') }} (las de TM no
            siempre lo ponen primero). Las que no son arquero pasan a <b>{{ $sinPuesto }}</b>: LF no dice si son
            defensores o volantes. Esta página no cambia nada hasta que apretás un botón.
        </p>

        @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
        @if(session('error'))<div class="alert alert-danger">{{ session('error') }}</div>@endif

        @if($total === 0)
            <div class="alert alert-success">No hay fichas con el puesto sin confirmar.</div>
        @else
            <table class="table table-condensed" style="max-width: 760px">
                <thead><tr><th>Clase</th><th class="plf-num">Fichas</th><th>Qué se hace</th></tr></thead>
                <tbody>
                <tr><td>Siempre el primer titular</td><td class="plf-num">{{ count($porClase['arquero']) }}</td>
                    <td>Quedan <b>Arquero</b> (automático)</td></tr>
                <tr><td>Titular, nunca el primero</td><td class="plf-num">{{ count($porClase['no_arquero']) }}</td>
                    <td>Pasan a <b>{{ $sinPuesto }}</b> (automático)</td></tr>
                <tr><td>Suplente que entró sólo por jugadores de campo</td><td class="plf-num">{{ count($porClase['suplente_campo']) }}</td>
                    <td>Pasan a <b>{{ $sinPuesto }}</b> (automático)</td></tr>
                <tr><td>A veces primero, a veces no</td><td class="plf-num">{{ count($porClase['mixto']) }}</td>
                    <td>Revisión por equipo, abajo</td></tr>
                <tr><td>Suplente: nunca entró, o entró por el arquero</td><td class="plf-num">{{ count($porClase['sin_titular']) }}</td>
                    <td>Revisión por equipo, abajo</td></tr>
                </tbody>
            </table>

            @php $noArq = array_merge($porClase['no_arquero'], $porClase['suplente_campo']); @endphp
            @if(count($porClase['arquero']) || count($noArq))
                <form method="POST" action="{{ route('controles.puestosLf.automaticos') }}" style="margin-bottom: 1em"
                      onsubmit="return confirm('¿Aplicar las {{ count($porClase['arquero']) + count($noArq) }} automáticas?');">
                    @csrf
                    <button class="btn btn-primary">Aplicar las automáticas
                        ({{ count($porClase['arquero']) }} arqueros · {{ count($noArq) }} a {{ $sinPuesto }})</button>
                </form>

                <details>
                    <summary>Ver las {{ count($porClase['arquero']) }} que quedan como arquero</summary>
                    <ul class="plf-lista">
                        @foreach($porClase['arquero'] as $f)
                            <li><a href="{{ route('jugadores.edit', $f['id']) }}" target="_blank">{{ $nombre($f) }}</a>
                                ({{ $equipos[$f['equipo_id']] ?? '?' }}) · {{ $f['tit'] }} tit.</li>
                        @endforeach
                    </ul>
                </details>
                <details>
                    <summary>Ver las {{ count($noArq) }} que pasan a {{ $sinPuesto }}</summary>
                    <ul class="plf-lista">
                        @foreach($noArq as $f)
                            <li><a href="{{ route('jugadores.edit', $f['id']) }}" target="_blank">{{ $nombre($f) }}</a>
                                ({{ $equipos[$f['equipo_id']] ?? '?' }}) · {{ $f['tit'] }} tit.</li>
                        @endforeach
                    </ul>
                </details>
            @endif

            @if($aRevisar)
                <h3 style="margin-top: 1.5em">Para revisar ({{ count($porClase['mixto']) + count($porClase['sin_titular']) }} fichas en {{ count($aRevisar) }} equipos)</h3>
                <p class="ctrl-intro">Tildá los que son arqueros. Al confirmar, los tildados quedan <b>Arquero</b> y el
                    resto del equipo pasa a <b>{{ $sinPuesto }}</b>. La tilde que viene puesta es sólo una sugerencia:
                    en los mixtos, si fue primer titular en más de la mitad de sus partidos; en los suplentes, si
                    entró alguna vez por el arquero (ojo con dos cambios en el mismo minuto).</p>

                @if($sinBuscar || $viejas)
                    <form method="POST" action="{{ route('controles.puestosLf.buscarTm') }}" style="margin: 1em 0">
                        @csrf
                        <button class="btn btn-primary btn-sm">Buscar en TM las próximas</button>
                        <input type="number" name="n" value="25" min="1" max="100" style="width: 5em">
                        <label style="font-weight: normal; margin: 0 .5em"><input type="checkbox" name="repetir" value="1">
                            volver a buscar las {{ $viejas }} buscadas antes del control</label>
                        <span class="sub">de {{ $sinBuscar }} sin buscar · 1 llamada cada una. Si TM da un solo
                            jugador con el mismo nombre, le carga su puesto real (Arquero, Defensor, Medio o Delantero)
                            y sale de la lista; si no, queda acá con los candidatos.</span>
                    </form>
                @endif

                @if($sinApi)
                    <form method="POST" action="{{ route('controles.puestosLf.completar') }}" style="margin: 1em 0">
                        @csrf
                        <button class="btn btn-primary btn-sm">Completar los {{ $sinApi }} candidatos (puesto y nacimiento)</button>
                        <span class="sub">pide a la API el perfil de cada candidato, de a 50 por llamada. Si la ficha
                            tiene fecha de nacimiento y un solo candidato nació ese día, se resuelve sola.</span>
                    </form>
                @endif

                @if($unicos)
                    <form method="POST" action="{{ route('controles.puestosLf.unicos') }}" style="margin: 1em 0">
                        @csrf
                        <button class="btn btn-primary btn-sm">Aplicar las {{ $unicos }} con un único candidato del mismo nombre</button>
                        <span class="sub">TM trajo varios, pero uno solo se llama igual que la ficha (el resto son
                            parecidos). No vuelve a buscar: pide el puesto a la API, 1 llamada cada 50.</span>
                    </form>
                @endif

                @if($sinPistas)
                    <form method="POST" action="{{ route('controles.puestosLf.sinPistas') }}" style="margin: 1em 0"
                          onsubmit="return confirm('¿Pasar a {{ $sinPuesto }} las {{ $sinPistas }} fichas sin ninguna pista de arquero?');">
                        @csrf
                        <button class="btn btn-warning btn-sm">Pasar a {{ $sinPuesto }} las {{ $sinPistas }} sin pistas</button>
                        <span class="sub">sólo suplentes, que TM no tiene, que nunca entraron por el arquero y sin
                            dorsal de arquero ({{ implode(', ', \App\Services\PuestosLivefutbol::DORSALES_ARQUERO) }}).
                            Si alguno era arquero y recibió un penal, aparece en Penales sin cargar.</span>
                    </form>
                @endif

                @foreach($aRevisar as $equipoId => $lista)
                    <form method="POST" action="{{ route('controles.puestosLf.equipo') }}" class="plf-equipo">
                        @csrf
                        <input type="hidden" name="equipo_id" value="{{ $equipoId }}">
                        <h4>{{ $equipos[$equipoId] ?? 'Equipo #'.$equipoId }}</h4>
                        <table class="table table-condensed" style="margin-bottom: .5em">
                            <thead><tr><th>¿Arquero?</th><th>Jugador</th>
                                <th class="plf-num">Titular</th><th class="plf-num">1º titular</th>
                                <th class="plf-num">Suplente</th><th class="plf-num">Entró por</th>
                                <th class="plf-num">Dorsal</th><th>Buscar</th><th>En TM</th></tr></thead>
                            <tbody>
                            @foreach($lista as $f)
                                <tr>
                                    <td><input type="hidden" name="ids[]" value="{{ $f['id'] }}">
                                        <input type="checkbox" name="arquero[]" value="{{ $f['id'] }}" @if($f['sugerido']) checked @endif>
                                        @if($f['sugerido'])<span class="plf-sug">sugerido</span>@endif</td>
                                    <td><a href="{{ route('jugadores.edit', $f['id']) }}" target="_blank">{{ $nombre($f) }}</a>
                                        @if($f['nacimiento'])<br><span class="text-muted" style="font-size:.85em">nac. {{ \Carbon\Carbon::parse($f['nacimiento'])->format('d/m/Y') }}</span>@endif</td>
                                    <td class="plf-num">{{ $f['tit'] }}</td><td class="plf-num">{{ $f['prim_tit'] }}</td>
                                    <td class="plf-num">{{ $f['sup'] }}</td>
                                    <td class="plf-num">{{ $f['entro_por_arquero'] === null ? 'no entró' : ($f['entro_por_arquero'] ? 'el arquero' : 'campo') }}</td>
                                    <td class="plf-num">{{ $f['dorsales'] !== '' ? $f['dorsales'] : '—' }}</td>
                                    <td><a href="https://www.transfermarkt.com/schnellsuche/ergebnis/schnellsuche?query={{ urlencode(trim($f['nombre'].' '.$f['apellido'])) }}"
                                           target="_blank" rel="noopener">TM</a></td>
                                    <td style="font-size: .85em">
                                        @php $r = $tm[$f['id']] ?? null; @endphp
                                        @if($r === null) <span class="text-muted">sin buscar</span>
                                        @elseif(empty($r['hits'])) <span class="text-muted">no está</span>
                                        @else
                                            @foreach($r['hits'] as $h)
                                                <a href="{{ $h['url'] }}" target="_blank" rel="noopener">{{ $h['nombre'] }}</a>
                                                · {{ $h['puesto_tm'] ?: '?' }}
                                                @if(!empty($h['nac']))<span class="text-muted">· {{ \Carbon\Carbon::parse($h['nac'])->format('d/m/Y') }}</span>@endif
                                                <button class="btn btn-default btn-xs" formaction="{{ route('controles.puestosLf.usarTm') }}"
                                                        name="usar" value="{{ $f['id'] }}:{{ $h['tm_id'] }}"
                                                        title="Le carga a la ficha el puesto de este jugador de TM">usar este</button>
                                                @if(!$loop->last)<br>@endif
                                            @endforeach
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                        <button class="btn btn-default btn-sm">Confirmar {{ $equipos[$equipoId] ?? 'este equipo' }}</button>
                    </form>
                @endforeach
            @endif
        @endif
    </div>
@endsection

@extends('layouts.app')

@section('pageTitle', 'Clubes con país dudoso')

@section('content')
    <div class="container-fluid">
        <h1 class="display-6">Clubes "argentinos" que nunca jugaron contra un argentino</h1>
        <p class="text-muted small">
            La columna <code>equipos.pais</code> tenía <strong>Argentina por defecto</strong>, así que todo club que entró
            sin país quedó como argentino. Estos dicen Argentina pero <strong>nunca enfrentaron a un club argentino</strong>:
            casi seguro son de afuera. La columna <em>Rivales</em> es la mejor pista.
            <strong>Traer país de TM</strong> lo corrige solo para los que tienen id de Transfermarkt (y si TM dice que sí es
            argentino, lo saca de la lista). Para el resto: <em>Editar</em>, <em>Dejar país vacío</em>, o
            <strong>Es argentino</strong> si de verdad lo es (la Selección, por ejemplo).
        </p>

        @if (\Session::has('success'))
            <div class="alert alert-success">{!! \Session::get('success') !!}</div>
        @endif
        @if ($errors->any())
            <div class="alert alert-danger">{{ $errors->first() }}</div>
        @endif

        @if($equipos->total() == 0)
            <div class="alert alert-info">No hay clubes con país dudoso. Todo limpio.</div>
        @else
            {{-- El <form> va vacío y afuera de la tabla; los tildes se enganchan
                 con form=, igual que en Verificar personas. --}}
            <form id="formPais" method="POST" action="{{ route('equipos.pais.accion') }}"
                  onsubmit="return confirmarPais(event)"></form>
            <input type="hidden" name="_token" value="{{ csrf_token() }}" form="formPais">

            <div class="d-flex justify-content-between align-items-center mb-2">
                <label class="small mb-0"><input type="checkbox" id="tildarTodos"> tildar todo lo visible</label>
                <div>
                    <button form="formPais" name="accion" value="tm" class="btn btn-sm btn-primary">Traer país de TM</button>
                    <button form="formPais" name="accion" value="vaciar" class="btn btn-sm btn-warning">Dejar país vacío</button>
                    <button form="formPais" name="accion" value="confirmar" class="btn btn-sm btn-outline-success">Es argentino</button>
                </div>
            </div>

            <table class="table table-sm">
                <thead>
                    <tr>
                        <th style="width:28px;"></th><th></th><th>Id</th><th>Nombre</th><th>País</th>
                        <th>Partidos</th><th>Rivales (por país)</th><th>Torneos</th><th>TM</th><th></th>
                    </tr>
                </thead>
                <tbody>
                @foreach($equipos as $equipo)
                    @php $d = $detalle[$equipo->id] ?? ['partidos' => 0, 'rivales' => [], 'torneos' => [], 'tm' => null]; @endphp
                    <tr>
                        <td><input type="checkbox" class="tildable" name="equipos[]" value="{{ $equipo->id }}" form="formPais"></td>
                        <td>@if($equipo->escudo)<img src="{{ url('images/'.$equipo->escudo) }}" height="25" alt="">@endif</td>
                        <td>{{ $equipo->id }}</td>
                        <td>{{ $equipo->nombre }}</td>
                        <td>{{ $equipo->pais }}</td>
                        <td>{{ $d['partidos'] }}</td>
                        <td class="small">
                            @foreach(array_slice($d['rivales'], 0, 3, true) as $pais => $n)
                                <span class="badge badge-light border">{{ $pais }} {{ $n }}</span>
                            @endforeach
                        </td>
                        <td class="small">
                            {{ implode(' · ', array_slice($d['torneos'], 0, 3)) }}
                            @if(count($d['torneos']) > 3)<span class="text-muted">y {{ count($d['torneos']) - 3 }} más</span>@endif
                        </td>
                        <td class="small">
                            @if($d['tm'])
                                <a href="https://www.transfermarkt.es/-/startseite/verein/{{ $d['tm'] }}" target="_blank">TM {{ $d['tm'] }}</a>
                            @else
                                <span class="badge badge-secondary">sin TM</span>
                            @endif
                        </td>
                        <td><a href="{{ route('equipos.edit', $equipo->id) }}" class="btn btn-sm btn-primary">Editar</a></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            <div class="row">
                <div class="col-md-9">{{ $equipos->links() }}</div>
                <div class="col-md-3 text-right"><strong>Total: {{ $equipos->total() }}</strong></div>
            </div>
        @endif
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function () {
            var todos = document.getElementById('tildarTodos');
            if (todos) {
                todos.addEventListener('change', function () {
                    document.querySelectorAll('.tildable').forEach(function (c) { c.checked = todos.checked; });
                });
            }
        });

        function confirmarPais(evento) {
            var n = document.querySelectorAll('.tildable:checked').length;
            if (n === 0) {
                alert('No tildaste ningún club.');
                return false;
            }
            var b = evento.submitter ? evento.submitter.value : '';
            if (b === 'vaciar')    return confirm('Se va a dejar vacío el país de ' + n + ' clubes. ¿Seguís?');
            if (b === 'confirmar') return confirm('¿Confirmás que estos ' + n + ' clubes SÍ son argentinos?');
            return true;
        }
    </script>
@endsection

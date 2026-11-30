@extends('layouts.app')

@section('pageTitle', 'Borrar fecha')

@section('content')
    <div class="container">
        <h1 class="display-6">Borrar
            @if(is_numeric($fecha->numero)) Fecha {{ $fecha->numero }} @else {{ $fecha->numero }} @endif
            del grupo {{ $fecha->grupo->nombre }} de {{ $fecha->grupo->torneo->nombre }} {{ $fecha->grupo->torneo->year }}</h1>
        <hr/>

        @if (\Session::has('error'))
            <div class="alert alert-danger">{!! \Session::get('error') !!}</div>
        @endif

        <div class="alert alert-warning">
            Se borra <strong>la fecha, sus {{ $partidos->count() }} partido(s) y todo lo que les cuelga</strong>
            (alineaciones, goles, tarjetas, cambios, técnicos, árbitros, penales, incidencias…).
            <strong>No se puede deshacer.</strong> Los técnicos y jugadores de estos partidos los pierden de sus
            estadísticas. Las <strong>plantillas no se tocan</strong>: si un club queda de más en el torneo, sacale la
            plantilla aparte.
        </div>

        <h4>Partidos</h4>
        @if($partidos->isEmpty())
            <p>La fecha no tiene partidos.</p>
        @else
            <table class="table table-sm">
                <thead><tr><th>#</th><th>Día</th><th>Local</th><th></th><th>Visitante</th></tr></thead>
                <tbody>
                @foreach($partidos as $p)
                    <tr>
                        <td>#{{ $p->id }}</td>
                        <td>{{ $p->dia }}</td>
                        <td>{{ optional($p->equipol)->nombre }}</td>
                        <td>{{ $p->golesl }}:{{ $p->golesv }}@if($p->penalesl !== null) ({{ $p->penalesl }}:{{ $p->penalesv }} pen.)@endif</td>
                        <td>{{ optional($p->equipov)->nombre }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif

        <h4>Filas que se van con los partidos</h4>
        @if(empty($resumen))
            <p>Ninguna: los partidos no tienen nada cargado.</p>
        @else
            <table class="table table-sm" style="max-width: 480px">
                <tbody>
                @foreach($resumen as $tabla => $n)
                    <tr>
                        <td><code>{{ $tabla }}</code></td>
                        <td class="text-right">{{ $n }}</td>
                        <td>@if(in_array($tabla, $soltar, true)) <small>se suelta el partido, la fila queda</small> @endif</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif

        <form method="POST" action="{{ route('fechas.borrar.ejecutar', $fecha->id) }}"
              onsubmit="return confirm('¿Borrar la fecha y sus {{ $partidos->count() }} partido(s)? No se puede deshacer.');">
            @csrf
            @method('DELETE')
            <button type="submit" class="btn btn-danger">Borrar la fecha entera</button>
            <a href="{{ route('fechas.edit', $fecha->id) }}" class="btn btn-default btn-secondary m-1">Cancelar</a>
        </form>
    </div>
@endsection

@extends('layouts.app')

@section('pageTitle', 'Editar torneo')

@section('content')
    <div class="container">
    <h1 class="display-6">Editar torneo</h1>

    <hr/>
    <!-- if validation in the controller fails, show the errors -->
    @if ($errors->any())
        <div class="alert alert-danger">
            <ul>
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <!-- Open the form with the store function route. -->
    {{ Form::open(['action' => ['App\Http\Controllers\TorneoController@update', $torneo->id], 'method' => 'put', 'enctype' => 'multipart/form-data']) }}
    <!-- Include the CRSF token -->
    {{Form::token()}}
    <!-- build our form inputs -->
    <div class="row">
        <div class="form-group col-xs-12 col-sm-6 col-md-6">
            {{Form::label('nombre', 'Nombre')}}
            {{Form::text('nombre', $torneo->nombre, ['class' => 'form-control'])}}
        </div>

        <div class="form-group col-xs-12 col-sm-6 col-md-3">
            {{Form::label('year', 'Año')}}
            {{Form::text('year', $torneo->year, ['class' => 'form-control'])}}
        </div>
    </div>
    <div class="row">
        <div class="form-group col-xs-12 col-sm-6 col-md-2">
            {{Form::label('equipos', 'Nro. de equipos')}}
            {{Form::number('equipos', $torneo->equipos, ['class' => 'form-control'])}}
        </div>

        <div class="form-group col-xs-12 col-sm-6 col-md-2">
            {{Form::label('grupos', 'Nro. de grupos')}}
            {{Form::number('grupos', $torneo->grupos, ['class' => 'form-control'])}}
        </div>
        <div class="form-group col-xs-12 col-sm-6 col-md-2">
            {{Form::label('tipo', 'Tipo')}}
            {{ Form::select('tipo',[''=>'Seleccionar...','Liga'=>'Liga','Copa'=>'Copa'],$torneo->tipo, ['class' => 'form-control']) }}
        </div>
        <div class="form-group col-xs-12 col-sm-6 col-md-3">
            {{Form::label('ambito', 'Ambito')}}
            {{ Form::select('ambito',[''=>'Seleccionar...','Nacional'=>'Nacional','Internacional'=>'Internacional'],$torneo->ambito, ['class' => 'form-control']) }}
        </div>
    </div>
        <div class="row">

            <div class="form-group col-xs-12 col-sm-6 col-md-3">
                <div class="form-group">
                    Escudo
                    @if($torneo->escudo)
                        <img id="original" src="{{ url('images/'.$torneo->escudo) }}" height="200">
                    @endif
                    <input type="file" name="escudoTmp" class="form-control" placeholder="">

                </div>
            </div>

            <div class="form-group col-xs-12 col-sm-6 col-md-2">
                {{ Form::label('neutral', 'Cancha Neutral', ['class' => 'control-label']) }}
                <div class="checkbox">
                    <label>
                        <input type="hidden" name="neutral" value="0">
                        {{ Form::checkbox('neutral', 1, $torneo->neutral) }}
                    </label>
                </div>
            </div>
            <div class="form-group col-xs-12 col-sm-6 col-md-2">
                {{ Form::label('selecciones', 'De selecciones', ['class' => 'control-label']) }}
                <div class="checkbox">
                    <label title="Mundial, Copa América, Eliminatorias, Eurocopa… Va con ámbito Internacional y la región cargada (fifa, conmebol, uefa…): la región decide la zona del menú «Selecciones».">
                        {{-- El hidden va antes: un checkbox destildado no viaja y update($request->all()) no lo pisaría. --}}
                        <input type="hidden" name="selecciones" value="0">
                        {{ Form::checkbox('selecciones', 1, $torneo->selecciones ?? 0) }}
                    </label>
                </div>
            </div>
            <div class="form-group col-xs-12 col-sm-6 col-md-2">
                {{ Form::label('inconcluso', 'Inconcluso', ['class' => 'control-label']) }}
                <div class="checkbox">
                    <label title="Se suspendió y nunca terminó (ej. Copa de la Superliga 2020): no tiene posiciones finales ni le faltan partidos.">
                        {{-- El hidden va antes: un checkbox destildado no viaja y update($request->all()) no lo pisaría. --}}
                        <input type="hidden" name="inconcluso" value="0">
                        {{ Form::checkbox('inconcluso', 1, $torneo->inconcluso ?? 0) }}
                    </label>
                </div>
            </div>
            <div class="form-group col-xs-12 col-sm-6 col-md-2">
                {{ Form::label('sin_titulo', 'No da título', ['class' => 'control-label']) }}
                <div class="checkbox">
                    <label title="El primero no suma título (Apertura, Clausura e Intermedio de Uruguay: el título sale de la definición). Se le pueden guardar las posiciones igual: así tiene goleador y queda completo.">
                        <input type="hidden" name="sin_titulo" value="0">
                        {{ Form::checkbox('sin_titulo', 1, $torneo->sin_titulo ?? 0) }}
                    </label>
                </div>
            </div>
            @if(\App\Services\DesempateDirecto::hayColumna())
            <div class="form-group col-xs-12 col-sm-6 col-md-4">
                {{ Form::label('desempate', 'Desempate de la tabla') }}
                {{ Form::select('desempate', \App\Services\DesempateDirecto::OPCIONES, $torneo->desempate ?? '', ['class' => 'form-control']) }}
                <small class="text-muted">A igualdad de puntos. Es de cada liga y puede cambiar según la temporada. Al crear un torneo se copia de la edición anterior.</small>
            </div>
            @endif
            <div class="form-group col-xs-12 col-sm-6 col-md-2">
                {{Form::label('descenso', 'Descensos Gral.')}}
                {{Form::number('descenso', $torneo->descenso, ['class' => 'form-control'])}}
            </div>
            <div class="form-group col-xs-12 col-sm-6 col-md-2">
                {{Form::label('descenso_promedio', 'Descensos Promedio')}}
                {{Form::number('descenso_promedio', $torneo->descenso_promedio, ['class' => 'form-control'])}}
            </div>

        </div>
        <fieldset>
            <legend>futbol360.com.ar</legend>
        <div class="row">

                <div class="form-group col-xs-12 col-sm-6 col-md-3">
                    {{Form::label('pais', 'País')}}
                    {{Form::text('pais', $torneo->pais, ['class' => 'form-control', 'placeholder' => 'Argentina'])}}
                    <small class="text-muted">Solo para nacionales. En internacionales va vacío.</small>
                </div>
                <div class="form-group col-xs-12 col-sm-6 col-md-3">
                    {{Form::label('region', 'Región / Confederación')}}
                    {{Form::text('region', $torneo->region, ['class' => 'form-control'])}}
                    <small class="text-muted">Para internacionales: Conmebol, FIFA, UEFA…</small>
                </div>
                <div class="form-group col-xs-12 col-sm-6 col-md-5">
                    {{Form::label('url_nombre', 'Nombre/s')}}
                    {{Form::text('url_nombre', $torneo->url_nombre, ['class' => 'form-control'])}}
                </div>



        </div>
        </fieldset>
        <fieldset>
            <legend>transfermarkt.com</legend>
            <div class="row">
                <div class="form-group col-xs-12 col-sm-6 col-md-3">
                    {{Form::label('tm_competition_id', 'Id Competencia')}}
                    {{Form::text('tm_competition_id', $torneo->tm_competition_id, ['class' => 'form-control', 'placeholder' => 'ej ARGC'])}}
                </div>
                <div class="form-group col-xs-12 col-sm-6 col-md-3">
                    {{Form::label('tm_season_id', 'Id Temporada')}}
                    {{Form::text('tm_season_id', $torneo->tm_season_id, ['class' => 'form-control', 'placeholder' => 'ej 2025'])}}
                </div>
                <div class="form-group col-md-6">
                    <label>&nbsp;</label>
                    <p class="form-text text-muted" style="font-size:.85rem">
                        Con esto cargado, el <a href="{{ route('import_partidos.fixture') }}" target="_blank">importador de fixture</a>
                        baja los partidos de este torneo sin que tengas que tipear el id.
                        <b>Ojo con la temporada:</b> el <code>seasonId</code> de TM es el año de arranque y para
                        Argentina va <b>uno atrás</b> del año real — el Clausura 2026 es seasonId <b>2025</b>.
                        Acá va el seasonId (el número que entiende la API), no tu año.
                        Si no sabés el id, en esa pantalla hay un buscador por club.
                    </p>
                </div>
            </div>
        </fieldset>

        <!--<fieldset>
            <legend>sofascore.com</legend>
            <div class="row">
                <div class="form-group col-xs-12 col-sm-6 col-md-5">
                    {{Form::label('sofa_category_slug', 'Región')}}
                    {{Form::text('sofa_category_slug', $torneo->sofa_category_slug, ['class' => 'form-control'])}}
                </div>
                <div class="form-group col-xs-12 col-sm-6 col-md-5">
                    {{Form::label('sofa_slug', 'Nombre/s')}}
                    {{Form::text('sofa_slug', $torneo->sofa_slug, ['class' => 'form-control'])}}
                </div>
            </div>
            <div class="row">
                <div class="form-group col-xs-12 col-sm-4 col-md-3">
                    {{Form::label('sofa_category_id', 'Id Región')}}
                    {{Form::text('sofa_category_id', $torneo->sofa_category_id, ['class' => 'form-control'])}}
                </div>
                <div class="form-group col-xs-12 col-sm-4 col-md-3">
                    {{Form::label('sofa_tournament_id', 'Id Torneo')}}
                    {{Form::text('sofa_tournament_id', $torneo->sofa_tournament_id, ['class' => 'form-control'])}}
                </div>
                <div class="form-group col-xs-12 col-sm-4 col-md-3">
                    {{Form::label('sofa_season_id', 'Id Temporada')}}
                    {{Form::text('sofa_season_id', $torneo->sofa_season_id, ['class' => 'form-control'])}}
                </div>
            </div>
        </fieldset>-->
        <div class="form-group col-md-12">
            <h1 class="display-6">Grupos</h1>

            <table class="table" style="width: 50%">
                <thead>
                <th></th>
                <th>Grupos</th>
                <th>Equipos</th>
                <th>Agrupacion</th>
                <th>Posiciones</th>
                <th>Promedios</th>
                <th>Acumulado</th>
                <th>Penales</th>
                <th>Clasificados</th>
                <th><a href="#" class="addRowGrupo"><i class="glyphicon glyphicon-plus"></i></a></th>

                </thead>

                <tbody id="cuerpoGrupo">
                @php
                    $i = 0;
                @endphp
                @foreach($grupos ?? '' as $grupo)
                    @php
                        $i++;
                    @endphp
                    <tr>
                        <td>
                            {{Form::hidden('grupo_id[]',$grupo->id)}}
                            {{Form::hidden('items[]',$i)}}
                        </td>
                        <td>{{ Form::text('nombreGrupo[]', $grupo->nombre,['class' => 'form-control', 'style' => 'width: 250px']) }}</td>
                        <td>{{ Form::number('equiposGrupo[]', $grupo->equipos,['class' => 'form-control', 'style' => 'width: 60px']) }}</td>
                        <td>{{ Form::number('agrupacionGrupo[]', $grupo->agrupacion,['class' => 'form-control', 'style' => 'width: 50px']) }}</td>
                        <td>{{ Form::checkbox('posicionesGrupo[]', $i,$grupo->posiciones) }}</td>
                        <td>{{ Form::checkbox('promediosGrupo[]', $i,$grupo->promedios) }}</td>
                        <td>{{ Form::checkbox('acumuladoGrupo[]', $i,$grupo->acumulado) }}</td>
                        <td>{{ Form::checkbox('penalesGrupo[]', $i,$grupo->penales) }}</td>
                        <td>{{ Form::number('clasificadosGrupo[]', $grupo->clasificados ?? 0, ['class' => 'form-control', 'style' => 'width: 60px']) }}</td>


                        <td><a href="#" class="btn btn-danger removeGrupo"><i class="glyphicon glyphicon-remove"></i></a></td>
                    </tr>
                @endforeach

                <input type="hidden" name="cantGrupos" id="cantGrupos" value="{{$i}}">
                </tbody>




            </table>
        </div>


        <div class="form-group col-md-12">
            <h1 class="display-6">Torneos que cuentan para el promedio</h1>

            <table class="table" style="width: 50%">
                <thead>
                <th></th>
                <th>Torneos</th>

                <th><a href="#" class="addRowTorneo"><i class="glyphicon glyphicon-plus"></i></a></th>

                </thead>

                <tbody id="cuerpoTorneo">
                @foreach($promedioTorneos ?? '' as $promedioTorneo)

                    <tr>
                        <td>
                            {{Form::hidden('promedioTorneo_id[]',$promedioTorneo->id)}}</td>
                        <td>{{ Form::select('torneoAnterior[]',$torneosAnteriores, $promedioTorneo->torneoAnterior_id,['class' => 'form-control js-example-basic-single', 'style' => 'width: 300px']) }}</td>


                        <td><a href="#" class="btn btn-danger removeTorneo"><i class="glyphicon glyphicon-remove"></i></a></td>
                    </tr>
                @endforeach

                </tbody>




            </table>
        </div>

        <div class="form-group col-md-12">
            <h1 class="display-6">Torneos que cuentan para el acumulado</h1>

            <table class="table" style="width: 50%">
                <thead>
                <th></th>
                <th>Torneos</th>

                <th><a href="#" class="addRowTorneoAcumulado"><i class="glyphicon glyphicon-plus"></i></a></th>

                </thead>

                <tbody id="cuerpoTorneoAcumulado">
                @foreach($acumuladoTorneos ?? '' as $acumuladoTorneo)

                    <tr>
                        <td>
                            {{Form::hidden('acumuladoTorneo_id[]',$acumuladoTorneo->id)}}</td>
                        <td>{{ Form::select('torneoAnteriorAcumulado[]',$torneosAnteriores, $acumuladoTorneo->torneoAnterior_id,['class' => 'form-control js-example-basic-single', 'style' => 'width: 300px']) }}</td>


                        <td><a href="#" class="btn btn-danger removeTorneoAcumulado"><i class="glyphicon glyphicon-remove"></i></a></td>
                    </tr>
                @endforeach

                </tbody>




            </table>
        </div>
        <!-- Clasificaciones a copas -->
        <div class="form-group col-md-12">
            <h1 class="display-6">Clasificaciones a copas</h1>
            <table class="table" style="width: {{ $hayCupoCampeon ? '90%' : '50%' }}">
                <thead>
                <tr>
                    <th></th>
                    <th>Nombre</th>
                    <th>Cantidad</th>
                    @if($hayCupoCampeon)
                        <th>Cupo del campeón de <span class="text-muted" style="font-weight:normal" title="Dejalo vacío para un cupo por posición. Si elegís un torneo, el cupo es de su campeón (1° de sus posiciones finales): si ese equipo ya clasifica por la tabla a esta zona o a una mejor, el cupo baja al siguiente; si no, va él.">(?)</span></th>
                    @endif
                    <th><a href="#" class="addRowClasificacion"><i class="glyphicon glyphicon-plus"></i></a></th>
                </tr>
                </thead>
                <tbody id="cuerpoClasificacion">
                @foreach($torneo->clasificaciones ?? [] as $clasificacion)
                    <tr>
                        <td>{{ Form::hidden('clasificacion_id[]', $clasificacion->id) }}</td>
                        <td>{{ Form::text('nombreClasificacion[]', $clasificacion->nombre, ['class'=>'form-control','style'=>'width:250px']) }}</td>
                        <td>{{ Form::number('cantidadClasificacion[]', $clasificacion->cantidad, ['class'=>'form-control','style'=>'width:60px']) }}</td>
                        @if($hayCupoCampeon)
                            <td>{{ Form::select('campeonClasificacion[]', $torneosCampeon, $clasificacion->campeon_torneo_id, ['class' => 'form-control js-example-basic-single', 'style' => 'width: 350px']) }}</td>
                        @endif
                        <td><a href="#" class="btn btn-danger removeClasificacion"><i class="glyphicon glyphicon-remove"></i></a></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            @if($hayCupoCampeon)
                {{-- Molde para las filas nuevas (ver addRowClasificacion en el footer). --}}
                <template id="tplCampeonClasificacion">{{ Form::select('campeonClasificacion[]', $torneosCampeon, '', ['class' => 'form-control', 'style' => 'width: 350px']) }}</template>
                <p class="text-muted small">Cargá las cantidades oficiales. Un cupo que da ganar otro torneo (copa nacional, copa internacional) va en su propia fila con ese torneo elegido; si su campeón ya clasifica por la tabla, el cupo baja solo al siguiente.</p>
            @endif
        </div>

    {{Form::submit('Guardar', ['class' => 'btn btn-primary'])}}
        <a href="{{route('torneos.index')}}" class="btn btn-success m-1">Volver</a>
    {{ Form::close() }}
    </div>
@endsection

<?php

namespace App\Http\Controllers;

use App\Equipo;
use App\Services\Controles;
use App\Services\PuestosLivefutbol;
use Illuminate\Http\Request;

/**
 * Controles → «Puestos de LF»: las fichas que el importador de livefutbol dejó
 * como 'Arquero' por no mandar el puesto. Ver `App\Services\PuestosLivefutbol`.
 *
 * GET muestra todo sin tocar nada. Los dos POST escriben.
 */
class PuestosLfController extends Controller
{
    /** @var PuestosLivefutbol */
    private $puestos;

    public function __construct(PuestosLivefutbol $puestos)
    {
        $this->puestos = $puestos;
    }

    public function index()
    {
        if (!PuestosLivefutbol::disponible()) {
            return redirect()->route('controles.index')
                ->with('error', 'Falta correr la migración de `jugadors.puesto_revisado_at` (php artisan migrate).');
        }

        set_time_limit(0);
        $fichas = $this->puestos->sospechosas();

        $porClase = ['arquero' => [], 'no_arquero' => [], 'suplente_campo' => [], 'mixto' => [], 'sin_titular' => []];
        $aRevisar = [];   // equipo_id => [fichas]
        foreach ($fichas as $f) {
            $porClase[$f['clase']][] = $f;
            if ($f['clase'] === 'mixto' || $f['clase'] === 'sin_titular') {
                $aRevisar[(int) $f['equipo_id']][] = $f;
            }
        }
        foreach ($porClase as &$lista) {
            usort($lista, function ($a, $b) { return strcmp($a['apellido'], $b['apellido']); });
        }
        unset($lista);

        $equipos = Equipo::whereIn('id', array_filter(array_unique(array_column($fichas, 'equipo_id'))))
            ->pluck('nombre', 'id')->all();
        uksort($aRevisar, function ($a, $b) use ($equipos) {
            return strcmp($equipos[$a] ?? '', $equipos[$b] ?? '');
        });

        $tm = [];
        foreach ($aRevisar as $lista) {
            foreach ($lista as $f) $tm[$f['id']] = PuestosLivefutbol::resultadoTm($f['id']);
        }
        $sinBuscar = count(array_filter($tm, function ($x) { return $x === null; }));
        $viejas = count(array_filter($tm, function ($x) {
            return $x !== null && (int) ($x['v'] ?? 0) < PuestosLivefutbol::VERSION_TM;
        }));

        return view('controles.puestos_lf', [
            'tm'        => $tm,
            'sinBuscar' => $sinBuscar,
            'viejas'    => $viejas,
            'sinPistas' => count($this->puestos->sinPistas()),
            'unicos'    => count($this->puestos->unicosEnCache()),
            'sinApi'    => $this->puestos->candidatosSinApi(),
            'porClase' => $porClase,
            'aRevisar' => $aRevisar,
            'equipos'  => $equipos,
            'total'    => count($fichas),
            'desde'    => PuestosLivefutbol::DESDE,
            'sinPuesto' => PuestosLivefutbol::SIN_PUESTO,
        ]);
    }

    public function automaticos()
    {
        set_time_limit(0);
        $r = $this->puestos->aplicarAutomaticos();
        app(Controles::class)->invalidarConteos();

        return redirect()->route('controles.puestosLf')->with('success',
            'Listo: ' . $r['arqueros'] . ' confirmadas como arquero y ' . $r['no_arqueros']
            . ' pasadas a ' . PuestosLivefutbol::SIN_PUESTO . '. Los penales cargados a un arquero equivocado '
            . 'aparecen ahora en Penales · Arquero equivocado.');
    }

    /** Busca en TM por nombre las que quedan a mano, de a tandas (1 llamada c/u). */
    public function buscarTm(Request $request)
    {
        set_time_limit(0);
        $n = max(1, min(100, (int) $request->input('n', 25)));
        $r = $this->puestos->buscarEnTm($n, (bool) $request->input('repetir'));
        app(Controles::class)->invalidarConteos();

        return redirect()->route('controles.puestosLf')->with('success',
            'Busqué ' . $r['buscadas'] . ' en TM: ' . $r['aplicadas'] . ' con el puesto cargado, '
            . $r['dudosas'] . ' con varios resultados o nombre distinto, ' . $r['sin_resultado'] . ' sin resultado'
            . ($r['errores'] ? ', ' . $r['errores'] . ' en que TM no devolvió la búsqueda (se reintentan)' : '')
            . '. Quedan ' . $r['quedan'] . ' sin buscar y ' . $r['viejas'] . ' buscadas antes del control (las repite «volver a buscar»).');
    }

    /** «Usar este» en un candidato de TM: viene como «ficha:tm_id». */
    public function usarTm(Request $request)
    {
        list($id, $tmId) = array_pad(explode(':', (string) $request->input('usar'), 2), 2, '');
        $tipo = $this->puestos->usarCandidato((int) $id, preg_replace('/\D/', '', $tmId));
        app(Controles::class)->invalidarConteos();

        return redirect()->route('controles.puestosLf')->with($tipo ? 'success' : 'error', $tipo
            ? 'Listo: la ficha #' . (int) $id . ' quedó como ' . $tipo . '.'
            : 'No pude cargar ese candidato (TM no dio su puesto, o la ficha ya no está en la lista).');
    }

    /** Las dudosas con un único candidato del mismo nombre, desde lo guardado. */
    public function unicos()
    {
        set_time_limit(0);
        $r = $this->puestos->aplicarUnicosEnCache();
        app(Controles::class)->invalidarConteos();

        return redirect()->route('controles.puestosLf')->with('success',
            'Listo: ' . $r['aplicadas'] . ' con el puesto de su único candidato del mismo nombre'
            . ($r['sin_puesto'] ? '; ' . $r['sin_puesto'] . ' quedaron porque TM no dio el puesto' : '') . '.');
    }

    /** Puesto y nacimiento de todos los candidatos, por la API. */
    public function completar()
    {
        set_time_limit(0);
        $r = $this->puestos->completarCandidatos();
        app(Controles::class)->invalidarConteos();

        return redirect()->route('controles.puestosLf')->with('success',
            'Completé ' . $r['candidatos'] . ' candidatos con su puesto y fecha de nacimiento. '
            . $r['por_fecha'] . ' fichas se resolvieron solas porque un único candidato nació el mismo día.');
    }

    /** Las «no está» sin ninguna pista de arquero, todas a SIN_PUESTO. */
    public function sinPistas()
    {
        $n = $this->puestos->pasarSinPistas();
        app(Controles::class)->invalidarConteos();

        return redirect()->route('controles.puestosLf')->with('success',
            'Listo: ' . $n . ' fichas sin ninguna pista de arquero pasaron a ' . PuestosLivefutbol::SIN_PUESTO . '.');
    }

    public function equipo(Request $request)
    {
        $ids      = (array) $request->input('ids', []);
        $arqueros = (array) $request->input('arquero', []);
        $r = $this->puestos->aplicarEquipo($ids, $arqueros);
        app(Controles::class)->invalidarConteos();

        $equipo = Equipo::find((int) $request->input('equipo_id'));

        return redirect()->route('controles.puestosLf')->with('success',
            ($equipo ? $equipo->nombre . ': ' : '') . $r['arqueros'] . ' arquero(s) y ' . $r['no_arqueros']
            . ' pasada(s) a ' . PuestosLivefutbol::SIN_PUESTO . '.');
    }
}

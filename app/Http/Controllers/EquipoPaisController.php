<?php

namespace App\Http\Controllers;

use App\Equipo;
use App\Services\PaisClubDudoso;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;

/**
 * /admin/equipos-pais-dudoso — clubes "argentinos" que nunca jugaron contra un
 * club argentino (país puesto por el viejo DEFAULT de `equipos.pais`).
 * Ver App\Services\PaisClubDudoso.
 */
class EquipoPaisController extends Controller
{
    private const POR_PAGINA = 50;
    private const CACHE = 'equipos.pais_dudoso';

    public function __construct()
    {
        $this->middleware('auth');
    }

    public function index(Request $request)
    {
        $ids    = Cache::remember(self::CACHE, 600, function () {
            return PaisClubDudoso::ids();
        });
        // Lo corregido desde Editar (que no pasa por acá) sale en el momento.
        $ids    = $ids ? PaisClubDudoso::siguenDudosos($ids) : [];
        $pagina = max(1, (int) $request->query('page', 1));
        $tramo  = array_slice($ids, ($pagina - 1) * self::POR_PAGINA, self::POR_PAGINA);

        $equipos = collect();
        if ($tramo) {
            $orden = array_flip($tramo);
            $equipos = Equipo::whereIn('id', $tramo)->get()
                ->sortBy(function ($e) use ($orden) {
                    return $orden[$e->id] ?? PHP_INT_MAX;
                })
                ->values();
        }

        $paginador = new LengthAwarePaginator(
            $equipos, count($ids), self::POR_PAGINA, $pagina,
            ['path' => $request->url(), 'query' => $request->query()]
        );

        return view('equipos.paisDudoso', [
            'equipos' => $paginador,
            'detalle' => PaisClubDudoso::detalle($tramo),
        ]);
    }

    public function accion(Request $request)
    {
        $ids    = (array) $request->input('equipos', []);
        $accion = $request->input('accion');

        if (!$ids) {
            return redirect()->back()->withErrors(['error' => 'No tildaste ningún club.']);
        }

        if ($accion === 'tm') {
            set_time_limit(0);
            $r = PaisClubDudoso::completarDesdeTm($ids, auth()->id());
            $mensaje = "Se consultaron {$r['consultados']} clubes en Transfermarkt: {$r['corregidos']} con el país corregido";
            if ($r['argentinos']) $mensaje .= ", {$r['argentinos']} que sí son argentinos (salen de la lista)";
            if ($r['sin_dato'])   $mensaje .= ", {$r['sin_dato']} sin país en TM";
            $mensaje .= '.';
            if ($r['sin_tm'])     $mensaje .= " {$r['sin_tm']} no tienen id de TM: esos van a mano.";
        } elseif ($accion === 'vaciar') {
            $n = PaisClubDudoso::vaciar($ids);
            $mensaje = ($n === 1 ? '1 club quedó' : "{$n} clubes quedaron") . ' sin país.';
        } elseif ($accion === 'confirmar') {
            $n = PaisClubDudoso::confirmar($ids, auth()->id());
            $mensaje = ($n === 1 ? '1 club confirmado' : "{$n} clubes confirmados") . ' como argentino'
                . ($n === 1 ? '' : 's') . '. No vuelven a aparecer.';
        } else {
            return redirect()->back()->withErrors(['error' => 'Acción desconocida.']);
        }

        // El país de los clubes también decide la pestaña "Argentina dudosa"
        // de Verificar personas.
        Cache::forget(self::CACHE);
        Cache::forget('personas.argentina_dudosa');

        return redirect()->back()->with('success', $mensaje);
    }
}

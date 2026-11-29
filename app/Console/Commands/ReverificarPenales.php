<?php

namespace App\Console\Commands;

use App\Penal;
use App\Services\MinutoHelper;
use App\Services\TmDetallePartido;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Revisa para atrás los penales «Errado» ya cargados (29/11/2026).
 *
 * Antes de que existiera `penals.revisar`, un penal que TM no decía si fue
 * atajado o afuera entraba como «Errado» y el aviso se perdía. No hay forma de
 * saber desde la base cuáles fueron: hay que volver a preguntarle a TM, 1
 * llamada por partido.
 *
 * NO corrige nada: sólo MARCA (`revisar = 1`) los «Errado» en los que TM hoy
 * dice otra cosa (atajado), sigue sin decir nada, o ya no lista ese penal. Esos
 * aparecen en el control «Penales sin confirmar», con el botón «Penales TM»
 * para arreglarlos de a uno. Así no se pisa ninguna corrección hecha a mano.
 *
 * Cada fila preguntada queda con `tm_verificado_at`, y no se vuelve a pagar.
 *
 *   php artisan penales:reverificar                 (muestra cuántos hay)
 *   php artisan penales:reverificar --correr --limite=50
 *   php artisan penales:reverificar --dias=7   (sólo los bajados hasta 7 días después del partido)
 *   php artisan penales:reverificar --correr --partido=70804
 */
class ReverificarPenales extends Command
{
    protected $signature = 'penales:reverificar
        {--correr : Pregunta a TM (1 llamada por partido) y marca}
        {--limite=50 : Cuántos partidos por corrida}
        {--partido= : Un partido puntual, aunque ya esté verificado}
        {--dias= : Sólo los penales cargados hasta N días después de jugado el partido}';

    protected $description = 'Marca para revisar los penales «Errado» que TM hoy da como atajados o sin motivo';

    public function handle()
    {
        if (!Penal::tieneRevisar()) {
            $this->error('Falta la migración 2026_11_29_120000_add_revisar_a_penals (php artisan migrate).');
            return 1;
        }

        $uno = (int) $this->option('partido');

        $q = DB::table('penals')
            ->join('import_partidos as ip', 'ip.partido_id', '=', 'penals.partido_id')
            ->where('penals.tipo', 'Errado')
            ->whereNotNull('ip.external_id')
            ->whereIn('ip.estado', ['aplicado', 'duplicado']);
        if ($uno) {
            $q->where('penals.partido_id', $uno);
        } else {
            $q->whereNull('penals.tm_verificado_at');
        }

        // El motivo del penal lo completa TM días después del partido. Un
        // penal cargado mucho después de jugado casi seguro entró con el dato
        // completo; los que importan son los que se bajaron enseguida.
        if ($this->option('dias') !== null && $this->option('dias') !== '') {
            $q->join('partidos', 'partidos.id', '=', 'penals.partido_id')
                ->whereRaw('penals.created_at <= DATE_ADD(partidos.dia, INTERVAL ? DAY)', [(int) $this->option('dias')]);
        }

        $pendientes = (clone $q)->distinct()->count('penals.partido_id');
        $this->info($pendientes . ' partido(s) con penales «Errado» sin verificar.');

        if (!$this->option('correr')) {
            $this->line('Nada se consultó. Con --correr pregunta a TM (1 llamada por partido).');
            return 0;
        }

        // Un partido, un gameId: el de la fila más nueva (mismo criterio que
        // los demás lectores de import_partidos).
        $partidos = (clone $q)->select('penals.partido_id')->distinct()
            ->orderByDesc('penals.partido_id')
            ->limit(max(1, (int) $this->option('limite')))
            ->pluck('partido_id');

        $tm = new TmDetallePartido();
        $marcados = 0; $ok = 0; $fallaron = 0;

        foreach ($partidos as $pid) {
            $gameId = DB::table('import_partidos')->where('partido_id', $pid)
                ->whereNotNull('external_id')->whereIn('estado', ['aplicado', 'duplicado'])
                ->orderByDesc('id')->value('external_id');

            $r = $tm->soloPenales((int) $pid, (string) $gameId, ['escribir' => false]);
            if (empty($r['ok'])) {
                $fallaron++;
                $this->warn("#{$pid}: " . ($r['error'] ?? 'sin respuesta'));
                continue;
            }
            $ok++;

            // Lo que TM dice hoy de cada pateador, por jugador + minuto.
            $tmDice = [];
            foreach ($r['penals'] as $p) {
                if (!in_array($p['tipo'], ['Errado', 'Atajado'], true)) continue;
                $k = $p['jugador_id'] . '|' . $p['minuto'] . '|' . ($p['adicionado'] ?? '');
                $tmDice[$k] = ['tipo' => $p['tipo'], 'dudoso' => !empty($p['_dudoso']),
                    'fuente' => (string) ($p['_fuente'] ?? '')];
            }

            $filas = DB::table('penals')->where('partido_id', $pid)->where('tipo', 'Errado')->get();
            foreach ($filas as $f) {
                $k = $f->jugador_id . '|' . $f->minuto . '|' . ($f->adicionado ?? '');
                $dice = $tmDice[$k] ?? null;
                $marcar = !$dice || $dice['tipo'] !== 'Errado' || $dice['dudoso'];

                DB::table('penals')->where('id', $f->id)->update([
                    'tm_verificado_at' => now(),
                    // Sólo se prende: un «revisar» que ya estaba no se apaga desde acá.
                    'revisar' => $marcar ? 1 : DB::raw('revisar'),
                ]);

                if ($marcar) {
                    $marcados++;
                    $por = !$dice ? 'TM ya no lo lista' : ($dice['tipo'] === 'Atajado' ? 'TM dice ATAJADO' : 'TM sigue sin motivo');
                    // Lo que TM mandó, para sumar el código o la palabra a motivoPenal().
                    if ($dice && $dice['fuente'] !== '') $por .= ': «' . $dice['fuente'] . '»';
                    $this->line("#{$pid} · jugador {$f->jugador_id} · "
                        . MinutoHelper::texto($f->minuto, $f->adicionado ?? null) . "' → marcado ({$por})");
                }
            }
        }

        $this->info("Listo: {$ok} consultado(s), {$fallaron} con error, {$marcados} penal(es) marcado(s) para revisar.");
        $this->line('Los marcados aparecen en /admin/controles?check=penales.sin_confirmar');
        return 0;
    }
}

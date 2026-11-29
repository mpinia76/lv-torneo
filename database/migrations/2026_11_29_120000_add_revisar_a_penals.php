<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Penales cargados con duda (29/11/2026).
 *
 * Cuando Transfermarkt no dice si un penal fallado fue atajado o afuera
 * —pasa con los partidos recién jugados: el motivo llega días después—, el
 * importador lo carga como «Errado» y avisa en pantalla. El aviso se perdía al
 * cerrar la vista y el penal quedaba mal para siempre (Almada, Instituto–River,
 * 28/11/2026: atajado, cargado como errado).
 *
 *   · `revisar`          — 1 = el tipo no está confirmado. Lo lista el control
 *                          «Penales sin confirmar». Se limpia al rehacer los
 *                          penales desde TM con motivo conocido, o al guardar
 *                          la pantalla de Penales a mano.
 *   · `tm_verificado_at` — cuándo se le preguntó a TM por esta fila. Lo usa
 *                          `penales:reverificar` para no pagar dos veces la
 *                          misma llamada al revisar lo ya cargado.
 */
class AddRevisarAPenals extends Migration
{
    public function up()
    {
        Schema::table('penals', function (Blueprint $table) {
            if (!Schema::hasColumn('penals', 'revisar')) {
                $table->boolean('revisar')->default(false)->index();
            }
            if (!Schema::hasColumn('penals', 'tm_verificado_at')) {
                $table->timestamp('tm_verificado_at')->nullable();
            }
        });
    }

    public function down()
    {
        Schema::table('penals', function (Blueprint $table) {
            if (Schema::hasColumn('penals', 'revisar')) {
                $table->dropIndex(['revisar']);
                $table->dropColumn('revisar');
            }
            if (Schema::hasColumn('penals', 'tm_verificado_at')) {
                $table->dropColumn('tm_verificado_at');
            }
        });
    }
}

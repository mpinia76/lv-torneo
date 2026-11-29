<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class Penal extends Model
{
    protected $fillable = ['partido_id', 'jugador_id', 'minuto', 'adicionado', 'tipo', 'revisar', 'tm_verificado_at'];

    /**
     * ¿Ya se corrió la migración de `revisar`? (2026_11_29_120000). Mientras no,
     * nadie escribe esas columnas: el importador y la pantalla de penales
     * siguen andando como antes.
     */
    public static function tieneRevisar(): bool
    {
        static $hay = null;
        if ($hay === null) {
            $hay = \Illuminate\Support\Facades\Schema::hasColumn('penals', 'revisar');
        }
        return $hay;
    }

    /** El minuto como se escribe: «90», «90+6». Ver App\Services\MinutoHelper. */
    public function getMinutoTextoAttribute()
    {
        return \App\Services\MinutoHelper::texto($this->minuto, $this->adicionado);
    }

    public function partido() {
        return $this->belongsTo('App\Partido');
    }

    public function jugador() {
        return $this->belongsTo('App\Jugador');
    }
}

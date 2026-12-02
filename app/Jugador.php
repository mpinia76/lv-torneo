<?php

namespace App;


use Illuminate\Database\Eloquent\Model;

class Jugador extends Model
{
    protected $fillable = ['tipoJugador','pie','persona_id','url_nombre','transfermarkt_url'];

    /**
     * NUNCA UNA FICHA SIN PUESTO. `tipoJugador` es un enum NOT NULL sin
     * default: si el insert no lo manda, MariaDB guarda el primer valor del
     * enum, que es 'Arquero'. Así quedaron como arqueros planteles enteros
     * importados de livefutbol (la ficha de LF no traía demarcación) — Vendée
     * Fontenay con 9 «arqueros» titulares — y el control de penales elegía
     * cualquiera de ellos como el arquero del partido (2026-12-01).
     * Sin dato se usa 'Delantero', que es lo mismo que hace `alineacions.orden`
     * con lo desconocido (3) y nunca se confunde con el arquero.
     */
    protected static function booted()
    {
        static::creating(function (Jugador $j) {
            if (trim((string) $j->tipoJugador) === '') {
                $j->tipoJugador = 'Delantero';
                // Queda pendiente en Controles → «Puestos de LF».
                if (self::hayMarcaSinConfirmar()) $j->puesto_sin_confirmar_at = now();
            }
        });
    }

    /** La columna llega con una migración: hasta correrla, no se escribe. */
    private static function hayMarcaSinConfirmar(): bool
    {
        static $hay = null;
        if ($hay === null) $hay = \Illuminate\Support\Facades\Schema::hasColumn('jugadors', 'puesto_sin_confirmar_at');
        return $hay;
    }

    public function persona() {
        return $this->belongsTo('App\Persona');
    }


    public function getFullNameAgeTipoAttribute()
    {
        return $this->persona->getFullNameAgeAttribute().' ('.$this->tipoJugador.')';
    }

    // NUEVAS RELACIONES

    public function alineacions()
    {
        return $this->hasMany('App\Alineacion', 'jugador_id');
    }

    public function gols()
    {
        return $this->hasMany('App\Gol', 'jugador_id');
    }

    public function tarjetas()
    {
        return $this->hasMany('App\Tarjeta', 'jugador_id');
    }

    public function penals()
    {
        return $this->hasMany('App\Penal', 'jugador_id');
    }

    public function statsManual()
    {
        return $this->hasMany('App\JugadorEstadisticaManual', 'jugador_id');
    }

}

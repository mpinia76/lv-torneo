<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class Equipo extends Model
{
    protected $fillable = ['siglas','nombre', 'socios','fundacion','desaparicion','estadio','escudo','historia','historia_en','pais', 'url_nombre','url_id'];

    /**
     * Una fecha del club (fundación, desaparición) formateada, o '' si no hay.
     *
     * Sin esto, las vistas hacían `date('d/m/Y', strtotime($equipo->fundacion))`
     * y con la fecha vacía `strtotime()` da false → el 01/01/1970 de Unix, que
     * en la hora de Argentina se ve como 31/12/1969 (2026-12-02).
     */
    public function fecha(string $campo, string $formato = 'd/m/Y'): string
    {
        $v = $this->getAttribute($campo);
        if (!$v || substr((string) $v, 0, 4) === '0000') return '';
        try { return \Carbon\Carbon::parse($v)->format($formato); } catch (\Exception $e) { return ''; }
    }

    /** Años desde la fundación, o null si no hay fecha. */
    public function antiguedad()
    {
        $v = $this->getAttribute('fundacion');
        if (!$v || substr((string) $v, 0, 4) === '0000') return null;
        try { return \Carbon\Carbon::parse($v)->age; } catch (\Exception $e) { return null; }
    }

    public function getBanderaUrlAttribute()
    {
        // Reemplaza caracteres especiales en la nacionalidad
        $nacionalidadSinAcentos = str_replace(
            ['á', 'é', 'í', 'ó', 'ú', 'ñ', 'Á', 'É', 'Í', 'Ó', 'Ú', 'Ñ'],
            ['a', 'e', 'i', 'o', 'u', 'n', 'A', 'E', 'I', 'O', 'U', 'N'],
            // (string): desde 2026-12-09 `pais` puede venir NULL.
            (string) $this->pais
        );

        $path = 'images/' . $nacionalidadSinAcentos . '.gif';
        return file_exists(public_path($path)) ? url($path) : url('images/sinBandera.gif');
    }

    public function alineacions()
    {
        return $this->hasMany(Alineacion::class, 'equipo_id', 'id');
    }
}

{{-- Penal fallado que TM no dijo si fue atajado o afuera. --}}
@if(isset($fila->minuto) && $fila->minuto !== null)
    <span class="ctrl-chip neutro">minuto {{ \App\Services\MinutoHelper::texto($fila->minuto, $fila->adicionado ?? null) }}</span>
@endif
<span class="ctrl-chip mal">cargado: {{ $fila->tipo }}</span>
@php
    $dias = $fila->dia ? \Carbon\Carbon::parse($fila->dia)->startOfDay()->diffInDays(now()->startOfDay(), false) : null;
@endphp
@if($dias !== null && $dias >= 0 && $dias < 3)
    <span class="ctrl-motivo">jugado hace {{ $dias === 0 ? 'menos de un día' : $dias.' día'.($dias === 1 ? '' : 's') }}: lo más probable es que TM todavía no tenga el motivo. Probá «Penales TM» en un par de días.</span>
@endif

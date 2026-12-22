<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;

/**
 * Entidades del catálogo con historial (productos, mesas, insumos): en lugar de
 * eliminarse se archivan. Un registro archivado no está disponible para
 * operaciones nuevas, pero sigue existiendo para las facturas y movimientos
 * anteriores (nombre, precio y referencias históricas intactos).
 */
trait Archivable
{
    public function initializeArchivable(): void
    {
        $this->mergeCasts(['archivado_at' => 'datetime']);
    }

    public function scopeActivos(Builder $consulta): Builder
    {
        return $consulta->whereNull($this->qualifyColumn('archivado_at'));
    }

    public function scopeArchivados(Builder $consulta): Builder
    {
        return $consulta->whereNotNull($this->qualifyColumn('archivado_at'));
    }

    public function estaArchivado(): bool
    {
        return $this->archivado_at !== null;
    }
}

<?php

namespace App\Console\Commands;

use App\Exceptions\OperacionRechazada;
use App\Models\User;
use App\Support\Inventario\Conciliaciones;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Conciliaciones de inventario: retiros de unidades vendidas antes del libro de
 * movimientos (o de insumos ya eliminados), cuyo stock NO se devolvió porque su
 * descuento real es desconocido.
 *
 * Procedimiento seguro:
 *  1. php artisan inventario:conciliaciones           (lista las pendientes)
 *  2. Conteo físico de los insumos del producto.
 *  3. Si difiere del sistema: Inventario > Ajustar stock > "Corrección por conteo
 *     físico", con el motivo (queda en el libro de movimientos).
 *  4. php artisan inventario:conciliaciones --resolver=ID --usuario=correo --nota="Conteo: ..."
 *
 * Listar no modifica nada. Resolver solo marca la conciliación (no toca stock).
 */
class ConciliacionesInventario extends Command
{
    protected $signature = 'inventario:conciliaciones
        {--todas : Incluye las ya resueltas}
        {--resolver= : ID de la conciliación a marcar como resuelta}
        {--usuario= : Correo del administrador que la resuelve}
        {--nota= : Resultado del conteo físico o decisión tomada}';

    protected $description = 'Lista o resuelve conciliaciones de inventario pendientes (devoluciones sin trazabilidad)';

    public function handle(): int
    {
        if ($this->option('resolver')) {
            return $this->resolver((int) $this->option('resolver'));
        }

        $filas = DB::table('conciliaciones_inventario as c')
            ->leftJoin('productos', 'productos.id', '=', 'c.producto_id')
            ->leftJoin('facturas', 'facturas.id', '=', 'c.factura_id')
            ->when(! $this->option('todas'), fn ($q) => $q->where('c.estado', 'pendiente'))
            ->orderBy('c.id')
            ->get(['c.id', 'c.created_at', 'c.estado', 'c.cantidad', 'c.motivo', 'productos.nombre as producto', 'facturas.numero_orden', 'c.factura_id']);

        if ($filas->isEmpty()) {
            $this->info('No hay conciliaciones de inventario '.($this->option('todas') ? 'registradas.' : 'pendientes.'));

            return self::SUCCESS;
        }

        $this->table(['ID', 'Fecha', 'Estado', 'Producto', 'Unidades', 'Factura', 'Motivo'], $filas->map(fn ($f) => [
            $f->id, $f->created_at, $f->estado, $f->producto ?? '—', $f->cantidad,
            $f->factura_id ? ($f->numero_orden ?? '').' (#'.$f->factura_id.')' : '—', $f->motivo,
        ])->all());
        $this->line('El stock de estas unidades NO se devolvió. Verifica con un conteo físico y registra una corrección si corresponde.');

        return self::SUCCESS;
    }

    private function resolver(int $id): int
    {
        $usuario = User::where('email', (string) $this->option('usuario'))->first();
        if (! $usuario || ! $usuario->esAdmin()) {
            $this->error('Indica con --usuario el correo de un administrador.');

            return self::FAILURE;
        }

        try {
            Conciliaciones::resolver($id, $usuario->id, (string) $this->option('nota'));
        } catch (OperacionRechazada $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Conciliación #{$id} marcada como resuelta por {$usuario->email}.");

        return self::SUCCESS;
    }
}

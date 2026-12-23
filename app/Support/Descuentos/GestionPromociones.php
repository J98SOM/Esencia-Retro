<?php

namespace App\Support\Descuentos;

use App\Exceptions\OperacionRechazada;
use App\Models\Producto;
use App\Models\Promocion;
use App\Models\PromocionAlcance;
use App\Models\PromocionDia;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Alta, edición, activación y archivado de promociones (igual en web y API).
 *
 * - Cada cambio bloquea la fila de la promoción (FOR UPDATE) antes de tocar sus
 *   días o alcances. Las ventas leen las promociones con bloqueo compartido, así
 *   que un cambio y una venta no se cruzan: la venta usa la promoción anterior
 *   completa o la nueva completa.
 * - Edición con control de versión: el formulario envía la versión que estaba
 *   viendo; si otra persona la cambió, se rechaza (409) sin guardar.
 * - Una promoción archivada no se edita ni se reactiva, y nunca se elimina: las
 *   ventas conservan su nombre y porcentaje (instantánea en productosxfactura).
 */
final class GestionPromociones
{
    public const MAX_FECHAS = 366;

    public const MAX_PRODUCTOS = 500;

    /**
     * Normaliza y valida los datos de una promoción.
     *
     * @return array{nombre:string, modalidad:string, porcentaje:string, alcance:string, activa:bool,
     *   dias_semana:int[], dias_mes:int[], fechas:string[], productos:int[], categorias:string[]}
     */
    public static function validar(array $entrada, ?Promocion $actual = null): array
    {
        $errores = [];
        $nombre = is_string($entrada['nombre'] ?? null) ? trim($entrada['nombre']) : '';
        if ($nombre === '' || mb_strlen($nombre) > 120) {
            $errores['nombre'] = 'El nombre es obligatorio (máximo 120 caracteres).';
        }

        $modalidad = $entrada['modalidad'] ?? null;
        if (! in_array($modalidad, Promocion::MODALIDADES, true)) {
            $errores['modalidad'] = 'Selecciona la modalidad: semanal, fechas específicas o mensual.';
        }
        $alcance = $entrada['alcance'] ?? null;
        if (! in_array($alcance, Promocion::ALCANCES, true)) {
            $errores['alcance'] = 'Selecciona a qué aplica: todos los productos, productos específicos o categorías.';
        }

        try {
            $porcentaje = PreciosPromocionales::validarPorcentaje($entrada['porcentaje'] ?? null);
        } catch (ValidationException $e) {
            $errores += $e->errors();
            $porcentaje = null;
        }

        $diasSemana = $diasMes = $fechas = $productos = $categorias = [];
        if ($modalidad === Promocion::SEMANAL) {
            $diasSemana = self::enteros($entrada['dias_semana'] ?? null, 1, 7);
            if ($diasSemana === null || $diasSemana === []) {
                $errores['dias_semana'] = 'Selecciona uno o varios días de la semana (lunes a domingo).';
            }
        } elseif ($modalidad === Promocion::MENSUAL) {
            $diasMes = self::enteros($entrada['dias_mes'] ?? null, 1, 31);
            if ($diasMes === null || $diasMes === []) {
                $errores['dias_mes'] = 'Selecciona uno o varios días del mes (1 a 31).';
            }
        } elseif ($modalidad === Promocion::FECHAS) {
            $fechas = self::fechas($entrada['fechas'] ?? null);
            if ($fechas === null || $fechas === []) {
                $errores['fechas'] = 'Selecciona una o varias fechas válidas en el calendario (máximo '.self::MAX_FECHAS.').';
            }
        }

        if ($alcance === Promocion::PRODUCTOS) {
            $productos = self::enteros($entrada['productos'] ?? null, 1, PHP_INT_MAX);
            if ($productos === null || $productos === [] || count($productos) > self::MAX_PRODUCTOS) {
                $errores['productos'] = 'Selecciona uno o varios productos del catálogo.';
            } else {
                $previos = $actual ? $actual->alcances()->whereNotNull('producto_id')->pluck('producto_id')->map(fn ($id) => (int) $id)->all() : [];
                $existentes = Producto::whereIn('id', $productos)->get(['id', 'nombre', 'archivado_at'])->keyBy('id');
                foreach ($productos as $id) {
                    $producto = $existentes[$id] ?? null;
                    if (! $producto) {
                        $errores['productos'] = "El producto #{$id} no existe en el catálogo.";
                        break;
                    }
                    if ($producto->estaArchivado() && ! in_array($id, $previos, true)) {
                        $errores['productos'] = "El producto {$producto->nombre} está archivado: no se puede agregar a una promoción.";
                        break;
                    }
                }
            }
        } elseif ($alcance === Promocion::CATEGORIAS) {
            $categorias = self::categorias($entrada['categorias'] ?? null, $actual);
            if ($categorias === null || $categorias === []) {
                $errores['categorias'] = 'Selecciona una o varias categorías existentes del catálogo.';
            }
        }

        if ($errores !== []) {
            throw ValidationException::withMessages($errores);
        }

        return [
            'nombre' => $nombre,
            'modalidad' => $modalidad,
            'porcentaje' => $porcentaje,
            'alcance' => $alcance,
            'activa' => filter_var($entrada['activa'] ?? true, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true,
            'dias_semana' => $diasSemana,
            'dias_mes' => $diasMes,
            'fechas' => $fechas,
            'productos' => $productos,
            'categorias' => $categorias,
        ];
    }

    /** Crea una promoción con sus días y alcances. */
    public static function crear(array $entrada, User $usuario): Promocion
    {
        $datos = self::validar($entrada);

        return DB::transaction(function () use ($datos, $usuario) {
            $promocion = Promocion::create([
                'nombre' => $datos['nombre'],
                'modalidad' => $datos['modalidad'],
                'porcentaje' => $datos['porcentaje'],
                'alcance' => $datos['alcance'],
                'activa' => $datos['activa'],
                'creado_por' => $usuario->id,
                'actualizado_por' => $usuario->id,
            ]);
            self::escribirDetalle($promocion, $datos);

            return $promocion;
        }, 3);
    }

    /** Edita una promoción no archivada si nadie la cambió desde la versión vista. */
    public static function actualizar(int $id, array $entrada, mixed $versionVista, User $usuario): Promocion
    {
        return DB::transaction(function () use ($id, $entrada, $versionVista, $usuario) {
            $promocion = self::bloquear($id, $versionVista);
            $datos = self::validar($entrada, $promocion);

            $promocion->forceFill([
                'nombre' => $datos['nombre'],
                'modalidad' => $datos['modalidad'],
                'porcentaje' => $datos['porcentaje'],
                'alcance' => $datos['alcance'],
                'activa' => $datos['activa'],
                'actualizado_por' => $usuario->id,
                'version' => $promocion->version + 1,
            ])->save();
            $promocion->dias()->delete();
            $promocion->alcances()->delete();
            self::escribirDetalle($promocion, $datos);

            return $promocion;
        }, 3);
    }

    /** Activa o desactiva (no aplica a unidades nuevas; lo ya registrado no cambia). */
    public static function cambiarEstado(int $id, bool $activa, mixed $versionVista, User $usuario): Promocion
    {
        return DB::transaction(function () use ($id, $activa, $versionVista, $usuario) {
            $promocion = self::bloquear($id, $versionVista);
            if ($promocion->activa !== $activa) {
                $promocion->forceFill(['activa' => $activa, 'actualizado_por' => $usuario->id, 'version' => $promocion->version + 1])->save();
            }

            return $promocion;
        }, 3);
    }

    /** Archiva: deja de aplicarse y sale de la lista de configurables; se conserva. */
    public static function archivar(int $id, mixed $versionVista, User $usuario): Promocion
    {
        return DB::transaction(function () use ($id, $versionVista, $usuario) {
            $promocion = self::bloquear($id, $versionVista);
            $promocion->forceFill([
                'activa' => false,
                'archivado_at' => now(),
                'actualizado_por' => $usuario->id,
                'version' => $promocion->version + 1,
            ])->save();

            return $promocion;
        }, 3);
    }

    /** Categorías reales del catálogo (productos.categoria), sin duplicar por mayúsculas. */
    public static function categoriasDelCatalogo(): array
    {
        $vistas = [];
        foreach (Producto::query()->whereNotNull('categoria')->orderBy('categoria')->distinct()->pluck('categoria') as $categoria) {
            $clave = PreciosPromocionales::normalizarCategoria($categoria);
            if ($clave !== '' && ! isset($vistas[$clave])) {
                $vistas[$clave] = trim($categoria);
            }
        }

        return array_values($vistas);
    }

    private static function bloquear(int $id, mixed $versionVista): Promocion
    {
        $promocion = Promocion::whereKey($id)->lockForUpdate()->first();
        if (! $promocion) {
            throw new OperacionRechazada('La promoción no existe.', 404);
        }
        if ($promocion->estaArchivado()) {
            throw OperacionRechazada::conflicto('La promoción está archivada: no se puede modificar ni reactivar.')->conCodigo('promocion_archivada');
        }
        $version = is_int($versionVista) || (is_string($versionVista) && preg_match('/^\d{1,9}$/', $versionVista)) ? (int) $versionVista : null;
        if ($version === null) {
            throw ValidationException::withMessages(['version' => 'Falta la versión de la promoción. Recarga la pantalla.']);
        }
        if ($version !== $promocion->version) {
            throw OperacionRechazada::conflicto('Otra persona modificó esta promoción mientras la editabas. Recarga la pantalla y revisa los cambios antes de guardar.')
                ->conCodigo('promocion_cambiada');
        }

        return $promocion;
    }

    private static function escribirDetalle(Promocion $promocion, array $datos): void
    {
        foreach ($datos['dias_semana'] as $dia) {
            PromocionDia::create(['promocion_id' => $promocion->id, 'dia_semana' => $dia]);
        }
        foreach ($datos['dias_mes'] as $dia) {
            PromocionDia::create(['promocion_id' => $promocion->id, 'dia_mes' => $dia]);
        }
        foreach ($datos['fechas'] as $fecha) {
            PromocionDia::create(['promocion_id' => $promocion->id, 'fecha' => $fecha]);
        }
        foreach ($datos['productos'] as $productoId) {
            PromocionAlcance::create(['promocion_id' => $promocion->id, 'producto_id' => $productoId]);
        }
        foreach ($datos['categorias'] as $categoria) {
            PromocionAlcance::create(['promocion_id' => $promocion->id, 'categoria' => $categoria]);
        }
    }

    /** @return int[]|null enteros únicos y ordenados dentro del rango, o null si hay un valor inválido */
    private static function enteros(mixed $valores, int $minimo, int $maximo): ?array
    {
        if ($valores === null || $valores === '') {
            return [];
        }
        if (! is_array($valores)) {
            return null;
        }
        $resultado = [];
        foreach ($valores as $valor) {
            if (! (is_int($valor) || (is_string($valor) && preg_match('/^\d{1,9}$/', trim($valor))))) {
                return null;
            }
            $entero = (int) $valor;
            if ($entero < $minimo || $entero > $maximo) {
                return null;
            }
            $resultado[$entero] = $entero;
        }
        ksort($resultado);

        return array_values($resultado);
    }

    /** @return string[]|null fechas Y-m-d válidas, únicas y ordenadas */
    private static function fechas(mixed $valores): ?array
    {
        if ($valores === null || $valores === '') {
            return [];
        }
        if (is_string($valores)) {
            $valores = array_filter(array_map('trim', explode(',', $valores)), fn ($v) => $v !== '');
        }
        if (! is_array($valores) || count($valores) > self::MAX_FECHAS) {
            return null;
        }
        $resultado = [];
        foreach ($valores as $valor) {
            if (! is_string($valor) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', trim($valor), $p)) {
                return null;
            }
            [$anio, $mes, $dia] = [(int) $p[1], (int) $p[2], (int) $p[3]];
            if ($anio < 2000 || $anio > 2100 || ! checkdate($mes, $dia, $anio)) {
                return null;
            }
            $resultado[trim($valor)] = trim($valor);
        }
        ksort($resultado);

        return array_values($resultado);
    }

    /** @return string[]|null categorías existentes (o ya incluidas en la promoción) */
    private static function categorias(mixed $valores, ?Promocion $actual): ?array
    {
        if ($valores === null || $valores === '') {
            return [];
        }
        if (! is_array($valores) || count($valores) > 100) {
            return null;
        }
        $permitidas = [];
        foreach (self::categoriasDelCatalogo() as $categoria) {
            $permitidas[PreciosPromocionales::normalizarCategoria($categoria)] = $categoria;
        }
        if ($actual) {
            foreach ($actual->alcances()->whereNotNull('categoria')->pluck('categoria') as $categoria) {
                $permitidas[PreciosPromocionales::normalizarCategoria($categoria)] ??= $categoria;
            }
        }
        $resultado = [];
        foreach ($valores as $valor) {
            $clave = is_string($valor) ? PreciosPromocionales::normalizarCategoria($valor) : '';
            if ($clave === '' || ! isset($permitidas[$clave])) {
                return null;
            }
            $resultado[$clave] = $permitidas[$clave];
        }

        return array_values($resultado);
    }
}

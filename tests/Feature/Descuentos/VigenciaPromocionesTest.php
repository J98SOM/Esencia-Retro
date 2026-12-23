<?php

namespace Tests\Feature\Descuentos;

use App\Models\Producto;
use App\Models\Promocion;
use App\Support\Descuentos\GestionPromociones;
use App\Support\Descuentos\PreciosPromocionales;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Seguridad\ConUsuariosPorRol;
use Tests\TestCase;

/**
 * Etapa 05.3.1: vigencia de las promociones (semanal, fechas y mensual) en
 * America/Bogota, alcances, coincidencias (mayor porcentaje, sin acumular),
 * redondeo y validación del porcentaje.
 */
class VigenciaPromocionesTest extends TestCase
{
    use ConPromociones, ConUsuariosPorRol, RefreshDatabase;

    private Producto $mojito;

    private Producto $cerveza;

    private Producto $hamburguesa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
        $this->mojito = Producto::create(['nombre' => 'Mojito', 'precio' => 30000, 'categoria' => 'Cocteles']);
        $this->cerveza = Producto::create(['nombre' => 'Cerveza', 'precio' => 8000, 'categoria' => 'Bebidas']);
        $this->hamburguesa = Producto::create(['nombre' => 'Hamburguesa', 'precio' => 20000, 'categoria' => 'Comida']);
    }

    // ---- Semanal ----------------------------------------------------------------

    public function test_semanal_con_varios_dias_se_repite_cada_semana(): void
    {
        $this->promocion(['nombre' => 'Martes y jueves', 'porcentaje' => '5', 'dias_semana' => [2, 4]]);

        foreach (['2026-12-29' => 2850000, '2026-12-30' => 3000000, '2026-12-31' => 2850000, '2027-01-05' => 2850000, '2027-01-07' => 2850000, '2027-01-09' => 3000000] as $dia => $esperado) {
            $this->enBogota("{$dia} 12:00");
            $this->assertSame($esperado, $this->precioFinal($this->mojito), "Mojito el {$dia}");
        }
    }

    public function test_el_dia_vigente_es_el_de_colombia_de_00_00_a_23_59(): void
    {
        $this->promocion(['nombre' => 'Martes', 'dias_semana' => [2]]); // 2026-12-29 es martes

        $this->enBogota('2026-12-28 23:59:59');
        $this->assertSame(800000, $this->precioFinal($this->cerveza), 'lunes 23:59:59: aún no aplica');
        $this->enBogota('2026-12-29 00:00:00');
        $this->assertSame(720000, $this->precioFinal($this->cerveza), 'martes 00:00:00: ya aplica');
        $this->enBogota('2026-12-29 23:59:59');
        $this->assertSame(720000, $this->precioFinal($this->cerveza), 'martes 23:59:59: todavía aplica');
        $this->enBogota('2026-12-30 00:00:00');
        $this->assertSame(800000, $this->precioFinal($this->cerveza), 'miércoles 00:00:00: ya no aplica');

        // Un instante en UTC que ya es miércoles en UTC pero sigue siendo martes en Colombia
        $this->travelTo(CarbonImmutable::parse('2026-12-30 04:30:00', 'UTC'));
        $this->assertSame(720000, $this->precioFinal($this->cerveza), '04:30 UTC = 23:30 del martes en Bogotá');
        $this->travelTo(CarbonImmutable::parse('2026-12-30 05:00:00', 'UTC'));
        $this->assertSame(800000, $this->precioFinal($this->cerveza), '05:00 UTC = 00:00 del miércoles en Bogotá');
    }

    // ---- Fechas específicas -------------------------------------------------------

    public function test_fechas_especificas_multiples_sin_repetir_otros_anios(): void
    {
        $this->promocion(['nombre' => 'Fin de año', 'modalidad' => Promocion::FECHAS, 'porcentaje' => '20',
            'fechas' => ['2026-12-31', '2027-01-01', '2026-12-24']]);

        foreach (['2026-12-24' => true, '2026-12-25' => false, '2026-12-31' => true, '2027-01-01' => true, '2027-01-02' => false,
            '2027-12-31' => false, '2027-12-24' => false, '2028-01-01' => false] as $dia => $aplica) {
            $this->enBogota("{$dia} 18:00");
            $this->assertSame($aplica ? 1600000 : 2000000, $this->precioFinal($this->hamburguesa), "Hamburguesa el {$dia}");
        }
        $this->assertSame(['2026-12-24', '2026-12-31', '2027-01-01'], DB::table('promocion_dias')->orderBy('fecha')->pluck('fecha')->map(fn ($f) => substr($f, 0, 10))->all());
    }

    public function test_fechas_invalidas_o_inexistentes_se_rechazan(): void
    {
        foreach ([['2027-02-29'], ['2026-13-01'], ['31/12/2026'], ['2026-12-3x'], [], 'nada'] as $fechas) {
            try {
                $this->promocion(['modalidad' => Promocion::FECHAS, 'fechas' => $fechas]);
                $this->fail('Debió rechazar '.json_encode($fechas));
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('fechas', $e->errors());
            }
        }
        $this->assertSame(0, Promocion::count());
    }

    // ---- Mensual --------------------------------------------------------------------

    public function test_mensual_cambio_de_mes_y_de_anio(): void
    {
        $this->promocion(['nombre' => 'Quincena', 'modalidad' => Promocion::MENSUAL, 'porcentaje' => '15', 'dias_mes' => [1, 15]]);

        foreach (['2026-12-15' => true, '2026-12-16' => false, '2026-12-31' => false, '2027-01-01' => true, '2027-01-15' => true, '2027-02-01' => true, '2027-02-14' => false] as $dia => $aplica) {
            $this->enBogota("{$dia} 09:00");
            $this->assertSame($aplica ? 680000 : 800000, $this->precioFinal($this->cerveza), "Cerveza el {$dia}");
        }
    }

    public function test_mensual_dias_inexistentes_no_aplican_febrero_y_bisiestos(): void
    {
        $this->promocion(['nombre' => 'Fin de mes', 'modalidad' => Promocion::MENSUAL, 'porcentaje' => '10', 'dias_mes' => [29, 30, 31]]);

        $casos = [
            '2027-02-28' => false, // febrero normal: no tiene 29, 30 ni 31 (no se traslada al 28)
            '2027-03-01' => false, // ni al 1 de marzo
            '2028-02-28' => false,
            '2028-02-29' => true,  // 2028 es bisiesto: el 29 existe y aplica
            '2028-03-01' => false,
            '2027-04-30' => true,
            '2027-05-01' => false, // abril no tiene 31: no se traslada
            '2027-05-31' => true,
            '2100-02-28' => false, // 2100 no es bisiesto
        ];
        foreach ($casos as $dia => $aplica) {
            $this->enBogota("{$dia} 20:00");
            $this->assertSame($aplica ? 2700000 : 3000000, $this->precioFinal($this->mojito), "Mojito el {$dia}");
        }
    }

    // ---- Alcances y coincidencias ----------------------------------------------------

    public function test_por_producto_por_categoria_y_general(): void
    {
        $this->enBogota('2026-12-29 12:00');
        $this->promocion(['nombre' => 'Solo cerveza', 'porcentaje' => '25', 'dias_semana' => [2], 'alcance' => Promocion::PRODUCTOS, 'productos' => [$this->cerveza->id]]);
        $this->promocion(['nombre' => 'Comida', 'porcentaje' => '10', 'dias_semana' => [2], 'alcance' => Promocion::CATEGORIAS, 'categorias' => ['comida']]);

        $this->assertSame(600000, $this->precioFinal($this->cerveza));
        $this->assertSame(1800000, $this->precioFinal($this->hamburguesa), 'la categoría se compara sin distinguir mayúsculas');
        $this->assertSame(3000000, $this->precioFinal($this->mojito), 'otra categoría: sin descuento');

        $this->promocion(['nombre' => 'General', 'porcentaje' => '3', 'dias_semana' => [2]]);
        $this->assertSame(2910000, $this->precioFinal($this->mojito), 'la general alcanza a todos');
        $this->assertSame(600000, $this->precioFinal($this->cerveza), 'gana el mayor porcentaje (25 > 3), sin acumular');
    }

    public function test_productos_nuevos_de_una_categoria_promocionada_participan_solos(): void
    {
        $this->enBogota('2026-12-29 12:00');
        $this->promocion(['nombre' => 'Cocteles', 'porcentaje' => '50', 'dias_semana' => [2], 'alcance' => Promocion::CATEGORIAS, 'categorias' => ['Cocteles']]);

        $nuevo = Producto::create(['nombre' => 'Margarita', 'precio' => 26000, 'categoria' => ' cocteles ']);
        $this->assertSame(1300000, $this->precioFinal($nuevo));

        // Si cambia de categoría deja de participar; si entra a la categoría, participa
        $this->cerveza->update(['categoria' => 'Cocteles']);
        $this->assertSame(400000, $this->precioFinal($this->cerveza));
        $nuevo->update(['categoria' => 'Bebidas']);
        $this->assertSame(2600000, $this->precioFinal($nuevo));
    }

    public function test_coincidencias_entre_modalidades_usan_solo_el_mayor_porcentaje(): void
    {
        $this->enBogota('2027-01-05 12:00'); // martes 5 de enero
        $this->promocion(['nombre' => 'Martes', 'porcentaje' => '10', 'dias_semana' => [2]]);
        $this->promocion(['nombre' => 'Día 5', 'modalidad' => Promocion::MENSUAL, 'porcentaje' => '12.5', 'dias_mes' => [5]]);
        $this->promocion(['nombre' => 'Reyes', 'modalidad' => Promocion::FECHAS, 'porcentaje' => '7', 'fechas' => ['2027-01-05']]);

        $precio = PreciosPromocionales::resolverUno($this->mojito);
        $this->assertSame('Día 5', $precio->promocionNombre);
        $this->assertSame('12.50', $precio->porcentajeTexto());
        $this->assertSame(375000, $precio->descuentoCentavos, '30.000 x 12,5 % = 3.750 (no 10 + 12,5 + 7)');
        $this->assertSame(2625000, $precio->finalCentavos());

        // Empate: la promoción más antigua
        $this->promocion(['nombre' => 'Otra de 12,5', 'porcentaje' => '12.50', 'dias_semana' => [2]]);
        $this->assertSame('Día 5', PreciosPromocionales::resolverUno($this->mojito)->promocionNombre);
    }

    public function test_varias_promociones_el_mismo_dia_para_productos_distintos(): void
    {
        $this->enBogota('2026-12-29 12:00');
        $this->promocion(['nombre' => 'Cerveza martes', 'porcentaje' => '20', 'dias_semana' => [2], 'alcance' => Promocion::PRODUCTOS, 'productos' => [$this->cerveza->id]]);
        $this->promocion(['nombre' => 'Mojito martes', 'porcentaje' => '5', 'dias_semana' => [2], 'alcance' => Promocion::PRODUCTOS, 'productos' => [$this->mojito->id]]);

        $precios = PreciosPromocionales::resolver(Producto::orderBy('id')->get());
        $this->assertSame([2850000, 640000, 2000000], array_map(fn ($p) => $p->finalCentavos(), array_values($precios)));
        $this->assertSame(['Mojito martes', 'Cerveza martes', null], array_map(fn ($p) => $p->promocionNombre, array_values($precios)));
    }

    public function test_activacion_desactivacion_y_archivo(): void
    {
        $this->enBogota('2026-12-29 12:00');
        $promo = $this->promocion(['nombre' => 'Martes', 'porcentaje' => '10', 'dias_semana' => [2], 'activa' => false]);
        $this->assertSame(3000000, $this->precioFinal($this->mojito), 'inactiva no aplica');

        $admin = $this->admin();
        $promo = GestionPromociones::cambiarEstado($promo->id, true, $promo->version, $admin);
        $this->assertSame(2700000, $this->precioFinal($this->mojito));
        $promo = GestionPromociones::cambiarEstado($promo->id, false, $promo->version, $admin);
        $this->assertSame(3000000, $this->precioFinal($this->mojito));
        $promo = GestionPromociones::cambiarEstado($promo->id, true, $promo->version, $admin);
        GestionPromociones::archivar($promo->id, $promo->version, $admin);
        $this->assertSame(3000000, $this->precioFinal($this->mojito), 'archivada no aplica');
        $this->assertNotNull($promo->fresh()->archivado_at);
        $this->assertFalse($promo->fresh()->activa);
    }

    // ---- Redondeo y validación ---------------------------------------------------------

    public function test_redondeo_trunca_el_descuento_unitario_al_peso(): void
    {
        $this->assertSame(150000, PreciosPromocionales::descuentoUnitario(3000000, 500), '30.000 x 5 % = 1.500');
        $this->assertSame(92500, PreciosPromocionales::descuentoUnitario(1234500, 750), '12.345 x 7,5 % = 925,875 -> 925');
        $this->assertSame(33200, PreciosPromocionales::descuentoUnitario(99900, 3333), '999 x 33,33 % = 332,9667 -> 332');
        $this->assertSame(0, PreciosPromocionales::descuentoUnitario(100, 9999), '$1 x 99,99 % = 0,9999 -> 0: nunca gratis');
        $this->assertSame(9900, PreciosPromocionales::descuentoUnitario(10000, 9999), '$100 x 99,99 % = 99,99 -> 99: queda $1');
        $this->assertSame(15000, PreciosPromocionales::descuentoUnitario(150050, 1000), '$1.500,50 x 10 % = 150,05 -> 150');

        // El total de la línea es precio final x cantidad (redondeo por unidad, no por total)
        $this->enBogota('2026-12-29 12:00');
        $producto = Producto::create(['nombre' => 'Raro', 'precio' => '12345', 'categoria' => 'x']);
        $this->promocion(['nombre' => 'Martes', 'porcentaje' => '7.5', 'dias_semana' => [2]]);
        $precio = PreciosPromocionales::resolverUno($producto);
        $this->assertSame([1234500, 92500, 1142000], [$precio->originalCentavos, $precio->descuentoCentavos, $precio->finalCentavos()]);
    }

    public function test_porcentajes_invalidos_se_rechazan(): void
    {
        foreach (['0', '0.00', '100', '100.00', '150', '-5', '5.123', '5,5', 'abc', '', '1e1', ' ', '0.001', 5.123, 100.0, true, null, ['5']] as $invalido) {
            try {
                PreciosPromocionales::validarPorcentaje($invalido);
                $this->fail('Debió rechazar '.var_export($invalido, true));
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('porcentaje', $e->errors());
            }
        }
        $this->assertSame(['0.01', '5.00', '12.50', '99.99', '7.00', '12.50'], array_map(fn ($v) => PreciosPromocionales::validarPorcentaje($v), ['0.01', '5', '12.5', '99.99', 7, 12.5]));
    }

    public function test_datos_de_promocion_incompletos_o_inexistentes_se_rechazan(): void
    {
        foreach ([
            [['nombre' => ''], 'nombre'],
            [['modalidad' => 'diaria'], 'modalidad'],
            [['dias_semana' => [0]], 'dias_semana'],
            [['dias_semana' => [8]], 'dias_semana'],
            [['dias_semana' => []], 'dias_semana'],
            [['modalidad' => Promocion::MENSUAL, 'dias_mes' => [32]], 'dias_mes'],
            [['alcance' => Promocion::PRODUCTOS, 'productos' => [999999]], 'productos'],
            [['alcance' => Promocion::PRODUCTOS, 'productos' => []], 'productos'],
            [['alcance' => Promocion::CATEGORIAS, 'categorias' => ['Inexistente']], 'categorias'],
            [['alcance' => 'mesa'], 'alcance'],
        ] as [$datos, $campo]) {
            try {
                $this->promocion($datos + ['dias_semana' => [2]]);
                $this->fail('Debió rechazar '.json_encode($datos));
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($campo, $e->errors(), json_encode($datos));
            }
        }
        $this->mojito->forceFill(['archivado_at' => now()])->save();
        try {
            $this->promocion(['alcance' => Promocion::PRODUCTOS, 'productos' => [$this->mojito->id], 'dias_semana' => [2]]);
            $this->fail('Un producto archivado no se agrega a una promoción');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('archivado', $e->errors()['productos'][0]);
        }
        $this->assertSame(0, Promocion::count());
    }

    public function test_el_precio_original_del_producto_nunca_cambia(): void
    {
        $this->enBogota('2026-12-29 12:00');
        $this->promocion(['nombre' => 'Martes', 'porcentaje' => '40', 'dias_semana' => [2]]);
        PreciosPromocionales::resolver(Producto::all());
        $this->assertSame(['30000.00', '8000.00', '20000.00'], Producto::orderBy('id')->pluck('precio')->map(fn ($p) => (string) $p)->all());
    }

    public function test_el_catalogo_se_resuelve_por_lotes_sin_consultas_por_producto(): void
    {
        $this->enBogota('2026-12-29 12:00');
        for ($i = 0; $i < 40; $i++) {
            Producto::create(['nombre' => "P{$i}", 'precio' => 1000 + $i, 'categoria' => $i % 2 ? 'Bebidas' : 'Comida']);
        }
        $this->promocion(['nombre' => 'A', 'porcentaje' => '10', 'dias_semana' => [2], 'alcance' => Promocion::CATEGORIAS, 'categorias' => ['Bebidas']]);
        $this->promocion(['nombre' => 'B', 'porcentaje' => '20', 'dias_semana' => [2], 'alcance' => Promocion::PRODUCTOS, 'productos' => [$this->mojito->id]]);
        $productos = Producto::all();

        DB::enableQueryLog();
        DB::flushQueryLog();
        PreciosPromocionales::resolver($productos);
        $this->assertLessThanOrEqual(2, count(DB::getQueryLog()), 'promociones + alcances, sin importar cuántos productos');
        DB::disableQueryLog();
    }
}

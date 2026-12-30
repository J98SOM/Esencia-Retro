<?php

namespace Tests\Feature\Rendimiento;

use App\Models\Mesa;
use App\Providers\AppServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Etapa 05.4 - A: el arranque de Laravel ya no comprueba ni modifica el esquema
 * de mesas. La columna es_admin la crea la migración
 * 2026_07_28_064040_add_admin_fields_to_mesas_table (instalaciones nuevas y
 * existentes migradas).
 */
class EsquemaMesasArranqueTest extends TestCase
{
    use RefreshDatabase;

    public function test_las_migraciones_crean_es_admin_y_password_en_mesas(): void
    {
        $this->assertTrue(Schema::hasColumn('mesas', 'es_admin'));
        $this->assertTrue(Schema::hasColumn('mesas', 'password'));

        $columna = collect(DB::select("SELECT COLUMN_DEFAULT AS defecto, IS_NULLABLE AS nulo FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mesas' AND COLUMN_NAME = 'es_admin'"))->first();
        $this->assertSame('0', (string) $columna->defecto);
        $this->assertSame('NO', $columna->nulo);
    }

    public function test_una_mesa_nueva_no_es_administrativa_por_defecto(): void
    {
        $mesa = Mesa::create(['nombre' => 'Mesa 1', 'capacidad' => 4]);

        $this->assertFalse((bool) $mesa->fresh()->es_admin);
        $this->assertNull($mesa->fresh()->password);
    }

    public function test_el_arranque_no_consulta_ni_modifica_el_esquema(): void
    {
        $consultas = [];
        DB::listen(function ($q) use (&$consultas) { $consultas[] = $q->sql; });

        (new AppServiceProvider($this->app))->boot();

        $this->assertSame([], array_values(array_filter($consultas, fn ($sql) => preg_match('/information_schema|alter table|mesas/i', $sql))),
            'El arranque no debe consultar information_schema ni alterar la tabla mesas');
    }
}

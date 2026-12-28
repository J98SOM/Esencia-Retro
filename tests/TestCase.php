<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Salvaguarda: las pruebas solo pueden ejecutarse sobre SQLite en memoria o
     * sobre una base MySQL cuyo nombre termine en "_testing". Nunca sobre
     * esencia_retro_local ni ninguna otra base (RefreshDatabase la vaciaría).
     */
    protected function setUpTraits()
    {
        $conexion = config('database.default');
        $base = (string) config("database.connections.{$conexion}.database");

        $permitida = ($conexion === 'sqlite' && $base === ':memory:')
            || str_ends_with($base, '_testing');

        if (! $permitida) {
            throw new RuntimeException("Pruebas abortadas: la base '{$base}' ({$conexion}) no es una base de pruebas.");
        }

        // config/database.php activa PDO::ATTR_PERSISTENT para MySQL. Con
        // conexiones persistentes, cada aplicación de prueba comparte la misma
        // sesión MySQL y, al liberarse la de un test anterior, PHP revierte la
        // transacción de RefreshDatabase del test en curso. Solo en pruebas.
        if ($conexion === 'mysql') {
            $opciones = (array) config('database.connections.mysql.options');
            unset($opciones[\PDO::ATTR_PERSISTENT]);
            config(['database.connections.mysql.options' => $opciones]);
            DB::purge('mysql');
        }

        return parent::setUpTraits();
    }
}

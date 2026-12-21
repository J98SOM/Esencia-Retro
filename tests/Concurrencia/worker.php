<?php

/**
 * Proceso independiente para las pruebas de concurrencia real.
 *
 * Cada worker arranca su propia aplicación Laravel y abre su propia conexión
 * MySQL contra la base de pruebas, espera a una barrera de tiempo común y
 * envía una petición HTTP real a través del kernel (middleware, rutas,
 * autorización y transacciones incluidas).
 *
 * Uso: php tests/Concurrencia/worker.php <archivo-especificacion.json>
 * La especificación incluye: base, inicio (microtime), metodo, uri, datos,
 * cabeceras, usuario_id (sesión web) o token (Bearer, API).
 */

$especificacion = json_decode((string) file_get_contents($argv[1] ?? ''), true);
if (! is_array($especificacion)) {
    fwrite(STDERR, "Especificación inválida\n");
    exit(2);
}

$base = (string) ($especificacion['base'] ?? '');
if (! str_ends_with($base, '_testing')) {
    fwrite(STDERR, "Abortado: '{$base}' no es una base de pruebas\n");
    exit(2);
}

$entorno = [
    'APP_ENV' => 'testing',
    'DB_CONNECTION' => 'mysql',
    'DB_DATABASE' => $base,
    'DB_URL' => '',
    'SESSION_DRIVER' => 'array',
    'CACHE_STORE' => 'array',
    'QUEUE_CONNECTION' => 'sync',
    'BROADCAST_CONNECTION' => 'null',
    'MAIL_MAILER' => 'array',
    'LOG_CHANNEL' => 'null',
];
foreach ($entorno as $clave => $valor) {
    putenv("{$clave}={$valor}");
    $_ENV[$clave] = $valor;
    $_SERVER[$clave] = $valor;
}

$raiz = dirname(__DIR__, 2);
require $raiz.'/vendor/autoload.php';
$app = require $raiz.'/bootstrap/app.php';

$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$kernel->bootstrap();

// Conexión propia y no persistente (cada worker es una sesión MySQL distinta).
$opciones = (array) config('database.connections.mysql.options');
unset($opciones[\PDO::ATTR_PERSISTENT]);
config(['database.connections.mysql.options' => $opciones]);
Illuminate\Support\Facades\DB::purge('mysql');
Illuminate\Support\Facades\DB::connection()->getPdo();

if (config('database.connections.mysql.database') !== $base) {
    fwrite(STDERR, "Abortado: la conexión no apunta a la base de pruebas\n");
    exit(2);
}

$servidor = ['HTTP_ACCEPT' => 'application/json'];
foreach ((array) ($especificacion['cabeceras'] ?? []) as $nombre => $valor) {
    $servidor['HTTP_'.strtoupper(str_replace('-', '_', $nombre))] = $valor;
}
if (! empty($especificacion['token'])) {
    $servidor['HTTP_AUTHORIZATION'] = 'Bearer '.$especificacion['token'];
}

$metodo = strtoupper((string) ($especificacion['metodo'] ?? 'GET'));
$datos = (array) ($especificacion['datos'] ?? []);
$contenido = null;
if (! empty($especificacion['json'])) {
    $servidor['CONTENT_TYPE'] = 'application/json';
    $contenido = json_encode($datos);
    $datos = [];
}

$peticion = Illuminate\Http\Request::create((string) $especificacion['uri'], $metodo, $datos, [], [], $servidor, $contenido);

if (! empty($especificacion['usuario_id'])) {
    $app->instance('request', $peticion);
    $usuario = App\Models\User::findOrFail($especificacion['usuario_id']);
    $app['auth']->guard('web')->setUser($usuario);
}

// Barrera: todos los workers envían su petición en el mismo instante.
$inicio = (float) ($especificacion['inicio'] ?? 0);
while (microtime(true) < $inicio) {
    usleep(200);
}

$respuesta = $kernel->handle($peticion);

echo json_encode([
    'status' => $respuesta->getStatusCode(),
    'location' => $respuesta->headers->get('Location'),
    'cuerpo' => mb_substr((string) $respuesta->getContent(), 0, 2000),
    'sesion' => $peticion->hasSession() ? [
        'success' => $peticion->session()->get('success'),
        'error' => $peticion->session()->get('error'),
        'acceso_denegado' => $peticion->session()->get('acceso_denegado'),
    ] : null,
], JSON_UNESCAPED_UNICODE);

$kernel->terminate($peticion, $respuesta);

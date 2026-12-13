<?php

// SINTÉTICA / ENTORNO AISLADO. Fail closed before Laravel or any migration can boot.
$root = dirname(__DIR__, 2);
if (PDO::getAvailableDrivers() !== ['sqlite'] || is_file($root.'/.env') || is_file($root.'/.env.testing')
    || is_file($root.'/bootstrap/cache/config.php')) {
    throw new RuntimeException('STOP: requiere únicamente PDO SQLite, sin .env ni configuración cacheada.');
}
foreach (array_keys(getenv()) as $name) {
    if (preg_match('/^(DB_|DATABASE_|REDIS_|MAIL_|QUEUE_|CACHE_|AWS_|APP_|LARAVEL_|BROADCAST_|SESSION_)/', $name)) {
        putenv($name);
        unset($_ENV[$name], $_SERVER[$name]);
    }
}
foreach ([
    'APP_ENV' => 'testing', 'APP_BASE_PATH' => $root, 'APP_URL' => 'http://localhost',
    'APP_KEY' => 'base64:'.base64_encode(str_repeat('s', 32)),
    'APP_CONFIG_CACHE' => 'bootstrap/cache/observatorio-no-config.php',
    'APP_SERVICES_CACHE' => 'bootstrap/cache/observatorio-services.php',
    'APP_PACKAGES_CACHE' => 'bootstrap/cache/observatorio-packages.php',
    'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'DB_URL' => '',
    'DB_HOST' => '', 'DB_USERNAME' => '', 'DB_PASSWORD' => '',
    'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'MAIL_MAILER' => 'array',
    'QUEUE_CONNECTION' => 'sync', 'BROADCAST_CONNECTION' => 'null',
    'LOG_CHANNEL' => 'single', 'BCRYPT_ROUNDS' => '4', 'PAO_DISABLE' => '1',
] as $name => $value) {
    putenv("$name=$value");
    $_ENV[$name] = $_SERVER[$name] = $value;
}
if (is_file(getenv('APP_CONFIG_CACHE'))) {
    throw new RuntimeException('STOP: caché de configuración inesperada.');
}
require_once $root.'/vendor/autoload.php';

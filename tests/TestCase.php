<?php

namespace Wazza\DbEncrypt\Tests;

use Orchestra\Testbench\TestCase as OrchestraTestCase;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Wazza\DbEncrypt\Providers\DbEncryptServiceProvider;

abstract class TestCase extends OrchestraTestCase
{
    use DatabaseMigrations;

    /**
     * Add the package provider
     *
     * @param $app
     * @return array
     */
    protected function getPackageProviders($app)
    {
        return [
            DbEncryptServiceProvider::class,
        ];
    }

    /**
     * Define environment setup.
     *
     * @param  \Illuminate\Foundation\Application $app
     * @return void
     */
    protected function getEnvironmentSetUp($app)
    {
        $app['config']->set('database.default', 'testdb');
        $app['config']->set('database.connections.testdb', $this->databaseConfig());
        $app['config']->set('db-encrypt.db.primary_key_format', env('DB_ENCRYPT_DB_PRIMARY_KEY_FORMAT', 'int'));
        $app['config']->set('db-encrypt.logging.level', env('DB_ENCRYPT_LOG_LEVEL'));
        $app['config']->set('db-encrypt.logging.indicator', env('DB_ENCRYPT_LOG_INDICATOR'));
        $app['config']->set('db-encrypt.key', env('DB_ENCRYPT_KEY'));
    }

    /**
     * Use in-memory SQLite, unless DB_ENCRYPT_TEST_DRIVER names a server to test against.
     * Every test drops all the tables in that database, so never point it at one you need.
     *
     * @return array
     */
    private function databaseConfig(): array
    {
        $driver = env('DB_ENCRYPT_TEST_DRIVER', 'sqlite');

        if ($driver === 'sqlite') {
            return [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ];
        }

        return [
            'driver' => $driver,
            'host' => env('DB_ENCRYPT_TEST_HOST', '127.0.0.1'),
            'port' => env('DB_ENCRYPT_TEST_PORT', $driver === 'pgsql' ? 5432 : 3306),
            'database' => env('DB_ENCRYPT_TEST_DATABASE', 'db_encrypt_test'),
            'username' => env('DB_ENCRYPT_TEST_USERNAME', 'root'),
            'password' => env('DB_ENCRYPT_TEST_PASSWORD', ''),
            'charset' => $driver === 'pgsql' ? 'utf8' : 'utf8mb4',
            'prefix' => '',
            'strict' => true,
        ];
    }
}

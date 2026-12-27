<?php

namespace ElgiborSolution\Attachments\Tests;

use ElgiborSolution\Attachments\AttachmentsServiceProvider;
use ElgiborSolution\Attachments\Tests\Fixtures\User;
use ElgiborSolution\Support\SupportServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(\ElgiborSolution\Support\Config\LegacyConfig::class, 'installCommands'))->setValue(null, []);
        parent::tearDown();
    }

    protected function getPackageProviders($app): array
    {
        return [SupportServiceProvider::class, AttachmentsServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('auth.guards.api', ['driver' => 'session', 'provider' => 'users']);
        $app['config']->set('auth.providers.users.model', User::class);
        $app['config']->set('filesystems.disks.local', ['driver' => 'local', 'root' => storage_path('app/private')]);

        // Optional real-DB run: TEST_DB_DRIVER=pgsql|mysql plus DB_HOST/DB_PORT/DB_DATABASE/DB_USERNAME/DB_PASSWORD
        if ($driver = env('TEST_DB_DRIVER')) {
            $app['config']->set('database.default', $driver);
            $app['config']->set("database.connections.{$driver}", array_merge(
                (array) $app['config']->get("database.connections.{$driver}"),
                [
                    'host' => env('DB_HOST', '127.0.0.1'),
                    'port' => env('DB_PORT'),
                    'database' => env('DB_DATABASE', 'app'),
                    'username' => env('DB_USERNAME'),
                    'password' => env('DB_PASSWORD', ''),
                ],
            ));
        }
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/database/migrations');
    }

    protected function user(string $tenant = 'acme', int $id = 1): User
    {
        return User::query()->firstOrCreate(['id' => $id], ['name' => "user{$id}", 'tenant_id' => $tenant]);
    }
}

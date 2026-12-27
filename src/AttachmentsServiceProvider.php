<?php

namespace ElgiborSolution\Attachments;

use ElgiborSolution\Attachments\Scanning\ClamAvScanner;
use ElgiborSolution\Attachments\Scanning\NullScanner;
use ElgiborSolution\Attachments\Scanning\Scanner;
use ElgiborSolution\Support\Config\LegacyConfig;
use ElgiborSolution\Support\Exceptions\LegacyConfigException;
use Illuminate\Support\ServiceProvider;

class AttachmentsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/attachments.php', 'attachments');
        LegacyConfig::installCommand('attachments', 'attachments:install');

        $this->app->singleton(AttachmentManager::class);
        $this->app->bind(Scanner::class, function ($app) {
            $scanner = config('attachments.scanner');

            return match (true) {
                $scanner === null || $scanner === '' || $scanner === 'null' => new NullScanner,
                $scanner === 'clamav' => new ClamAvScanner(
                    (string) config('attachments.clamav.socket'),
                    (int) config('attachments.clamav.timeout', 30),
                    (int) config('attachments.clamav.chunk_size', 8192),
                ),
                default => $app->make((string) $scanner),
            };
        });
    }

    public function boot(): void
    {
        // Same policy as removed config: throws on HTTP, workers and route:cache; maintenance commands warn.
        if (($problem = AttachmentManager::publicDiskProblem((string) config('attachments.disk'))) !== null) {
            LegacyConfig::raise(new LegacyConfigException($problem), 'attachments');
        }

        $this->publishes([__DIR__.'/../config/attachments.php' => config_path('attachments.php')], 'attachments-config');
        $this->publishesMigrations([__DIR__.'/../database/migrations' => database_path('migrations')], 'attachments-migrations');
        if (config('attachments.migrations', true)) {
            $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        }

        $this->loadRoutesFrom(__DIR__.'/../routes/api.php');

        if ($this->app->runningInConsole()) {
            $this->commands([Console\InstallCommand::class, Console\PruneCommand::class, Console\RescanCommand::class]);
        }
    }
}

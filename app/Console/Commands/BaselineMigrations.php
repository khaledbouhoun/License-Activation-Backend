<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One-time step for databases that were built by hand (production):
 * records the migrations whose schema already exists as "ran", so that
 * `php artisan migrate` only applies what is really missing.
 *
 * It never creates, alters or drops an application table and never
 * touches application rows. Dry run unless --force is given.
 */
class BaselineMigrations extends Command
{
    protected $signature = 'licensing:baseline-migrations {--force : Write the records (default is a dry run)}';

    protected $description = 'Mark migrations whose schema already exists as ran (for hand-built databases)';

    public function handle(): int
    {
        $checks = [
            '2026_02_11_124709_create_applications_table' => fn () => Schema::hasTable('applications'),
            '2026_02_11_124711_create_clients_table' => fn () => Schema::hasTable('clients'),
            '2026_02_11_124712_create_subscriptions_table' => fn () => Schema::hasTable('subscriptions'),
            '2026_02_11_124713_create_licenses_table' => fn () => Schema::hasTable('licenses'),
            '2026_02_22_115855_update_unique_key_in_licenses_table' => fn () => $this->hasIndex('licenses', 'licenses_subscription_id_device_id_unique'),
            '2026_06_01_111600_add_note_to_subscriptions_table' => fn () => Schema::hasColumn('subscriptions', 'note'),
            '2026_12_14_000001_add_type_app_to_subscriptions_table' => fn () => Schema::hasColumn('subscriptions', 'type_app'),
        ];

        $repository = $this->laravel["migration.repository"];
        $force = (bool) $this->option('force');

        if (! $repository->repositoryExists()) {
            $this->line($force ? 'Creating the migrations table.' : 'Would create the migrations table.');
            if ($force) {
                $repository->createRepository();
            }
        }

        $alreadyRan = $repository->repositoryExists() ? $repository->getRan() : [];
        $batch = $repository->repositoryExists() ? $repository->getNextBatchNumber() : 1;

        foreach ($checks as $migration => $exists) {
            if (in_array($migration, $alreadyRan, true)) {
                $this->line("already recorded  {$migration}");
                continue;
            }

            if (! $exists()) {
                $this->line("left to migrate   {$migration}");
                continue;
            }

            $this->line(($force ? 'recorded          ' : 'would record      ').$migration);

            if ($force) {
                $repository->log($migration, $batch);
            }
        }

        if (! $force) {
            $this->warn('Dry run: nothing was written. Re-run with --force to record.');
        }

        return self::SUCCESS;
    }

    private function hasIndex(string $table, string $index): bool
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'mysql' || $driver === 'mariadb') {
            return count(DB::select("SHOW INDEX FROM `{$table}` WHERE Key_name = ?", [$index])) > 0;
        }

        if ($driver === 'sqlite') {
            return count(DB::select("SELECT name FROM sqlite_master WHERE type = 'index' AND name = ?", [$index])) > 0;
        }

        return false;
    }
}

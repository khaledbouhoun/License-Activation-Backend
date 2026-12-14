<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    private array $constraints = [
        'subscriptions_max_devices_positive' => 'max_devices >= 1',
        'subscriptions_duration_positive' => 'duration >= 1',
        'subscriptions_type_app_non_negative' => 'type_app >= 0',
    ];

    /**
     * Database-level guards matching the API validation. Every existing
     * production row already satisfies them (checked 2026-12-14). Only
     * applied on MySQL/MariaDB; SQLite (tests) relies on validation.
     */
    public function up(): void
    {
        if (! $this->supported()) {
            return;
        }

        foreach ($this->constraints as $name => $expression) {
            if (! $this->exists($name)) {
                DB::statement("ALTER TABLE `subscriptions` ADD CONSTRAINT `{$name}` CHECK ({$expression})");
            }
        }
    }

    public function down(): void
    {
        if (! $this->supported()) {
            return;
        }

        foreach (array_keys($this->constraints) as $name) {
            if ($this->exists($name)) {
                DB::statement("ALTER TABLE `subscriptions` DROP CONSTRAINT `{$name}`");
            }
        }
    }

    private function supported(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    private function exists(string $name): bool
    {
        return DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::connection()->getDatabaseName())
            ->where('TABLE_NAME', 'subscriptions')
            ->where('CONSTRAINT_NAME', $name)
            ->exists();
    }
};

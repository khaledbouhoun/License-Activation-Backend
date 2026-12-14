<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Production was built by hand (no migrations table, type_app and note
 * added manually). These tests rebuild that situation and check that the
 * baseline + migrate path keeps every row.
 */
class MigrationSafetyTest extends TestCase
{
    private function buildHandMadeProductionSchema(): void
    {
        Schema::create('applications', function (Blueprint $t) { $t->id(); $t->string('name'); $t->timestamps(); });
        Schema::create('clients', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->string('phone', 15)->nullable(); $t->string('email', 100)->nullable();
            $t->string('address')->nullable(); $t->timestamps();
        });
        Schema::create('subscriptions', function (Blueprint $t) {
            $t->id(); $t->foreignId('client_id')->constrained()->cascadeOnDelete(); $t->foreignId('application_id')->constrained()->cascadeOnDelete();
            $t->integer('type_app')->default(0); $t->string('license_key')->unique(); $t->integer('max_devices'); $t->integer('duration');
            $t->date('start_date')->nullable(); $t->date('expiry_date')->nullable(); $t->boolean('is_active')->default(true);
            $t->text('note')->nullable(); $t->timestamps();
        });
        Schema::create('licenses', function (Blueprint $t) {
            $t->id(); $t->foreignId('subscription_id')->constrained()->cascadeOnDelete(); $t->string('device_id');
            $t->string('device_model')->nullable(); $t->dateTime('last_sync_date')->nullable(); $t->date('start_date'); $t->date('expiry_date');
            $t->unique(['subscription_id', 'device_id']);
        });

        DB::table('applications')->insert(['id' => 1, 'name' => 'GestCom']);
        DB::table('clients')->insert(['id' => 1, 'name' => 'Client']);
        DB::table('subscriptions')->insert([
            'id' => 5, 'client_id' => 1, 'application_id' => 1, 'type_app' => 2, 'license_key' => 'AAAA-BBBB-CCCC-DDDD',
            'max_devices' => 3, 'duration' => 10, 'start_date' => '2026-03-04', 'expiry_date' => '2027-01-04', 'is_active' => 1, 'note' => 'kept',
        ]);
        DB::table('licenses')->insert(['subscription_id' => 5, 'device_id' => 'd1', 'start_date' => '2026-03-04', 'expiry_date' => '2027-01-04']);
    }

    public function test_plain_migrate_on_the_hand_built_schema_would_fail(): void
    {
        $this->buildHandMadeProductionSchema();

        $this->expectException(\Illuminate\Database\QueryException::class);
        Artisan::call('migrate', ['--force' => true]);
    }

    public function test_baseline_dry_run_writes_nothing(): void
    {
        $this->buildHandMadeProductionSchema();

        Artisan::call('licensing:baseline-migrations');

        $this->assertFalse(Schema::hasTable('migrations'));
    }

    public function test_baseline_then_migrate_keeps_every_row(): void
    {
        $this->buildHandMadeProductionSchema();

        $this->assertSame(0, Artisan::call('licensing:baseline-migrations', ['--force' => true]));
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true])); // idempotent

        $this->assertSame(8, DB::table("migrations")->count());
        $this->assertSame(1, DB::table('subscriptions')->count());
        $this->assertSame(1, DB::table('licenses')->count());
        $row = DB::table('subscriptions')->first();
        $this->assertSame(2, (int) $row->type_app);
        $this->assertSame('kept', $row->note);
        $this->assertSame('2027-01-04', $row->expiry_date);
    }

    public function test_fresh_database_gets_the_full_schema_from_migrations(): void
    {
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));

        $this->assertTrue(Schema::hasColumns('subscriptions', ['type_app', 'note', 'license_key', 'is_active']));
        $this->assertSame(0, Artisan::call('licensing:baseline-migrations', ['--force' => true]));
    }
}

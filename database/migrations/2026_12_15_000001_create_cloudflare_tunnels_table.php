<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Remotely managed Cloudflare tunnels created from the admin app, and
     * the public routes (hostname -> local service) each one publishes.
     * Tunnel tokens are never stored: they are fetched from Cloudflare.
     */
    public function up(): void
    {
        Schema::create('cloudflare_tunnels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->restrictOnDelete();
            $table->foreignId('application_id')->nullable()->constrained()->nullOnDelete();
            $table->string('cf_tunnel_id', 64)->unique();
            $table->string('name', 100)->unique();
            $table->string('status', 20)->default('inactive');
            $table->timestamp('status_checked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('cloudflare_tunnel_routes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cloudflare_tunnel_id')->constrained()->cascadeOnDelete();
            $table->string('zone_id', 64);
            $table->string('zone_name');
            $table->string('hostname')->unique();
            $table->string('service_url');
            $table->string('dns_record_id', 64)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cloudflare_tunnel_routes');
        Schema::dropIfExists('cloudflare_tunnels');
    }
};

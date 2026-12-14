<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Run the migrations.
     *
     * Production received this column by hand before the migration existed,
     * so it is only added where it is missing.
     */
    public function up(): void
    {
        if (Schema::hasColumn('subscriptions', 'note')) {
            return;
        }

        Schema::table('subscriptions', function (Blueprint $table) {
            $table->text('note')->nullable()->after('is_active');
        });
    }

    /**
     * Reverse the migrations.
     *
     * Intentionally does nothing: dropping the column would destroy the notes
     * kept on production subscriptions.
     */
    public function down(): void
    {
        //
    }
};

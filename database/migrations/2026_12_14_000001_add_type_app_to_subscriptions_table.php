<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Run the migrations.
     *
     * type_app (0 = None, 1 = General, 2 = Conception) was added to the
     * production database by hand. Same definition as production; only
     * added where it is missing.
     */
    public function up(): void
    {
        if (Schema::hasColumn('subscriptions', 'type_app')) {
            return;
        }

        Schema::table('subscriptions', function (Blueprint $table) {
            $table->integer('type_app')->default(0)->after('application_id');
        });
    }

    /**
     * Reverse the migrations.
     *
     * Intentionally does nothing: dropping the column would destroy the
     * application type of every production subscription.
     */
    public function down(): void
    {
        //
    }
};

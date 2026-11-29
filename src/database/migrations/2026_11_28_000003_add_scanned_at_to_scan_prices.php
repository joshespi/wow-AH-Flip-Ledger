<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The scan's own time inside its hour, so an older upload cannot replace a newer scan of the
     * same hour (like gold_days.at). Older rows get the start of their hour, so any real scan of
     * that hour replaces them.
     */
    public function up(): void
    {
        Schema::table('scan_prices', function (Blueprint $table) {
            $table->dateTime('scanned_at')->nullable()->after('taken_at');
        });

        DB::table('scan_prices')->update(['scanned_at' => DB::raw('taken_at')]);

        Schema::table('scan_prices', function (Blueprint $table) {
            $table->dateTime('scanned_at')->nullable(false)->change();
        });
    }

    public function down(): void
    {
        Schema::table('scan_prices', fn (Blueprint $table) => $table->dropColumn('scanned_at'));
    }
};

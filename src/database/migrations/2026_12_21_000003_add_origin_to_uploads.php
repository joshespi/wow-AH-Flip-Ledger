<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `origin` = what kind of file the upload was ('tsm' | 'addon'; TsmData::ORIGIN_*). Old rows
     * are told apart the way the feed used to: addon uploads carry `covered_by_tsm` in their
     * counts. Failed uploads and rows without counts stay null (nothing was stored from them).
     */
    public function up(): void
    {
        Schema::table('uploads', function (Blueprint $table) {
            $table->string('origin', 8)->nullable()->after('source');
        });

        // In PHP: JSON functions differ between SQLite and MariaDB.
        DB::table('uploads')->where('status', 'ok')->whereNotNull('counts')->orderBy('id')
            ->select('id', 'counts')->chunkById(500, function ($rows) {
                $ids = ['addon' => [], 'tsm' => []];

                foreach ($rows as $r) {
                    $counts = json_decode((string) $r->counts, true);

                    if (is_array($counts)) {
                        $ids[array_key_exists('covered_by_tsm', $counts) ? 'addon' : 'tsm'][] = $r->id;
                    }
                }

                foreach ($ids as $origin => $list) {
                    if ($list !== []) {
                        DB::table('uploads')->whereIn('id', $list)->update(['origin' => $origin]);
                    }
                }
            });
    }

    public function down(): void
    {
        Schema::table('uploads', function (Blueprint $table) {
            $table->dropColumn('origin');
        });
    }
};

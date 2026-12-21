<?php

use App\Support\ItemName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Uploads no longer write items.name, but older upload-written ('tsm') names are still in the
     * shared catalog. Null them so prices:names refetches Blizzard's. One-way: the old names are
     * not kept, and down() does nothing.
     */
    public function up(): void
    {
        DB::table('items')
            ->where('name_source', '!=', ItemName::SOURCE_BLIZZARD)
            ->where(fn ($q) => $q->whereNotNull('name')->orWhere('name_source', '!=', ItemName::SOURCE_NONE))
            ->update(['name' => null, 'name_source' => ItemName::SOURCE_NONE]);
    }

    public function down(): void
    {
        // The nulled names cannot be restored.
    }
};

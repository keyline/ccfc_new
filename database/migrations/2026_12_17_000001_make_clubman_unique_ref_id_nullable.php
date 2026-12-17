<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up()
    {
        // Repair installations where this column was manually created as NOT NULL.
        // No reference exists until Clubman accepts a posting.
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE payu_transactions MODIFY clubman_unique_ref_id TEXT NULL');
        }
    }

    public function down()
    {
        // Keep legitimate NULL values; the original schema also requires nullable references.
    }
};

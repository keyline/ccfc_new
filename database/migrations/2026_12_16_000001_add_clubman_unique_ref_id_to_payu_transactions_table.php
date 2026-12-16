<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::table('payu_transactions', function (Blueprint $table) {
            $table->text('clubman_unique_ref_id')->nullable();
        });
    }

    public function down()
    {
        Schema::table('payu_transactions', function (Blueprint $table) {
            $table->dropColumn('clubman_unique_ref_id');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddPaidAtToPayuTransactionsTable extends Migration
{
    public function up()
    {
        Schema::table('payu_transactions', function (Blueprint $table) {
            $table->dateTime('paid_at')->nullable()->index();
        });
    }

    public function down()
    {
        Schema::table('payu_transactions', function (Blueprint $table) {
            $table->dropColumn('paid_at');
        });
    }
}

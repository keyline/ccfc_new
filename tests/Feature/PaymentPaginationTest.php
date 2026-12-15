<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\PaymentsController;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PaymentPaginationTest extends TestCase
{
    public function test_combined_filters_use_displayed_payment_date_and_persist_on_next_page(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Gate::shouldReceive('denies')->with('payment_access')->twice()->andReturn(false);
        Schema::create('users', function (Blueprint $table) {
            $table->id(); $table->string('name'); $table->string('user_code'); $table->softDeletes();
        });
        Schema::create('payu_transactions', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('paid_for_id'); $table->string('paid_for_type');
            $table->string('destination'); $table->string('status'); $table->dateTime('paid_at')->nullable();
            $table->dateTime('updated_at'); $table->softDeletes();
        });
        DB::table('users')->insert(['id' => 1, 'name' => 'Member', 'user_code' => 'M1']);
        $row = ['paid_for_id' => 1, 'paid_for_type' => User::class,
            'destination' => 'https://example.test/member/payment/hdfcsmartpaycallback', 'status' => 'successful',
            'paid_at' => '2026-12-10 23:59:59', 'updated_at' => '2026-12-15 12:00:00'];
        for ($id = 1; $id <= 25; $id++) {
            DB::table('payu_transactions')->insert($row);
        }
        // Existing unrecovered payments use updated_at, just like the table does.
        DB::table('payu_transactions')->insert(array_merge($row, ['paid_at' => null, 'updated_at' => '2026-12-10 00:00:00']));
        foreach ([['status' => 'pending'], ['destination' => 'https://example.test/member/payment/status'],
            ['paid_at' => '2026-12-11 00:00:00'], ['paid_at' => '2026-12-09 23:59:59', 'updated_at' => '2026-12-10 12:00:00']] as $extra) {
            DB::table('payu_transactions')->insert(array_merge($row, $extra));
        }
        $filters = ['gateway' => 'hdfcsmartpaycallback', 'status' => 'successful', 'date_from' => '2026-12-10', 'date_to' => '2026-12-10'];
        $this->app['request']->query->replace($filters);
        $controller = new PaymentsController();
        $payments = $controller->index()->getData()['payments'];
        $this->assertSame(26, $payments->total());
        $this->assertCount(25, $payments);
        parse_str(parse_url($payments->nextPageUrl(), PHP_URL_QUERY), $nextQuery);
        foreach ($filters as $key => $value) {
            $this->assertSame($value, $nextQuery[$key]);
        }
        $this->app['request']->query->set('page', 2);
        $this->assertCount(1, $controller->index()->getData()['payments']);
    }

    public function test_reversed_date_range_is_rejected(): void
    {
        Gate::shouldReceive('denies')->with('payment_access')->once()->andReturn(false);
        $this->app['request']->query->replace(['date_from' => '2026-12-11', 'date_to' => '2026-12-10']);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        (new PaymentsController())->index();
    }

    public function test_out_of_range_page_redirects_to_first_page_with_filters(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Gate::shouldReceive('denies')->with('payment_access')->once()->andReturn(false);
        Schema::create('users', function (Blueprint $table) {
            $table->id(); $table->string('name'); $table->string('user_code'); $table->softDeletes();
        });
        Schema::create('payu_transactions', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('paid_for_id'); $table->string('paid_for_type');
            $table->string('status'); $table->softDeletes();
        });
        DB::table('users')->insert(['id' => 1, 'name' => 'Member', 'user_code' => 'M1']);
        for ($id = 1; $id <= 17; $id++) {
            DB::table('payu_transactions')->insert(['id' => $id, 'paid_for_id' => 1,
                'paid_for_type' => User::class, 'status' => 'successful']);
        }
        $this->app['request']->query->replace(['page' => 2]);
        $response = (new PaymentsController())->index();
        $this->assertSame(route('admin.payments.index', ['status' => 'successful']), $response->getTargetUrl());
    }

    public function test_payments_are_paginated_newest_first_with_member_details(): void
    {
        // Explicitly choosing All statuses must still show every payment.
        $this->app['request']->query->set('status', '');
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Gate::shouldReceive('denies')->with('payment_access')->twice()->andReturn(false);

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('user_code');
            $table->softDeletes();
        });
        Schema::create('payu_transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('paid_for_id');
            $table->string('paid_for_type');
            $table->softDeletes();
        });
        DB::table('users')->insert(['id' => 1, 'name' => 'Member', 'user_code' => 'M1']);
        for ($id = 1; $id <= 26; $id++) {
            DB::table('payu_transactions')->insert([
                'id' => $id, 'paid_for_id' => 1, 'paid_for_type' => User::class,
            ]);
        }
        DB::table('payu_transactions')->insert([
            'id' => 27, 'paid_for_id' => 999, 'paid_for_type' => User::class,
        ]);

        $controller = new PaymentsController();
        $payments = $controller->index()->getData()['payments'];
        $this->assertSame(26, $payments->total());
        $this->assertCount(25, $payments);
        $this->assertSame(26, $payments->first()->id);
        $this->assertSame(2, $payments->last()->id);
        $this->assertSame('Member', $payments->first()->member_name);
        $this->assertSame('M1', $payments->first()->member_code);

        $this->app['request']->query->set('page', 2);
        $nextPage = $controller->index()->getData()['payments'];
        $this->assertCount(1, $nextPage);
        $this->assertSame(1, $nextPage->first()->id);
    }
}

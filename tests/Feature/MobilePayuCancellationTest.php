<?php

namespace Tests\Feature;

use App\Libraries\JWT;
use App\Models\User;
use App\Services\ClubmanPaymentPosting;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
use Tzsk\Payu\Checksum;

class MobilePayuCancellationTest extends TestCase
{
    private $headers;
    private $payload = ['id' => 'order_1', 'status' => 'failed', 'reason' => 'checkout_closed'];

    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Support\Facades\Log::shouldReceive('error')->zeroOrMoreTimes();
        $this->app['url']->forceRootUrl('http://localhost');
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('status');
            $table->string('user_code');
            $table->softDeletes();
        });
        Schema::create('user_devices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->text('app_access_token');
        });
        Schema::create('payment_details', function (Blueprint $table) {
            $table->id();
            $table->string('payu_txnid');
            $table->string('membership_no');
            $table->string('pg_name');
            $table->string('source');
            $table->decimal('amount', 10, 2);
            $table->string('status')->nullable();
            $table->string('decision')->nullable();
        });
        require_once database_path('migrations/2022_03_21_092518_create_payu_transactions_table.php');
        (new \CreatePayuTransactionsTable())->up();
        Schema::table('payu_transactions', function (Blueprint $table) {
            $table->string('payment_source')->nullable();
            $table->string('clubman_status')->nullable();
            $table->string('clubman_unique_ref_id')->nullable();
            $table->timestamp('clubman_checked_at')->nullable();
        });
        DB::table('users')->insert(['id' => 1, 'status' => 'ACTIVE', 'user_code' => 'M1']);
        DB::table('payment_details')->insert([
            'payu_txnid' => 'order_1', 'membership_no' => 'M1', 'pg_name' => 'payu', 'source' => 'mobile', 'amount' => 50,
        ]);
        $token = JWT::encode(['id' => 1, 'email' => 'test@example.com', 'phone' => '123', 'exp' => time() + 600], '1234567890qwertyuiopmnbvcxzasdfghjkl');
        DB::table('user_devices')->insert(['user_id' => 1, 'app_access_token' => $token]);
        $this->headers = ['key' => 'facb6e0a6fcbe200dca2fb60dec75be7', 'authorization' => $token];
    }

    public function test_cancellation_saves_actual_amount_for_admin_and_is_repeatable(): void
    {
        $this->mock(ClubmanPaymentPosting::class)->shouldNotReceive('postAndRecord');
        $this->payload['reason'] = 'Checkout closed by member';
        foreach ([1, 2] as $attempt) {
            $this->postJson('/api/v2/member/payucancel', $this->payload + ['amount' => 0], $this->headers)
                ->assertOk()->assertJsonPath('data.payment_status', 'failed');
            $this->assertSame(1, DB::table('payu_transactions')->count());
            $payment = \Tzsk\Payu\Models\PayuTransaction::first();
            $this->assertSame('failed', $payment->status);
            $this->assertSame('50.00', number_format($payment->response('amount'), 2, '.', ''));
            $this->assertSame('mobile_app', $payment->payment_source);
            $this->assertSame($this->payload['reason'], $payment->response('comment'));
            $this->assertSame($this->payload['reason'], $payment->response('cancellation_reason'));
        }
    }

    public function test_another_members_or_unknown_attempt_cannot_be_cancelled(): void
    {
        DB::table('payment_details')->update(['membership_no' => 'M2']);
        $this->postJson('/api/v2/member/payucancel', $this->payload, $this->headers)->assertNotFound();
        DB::table('payment_details')->delete();
        $this->postJson('/api/v2/member/payucancel', $this->payload, $this->headers)->assertNotFound();
        $this->assertSame(0, DB::table('payu_transactions')->count());
    }

    public function test_invalid_token_and_invalid_reason_are_rejected(): void
    {
        $this->postJson('/api/v2/member/payucancel', $this->payload)->assertUnauthorized();
        $headers = $this->headers;
        $headers['authorization'] = 'invalid';
        $this->postJson('/api/v2/member/payucancel', $this->payload, $headers)->assertUnauthorized();
        foreach (['', ['invalid'], str_repeat('a', 501)] as $reason) {
            $this->postJson('/api/v2/member/payucancel', array_replace($this->payload, ['reason' => $reason]), $this->headers)->assertStatus(422);
        }
        $this->assertSame(0, DB::table('payu_transactions')->count());
    }

    public function test_completed_webview_payment_cannot_be_cancelled(): void
    {
        DB::table('payment_details')->update(['status' => 'success', 'decision' => 'success']);
        $this->postJson('/api/v2/member/payucancel', $this->payload, $this->headers)
            ->assertOk()->assertJsonPath('data.payment_status', 'successful');
        $this->assertSame(0, DB::table('payu_transactions')->count());
    }

    public function test_signed_success_can_replace_cancellation_and_later_cancel_cannot_overwrite_it(): void
    {
        $this->postJson('/api/v2/member/payucancel', $this->payload, $this->headers)->assertOk();
        $gateway = config('payu.gateways.money');
        $response = ['id' => 32089116249, 'key' => $gateway->key, 'txnid' => 'order_1', 'amount' => '50.00',
            'status' => 'success', 'productinfo' => 'Dues', 'firstname' => 'Member', 'email' => 'test@example.com'];
        $response['hash'] = Checksum::with($gateway->salt())->generate($response, true);
        $this->mock(ClubmanPaymentPosting::class)->shouldReceive('confirmPayu')->once()
            ->with('M1', '32089116249', 50.0)
            ->andReturn('CLUB1');
        $this->postJson('/api/v2/member/payuresponse', [
            'amount' => '50.00', 'id' => 32089116249, 'status' => 'success', 'hash' => $response['hash'], 'payuResponse' => $response,
        ], $this->headers)->assertOk();
        $before = DB::table('payu_transactions')->first();
        $this->assertSame('successful', $before->status);
        $this->postJson('/api/v2/member/payucancel', $this->payload, $this->headers)
            ->assertOk()->assertJsonPath('data.payment_status', 'successful');
        $this->assertEquals($before, DB::table('payu_transactions')->first());
    }
}

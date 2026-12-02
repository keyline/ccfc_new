<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V2\Member\ApiController;
use App\Http\Controllers\Admin\PaymentsController;
use App\Libraries\JWT;
use App\Models\User;
use App\Services\ClubmanPaymentPosting;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MobileRazorpayAmountTest extends TestCase
{
    /** @dataProvider attempts */
    public function test_attempt_amount_and_status_are_saved_for_admin($status, $amount, $expectedStatus, $callback = null): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'services.razorpay.key' => 'test_key', 'services.razorpay.secret' => 'test_secret']);
        DB::purge('sqlite');
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('user_code');
            $table->string('status');
            $table->softDeletes();
        });
        Schema::create('user_devices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->text('app_access_token');
        });
        require_once database_path('migrations/2022_03_21_092518_create_payu_transactions_table.php');
        (new \CreatePayuTransactionsTable())->up();
        Schema::table('payu_transactions', function (Blueprint $table) {
            $table->string('payment_source')->nullable();
        });
        DB::table('users')->insert(['id' => 1, 'name' => 'Member', 'user_code' => 'M1', 'status' => 'ACTIVE']);
        $token = JWT::encode(['id' => 1, 'email' => 'test@example.com', 'phone' => '123', 'exp' => time() + 600], '1234567890qwertyuiopmnbvcxzasdfghjkl');
        DB::table('user_devices')->insert(['user_id' => 1, 'app_access_token' => $token]);
        $this->mock(ClubmanPaymentPosting::class)->shouldNotReceive('postAndRecord');
        $controller = new class extends ApiController {
            public function response_to_json($success = true, $message = 'success', $data = null, $extraField = null, $extraData = null)
            {
                return response()->json(['status' => $success, 'message' => $message, 'data' => $data]);
            }
        };
        $request = Request::create('/api/v2/member/razorpayResponse', 'POST', [], [], [], [
            'HTTP_KEY' => 'facb6e0a6fcbe200dca2fb60dec75be7', 'HTTP_AUTHORIZATION' => $token,
        ], json_encode(['amount' => $amount, 'status' => $status, 'data' => $callback ?? ['error' => ['description' => 'Attempt incomplete']]]));
        $result = $controller->razorpayResponse($request)->getData(true);
        if ($expectedStatus === null) {
            $this->assertFalse($result['status']);
            $this->assertSame(0, DB::table('payu_transactions')->count());
            return;
        }
        $this->assertTrue($result['status']);
        Gate::shouldReceive('denies')->with('payment_access')->once()->andReturn(false);
        $payment = (new PaymentsController())->index()->getData()['payments']->first();
        $this->assertSame($expectedStatus, $payment->status);
        $this->assertSame(12345, $payment->response('amount'));
        $this->assertSame('123.45', number_format($payment->response('amount') / 100, 2, '.', ''));
        $this->assertSame('Attempt incomplete', $payment->response('error.description'));
        $this->assertSame(User::class, $payment->paid_for_type);
    }

    public static function attempts(): array
    {
        return [
            ['failed', '123.45', 'failed'],
            ['failure', 123.45, 'failed'],
            ['pending', '123.45', 'pending'],
            ['created', 123.45, 'pending'],
            ['authorized', 123.45, 'pending'],
            ['pending', 0, null],
            ['failed', -1, null],
            ['pending', 'invalid', null],
            ['success', '123.45', null, ['razorpay_payment_id' => 'pay_fake', 'razorpay_order_id' => 'order_fake', 'razorpay_signature' => str_repeat('0', 64)]],
        ];
    }
}

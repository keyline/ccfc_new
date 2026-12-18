<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V2\Member\ApiController;
use App\Libraries\JWT;
use App\Services\ClubmanPaymentPosting;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
use Tzsk\Payu\Checksum;

class MobilePayuResponseTest extends TestCase
{
    /** @dataProvider paymentCases */
    public function test_callback_saves_and_retries_without_downgrading_success($existingStatus, $clubmanStatus, $fails, $tampered, $referenceId = 'order_1', $legacy = false, $sdkWrapped = false): void
    {
        \Illuminate\Support\Facades\Log::shouldReceive('error')->zeroOrMoreTimes();
        \Illuminate\Support\Facades\Log::shouldReceive('warning')->zeroOrMoreTimes();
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
        require_once database_path('migrations/2022_03_21_092518_create_payu_transactions_table.php');
        (new \CreatePayuTransactionsTable())->up();
        Schema::table('payu_transactions', function (Blueprint $table) {
            $table->string('payment_source')->nullable();
            $table->string('clubman_status')->nullable();
            $table->string('clubman_unique_ref_id')->nullable();
            $table->timestamp('clubman_checked_at')->nullable();
        });
        DB::table('users')->insert(['id' => 1, 'status' => 'ACTIVE', 'user_code' => 'M1']);
        $token = JWT::encode(['id' => 1, 'email' => 'test@example.com', 'phone' => '123', 'exp' => time() + 600], '1234567890qwertyuiopmnbvcxzasdfghjkl');
        DB::table('user_devices')->insert(['user_id' => 1, 'app_access_token' => $token]);
        $gateway = config('payu.gateways.money');
        $payload = ['key' => $gateway->key, 'txnid' => 'order_1', 'amount' => '123.45', 'status' => 'success', 'mihpayid' => 'payu_1', 'productinfo' => 'Dues', 'firstname' => 'Member', 'email' => 'test@example.com'];
        $gatewayReference = 'payu_1';
        if (is_int($referenceId) || ctype_digit($referenceId)) {
            unset($payload['mihpayid']);
            $payload['id'] = (int) $referenceId;
            $gatewayReference = (string) $referenceId;
        }
        $storedTransactionId = $legacy ? (string) $referenceId : 'order_1';
        $rejected = $tampered || $referenceId === 'wrong';
        $payload['hash'] = Checksum::with($gateway->salt())->generate($payload, true);
        if ($existingStatus) {
            DB::table('payu_transactions')->insert([
                'paid_for_id' => 1, 'paid_for_type' => \App\Models\User::class,
                'transaction_id' => $storedTransactionId, 'gateway' => 'PayU', 'body' => '', 'destination' => 'status',
                'hash' => $payload['hash'], 'response' => json_encode($payload), 'status' => $existingStatus,
                'clubman_status' => $clubmanStatus,
                'clubman_unique_ref_id' => $clubmanStatus === 'success' ? 'CLUB1' : null,
            ]);
        }
        $posting = $this->mock(ClubmanPaymentPosting::class);
        if (!$rejected && $clubmanStatus !== 'success') {
            $expectation = $posting->shouldReceive('confirmPayu')->once()->with('M1', $gatewayReference, 123.45);
            if ($fails) {
                $expectation->andThrow(new \RuntimeException('Clubman unavailable'));
            } else {
                $expectation->andReturnUsing(function () use ($existingStatus) {
                    $this->assertSame($existingStatus, DB::table('payu_transactions')->value('status'));
                    return 'CLUB1';
                });
            }
        } else {
            $posting->shouldNotReceive('confirmPayu');
        }
        if ($tampered) {
            $payload['amount'] = '1.00';
        }
        $requestData = [
            'amount' => $payload['amount'], 'hash' => $payload['hash'], 'id' => $referenceId, 'status' => 'success', 'payuResponse' => $payload,
        ];
        if ($sdkWrapped) {
            $requestData = ['status' => 'success', 'payuResponse' => ['result' => $payload, 'status' => 'success']];
        }
        $request = Request::create('/api/v2/member/payuresponse', 'POST', [], [], [], ['HTTP_KEY' => 'facb6e0a6fcbe200dca2fb60dec75be7', 'HTTP_AUTHORIZATION' => $token], json_encode($requestData));
        $result = (new ApiController())->payuResponse($request);
        $this->assertSame($rejected ? 422 : ($fails ? 503 : 200), $result->getStatusCode());
        if ($fails) {
            $this->assertSame(0, DB::table('payu_transactions')->count());
            return;
        }
        if (!$rejected) {
            $this->assertSame(1, DB::table('payu_transactions')->count());
            $this->assertSame($storedTransactionId, DB::table('payu_transactions')->value('transaction_id'));
            $this->assertSame('successful', DB::table('payu_transactions')->value('status'));
            $this->assertSame('CLUB1', DB::table('payu_transactions')->value('clubman_unique_ref_id'));
            $this->assertSame($fails, $result->getData(true)['data']['clubman_posting_failed']);
        } else {
            $this->assertSame(0, DB::table('payu_transactions')->count());
            $error = $result->getData(true)['errors']['payuResponse'][0];
            $this->assertSame($tampered ? 'PayU hash mismatch. Check the server merchant salt and unchanged response fields.' : 'Request ID does not match the PayU transaction or payment reference.', $error);
        }
    }

    public static function paymentCases(): array
    {
        return [
            'new payment' => [null, null, false, false],
            'wrapped UPI SDK response' => [null, null, false, false, 'order_1', false, true],
            'tampered wrapped SDK response' => [null, null, false, true, 'order_1', false, true],
            'pending payment' => ['pending', null, false, false],
            'failed payment' => ['failed', null, false, false],
            'Clubman retry' => ['successful', 'failure', false, false],
            'already posted' => ['successful', 'success', false, false],
            'Clubman unavailable' => [null, null, true, false],
            'tampered amount' => [null, null, false, true],
            'numeric SDK payment reference' => [null, null, false, false, 32087506724],
            'string SDK payment reference' => [null, null, false, false, '32087506724'],
            'legacy SDK payment record' => ['successful', 'success', false, false, 32087506724, true],
            'unrelated transaction reference' => [null, null, false, false, 'wrong'],
        ];
    }
}

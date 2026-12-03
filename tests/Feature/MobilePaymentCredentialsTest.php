<?php

namespace Tests\Feature;

use App\Libraries\JWT;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
use Tzsk\Payu\Gateway\PayuMoney;

class MobilePaymentCredentialsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'http://localhost']);
        app('url')->forceRootUrl('http://localhost');
    }

    public function test_credentials_require_authentication(): void
    {
        $this->getJson(route('api.v2.member.paymentcredentials'))->assertStatus(401);
        $this->postJson('/api/v2/member/paymenthash', [])->assertStatus(401);
        $this->postJson('/api/v2/member/razorpayorder', [])->assertStatus(401);
    }

    public function test_returns_public_keys_only_and_handles_missing_configuration(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('user_code');
            $table->string('status');
            $table->softDeletes();
        });
        DB::table('users')->insert(['id' => 1, 'name' => 'Member', 'user_code' => 'B47CEO', 'status' => 'ACTIVE']);
        Schema::create('payment_details', function (Blueprint $table) {
            $table->id();
            $table->string('payu_txnid');
            $table->string('membership_no');
            $table->string('pg_name');
            $table->decimal('amount', 12, 2);
        });
        DB::table('payment_details')->insert(['payu_txnid' => 'owned_txn', 'membership_no' => 'B47CEO', 'pg_name' => 'payu', 'amount' => '12.34']);
        Schema::create('user_devices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->text('app_access_token');
        });
        $token = JWT::encode(['id' => 1, 'email' => 'member@example.com', 'phone' => '123', 'exp' => time() + 600], '1234567890qwertyuiopmnbvcxzasdfghjkl');
        DB::table('user_devices')->insert(['user_id' => 1, 'app_access_token' => $token]);
        config([
            'services.razorpay.key' => 'rzp_test_public',
            'services.razorpay.secret' => 'private_razorpay_secret',
            'payu.default' => 'money',
            'payu.gateways.money' => new PayuMoney(['key' => 'public_payu_key', 'salt' => 'private_payu_salt', 'mode' => 'test']),
        ]);
        $headers = ['key' => 'facb6e0a6fcbe200dca2fb60dec75be7', 'authorization' => $token];
        $response = $this->getJson(route('api.v2.member.paymentcredentials'), $headers);
        $response->assertOk()->assertExactJson([
            'status' => true, 'message' => 'Payment keys available.',
            'data' => ['razorpay' => ['key_id' => 'rzp_test_public'], 'payu' => ['key' => 'public_payu_key', 'mode' => 'test', 'enabled' => true]],
        ]);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->postJson('/api/v2/member/paymenthash', ['hashName' => 'vas_for_mobile_sdk', 'hashString' => 'public_payu_key|vas_for_mobile_sdk|default|'], $headers)
            ->assertOk()->assertJsonPath('data.vas_for_mobile_sdk', hash('sha512', 'public_payu_key|vas_for_mobile_sdk|default|private_payu_salt'));
        foreach (['get_checkout_details', 'get_sdk_configuration', 'get_all_offer_details'] as $command) {
            $hashString = 'public_payu_key|' . $command . '|{"requestId":"checkout-test","transactionDetails":{"amount":12.34}}|';
            $this->postJson('/api/v2/member/paymenthash', ['hashName' => $command, 'hashString' => $hashString], $headers)
                ->assertOk()->assertExactJson(['status' => true, 'data' => [$command => hash('sha512', $hashString . 'private_payu_salt')]]);
            $this->postJson('/api/v2/member/paymenthash', ['hashName' => $command, 'hashString' => str_replace('public_payu_key|', 'wrong_key|', $hashString)], $headers)
                ->assertStatus(422);
            $this->postJson('/api/v2/member/paymenthash', ['hashName' => $command, 'hashString' => 'public_payu_key|cancel_refund_transaction|anything|'], $headers)
                ->assertStatus(422);
        }
        $this->postJson('/api/v2/member/paymenthash', ['hashName' => 'payment_hash', 'hashString' => 'wrong_key|'], $headers)->assertStatus(422);
        $this->postJson('/api/v2/member/paymenthash', ['hashName' => 'refund', 'hashString' => 'public_payu_key|cancel_refund_transaction|anything|'], $headers)->assertStatus(422);
        $this->postJson('/api/v2/member/paymenthash', ['hashName' => 'cards', 'hashString' => 'public_payu_key|get_user_cards|public_payu_key:OTHER|'], $headers)->assertStatus(422);
        $sdkOfferString = '{"amount":2}|Thu, 03 Dec 2026 05:49:29 GMT|';
        $offerResponse = $this->postJson('/api/v2/member/paymenthash', ['hashName' => 'get_all_offer_details', 'hashString' => $sdkOfferString], $headers);
        $offerResponse->assertOk()->assertExactJson(['status' => true, 'data' => [
            'get_all_offer_details' => hash('sha512', $sdkOfferString . 'private_payu_salt'),
        ]]);
        $this->assertStringContainsString('no-store', $offerResponse->headers->get('Cache-Control'));
        foreach ([
            '{"amount":0}|Thu, 03 Dec 2026 05:49:29 GMT|',
            '{"amount":-2}|Thu, 03 Dec 2026 05:49:29 GMT|',
            '{"amount":10000001}|Thu, 03 Dec 2026 05:49:29 GMT|',
            '{"amount":2,"command":"refund"}|Thu, 03 Dec 2026 05:49:29 GMT|',
            '{"amount":2}|invalid-date|',
            '{"amount":2}',
        ] as $invalidOfferString) {
            $this->postJson('/api/v2/member/paymenthash', ['hashName' => 'get_all_offer_details', 'hashString' => $invalidOfferString], $headers)->assertStatus(422);
        }
        $this->postJson('/api/v2/member/paymenthash', ['hashName' => 'payment_hash', 'hashString' => $sdkOfferString], $headers)->assertStatus(422);
        $this->postJson('/api/v2/member/paymenthash', ['hashName' => 'refund', 'hashString' => $sdkOfferString], $headers)->assertStatus(422);
        $paymentString = 'public_payu_key|owned_txn|12.34|B47CEO|Member|member@example.com|B47CEO||||||||||';
        $offerString = 'public_payu_key|get_all_offer_details|12.34|public_payu_key:B47CEO|default|default|';
        $this->postJson('/api/v2/member/paymenthash', ['hashName' => 'get_all_offer_details', 'hashString' => $offerString], $headers)
            ->assertOk()->assertExactJson(['status' => true, 'data' => ['get_all_offer_details' => hash('sha512', $offerString . 'private_payu_salt')]]);
        $this->postJson('/api/v2/member/paymenthash', ['hashName' => 'payment_hash', 'hashString' => $offerString], $headers)->assertStatus(422);
        $this->postJson('/api/v2/member/paymenthash', ['hashName' => 'payment_hash', 'hashString' => $paymentString, 'postSalt' => 'extra'], $headers)
            ->assertOk()->assertJsonPath('data.payment_hash', hash('sha512', $paymentString . 'private_payu_saltextra'));
        $this->postJson('/api/v2/member/paymenthash', ['hashName' => 'payment_hash', 'hashString' => str_replace('12.34', '1.00', $paymentString)], $headers)->assertStatus(422);
        $this->postJson('/api/v2/member/paymenthash', ['hashName' => 'another_hash', 'hashString' => str_replace('owned_txn', 'other_txn', $paymentString)], $headers)->assertStatus(422);
        $gateway = config('payu.gateways.money');
        config(['payu.gateways.money' => new PayuMoney(['key' => 'gtKFFx', 'salt' => 'private_payu_salt', 'mode' => 'test'])]);
        $quickPayString = '{"amount":1.25,"userToken":"","phone":"","requestId":"69b90e672bb06a0db9a71796196459914","requestType":"quickpay","deviceId":"af74b4cd-d100-4df9-9e32-bc51a075fe7c","userCredential":"gtKFFx:B47CEO"}|Wed, 02 Dec 2026 07:27:39 GMT|';
        $quickPay = $this->postJson('/api/v2/member/paymenthash', ['hashName' => 'quickPayEvent', 'hashString' => $quickPayString], $headers);
        $quickPay->assertOk()->assertExactJson(['status' => true, 'data' => ['quickPayEvent' => hash('sha512', $quickPayString . 'private_payu_salt')]]);
        $this->assertStringContainsString('no-store', $quickPay->headers->get('Cache-Control'));
        foreach ([
            str_replace('B47CEO', 'OTHER', $quickPayString),
            str_replace('gtKFFx', 'wrong_key', $quickPayString),
            str_replace('1.25', '-1', $quickPayString),
            str_replace('quickpay', 'refund', $quickPayString),
            'not-json|Wed, 02 Dec 2026 07:27:39 GMT|',
            '{"amount":1.25}',
        ] as $invalidString) {
            $this->postJson('/api/v2/member/paymenthash', ['hashName' => 'quickPayEvent', 'hashString' => $invalidString], $headers)->assertStatus(422);
        }
        config(['payu.gateways.money' => $gateway]);
        \Illuminate\Support\Facades\Http::fake([
            'api.razorpay.com/v1/orders' => \Illuminate\Support\Facades\Http::response(['id' => 'order_123', 'amount' => 12345, 'currency' => 'INR']),
        ]);
        $this->postJson('/api/v2/member/razorpayorder', ['amount' => '123.45'], $headers)
            ->assertOk()->assertExactJson(['status' => true, 'data' => ['id' => 'order_123', 'amount' => 12345, 'currency' => 'INR', 'key_id' => 'rzp_test_public']]);
        \Illuminate\Support\Facades\Http::assertSent(fn ($request) => $request['amount'] === 12345 && $request['notes']['user_id'] === 'B47CEO');
        $this->postJson('/api/v2/member/razorpayorder', ['amount' => '-1'], $headers)->assertStatus(422);
        $this->postJson('/api/v2/member/razorpayorder', ['amount' => '1.001'], $headers)->assertStatus(422);
        DB::table('users')->where('id', 1)->update(['user_code' => 'OTHER']);
        $this->getJson(route('api.v2.member.paymentcredentials'), $headers)->assertJsonPath('data.payu.enabled', true);
        $this->postJson('/api/v2/member/paymenthash', ['hashName' => 'vas_for_mobile_sdk', 'hashString' => 'public_payu_key|vas_for_mobile_sdk|default|'], $headers)->assertOk();
        $this->postJson('/api/v2/member/paymenthash', ['hashName' => 'payment_hash', 'hashString' => $paymentString], $headers)->assertStatus(422);
        config(['services.razorpay.key' => null]);
        $this->getJson(route('api.v2.member.paymentcredentials'), $headers)->assertStatus(503);
    }
}

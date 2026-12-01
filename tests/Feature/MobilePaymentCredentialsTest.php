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
    }

    public function test_returns_public_keys_only_and_handles_missing_configuration(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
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
            'data' => ['razorpay' => ['key_id' => 'rzp_test_public'], 'payu' => ['key' => 'public_payu_key', 'mode' => 'test']],
        ]);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        config(['services.razorpay.key' => null]);
        $this->getJson(route('api.v2.member.paymentcredentials'), $headers)->assertStatus(503);
    }
}

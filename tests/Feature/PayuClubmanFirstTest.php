<?php

namespace Tests\Feature;

use App\Services\ClubmanPaymentPosting;
use App\Services\PayuSuccessResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;
use Tzsk\Payu\Checksum;
use Tzsk\Payu\Models\PayuTransaction;

class PayuClubmanFirstTest extends TestCase
{
    /** @dataProvider outcomes */
    public function test_web_success_is_saved_only_after_clubman_confirmation($fails, $invalid): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        DB::statement('CREATE TABLE users (id INTEGER PRIMARY KEY, user_code TEXT, deleted_at TEXT)');
        DB::statement('CREATE TABLE payu_transactions (id INTEGER PRIMARY KEY, transaction_id TEXT UNIQUE, paid_for_id INTEGER, gateway TEXT, body TEXT, response TEXT, status TEXT, clubman_status TEXT, clubman_unique_ref_id TEXT, clubman_checked_at TEXT, created_at TEXT, updated_at TEXT, deleted_at TEXT)');
        DB::table('users')->insert(['id' => 1, 'user_code' => 'M1']);
        Event::fake();
        Log::shouldReceive('error')->zeroOrMoreTimes();
        $transaction = new PayuTransaction();
        $gateway = config('payu.gateways.money');
        $transaction->forceFill(['transaction_id' => 'TX1', 'paid_for_id' => 1, 'status' => 'pending',
            'gateway' => $gateway, 'body' => \Tzsk\Payu\Concerns\Transaction::make('TX1')->charge(100)])->save();
        $payload = ['txnid' => 'TX1', 'status' => 'success', 'amount' => '100.00', 'udf1' => '1', 'mihpayid' => '123456'];
        $payload['hash'] = $invalid ? 'invalid' : Checksum::with($gateway->salt())->generate($payload, true);
        $posting = $this->mock(ClubmanPaymentPosting::class);
        if ($invalid) {
            $posting->shouldNotReceive('confirmPayu');
        } else {
            $posting->shouldReceive('confirmPayu')->once()->with('M1', '123456', 100.0)
                ->andReturnUsing(function () use ($fails) {
                    $this->assertSame('pending', DB::table('payu_transactions')->value('status'));
                    if ($fails) throw new \RuntimeException('Unavailable');
                    return 'CLUB1';
                });
        }
        (new PayuSuccessResponse(Request::create('/callback', 'POST', $payload)))->handle($transaction);
        $row = DB::table('payu_transactions')->first();
        $this->assertSame($invalid ? 'invalid' : ($fails ? 'pending' : 'successful'), $row->status);
        $this->assertSame($invalid || $fails ? null : 'CLUB1', $row->clubman_unique_ref_id);
        $this->assertInstanceOf(\App\Http\Controllers\Member\PayuStatusController::class,
            app(\Tzsk\Payu\Controllers\StatusController::class));
        if (!$invalid && !$fails) {
            (new PayuSuccessResponse(Request::create('/callback', 'POST', $payload)))->handle($transaction->fresh());
            $this->assertSame(1, DB::table('payu_transactions')->count());
        }
    }

    public static function outcomes(): array { return [[false, false], [true, false], [false, true]]; }
}

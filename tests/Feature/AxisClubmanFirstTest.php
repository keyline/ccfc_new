<?php

namespace Tests\Feature;

use App\Services\AxisPaymentConfirmation;
use App\Services\ClubmanPaymentPosting;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class AxisClubmanFirstTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        DB::statement('CREATE TABLE users (id INTEGER PRIMARY KEY, user_code TEXT, deleted_at TEXT)');
        DB::statement('CREATE TABLE payu_transactions (id INTEGER PRIMARY KEY, transaction_id TEXT UNIQUE, gateway TEXT, paid_for_id INTEGER, paid_for_type TEXT, response TEXT, status TEXT, clubman_status TEXT, clubman_unique_ref_id TEXT, clubman_checked_at TEXT, updated_at TEXT, deleted_at TEXT)');
        DB::statement('CREATE TABLE member_dues (member_code TEXT, outstanding_balance REAL, status TEXT, paid_amount REAL, dues_for_this_month REAL, updated_at TEXT)');
        DB::table('users')->insert(['id' => 1, 'user_code' => 'M1']);
        DB::table('payu_transactions')->insert(['transaction_id' => 'order_1', 'gateway' => 'AXIS',
            'paid_for_id' => 1, 'paid_for_type' => \App\Models\User::class, 'status' => 'pending']);
        DB::table('member_dues')->insert(['member_code' => 'M1', 'outstanding_balance' => 500]);
    }

    private function payment(array $changes = []): array
    {
        return array_merge(['id' => 'pay_1', 'order_id' => 'order_1', 'amount' => 10000,
            'status' => 'captured', 'captured' => true, 'currency' => 'INR',
            'notes' => ['udf1' => '1', 'udf2' => 'M1']], $changes);
    }

    public function test_clubman_precedes_local_success_and_retries_do_not_repost_or_change_dues(): void
    {
        $this->mock(ClubmanPaymentPosting::class)->shouldReceive('confirmAxis')->once()
            ->with('M1', 'pay_1', 100.0)->andReturnUsing(function () {
                $this->assertSame('pending', DB::table('payu_transactions')->value('status'));
                $this->assertNull(DB::table('member_dues')->value('paid_amount'));
                return 'AXIS1';
            });
        $service = new AxisPaymentConfirmation();
        $service->confirm($this->payment());
        $this->assertSame('AXIS1', DB::table('payu_transactions')->value('clubman_unique_ref_id'));
        $this->assertSame('successful', DB::table('payu_transactions')->value('status'));
        DB::table('member_dues')->update(['outstanding_balance' => 400]);
        $this->assertTrue($service->confirm($this->payment())['already_successful']);
        $this->assertEquals(400, DB::table('member_dues')->value('dues_for_this_month'));
    }

    public function test_clubman_failure_does_not_save_success_or_update_dues(): void
    {
        $this->mock(ClubmanPaymentPosting::class)->shouldReceive('confirmAxis')->once()->andThrow(new RuntimeException('Unavailable'));
        try {
            (new AxisPaymentConfirmation())->confirm($this->payment());
            $this->fail('Confirmation must fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Unavailable', $exception->getMessage());
        }
        $this->assertSame('pending', DB::table('payu_transactions')->value('status'));
        $this->assertNull(DB::table('payu_transactions')->value('clubman_unique_ref_id'));
        $this->assertNull(DB::table('member_dues')->value('paid_amount'));
    }

    /** @dataProvider invalidPayments */
    public function test_invalid_payments_never_reach_clubman(array $changes): void
    {
        $this->mock(ClubmanPaymentPosting::class)->shouldNotReceive('confirmAxis');
        $this->expectException(RuntimeException::class);
        (new AxisPaymentConfirmation())->confirm($this->payment($changes));
    }

    public static function invalidPayments(): array
    {
        return [[['status' => 'authorized']], [['currency' => 'USD']], [['amount_refunded' => 100]],
            [['order_id' => 'missing']], [['notes' => ['udf1' => '2', 'udf2' => 'M2']]]];
    }
}

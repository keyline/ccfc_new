<?php

namespace Tests\Feature;

use App\Http\Controllers\Member\PaymentController;
use App\Models\User;
use App\Services\ClubmanPaymentPosting;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;
use Tzsk\Payu\Models\PayuTransaction;

class RazorpayCheckoutExitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->softDeletes();
        });
        require_once database_path('migrations/2022_03_21_092518_create_payu_transactions_table.php');
        (new \CreatePayuTransactionsTable())->up();
        DB::table('users')->insert(['id' => 1]);
        session(['LoggedMember' => 1]);
        $this->mock(ClubmanPaymentPosting::class)->shouldNotReceive('postAndRecord');
    }

    /** @dataProvider storedAttempts */
    public function test_exit_keeps_actual_amount_and_never_overwrites_success($status, $response): void
    {
        $this->insertAttempt($status, $response);
        $controller = new PaymentController();
        $request = Request::create('/member/payment/razorpay-dismiss', 'POST', ['order_id' => 'order_1', 'amount' => 0]);
        $expectedStatus = $status === 'successful' ? 'successful' : 'failed';
        foreach ([1, 2] as $attempt) {
            $result = $controller->razorpayDismiss($request);
            $this->assertSame($expectedStatus, $result->getData(true)['status']);
            $payment = PayuTransaction::first();
            $this->assertSame($expectedStatus, $payment->status);
            $this->assertSame(5000, $payment->response('amount'));
            $this->assertSame('50.00', number_format($payment->response('amount') / 100, 2, '.', ''));
            $this->assertSame(1, DB::table('payu_transactions')->count());
        }
        if ($status === 'successful') {
            $this->assertSame($response, json_decode(DB::table('payu_transactions')->value('response'), true));
        }
    }

    public static function storedAttempts(): array
    {
        return [
            'old pending order' => ['pending', null],
            'new pending order' => ['pending', ['amount' => 5000, 'currency' => 'INR']],
            'successful payment' => ['successful', ['amount' => 5000, 'id' => 'pay_1', 'status' => 'captured']],
        ];
    }

    /** @dataProvider invalidAttempts */
    public function test_exit_cannot_change_other_members_or_other_gateways($memberId, $destination): void
    {
        $this->insertAttempt('pending', null, $memberId, $destination);
        try {
            (new PaymentController())->razorpayDismiss(Request::create('/', 'POST', ['order_id' => 'order_1']));
            $this->fail('Unrelated payment must be rejected.');
        } catch (HttpException $exception) {
            $this->assertSame(404, $exception->getStatusCode());
        }
        $this->assertSame('pending', DB::table('payu_transactions')->value('status'));
    }

    public static function invalidAttempts(): array
    {
        return [[2, null], [1, 'https://example.test/member/payment/axisstatus']];
    }

    public function test_guest_cannot_mark_an_order_failed(): void
    {
        session()->forget('LoggedMember');
        $this->expectException(HttpException::class);
        (new PaymentController())->razorpayDismiss(Request::create('/', 'POST', ['order_id' => 'order_1']));
    }

    public function test_quick_access_member_can_record_exit_before_profile_update(): void
    {
        $this->insertAttempt('pending', null);
        $user = User::find(1);
        $user->forceFill(['status' => 'ACTIVE', 'first_update_required' => true]);
        $this->actingAs($user, 'members');
        session(['quickaccess.payment_in_progress' => true]);
        $request = Request::create('/member/payment/razorpay-dismiss', 'POST', ['order_id' => 'order_1']);
        $request->setLaravelSession(app('session.store'));
        $route = app('router')->getRoutes()->match($request);
        $request->setRouteResolver(function () use ($route) { return $route; });

        $response = (new \App\Http\Middleware\MemberAuthMiddleware())->handle($request, function ($request) {
            return (new PaymentController())->razorpayDismiss($request);
        });

        $this->assertSame('failed', $response->getData(true)['status']);
        $this->assertSame('failed', DB::table('payu_transactions')->value('status'));
    }

    private function insertAttempt($status, $response, $memberId = 1, $destination = null): void
    {
        DB::table('payu_transactions')->insert([
            'paid_for_id' => $memberId, 'paid_for_type' => User::class,
            'transaction_id' => 'order_1', 'gateway' => 'Razor Pay',
            'body' => json_encode(['id' => 'order_1', 'amount' => 5000, 'currency' => 'INR']),
            'destination' => $destination ?? route('member.razorpaycallback'), 'hash' => '',
            'response' => $response ? json_encode($response) : '', 'status' => $status,
        ]);
    }
}

<?php

namespace Tests\Unit;

use App\Services\ClubmanPaymentPosting;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ClubmanPaymentStatusTest extends TestCase
{
    public function test_mobile_payu_retry_accepts_numeric_id_when_mihpayid_is_absent(): void
    {
        $payment = new \Tzsk\Payu\Models\PayuTransaction();
        $payment->forceFill([
            'transaction_id' => 'order_1', 'status' => 'successful',
            'clubman_status' => 'failure', 'destination' => 'https://example.test/member/payment/status',
            'response' => ['id' => 12345678901, 'amount' => '1600.00', 'status' => 'success'],
        ]);
        $service = \Mockery::mock(ClubmanPaymentPosting::class)->makePartial();
        $service->shouldReceive('post')->once()->with(
            'M1', '12345678901', 1600.0, '12345678901', 'Retry payment against outstanding', 'PayU'
        )->andReturn(['Status' => 'success', 'UniqueRefId' => 'HDF/000006/26-27']);

        $service->retry($payment, 'M1');

        $this->assertSame('success', DB::table('payu_transactions')->where('transaction_id', 'order_1')->value('clubman_status'));
        \Mockery::close();
    }

    /** @dataProvider hdfcVasResponses */
    public function test_hdfc_vas_retry_uses_the_stored_txn_id(array $response): void
    {
        $payment = new \Tzsk\Payu\Models\PayuTransaction();
        $payment->forceFill([
            'transaction_id' => 'order_1', 'status' => 'successful',
            'clubman_status' => 'failure', 'destination' => 'https://example.test/member/payment/hdfcstatus',
            'response' => $response,
        ]);
        $service = \Mockery::mock(ClubmanPaymentPosting::class)->makePartial();
        $service->shouldReceive('post')->once()->with(
            'M1', 'hdfc_1', 123.45, 'hdfc_1', 'Retry payment against outstanding', 'HDFC VAS'
        )->andReturn(['Status' => 'success', 'UniqueRefId' => 'HDF/000006/26-27']);

        $service->retry($payment, 'M1');

        $this->assertSame('success', DB::table('payu_transactions')->where('transaction_id', 'order_1')->value('clubman_status'));
        \Mockery::close();
    }

    public function hdfcVasResponses(): array
    {
        return [
            'gateway response' => [['txn_id' => 'hdfc_1', 'txn_amount' => '123.45']],
            'older amount field' => [['txn_id' => 'hdfc_1', 'amount' => '123.45']],
            'gateway amount takes precedence' => [['txn_id' => 'hdfc_1', 'txn_amount' => '123.45', 'amount' => '999.00']],
        ];
    }

    public function test_mobile_payu_failure_can_be_retried_with_the_gateway_reference(): void
    {
        $payment = new \Tzsk\Payu\Models\PayuTransaction();
        $payment->forceFill([
            'transaction_id' => 'order_1', 'status' => 'successful',
            'clubman_status' => 'failure', 'destination' => 'https://ccfc1792.com/member/payment/status',
            'response' => ['mihpayid' => 'payu_mobile_1', 'amount' => '123.45'],
        ]);
        $service = new class extends ClubmanPaymentPosting {
            public $arguments;
            public function post(string $memberCode, string $voucherNo, float $amount, string $instrumentNo, string $description = 'Online payment against outstanding', string $paymentGateway = ''): array
            {
                $this->arguments = [$memberCode, $voucherNo, $amount, $instrumentNo, $paymentGateway];
                return ['Status' => 'success', 'UniqueRefId' => 'HDF/000006/26-27'];
            }
        };
        $service->retry($payment, 'M1');
        $this->assertSame(['M1', 'payu_mobile_1', 123.45, 'payu_mobile_1', 'PayU'], $service->arguments);
        $this->assertSame('success', DB::table('payu_transactions')->where('transaction_id', 'order_1')->value('clubman_status'));
    }

    public function test_missing_mobile_payu_reference_records_failure_for_admin_retry(): void
    {
        try {
            (new ClubmanPaymentPosting())->postAndRecord('order_1', 'M1', '', 123.45, '', 'Online payment against outstanding', 'PayU');
            $this->fail('Expected missing reference to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('reference is missing', $exception->getMessage());
        }
        $row = DB::table('payu_transactions')->where('transaction_id', 'order_1')->first();
        $this->assertSame('failure', $row->clubman_status);
        $this->assertSame('successful', $row->status);
    }

    public function test_retry_uses_original_razorpay_reference_and_converts_paise(): void
    {
        $payment = new \Tzsk\Payu\Models\PayuTransaction();
        $payment->forceFill([
            'transaction_id' => 'order_1', 'status' => 'successful',
            'clubman_status' => 'failure', 'destination' => 'https://example.test/payment/razorpaycallback',
            'response' => ['id' => 'pay_original', 'amount' => 12345],
        ]);
        $service = new class extends ClubmanPaymentPosting {
            public $arguments;
            public function post(string $memberCode, string $voucherNo, float $amount, string $instrumentNo, string $description = 'Online payment against outstanding', string $paymentGateway = ''): array
            {
                $this->arguments = [$memberCode, $voucherNo, $amount, $instrumentNo, $paymentGateway];
                return ['Status' => 'success', 'UniqueRefId' => 'HDF/000006/26-27'];
            }
        };
        $service->retry($payment, 'M1');
        $this->assertSame(['M1', 'pay_original', 123.45, 'pay_original', 'Razor Pay'], $service->arguments);
        $this->assertSame('success', DB::table('payu_transactions')->where('transaction_id', 'order_1')->value('clubman_status'));
    }

    public function test_retry_rejects_a_posting_that_already_succeeded(): void
    {
        $payment = new \Tzsk\Payu\Models\PayuTransaction();
        $payment->forceFill(['status' => 'successful', 'clubman_status' => 'success']);
        $this->expectException(RuntimeException::class);
        $this->service(false)->retry($payment, 'M1');
    }

    public function test_retry_rejects_an_unsuccessful_gateway_payment(): void
    {
        $payment = new \Tzsk\Payu\Models\PayuTransaction();
        $payment->forceFill(['status' => 'failed', 'clubman_status' => 'failure']);
        $this->expectException(RuntimeException::class);
        $this->service(false)->retry($payment, 'M1');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $database = new Manager();
        $database->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        DB::swap($database->getDatabaseManager());
        DB::statement('CREATE TABLE payu_transactions (transaction_id TEXT, status TEXT, clubman_status TEXT, clubman_checked_at TEXT, clubman_unique_ref_id TEXT)');
        foreach (['order_1', 'order_2'] as $order) {
            DB::table('payu_transactions')->insert(['transaction_id' => $order, 'status' => 'successful']);
        }
    }

    protected function tearDown(): void
    {
        DB::clearResolvedInstances();
        parent::tearDown();
    }

    public function test_success_is_saved_on_the_matching_order_only(): void
    {
        $service = $this->service(false);
        $service->postAndRecord('order_1', 'M1', 'payment_1', 10, 'payment_1');
        $row = DB::table('payu_transactions')->where('transaction_id', 'order_1')->first();
        $this->assertSame('success', $row->clubman_status);
        $this->assertNotNull($row->clubman_checked_at);
        $this->assertSame('successful', $row->status);
        $this->assertNull(DB::table('payu_transactions')->where('transaction_id', 'order_2')->value('clubman_status'));
    }

    public function test_failure_is_saved_without_changing_gateway_success_and_is_rethrown(): void
    {
        try {
            $this->service(true)->postAndRecord('order_1', 'M1', 'payment_1', 10, 'payment_1');
            $this->fail('Expected Clubman rejection.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Clubman rejected posting', $exception->getMessage());
        }
        $row = DB::table('payu_transactions')->where('transaction_id', 'order_1')->first();
        $this->assertSame('failure', $row->clubman_status);
        $this->assertNotNull($row->clubman_checked_at);
        $this->assertSame('successful', $row->status);
    }

    /** @dataProvider referenceResponses */
    public function test_success_requires_a_nonblank_reference(array $response, bool $success): void
    {
        $service = \Mockery::mock(ClubmanPaymentPosting::class)->makePartial();
        $service->shouldReceive('post')->once()->andReturn($response);
        try {
            $service->postAndRecord('order_1', 'M1', 'payment_1', 10, 'payment_1');
            $this->assertTrue($success);
        } catch (RuntimeException $exception) {
            $this->assertFalse($success, $exception->getMessage());
        } finally {
            \Mockery::close();
        }
        $row = DB::table('payu_transactions')->where('transaction_id', 'order_1')->first();
        $this->assertSame($success ? 'success' : 'failure', $row->clubman_status);
        $this->assertSame($success ? 'REF/1' : null, $row->clubman_unique_ref_id);
        $this->assertNotNull($row->clubman_checked_at);
    }

    public function referenceResponses(): array
    {
        return [
            'reference overrides status' => [['Status' => 'failure', 'UniqueRefId' => ' REF/1 '], true],
            'missing status' => [['UniqueRefId' => 'REF/1'], true],
            'missing reference' => [['Status' => 'success'], false],
            'null' => [['UniqueRefId' => null], false],
            'empty' => [['UniqueRefId' => ''], false],
            'whitespace' => [['UniqueRefId' => '   '], false],
            'invalid type' => [['UniqueRefId' => []], false],
        ];
    }

    private function service(bool $fail): ClubmanPaymentPosting
    {
        return new class($fail) extends ClubmanPaymentPosting {
            private $fail;

            public function __construct(bool $fail) { $this->fail = $fail; }

            public function post(string $memberCode, string $voucherNo, float $amount, string $instrumentNo, string $description = 'Online payment against outstanding', string $paymentGateway = ''): array
            {
                if ($this->fail) {
                    throw new RuntimeException('Clubman rejected posting');
                }
                return ['Status' => 'success', 'UniqueRefId' => 'HDF/000006/26-27'];
            }
        };
    }
}

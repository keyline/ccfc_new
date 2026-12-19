<?php

namespace Tests\Unit;

use App\Services\AxisPaymentRecovery;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AxisPaymentRecoveryTest extends TestCase
{
    public function test_axis_does_not_fall_back_to_the_other_razorpay_account(): void
    {
        config(['services.razorpay.axis_key' => null, 'services.razorpay.axis_secret' => null,
            'services.razorpay.key' => 'other-account', 'services.razorpay.secret' => 'other-secret']);
        $this->expectExceptionMessage('Axis credentials are missing');
        iterator_to_array((new AxisPaymentRecovery())->capturedPaymentIds(30));
    }

    public function test_razorpay_local_records_cannot_be_recovered_as_axis(): void
    {
        DB::table('payu_transactions')->insert(['transaction_id' => 'order_recovery',
            'gateway' => 'Razor Pay', 'paid_for_id' => 1, 'status' => 'pending']);
        $this->expectExceptionMessage('Conflicting or deleted local payment');
        $this->gatewayService()->recover('order_recovery', [], true);
    }

    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Support\Facades\Log::shouldReceive('error')->zeroOrMoreTimes();
        $db = new Manager();
        $db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        DB::swap($db->getDatabaseManager());
        DB::statement('CREATE TABLE users (id INTEGER PRIMARY KEY, user_code TEXT, deleted_at TEXT)');
        DB::statement('CREATE TABLE payu_transactions (id INTEGER PRIMARY KEY, transaction_id TEXT UNIQUE, gateway TEXT, paid_for_id INTEGER, paid_for_type TEXT, body TEXT, response TEXT, status TEXT, paid_at TEXT, verified_at TEXT, created_at TEXT, updated_at TEXT, deleted_at TEXT, destination TEXT, hash TEXT, payment_source TEXT, clubman_status TEXT, clubman_unique_ref_id TEXT, clubman_checked_at TEXT)');
        DB::table('users')->insert(['id' => 1, 'user_code' => 'D077']);
        config(['axis_recovery.report_timezone' => 'Asia/Kolkata']);
        $this->mock(\App\Services\ClubmanPaymentLookup::class)->shouldReceive('checkVoucher')->andReturn(['status' => 'found', 'unique_ref_id' => 'REF/EXISTING']);
    }

    private function gatewayService(array $paymentOverrides = [], ?array $pages = null, ?array $orderNotes = null): AxisPaymentRecovery
    {
        $payment = array_merge(['id' => 'pay_recovery', 'order_id' => 'order_recovery',
            'amount' => 118676, 'currency' => 'INR', 'status' => 'captured', 'captured' => true,
            'created_at' => 1768034049, 'amount_refunded' => 0], $paymentOverrides);
        $gatewayOrder = \Mockery::mock();
        $gatewayOrder->shouldReceive('toArray')->andReturn(['id' => 'order_recovery', 'amount' => 118676,
            'currency' => 'INR', 'notes' => $orderNotes ?? ['udf1' => '1', 'udf2' => 'D077']]);
        $list = \Mockery::mock();
        $list->shouldReceive('toArray')->andReturn(['items' => [$payment]]);
        $gatewayOrder->shouldReceive('payments')->andReturn($list);
        $orders = \Mockery::mock();
        $orders->shouldReceive('fetch')->with('order_recovery')->andReturn($gatewayOrder);
        $gatewayPayment = \Mockery::mock();
        $gatewayPayment->shouldReceive('toArray')->andReturn($payment);
        $payments = \Mockery::mock();
        $payments->shouldReceive('fetch')->with('pay_recovery')->andReturn($gatewayPayment);
        $pages = $pages ?? [['items' => [$payment]]];
        $payments->shouldReceive('all')->andReturnUsing(function ($options) use ($pages) {
            $this->assertSame(100, $options['count']);
            $this->assertGreaterThan($options['from'], $options['to']);
            $result = \Mockery::mock();
            $result->shouldReceive('toArray')->andReturn($pages[(int) ($options['skip'] / 100)] ?? ['items' => []]);
            return $result;
        });
        $api = new class($orders, $payments) extends \Razorpay\Api\Api {
            public $order;
            public $payment;
            public function __construct($orders, $payments)
            {
                $this->order = $orders;
                $this->payment = $payments;
            }
        };
        $service = \Mockery::mock(AxisPaymentRecovery::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $service->shouldReceive('api')->andReturn($api);
        $this->mock(\App\Services\ClubmanPaymentLookup::class)->shouldReceive('checkVoucher')
            ->with('D077', 'pay_recovery', 1186.76)
            ->andReturn(['status' => 'found']);
        return $service;
    }

    public function test_gateway_check_previews_without_writes_and_converts_paise(): void
    {
        $service = $this->gatewayService();
        $this->assertSame('would-insert', $service->recover('order_recovery', [], true));
        $this->assertSame('1186.76', $service->preview()['display']['amount']);
        $this->assertSame('pay_recovery', $service->preview()['display']['payment_id']);
        $this->assertSame(0, DB::table('payu_transactions')->count());
    }

    public function test_mobile_payment_id_is_updated_without_creating_an_order_duplicate(): void
    {
        DB::table('payu_transactions')->insert(['transaction_id' => 'pay_recovery', 'gateway' => 'AXIS',
            'paid_for_id' => 1, 'status' => 'pending']);
        $service = $this->gatewayService();
        $this->assertSame('would-update', $service->recover('order_recovery', [], true));
        $this->assertSame('pay_recovery', $service->preview()['display']['order_id']);
        $this->assertSame('updated', $service->saveVerified($service->preview()['order']));
        $this->assertSame(1, DB::table('payu_transactions')->count());
        $this->assertSame('successful', DB::table('payu_transactions')->value('status'));
    }

    public function test_payment_id_can_be_checked_directly(): void
    {
        $this->assertSame('would-insert', $this->gatewayService()->recover('pay_recovery', [], true));
    }

    public function test_refunded_payment_is_excluded(): void
    {
        $this->expectExceptionMessage('capture mismatch');
        $this->gatewayService(['amount_refunded' => 100])->recover('order_recovery', [], true);
    }

    public function test_authorized_payment_is_not_recovered_or_captured(): void
    {
        $this->assertSame('not-successful', $this->gatewayService(['status' => 'authorized', 'captured' => false])
            ->recover('order_recovery', [], true));
        $this->assertSame(0, DB::table('payu_transactions')->count());
    }

    public function test_gateway_member_conflict_is_rejected(): void
    {
        $this->expectExceptionMessage('member metadata mismatch');
        $this->gatewayService(['notes' => ['udf1' => '999']])->recover('order_recovery', [], true);
    }

    public function test_mobile_membership_code_in_udf1_is_not_treated_as_a_database_id(): void
    {
        DB::table('users')->where('id', 1)->update(['user_code' => 'S229']);
        $service = $this->gatewayService(['notes' => ['udf1' => 'S229', 'udf2' => 'S229', 'user_id' => 'S229']], null,
            ['udf1' => 'S229', 'udf2' => 'S229']);
        // Replace the helper's D077-specific Clubman expectation for this member.
        $this->mock(\App\Services\ClubmanPaymentLookup::class)->shouldReceive('checkVoucher')
            ->with('S229', 'pay_recovery', 1186.76)->andReturn(['status' => 'found']);
        $this->assertSame('would-insert', $service->recover('pay_recovery', [], true));
        $this->assertSame('S229', $service->preview()['display']['member_code']);
        $this->assertSame('', $service->preview()['order']['udf2']);
        $this->assertSame('inserted', $service->saveVerified($service->preview()['order']));
        $this->assertSame(1, DB::table('payu_transactions')->value('paid_for_id'));
    }

    public function test_different_note_formats_resolve_to_the_same_member(): void
    {
        $service = $this->gatewayService(['notes' => ['udf1' => 'D077', 'udf2' => 'D077', 'user_id' => 'D077']]);
        $this->assertSame('would-insert', $service->recover('pay_recovery', [], true));
        $this->assertSame('1', $service->preview()['order']['udf2']);
    }

    public function test_conflicting_mobile_member_codes_are_rejected(): void
    {
        $this->expectExceptionMessage('member metadata mismatch');
        $this->gatewayService(['notes' => ['udf1' => 'WRONG', 'udf2' => 'D077']])->recover('pay_recovery', [], true);
    }

    public function test_command_stages_a_preview_without_saving_payments(): void
    {
        config(['cache.default' => 'array']);
        $service = $this->gatewayService();
        $this->app->instance(AxisPaymentRecovery::class, $service);
        $this->artisan('payments:recover-axis', ['--order' => 'order_recovery', '--preview' => true])->assertExitCode(0);
        $preview = \Illuminate\Support\Facades\Cache::get('axis-recovery-preview');
        $this->assertCount(1, $preview['items']);
        $this->assertSame(0, DB::table('payu_transactions')->count());
    }

    public function test_button_scan_discovers_an_entirely_missing_payment_without_a_report(): void
    {
        config(['cache.default' => 'array', 'axis_recovery.report_directory' => storage_path('app/testing-no-reports')]);
        $this->app->instance(AxisPaymentRecovery::class, $this->gatewayService());
        $this->artisan('payments:recover-axis', ['--preview' => true])->assertExitCode(0);
        $preview = \Illuminate\Support\Facades\Cache::get('axis-recovery-preview');
        $this->assertCount(1, $preview['items']);
        $this->assertSame('Add', $preview['items'][0]['display']['action']);
        $this->assertSame(1, \Illuminate\Support\Facades\Cache::get('axis-recovery-status')['discovered']);
        $this->assertSame(0, DB::table('payu_transactions')->count());
    }

    public function test_scheduled_check_uses_the_requested_date_range(): void
    {
        config(['cache.default' => 'array', 'axis_recovery.report_directory' => storage_path('app/testing-no-reports')]);
        $range = ['date_from' => '2026-01-01', 'date_to' => '2026-01-31'];
        \Illuminate\Support\Facades\Cache::put('axis-recovery-requested', $range, 60);
        $service = $this->gatewayService();
        $service->shouldReceive('capturedPaymentIds')->with(30, $range)->once()->andReturnUsing(function () { yield 'pay_recovery'; });
        $this->app->instance(AxisPaymentRecovery::class, $service);
        $this->artisan('payments:recover-axis', ['--preview' => true])->assertExitCode(0);
        $this->assertCount(1, \Illuminate\Support\Facades\Cache::get('axis-recovery-preview')['items']);
        $this->assertFalse(\Illuminate\Support\Facades\Cache::has('axis-recovery-requested'));
    }

    public function test_custom_dates_are_sent_to_axis_as_ist_timestamp_bounds(): void
    {
        $payments = \Mockery::mock();
        $page = \Mockery::mock();
        $page->shouldReceive('toArray')->andReturn(['items' => []]);
        $payments->shouldReceive('all')->once()->with([
            'from' => \Carbon\Carbon::parse('2026-01-10 00:00:00', 'Asia/Kolkata')->timestamp,
            'to' => \Carbon\Carbon::parse('2026-01-10 23:59:59', 'Asia/Kolkata')->timestamp,
            'count' => 100, 'skip' => 0,
        ])->andReturn($page);
        $api = new class($payments) extends \Razorpay\Api\Api {
            public $payment;
            public function __construct($payments) { $this->payment = $payments; }
        };
        $service = \Mockery::mock(AxisPaymentRecovery::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $service->shouldReceive('api')->andReturn($api);
        $this->assertSame([], iterator_to_array($service->capturedPaymentIds(30, ['date_from' => '2026-01-10', 'date_to' => '2026-01-10'])));
    }

    public function test_discovery_pages_beyond_100_and_filters_non_captured_payments(): void
    {
        $first = [];
        for ($i = 0; $i < 100; $i++) {
            $first[] = ['id' => 'pay_' . $i, 'status' => $i === 0 ? 'failed' : 'captured'];
        }
        $service = $this->gatewayService([], [['items' => $first], ['items' => [['id' => 'pay_last', 'status' => 'captured']]]]);
        $ids = iterator_to_array($service->capturedPaymentIds(30), false);
        $this->assertCount(100, $ids);
        $this->assertSame('pay_last', end($ids));
        $this->assertNotContains('pay_0', $ids);
    }

    public function test_running_scan_publishes_partial_results_and_blocks_confirmation(): void
    {
        config(['cache.default' => 'array', 'axis_recovery.report_directory' => storage_path('app/testing-no-reports')]);
        $service = \Mockery::mock(AxisPaymentRecovery::class)->makePartial();
        $service->shouldReceive('capturedPaymentIds')->andReturnUsing(function () {
            yield 'pay_first';
            yield 'pay_second';
        });
        $service->shouldReceive('recover')->with('pay_first', [], true)->andReturnUsing(function () use ($service) {
            return $service->saveVerified($this->order(), [], true);
        });
        $service->shouldReceive('recover')->with('pay_second', [], true)->andReturnUsing(function () use ($service) {
            $status = \Illuminate\Support\Facades\Cache::get('axis-recovery-status');
            $preview = \Illuminate\Support\Facades\Cache::get('axis-recovery-preview');
            $this->assertSame('running', $status['state']);
            $this->assertSame(1, $status['checked']);
            $this->assertCount(1, $preview['items']);
            $this->assertSame(0, DB::table('payu_transactions')->count());
            try {
                (new \App\Services\AxisRecoveryReview())->confirm($preview['id'], $service);
                $this->fail('Running previews must not be confirmed.');
            } catch (\RuntimeException $exception) {
                $this->assertStringContainsString('check is running', $exception->getMessage());
            }
            return $service->saveVerified($this->order(), [], true);
        });
        $this->app->instance(AxisPaymentRecovery::class, $service);
        $this->artisan('payments:recover-axis', ['--preview' => true])->assertExitCode(0);
        $this->assertSame('awaiting-confirmation', \Illuminate\Support\Facades\Cache::get('axis-recovery-status')['state']);
    }

    public function test_incomplete_discovery_is_reported_in_the_preview_status(): void
    {
        config(['cache.default' => 'array', 'axis_recovery.report_directory' => storage_path('app/testing-no-reports')]);
        $this->app->instance(AxisPaymentRecovery::class, $this->gatewayService([], [[]]));
        $this->artisan('payments:recover-axis', ['--preview' => true])->assertExitCode(1);
        $status = \Illuminate\Support\Facades\Cache::get('axis-recovery-status');
        $this->assertSame(1, $status['errors'], json_encode($status));
        $this->assertSame('Axis discovery', $status['issues'][0]['reference']);
        $this->assertStringContainsString('incomplete', $status['issues'][0]['message']);
    }

    public function test_an_unrecoverable_captured_payment_has_a_visible_reference_and_reason(): void
    {
        config(['cache.default' => 'array', 'axis_recovery.report_directory' => storage_path('app/testing-no-reports')]);
        $this->app->instance(AxisPaymentRecovery::class, $this->gatewayService(['amount_refunded' => 100]));
        $this->artisan('payments:recover-axis', ['--preview' => true])->assertExitCode(1);
        $status = \Illuminate\Support\Facades\Cache::get('axis-recovery-status');
        $this->assertSame('pay_recovery', $status['issues'][0]['reference']);
        $this->assertStringContainsString('mismatch', $status['issues'][0]['message']);
    }

    public function test_button_requires_payment_edit_permission(): void
    {
        \Illuminate\Support\Facades\Gate::shouldReceive('denies')->with('payment_edit')->once()->andReturn(true);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        (new \App\Http\Controllers\Admin\PaymentsController())->recoverAxis();
    }

    public function test_payment_page_template_compiles_with_both_recovery_buttons(): void
    {
        $template = file_get_contents(resource_path('views/admin/payments/index.blade.php'));
        $compiled = app('blade.compiler')->compileString($template);
        $this->assertStringContainsString('Check Axis Payments Now', $compiled);
        $this->assertStringContainsString('Check HDFC Payments Now', $compiled);
        $this->assertNotEmpty(app('router')->getRoutes()->getByName('admin.payments.axisConfirm'));
    }

    public function test_only_selected_payment_is_inserted_and_remaining_preview_is_preserved(): void
    {
        config(['cache.default' => 'array']);
        $service = \Mockery::mock(AxisPaymentRecovery::class)->makePartial();
        $first = $this->order();
        $second = $this->order(['orderId' => 'order_other', 'razorpay_payment' => ['id' => 'pay_other', 'order_id' => 'order_other', 'amount' => 118676]]);
        $service->saveVerified($first, [], true);
        $one = $service->preview();
        $service->saveVerified($second, [], true);
        $two = $service->preview();
        \Illuminate\Support\Facades\Cache::put('axis-recovery-preview', ['id' => 'selection', 'items' => [$one, $two]], 60);
        $service->shouldReceive('recover')->with('order_recovery', [], true)->once()->andReturnUsing(function () use ($service, $first) {
            return $service->saveVerified($first, [], true);
        });
        $counts = (new \App\Services\AxisRecoveryReview())->confirm('selection', $service, ['order_recovery']);
        $this->assertSame(1, $counts['inserted']);
        $this->assertSame(1, DB::table('payu_transactions')->count());
        $this->assertSame('order_recovery', DB::table('payu_transactions')->value('transaction_id'));
        $this->assertSame('success', DB::table('payu_transactions')->value('clubman_status'));
        $this->assertSame('REF/EXISTING', DB::table('payu_transactions')->value('clubman_unique_ref_id'));
        $remaining = \Illuminate\Support\Facades\Cache::get('axis-recovery-preview');
        $this->assertNotSame('selection', $remaining['id']);
        $this->assertSame('order_other', $remaining['items'][0]['display']['order_id']);
    }

    /** @dataProvider invalidSelections */
    public function test_invalid_selection_saves_nothing(array $selection): void
    {
        $service = new AxisPaymentRecovery();
        $this->stageReview($service, $this->order());
        try {
            (new \App\Services\AxisRecoveryReview())->confirm('test-preview', $service, $selection);
            $this->fail('Invalid selection must fail.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Select valid payments', $exception->getMessage());
        }
        $this->assertSame(0, DB::table('payu_transactions')->count());
    }

    public function invalidSelections(): array
    {
        return [[[]], [['unknown']], [['order_recovery', 'order_recovery']]];
    }

    public function test_missing_clubman_payment_is_posted_before_local_insert_and_reference_is_saved(): void
    {
        $service = \Mockery::mock(AxisPaymentRecovery::class)->makePartial();
        $this->stageReview($service, $this->order());
        $service->shouldReceive('recover')->once()->andReturnUsing(function () use ($service) {
            return $service->saveVerified($this->order(), [], true);
        });
        $this->mock(\App\Services\ClubmanPaymentLookup::class)->shouldReceive('checkVoucher')->once()
            ->with('D077', 'pay_recovery', 1186.76)->andReturn(['status' => 'not_found']);
        $this->partialMock(\App\Services\ClubmanPaymentPosting::class)->shouldReceive('post')->once()
            ->with('D077', 'pay_recovery', 1186.76, 'pay_recovery', 'AXIS Razor Pay payment against outstanding', 'AXIS Razor Pay')
            ->andReturnUsing(function () {
                $this->assertSame(0, DB::table('payu_transactions')->count());
                return ['Status' => 'success', 'UniqueRefId' => 'CLUB/NEW'];
            });
        (new \App\Services\AxisRecoveryReview())->confirm('test-preview', $service, ['order_recovery']);
        $row = DB::table('payu_transactions')->first();
        $this->assertSame('CLUB/NEW', $row->clubman_unique_ref_id);
        $this->assertSame('success', $row->clubman_status);
        $this->assertNotNull($row->clubman_checked_at);
    }

    /** @dataProvider blockingClubmanResults */
    public function test_uncertain_or_failed_clubman_posting_does_not_save_locally(string $lookup, ?array $response): void
    {
        $service = \Mockery::mock(AxisPaymentRecovery::class)->makePartial();
        $this->stageReview($service, $this->order());
        $service->shouldReceive('recover')->once()->andReturnUsing(function () use ($service) {
            return $service->saveVerified($this->order(), [], true);
        });
        $this->mock(\App\Services\ClubmanPaymentLookup::class)->shouldReceive('checkVoucher')->andReturn(['status' => $lookup]);
        $posting = $this->partialMock(\App\Services\ClubmanPaymentPosting::class);
        if ($lookup === 'not_found') {
            if ($response === null) $posting->shouldReceive('post')->once()->andThrow(new \RuntimeException('Clubman timeout'));
            else $posting->shouldReceive('post')->once()->andReturn($response);
        } else $posting->shouldNotReceive('post');
        try {
            (new \App\Services\AxisRecoveryReview())->confirm('test-preview', $service, ['order_recovery']);
            $this->fail('Clubman must be confirmed before local save.');
        } catch (\RuntimeException $exception) {
            $this->assertSame(0, DB::table('payu_transactions')->count());
            $this->assertNotNull(\Illuminate\Support\Facades\Cache::get('axis-recovery-preview'));
        }
    }

    public function blockingClubmanResults(): array
    {
        return [['unknown', null], ['not_found', null], ['not_found', ['Status' => 'success', 'UniqueRefId' => ' ']]];
    }

    private function order(array $extra = []): array
    {
        return array_merge(['orderId' => 'order_recovery', 'amount' => '1186.76', 'status' => 'captured',
            'currency' => 'INR', 'udf1' => 'D077', 'udf2' => '1',
            'razorpay_payment' => ['id' => 'pay_recovery', 'order_id' => 'order_recovery', 'amount' => 118676, 'status' => 'captured'], 'paymentGatewayResponse' => ['created' => '2026-01-10T08:34:09Z']], $extra);
    }

    private function pending(): void
    {
        DB::table('payu_transactions')->insert(['transaction_id' => 'order_recovery', 'gateway' => 'AXIS',
            'paid_for_id' => 1, 'body' => json_encode(['amount' => 118676]),
            'status' => 'pending', 'created_at' => '2026-01-10 14:00:00']);
    }

    public function test_missing_payment_is_inserted_with_original_payment_time_and_repeat_is_ignored(): void
    {
        $service = new AxisPaymentRecovery();
        $this->assertSame('inserted', $service->saveVerified($this->order()));
        $this->assertSame('ignored', $service->saveVerified($this->order()));
        $this->assertSame(1, DB::table('payu_transactions')->count());
        $row = DB::table('payu_transactions')->first();
        $this->assertSame('2026-01-10 14:04:09', $row->paid_at);
        $this->assertSame($row->paid_at, $row->created_at);
        $this->assertEquals(118676, json_decode($row->response, true)['amount']);
    }

    public function test_pending_payment_is_updated_instead_of_duplicated(): void
    {
        $this->pending();
        $this->assertSame('updated', (new AxisPaymentRecovery())->saveVerified($this->order()));
        $this->assertSame(1, DB::table('payu_transactions')->count());
        $this->assertSame('successful', DB::table('payu_transactions')->value('status'));
        $this->assertSame('2026-01-10 14:00:00', DB::table('payu_transactions')->value('created_at'));
    }

    public function test_non_success_is_not_saved(): void
    {
        $this->assertSame('not-successful', (new AxisPaymentRecovery())->saveVerified($this->order(['status' => 'PENDING'])));
        $this->assertSame(0, DB::table('payu_transactions')->count());
    }

    public function test_mismatched_amount_is_rejected_without_writes(): void
    {
        $this->pending();
        try {
            (new AxisPaymentRecovery())->saveVerified($this->order(['amount' => '2000.00']));
            $this->fail('Expected mismatch');
        } catch (\RuntimeException $e) {
            $this->assertSame('Axis/report amount mismatch.', $e->getMessage());
        }
        $this->assertSame('pending', DB::table('payu_transactions')->value('status'));
    }

    public function test_missing_payment_date_is_not_replaced_with_recovery_time(): void
    {
        $this->expectExceptionMessage('Payment timestamp missing');
        (new AxisPaymentRecovery())->saveVerified($this->order(['paymentGatewayResponse' => []]));
    }

    public function test_csv_payment_date_and_member_are_checked(): void
    {
        $service = new AxisPaymentRecovery();
        $this->assertSame('inserted', $service->saveVerified($this->order(), [
            'member_code' => 'D077', 'amount' => '1186.76', 'paid_at' => '2026-01-10T14:05:00+05:30',
        ]));
        $this->assertSame('2026-01-10 14:05:00', DB::table('payu_transactions')->value('paid_at'));
    }

    public function test_dry_run_does_not_insert(): void
    {
        $this->assertSame('would-insert', (new AxisPaymentRecovery())->saveVerified($this->order(), [], true));
        $this->assertSame(0, DB::table('payu_transactions')->count());
    }

    public function test_member_mismatch_is_rejected(): void
    {
        $this->expectExceptionMessage('member mismatch');
        (new AxisPaymentRecovery())->saveVerified($this->order(['udf1' => 'WRONG']));
    }

    public function test_existing_success_is_ignored_before_any_gateway_request(): void
    {
        $this->pending();
        DB::table('payu_transactions')->update(['status' => 'successful']);
        $this->assertSame('ignored', (new AxisPaymentRecovery())->recover('order_recovery'));
    }

    public function test_invalid_payment_date_is_rejected(): void
    {
        $this->expectExceptionMessage('Invalid payment date');
        (new AxisPaymentRecovery())->saveVerified($this->order(), ['paid_at' => '2026-02-30T08:00:00Z']);
    }

    public function test_deleted_payment_is_not_restored(): void
    {
        $this->pending();
        DB::table('payu_transactions')->update(['deleted_at' => '2026-01-11 00:00:00']);
        $this->expectExceptionMessage('Payment was deleted');
        (new AxisPaymentRecovery())->saveVerified($this->order());
    }

    public function test_csv_preserves_text_order_id_and_payment_timestamp(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'axis-test-');
        try {
            file_put_contents($file, "order_id,amount,member_code,paid_at\n529271946454695000,1186.76,D077,2026-01-10T14:05:00+05:30\n");
            $rows = iterator_to_array((new \App\Console\Commands\RecoverAxisPayments())->reportRows($file));
            $this->assertSame('529271946454695000', $rows[0]['order_id']);
            $this->assertSame('2026-01-10T14:05:00+05:30', $rows[0]['paid_at']);
        } finally {
            unlink($file);
        }
    }

    private function stageReview(AxisPaymentRecovery $service, array $order): array
    {
        config(['cache.default' => 'array']);
        $service->saveVerified($order, [], true);
        $item = $service->preview();
        \Illuminate\Support\Facades\Cache::put('axis-recovery-preview', ['id' => 'test-preview', 'items' => [$item]], 60);
        return $item;
    }

    public function test_confirmation_inserts_only_after_preview_and_cannot_be_replayed(): void
    {
        $service = \Mockery::mock(AxisPaymentRecovery::class)->makePartial();
        $this->stageReview($service, $this->order());
        $this->assertSame(0, DB::table('payu_transactions')->count());
        $service->shouldReceive('recover')->once()->with('order_recovery', [], true)
            ->andReturnUsing(function () use ($service) { return $service->saveVerified($this->order(), [], true); });
        $review = new \App\Services\AxisRecoveryReview();
        $counts = $review->confirm('test-preview', $service);
        $this->assertSame(1, $counts['inserted']);
        $this->assertSame(1, DB::table('payu_transactions')->count());
        $this->expectExceptionMessage('expired or was already applied');
        $review->confirm('test-preview', $service);
    }

    public function test_confirmation_rejects_a_changed_local_payment(): void
    {
        $this->pending();
        $service = new AxisPaymentRecovery();
        $this->stageReview($service, $this->order());
        DB::table('payu_transactions')->update(['status' => 'failed']);
        try {
            (new \App\Services\AxisRecoveryReview())->confirm('test-preview', $service);
            $this->fail('Expected stale preview rejection');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('changed after preview', $e->getMessage());
        }
        $this->assertSame('failed', DB::table('payu_transactions')->value('status'));
    }

    public function test_confirmation_ignores_payment_completed_by_callback(): void
    {
        $this->pending();
        $service = new AxisPaymentRecovery();
        $this->stageReview($service, $this->order());
        DB::table('payu_transactions')->update(['status' => 'successful']);
        $counts = (new \App\Services\AxisRecoveryReview())->confirm('test-preview', $service);
        $this->assertSame(1, $counts['ignored']);
        $this->assertSame(0, $counts['updated']);
    }

    public function test_confirmation_rejects_changed_axis_details_without_writes(): void
    {
        $service = \Mockery::mock(AxisPaymentRecovery::class)->makePartial();
        $this->stageReview($service, $this->order());
        $service->shouldReceive('recover')->once()->andReturnUsing(function () use ($service) {
            return $service->saveVerified($this->order(['amount' => '1200.00']), [], true);
        });
        try {
            (new \App\Services\AxisRecoveryReview())->confirm('test-preview', $service);
            $this->fail('Expected Axis change rejection');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('details changed', $e->getMessage());
        }
        $this->assertSame(0, DB::table('payu_transactions')->count());
    }

    public function test_batch_confirmation_rolls_back_earlier_inserts_if_later_order_changes(): void
    {
        config(['cache.default' => 'array']);
        $service = \Mockery::mock(AxisPaymentRecovery::class)->makePartial();
        $first = $this->order();
        $second = $this->order(['orderId' => 'order_second', 'razorpay_payment' => ['id' => 'pay_second', 'order_id' => 'order_second', 'amount' => 118676]]);
        $service->saveVerified($first, [], true);
        $one = $service->preview();
        $service->saveVerified($second, [], true);
        $two = $service->preview();
        \Illuminate\Support\Facades\Cache::put('axis-recovery-preview', ['id' => 'batch', 'items' => [$one, $two]], 60);
        $service->shouldReceive('recover')->with('order_recovery', [], true)->once()
            ->andReturnUsing(function () use ($service, $first) { return $service->saveVerified($first, [], true); });
        $service->shouldReceive('recover')->with('order_second', [], true)->once()
            ->andReturnUsing(function () use ($service, $second) {
                $second['amount'] = '2000.00';
                return $service->saveVerified($second, [], true);
            });
        try {
            (new \App\Services\AxisRecoveryReview())->confirm('batch', $service);
            $this->fail('Expected batch rollback');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('details changed', $e->getMessage());
        }
        $this->assertSame(0, DB::table('payu_transactions')->count());
    }

    public function test_informational_clubman_result_does_not_change_payment_confirmation(): void
    {
        $service = \Mockery::mock(AxisPaymentRecovery::class)->makePartial();
        $item = $this->stageReview($service, $this->order());
        $old = $item;
        $old['display']['clubman'] = ['status' => 'unknown', 'checked_at' => 'before'];
        \Illuminate\Support\Facades\Cache::put('axis-recovery-preview', ['id' => 'test-preview', 'items' => [$old]], 60);
        $fresh = $item;
        $fresh['display']['clubman'] = ['status' => 'found', 'checked_at' => 'after'];
        $service->shouldReceive('recover')->once()->with('order_recovery', [], true)->andReturn('would-insert');
        $service->shouldReceive('preview')->once()->andReturn($fresh);
        $counts = (new \App\Services\AxisRecoveryReview())->confirm('test-preview', $service);
        $this->assertSame(1, $counts['inserted']);
        $this->assertArrayNotHasKey('clubman', json_decode(DB::table('payu_transactions')->value('response'), true));
    }
}

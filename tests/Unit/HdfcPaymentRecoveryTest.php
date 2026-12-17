<?php

namespace Tests\Unit;

use App\Services\HdfcPaymentRecovery;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class HdfcPaymentRecoveryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $db = new Manager();
        $db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        DB::swap($db->getDatabaseManager());
        DB::statement('CREATE TABLE users (id INTEGER PRIMARY KEY, user_code TEXT, deleted_at TEXT)');
        DB::statement('CREATE TABLE payu_transactions (id INTEGER PRIMARY KEY, transaction_id TEXT UNIQUE, gateway TEXT, paid_for_id INTEGER, paid_for_type TEXT, body TEXT, response TEXT, status TEXT, paid_at TEXT, verified_at TEXT, created_at TEXT, updated_at TEXT, deleted_at TEXT, destination TEXT, hash TEXT, payment_source TEXT, clubman_status TEXT, clubman_unique_ref_id TEXT, clubman_checked_at TEXT)');
        DB::table('users')->insert(['id' => 1, 'user_code' => 'D077']);
        config(['hdfc_recovery.report_timezone' => 'Asia/Kolkata']);
        $this->mock(\App\Services\ClubmanPaymentLookup::class)->shouldReceive('checkVoucher')->andReturn(['status' => 'found', 'unique_ref_id' => 'HDFC/EXISTING']);
    }

    private function order(array $extra = []): array
    {
        return array_merge(['orderId' => 'order_recovery', 'amount' => '1186.76', 'status' => 'CHARGED',
            'currency' => 'INR', 'udf1' => 'D077', 'udf2' => '1',
            'paymentGatewayResponse' => ['created' => '2026-01-10T08:34:09Z']], $extra);
    }

    public function test_selected_hdfc_payment_posts_to_clubman_before_insert(): void
    {
        $service = \Mockery::mock(HdfcPaymentRecovery::class)->makePartial();
        $this->stageReview($service, $this->order());
        $service->shouldReceive('recover')->once()->andReturnUsing(function () use ($service) {
            return $service->saveVerified($this->order(), [], true);
        });
        $this->mock(\App\Services\ClubmanPaymentLookup::class)->shouldReceive('checkVoucher')
            ->with('D077', 'order_recovery', 1186.76)->once()->andReturn(['status' => 'not_found']);
        $this->mock(\App\Services\ClubmanPaymentPosting::class)->shouldReceive('post')
            ->with('D077', 'order_recovery', 1186.76, 'order_recovery', 'Recovered HDFC payment against outstanding', 'HDFC')
            ->once()->andReturnUsing(function () {
                $this->assertSame(0, DB::table('payu_transactions')->count());
                return ['UniqueRefId' => 'HDFC/NEW'];
            });
        (new \App\Services\HdfcRecoveryReview())->confirm('test-preview', $service, ['order_recovery']);
        $this->assertSame('HDFC/NEW', DB::table('payu_transactions')->value('clubman_unique_ref_id'));
        $this->assertSame('success', DB::table('payu_transactions')->value('clubman_status'));
    }

    public function test_unknown_clubman_result_blocks_hdfc_save(): void
    {
        $service = \Mockery::mock(HdfcPaymentRecovery::class)->makePartial();
        $this->stageReview($service, $this->order());
        $service->shouldReceive('recover')->once()->andReturnUsing(function () use ($service) {
            return $service->saveVerified($this->order(), [], true);
        });
        $this->mock(\App\Services\ClubmanPaymentLookup::class)->shouldReceive('checkVoucher')->andReturn(['status' => 'unknown']);
        $this->mock(\App\Services\ClubmanPaymentPosting::class)->shouldNotReceive('post');
        try {
            (new \App\Services\HdfcRecoveryReview())->confirm('test-preview', $service, ['order_recovery']);
            $this->fail('Expected Clubman verification failure.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Clubman could not verify', $exception->getMessage());
        }
        $this->assertSame(0, DB::table('payu_transactions')->count());
    }

    public function test_hdfc_selection_does_not_insert_unselected_records(): void
    {
        $service = \Mockery::mock(HdfcPaymentRecovery::class)->makePartial();
        $one = $this->stageReview($service, $this->order());
        $service->saveVerified($this->order(['orderId' => 'order_second']), [], true);
        \Illuminate\Support\Facades\Cache::put('hdfc-recovery-preview', ['id' => 'selection', 'items' => [$one, $service->preview()]], 60);
        $service->shouldReceive('recover')->with('order_recovery', [], true)->once()->andReturnUsing(function () use ($service) {
            return $service->saveVerified($this->order(), [], true);
        });
        (new \App\Services\HdfcRecoveryReview())->confirm('selection', $service, ['order_recovery']);
        $this->assertSame(1, DB::table('payu_transactions')->count());
        $this->assertSame('order_second', \Illuminate\Support\Facades\Cache::get('hdfc-recovery-preview')['items'][0]['display']['order_id']);
    }

    private function pending(): void
    {
        DB::table('payu_transactions')->insert(['transaction_id' => 'order_recovery', 'gateway' => 'HDFC SMART Pay',
            'paid_for_id' => 1, 'body' => serialize(['payload' => ['amount' => '1186.76']]),
            'status' => 'pending', 'created_at' => '2026-01-10 14:00:00']);
    }

    public function test_missing_payment_is_inserted_with_original_payment_time_and_repeat_is_ignored(): void
    {
        $service = new HdfcPaymentRecovery();
        $this->assertSame('inserted', $service->saveVerified($this->order()));
        $this->assertSame('ignored', $service->saveVerified($this->order()));
        $this->assertSame(1, DB::table('payu_transactions')->count());
        $row = DB::table('payu_transactions')->first();
        $this->assertSame('2026-01-10 14:04:09', $row->paid_at);
        $this->assertSame($row->paid_at, $row->created_at);
        $this->assertEquals(1186.76, json_decode($row->response, true)['amount']);
    }

    public function test_pending_payment_is_updated_instead_of_duplicated(): void
    {
        $this->pending();
        $this->assertSame('updated', (new HdfcPaymentRecovery())->saveVerified($this->order()));
        $this->assertSame(1, DB::table('payu_transactions')->count());
        $this->assertSame('successful', DB::table('payu_transactions')->value('status'));
        $this->assertSame('2026-01-10 14:00:00', DB::table('payu_transactions')->value('created_at'));
    }

    public function test_non_success_is_not_saved(): void
    {
        $this->assertSame('not-successful', (new HdfcPaymentRecovery())->saveVerified($this->order(['status' => 'PENDING'])));
        $this->assertSame(0, DB::table('payu_transactions')->count());
    }

    public function test_mismatched_amount_is_rejected_without_writes(): void
    {
        $this->pending();
        try {
            (new HdfcPaymentRecovery())->saveVerified($this->order(['amount' => '2000.00']));
            $this->fail('Expected mismatch');
        } catch (\RuntimeException $e) {
            $this->assertSame('HDFC/report amount mismatch.', $e->getMessage());
        }
        $this->assertSame('pending', DB::table('payu_transactions')->value('status'));
    }

    public function test_missing_payment_date_is_not_replaced_with_recovery_time(): void
    {
        $this->expectExceptionMessage('Payment timestamp missing');
        (new HdfcPaymentRecovery())->saveVerified($this->order(['paymentGatewayResponse' => []]));
    }

    public function test_csv_payment_date_and_member_are_checked(): void
    {
        $service = new HdfcPaymentRecovery();
        $this->assertSame('inserted', $service->saveVerified($this->order(), [
            'member_code' => 'D077', 'amount' => '1186.76', 'paid_at' => '2026-01-10T14:05:00+05:30',
        ]));
        $this->assertSame('2026-01-10 14:05:00', DB::table('payu_transactions')->value('paid_at'));
    }

    public function test_dry_run_does_not_insert(): void
    {
        $this->assertSame('would-insert', (new HdfcPaymentRecovery())->saveVerified($this->order(), [], true));
        $this->assertSame(0, DB::table('payu_transactions')->count());
    }

    public function test_member_mismatch_is_rejected(): void
    {
        $this->expectExceptionMessage('member mismatch');
        (new HdfcPaymentRecovery())->saveVerified($this->order(['udf1' => 'WRONG']));
    }

    public function test_existing_success_is_ignored_before_any_gateway_request(): void
    {
        $this->pending();
        DB::table('payu_transactions')->update(['status' => 'successful']);
        $this->assertSame('ignored', (new HdfcPaymentRecovery())->recover('order_recovery'));
    }

    public function test_invalid_payment_date_is_rejected(): void
    {
        $this->expectExceptionMessage('Invalid payment date');
        (new HdfcPaymentRecovery())->saveVerified($this->order(), ['paid_at' => '2026-02-30T08:00:00Z']);
    }

    public function test_deleted_payment_is_not_restored(): void
    {
        $this->pending();
        DB::table('payu_transactions')->update(['deleted_at' => '2026-01-11 00:00:00']);
        $this->expectExceptionMessage('Payment was deleted');
        (new HdfcPaymentRecovery())->saveVerified($this->order());
    }

    public function test_csv_preserves_text_order_id_and_payment_timestamp(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'hdfc-test-');
        try {
            file_put_contents($file, "order_id,amount,member_code,paid_at\n529271946454695000,1186.76,D077,2026-01-10T14:05:00+05:30\n");
            $rows = iterator_to_array((new \App\Console\Commands\RecoverHdfcPayments())->reportRows($file));
            $this->assertSame('529271946454695000', $rows[0]['order_id']);
            $this->assertSame('2026-01-10T14:05:00+05:30', $rows[0]['paid_at']);
        } finally {
            unlink($file);
        }
    }

    private function stageReview(HdfcPaymentRecovery $service, array $order): array
    {
        config(['cache.default' => 'array']);
        $service->saveVerified($order, [], true);
        $item = $service->preview();
        \Illuminate\Support\Facades\Cache::put('hdfc-recovery-preview', ['id' => 'test-preview', 'items' => [$item]], 60);
        return $item;
    }

    public function test_confirmation_inserts_only_after_preview_and_cannot_be_replayed(): void
    {
        $service = \Mockery::mock(HdfcPaymentRecovery::class)->makePartial();
        $this->stageReview($service, $this->order());
        $this->assertSame(0, DB::table('payu_transactions')->count());
        $service->shouldReceive('recover')->once()->with('order_recovery', [], true)
            ->andReturnUsing(function () use ($service) { return $service->saveVerified($this->order(), [], true); });
        $review = new \App\Services\HdfcRecoveryReview();
        $counts = $review->confirm('test-preview', $service);
        $this->assertSame(1, $counts['inserted']);
        $this->assertSame(1, DB::table('payu_transactions')->count());
        $this->expectExceptionMessage('expired or was already applied');
        $review->confirm('test-preview', $service);
    }

    public function test_confirmation_rejects_a_changed_local_payment(): void
    {
        $this->pending();
        $service = new HdfcPaymentRecovery();
        $this->stageReview($service, $this->order());
        DB::table('payu_transactions')->update(['status' => 'failed']);
        try {
            (new \App\Services\HdfcRecoveryReview())->confirm('test-preview', $service);
            $this->fail('Expected stale preview rejection');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('changed after preview', $e->getMessage());
        }
        $this->assertSame('failed', DB::table('payu_transactions')->value('status'));
    }

    public function test_confirmation_ignores_payment_completed_by_callback(): void
    {
        $this->pending();
        $service = new HdfcPaymentRecovery();
        $this->stageReview($service, $this->order());
        DB::table('payu_transactions')->update(['status' => 'successful']);
        $counts = (new \App\Services\HdfcRecoveryReview())->confirm('test-preview', $service);
        $this->assertSame(1, $counts['ignored']);
        $this->assertSame(0, $counts['updated']);
    }

    public function test_confirmation_rejects_changed_hdfc_details_without_writes(): void
    {
        $service = \Mockery::mock(HdfcPaymentRecovery::class)->makePartial();
        $this->stageReview($service, $this->order());
        $service->shouldReceive('recover')->once()->andReturnUsing(function () use ($service) {
            return $service->saveVerified($this->order(['amount' => '1200.00']), [], true);
        });
        try {
            (new \App\Services\HdfcRecoveryReview())->confirm('test-preview', $service);
            $this->fail('Expected HDFC change rejection');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('details changed', $e->getMessage());
        }
        $this->assertSame(0, DB::table('payu_transactions')->count());
    }

    public function test_batch_confirmation_rolls_back_earlier_inserts_if_later_order_changes(): void
    {
        config(['cache.default' => 'array']);
        $service = \Mockery::mock(HdfcPaymentRecovery::class)->makePartial();
        $first = $this->order();
        $second = $this->order(['orderId' => 'order_second']);
        $service->saveVerified($first, [], true);
        $one = $service->preview();
        $service->saveVerified($second, [], true);
        $two = $service->preview();
        \Illuminate\Support\Facades\Cache::put('hdfc-recovery-preview', ['id' => 'batch', 'items' => [$one, $two]], 60);
        $service->shouldReceive('recover')->with('order_recovery', [], true)->once()
            ->andReturnUsing(function () use ($service, $first) { return $service->saveVerified($first, [], true); });
        $service->shouldReceive('recover')->with('order_second', [], true)->once()
            ->andReturnUsing(function () use ($service, $second) {
                $second['amount'] = '2000.00';
                return $service->saveVerified($second, [], true);
            });
        try {
            (new \App\Services\HdfcRecoveryReview())->confirm('batch', $service);
            $this->fail('Expected batch rollback');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('details changed', $e->getMessage());
        }
        $this->assertSame(0, DB::table('payu_transactions')->count());
    }

    public function test_informational_clubman_result_does_not_change_payment_confirmation(): void
    {
        $service = \Mockery::mock(HdfcPaymentRecovery::class)->makePartial();
        $item = $this->stageReview($service, $this->order());
        $old = $item;
        $old['display']['clubman'] = ['status' => 'unknown', 'checked_at' => 'before'];
        \Illuminate\Support\Facades\Cache::put('hdfc-recovery-preview', ['id' => 'test-preview', 'items' => [$old]], 60);
        $fresh = $item;
        $fresh['display']['clubman'] = ['status' => 'found', 'checked_at' => 'after'];
        $service->shouldReceive('recover')->once()->with('order_recovery', [], true)->andReturn('would-insert');
        $service->shouldReceive('preview')->once()->andReturn($fresh);
        $counts = (new \App\Services\HdfcRecoveryReview())->confirm('test-preview', $service);
        $this->assertSame(1, $counts['inserted']);
        $this->assertArrayNotHasKey('clubman', json_decode(DB::table('payu_transactions')->value('response'), true));
    }
}

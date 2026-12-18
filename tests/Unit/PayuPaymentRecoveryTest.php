<?php

namespace Tests\Unit;

use App\Services\ClubmanPaymentLookup;
use App\Services\ClubmanPaymentPosting;
use App\Services\PayuPaymentRecovery;
use App\Services\PayuRecoveryReview;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class PayuPaymentRecoveryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        DB::statement('CREATE TABLE users (id INTEGER PRIMARY KEY, user_code TEXT, name TEXT, deleted_at TEXT)');
        DB::statement('CREATE TABLE payu_transactions (id INTEGER PRIMARY KEY, transaction_id TEXT UNIQUE, gateway TEXT, paid_for_id INTEGER, paid_for_type TEXT, body TEXT, response TEXT, status TEXT, paid_at TEXT, verified_at TEXT, created_at TEXT, updated_at TEXT, deleted_at TEXT, destination TEXT, hash TEXT, payment_source TEXT, clubman_status TEXT, clubman_unique_ref_id TEXT, clubman_checked_at TEXT)');
        DB::table('users')->insert(['id' => 1, 'user_code' => 'M1', 'name' => 'Member']);
        config(['cache.default' => 'array', 'payu_recovery.gateway' => 'biz',
            'payu.gateways.biz' => new \Tzsk\Payu\Gateway\PayuBiz(['key' => 'testkey', 'salt' => 'testsalt', 'mode' => 'test'])]);
        Cache::flush();
        $this->mock(ClubmanPaymentLookup::class)->shouldReceive('checkVoucher')->andReturn(['status' => 'not_found']);
    }

    private function payment(array $changes = []): array
    {
        return array_merge(['txnid' => 'TX1', 'mihpayid' => '123456789', 'status' => 'success',
            'unmappedstatus' => 'captured', 'amt' => '123.45', 'udf1' => '1', 'addedon' => '2026-01-01 12:00:00'], $changes);
    }

    private function gateway(array $changes = []): PayuPaymentRecovery
    {
        Http::fake(['*' => Http::response(['status' => 1, 'transaction_details' => ['TX1' => $this->payment($changes)]])]);
        return new PayuPaymentRecovery();
    }

    public function test_preview_verifies_hash_and_does_not_write(): void
    {
        $service = $this->gateway();
        $this->assertSame('would-insert', $service->recover('TX1', [], true));
        $this->assertSame('123.45', $service->preview()['display']['amount']);
        $this->assertSame(0, DB::table('payu_transactions')->count());
        Http::assertSent(function ($request) {
            return $request['command'] === 'verify_payment' && $request['hash'] === hash('sha512', 'testkey|verify_payment|TX1|testsalt');
        });
    }

    public function test_confirmation_posts_clubman_before_database_insert_and_is_repeat_safe(): void
    {
        $service = $this->gateway();
        $service->recover('TX1', [], true);
        $id = (string) Str::uuid();
        Cache::put('payu-recovery-preview', ['id' => $id, 'items' => [$service->preview()]], 600);
        $this->mock(ClubmanPaymentPosting::class)->shouldReceive('post')->once()->andReturnUsing(function () {
            $this->assertSame(0, DB::table('payu_transactions')->count());
            return ['UniqueRefId' => 'CLUB1'];
        });
        $counts = (new PayuRecoveryReview())->confirm($id, $service, ['TX1']);
        $this->assertSame(1, $counts['inserted']);
        $row = DB::table('payu_transactions')->first();
        $this->assertSame('successful', $row->status);
        $this->assertSame('CLUB1', $row->clubman_unique_ref_id);
        $this->assertSame('2026-01-01 12:00:00', $row->paid_at);
        $this->assertSame('ignored', $service->recover('TX1', [], true));
    }

    public function test_clubman_failure_leaves_database_unchanged_and_preview_available(): void
    {
        $service = $this->gateway();
        $service->recover('TX1', [], true);
        $id = (string) Str::uuid();
        Cache::put('payu-recovery-preview', ['id' => $id, 'items' => [$service->preview()]], 600);
        $this->mock(ClubmanPaymentPosting::class)->shouldReceive('post')->once()->andThrow(new RuntimeException('Unavailable'));
        try {
            (new PayuRecoveryReview())->confirm($id, $service, ['TX1']);
            $this->fail('Confirmation must fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Unavailable', $exception->getMessage());
        }
        $this->assertSame(0, DB::table('payu_transactions')->count());
        $this->assertTrue(Cache::has('payu-recovery-preview'));
    }

    public function test_authorized_payment_is_not_recovered(): void
    {
        $this->assertSame('not-successful', $this->gateway(['unmappedstatus' => 'auth'])->recover('TX1', [], true));
    }

    public function test_unknown_member_is_rejected(): void
    {
        $this->expectException(RuntimeException::class);
        $this->gateway(['udf1' => '99'])->recover('TX1', [], true);
    }

    public function test_mobile_membership_code_is_matched_to_user(): void
    {
        DB::table('users')->where('id', 1)->update(['user_code' => 'S229']);
        $service = $this->gateway(['udf1' => 'S229', 'udf2' => 'Member', 'productinfo' => 'S229']);
        $this->assertSame('would-insert', $service->recover('TX1', [], true));
        $this->assertSame('S229', $service->preview()['display']['member_code']);
        $this->assertSame('inserted', $service->saveVerified($service->preview()['order'], [], false, 'CLUB1'));
        $this->assertSame(1, (int) DB::table('payu_transactions')->value('paid_for_id'));
    }

    public function test_member_code_conflicting_with_local_owner_is_rejected(): void
    {
        DB::table('users')->insert(['id' => 2, 'user_code' => 'S229', 'name' => 'Other member']);
        DB::table('payu_transactions')->insert(['transaction_id' => 'TX1', 'gateway' => 'PayU',
            'paid_for_id' => 1, 'paid_for_type' => \App\Models\User::class, 'status' => 'pending']);
        $this->expectException(RuntimeException::class);
        $this->gateway(['udf1' => 'S229'])->recover('TX1', [], true);
    }

    public function test_ambiguous_numeric_member_code_is_rejected(): void
    {
        DB::table('users')->insert(['id' => 2, 'user_code' => '1', 'name' => 'Other member']);
        $this->expectException(RuntimeException::class);
        $this->gateway(['udf1' => '1'])->recover('TX1', [], true);
    }

    public function test_missing_clubman_reference_blocks_save(): void
    {
        $service = $this->gateway();
        $service->recover('TX1', [], true);
        $this->expectException(RuntimeException::class);
        $service->saveVerified($service->preview()['order'], [], false);
    }

    public function test_legacy_web_gateway_and_amount_are_supported(): void
    {
        DB::table('payu_transactions')->insert(['transaction_id' => 'TX1', 'gateway' => serialize(config('payu.gateways.biz')),
            'paid_for_id' => 1, 'paid_for_type' => \App\Models\User::class, 'status' => 'pending',
            'body' => serialize(\Tzsk\Payu\Concerns\Transaction::make('TX1')->charge(123.45))]);
        $this->assertSame('would-update', $this->gateway()->recover('TX1', [], true));
        DB::table('payu_transactions')->where('transaction_id', 'TX1')->update([
            'body' => serialize(\Tzsk\Payu\Concerns\Transaction::make('TX1')->charge(123.46)),
        ]);
        $this->expectException(RuntimeException::class);
        (new PayuPaymentRecovery())->recover('TX1', [], true);
    }

    public function test_discovery_pages_until_empty_and_returns_only_captured_payments(): void
    {
        Http::fakeSequence()->push(['status' => 1, 'Transaction_details' => [
            ['txnid' => 'TX1', 'status' => 'captured'], ['txnid' => 'TX2', 'status' => 'failed']]])
            ->push(['status' => 1, 'Transaction_details' => []]);
        $this->assertSame(['TX1'], iterator_to_array((new PayuPaymentRecovery())->capturedPaymentIds(1,
            ['date_from' => '2026-01-01', 'date_to' => '2026-01-01'])));
        Http::assertSentCount(2);
    }

    public function test_admin_command_publishes_preview_without_saving_payments(): void
    {
        Http::fake(function ($request) {
            if ($request['command'] === 'verify_payment') {
                return Http::response(['status' => 1, 'transaction_details' => ['TX1' => $this->payment()]]);
            }
            return Http::response(['status' => 1, 'Transaction_details' => $request['var3'] == 1
                ? [['txnid' => 'TX1', 'status' => 'captured']] : []]);
        });
        $this->artisan('payments:recover-payu', ['--preview' => true, '--from' => '2026-01-01', '--to' => '2026-01-01'])->assertExitCode(0);
        $this->assertSame(0, DB::table('payu_transactions')->count());
        $this->assertCount(1, Cache::get('payu-recovery-preview')['items']);
        $this->assertSame('awaiting-confirmation', Cache::get('payu-recovery-status')['state']);
        $this->assertTrue(\Illuminate\Support\Facades\Route::has('admin.payments.payuConfirm'));
        $compiled = app('blade.compiler')->compileString(file_get_contents(resource_path('views/admin/payments/index.blade.php')));
        $this->assertStringContainsString('payu-check-form', $compiled);
        $this->assertStringContainsString('admin.payments.payuConfirm', $compiled);
    }

    public function test_payment_changed_after_preview_is_not_saved_or_posted(): void
    {
        $service = $this->gateway();
        $service->recover('TX1', [], true);
        $id = (string) Str::uuid();
        Cache::put('payu-recovery-preview', ['id' => $id, 'items' => [$service->preview()]], 600);
        DB::table('payu_transactions')->insert(['transaction_id' => 'TX1', 'gateway' => 'PayU', 'status' => 'pending']);
        $this->mock(ClubmanPaymentPosting::class)->shouldNotReceive('post');
        $this->expectException(RuntimeException::class);
        (new PayuRecoveryReview())->confirm($id, $service, ['TX1']);
    }

    public function test_existing_clubman_payment_reuses_reference(): void
    {
        $this->mock(ClubmanPaymentLookup::class)->shouldReceive('checkVoucher')
            ->andReturn(['status' => 'found', 'unique_ref_id' => 'EXISTING1']);
        $this->mock(ClubmanPaymentPosting::class)->shouldNotReceive('post');
        $service = $this->gateway();
        $service->recover('TX1', [], true);
        $this->assertSame('EXISTING1', $service->confirmClubman($service->preview()));
    }
}

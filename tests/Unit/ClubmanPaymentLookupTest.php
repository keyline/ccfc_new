<?php

namespace Tests\Unit;

use App\Services\ClubmanAccessToken;
use App\Services\ClubmanPaymentLookup;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ClubmanPaymentLookupTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.clubman.payment_lookup_url' => 'https://clubman.test/Api/MemberTransactionMonthly/POST',
            'services.clubman.payment_voucher_lookup_url' => 'https://clubman.test/api/Payment',
            'services.clubman.payment_lookup_month_format' => 'F-Y',
            'services.clubman.payment_lookup_reference_fields' => ['VoucherNo', 'InstrumentNo'],
            'services.clubman.payment_lookup_amount_fields' => ['Amount', 'CreditAmount', 'Credit']]);
    }

    private function service(): ClubmanPaymentLookup
    {
        $tokens = \Mockery::mock(ClubmanAccessToken::class);
        $tokens->shouldReceive('get')->andReturn('test-token');
        $tokens->shouldReceive('canRefresh')->andReturn(false);
        return new ClubmanPaymentLookup($tokens);
    }

    public function test_voucher_lookup_uses_read_only_get_and_confirms_member_amount_and_reference(): void
    {
        Http::fake(['*' => Http::response(['Status' => 'success', 'VoucherNo' => 'pay_test',
            'MemberId' => 'S229', 'Amount' => '6579.00', 'UniqueRefId' => 'HDF/123'])]);
        $result = $this->service()->checkVoucher('S229', 'pay_test', 6579);
        $this->assertSame('found', $result['status']);
        $this->assertSame('HDF/123', $result['unique_ref_id']);
        Http::assertSent(function ($request) {
            return $request->method() === 'GET' && $request->url() === 'https://clubman.test/api/Payment?voucherno=pay_test'
                && $request->hasHeader('Authorization', 'Bearer test-token');
        });
        Http::assertSentCount(1);
    }

    /** @dataProvider voucherCases */
    public function test_voucher_lookup_distinguishes_absence_from_errors(array $payload, int $httpStatus, string $expected): void
    {
        Http::fake(['*' => Http::response($payload, $httpStatus)]);
        $this->assertSame($expected, $this->service()->checkVoucher('S229', 'pay_test', 6579)['status']);
    }

    public function voucherCases(): array
    {
        $found = ['Status' => 'success', 'VoucherNo' => 'pay_test', 'MemberId' => 'S229', 'Amount' => 6579, 'UniqueRefId' => 'HDF/123'];
        return [
            'explicit missing' => [['Status' => 'failure', 'StatusMessage' => 'Payment not found.'], 200, 'not_found'],
            'missing status' => [['Status' => 'not_found'], 200, 'not_found'],
            'authentication failure' => [['Status' => 'failure', 'StatusMessage' => 'Invalid token'], 200, 'unknown'],
            'http404 is not proof' => [[], 404, 'unknown'],
            'server failure' => [[], 500, 'unknown'],
            'empty response' => [[], 200, 'unknown'],
            'missing reference' => [array_merge($found, ['UniqueRefId' => ' ']), 200, 'unknown'],
            'wrong voucher' => [array_merge($found, ['VoucherNo' => 'other']), 200, 'unknown'],
            'wrong member' => [array_merge($found, ['MemberId' => 'OTHER']), 200, 'unknown'],
            'wrong amount' => [array_merge($found, ['Amount' => 10]), 200, 'unknown'],
            'contradictory absence' => [array_merge($found, ['Status' => 'not_found']), 200, 'unknown'],
        ];
    }

    public function test_voucher_lookup_refreshes_an_expired_token_once(): void
    {
        Http::fake(['*' => Http::sequence()->push([], 401)->push(['Status' => 'success',
            'VoucherNo' => 'pay_test', 'MemberId' => 'S229', 'Amount' => 6579, 'UniqueRefId' => 'REF/1'])]);
        $tokens = \Mockery::mock(ClubmanAccessToken::class);
        $tokens->shouldReceive('get')->withNoArgs()->once()->andReturn('old');
        $tokens->shouldReceive('canRefresh')->once()->andReturn(true);
        $tokens->shouldReceive('forget')->once();
        $tokens->shouldReceive('get')->with(true)->once()->andReturn('new');
        $this->assertSame('found', (new ClubmanPaymentLookup($tokens))->checkVoucher('S229', 'pay_test', 6579)['status']);
        Http::assertSentCount(2);
        Http::assertSent(function ($request) { return $request->hasHeader('Authorization', 'Bearer new'); });
    }

    public function test_exact_reference_and_amount_are_found_with_member_scoped_request(): void
    {
        Http::fake(['*' => Http::response(['Result' => 'success', 'data' => [
            ['MemberId' => 'D077', 'VoucherNo' => 'order_1', 'Amount' => '1186.76'],
        ]])]);
        $result = $this->service()->check('D077', 'order_1', 1186.76, '2026-12-10 08:34:09');
        $this->assertSame('found', $result['status']);
        $this->assertSame('order_1', $result['reference']);
        Http::assertSent(function ($request) {
            return $request->method() === 'POST' && strpos($request->url(), 'mcode=D077') !== false
                && strpos($request->url(), 'month=December-2026') !== false
                && $request['mcode'] === 'D077' && $request->hasHeader('Authorization', 'Bearer test-token');
        });
        Http::assertSentCount(1);
    }

    /** @dataProvider transactionCases */
    public function test_lookup_does_not_guess_payment_status(array $rows, string $expected): void
    {
        Http::fake(['*' => Http::response(['Result' => 'success', 'data' => $rows])]);
        $this->assertSame($expected, $this->service()->check('D077', 'order_1', 1186.76, '2026-12-10 08:34:09')['status']);
    }

    public function transactionCases(): array
    {
        return [
            'same amount with another reference' => [[['VoucherNo' => 'other', 'Amount' => 1186.76]], 'not_found'],
            'empty returned month' => [[], 'not_found'],
            'invoice without payment references' => [[['BillNo' => 'order_1', 'Amount' => 1186.76]], 'unknown'],
            'wrong amount' => [[['VoucherNo' => 'order_1', 'Amount' => 100]], 'unknown'],
            'wrong member' => [[['MemberId' => 'OTHER', 'VoucherNo' => 'order_1', 'Amount' => 1186.76]], 'unknown'],
            'case and underscore fields' => [[['instrument_no' => 'order_1', 'credit_amount' => '1186.76']], 'found'],
            'duplicate receipt reference' => [[['VoucherNo' => 'order_1', 'Amount' => 1186.76], ['VoucherNo' => 'order_1', 'Amount' => 1186.76]], 'unknown'],
            'reference must match exactly' => [[['VoucherNo' => 'prefix_order_1', 'Amount' => 1186.76]], 'not_found'],
            'rounded floating point reference' => [[['VoucherNo' => 529271946454695000.0, 'Amount' => 1186.76]], 'unknown'],
            'cancelled receipt is not confirmed as saved' => [[['VoucherNo' => 'order_1', 'Amount' => 1186.76, 'Status' => 'Cancelled']], 'unknown'],
        ];
    }

    public function test_http_failure_does_not_mean_payment_is_missing(): void
    {
        Http::fake(['*' => Http::response([], 500)]);
        $this->assertSame('unknown', $this->service()->check('D077', 'order_1', 1186.76, '2026-12-10 08:34:09')['status']);
    }

    public function test_rejected_and_partial_payloads_do_not_mean_payment_is_missing(): void
    {
        foreach ([['Result' => 'failure', 'data' => []], ['Result' => 'success'],
            ['Result' => 'success', 'data' => [], 'has_more' => true]] as $payload) {
            Http::swap(new \Illuminate\Http\Client\Factory());
            Http::fake(['*' => Http::response($payload)]);
            $this->assertSame('unknown', $this->service()->check('D077', 'order_1', 1186.76, '2026-12-10 08:34:09')['status']);
        }
    }

    public function test_token_is_refreshed_once_when_clubman_rejects_it(): void
    {
        $tokens = \Mockery::mock(ClubmanAccessToken::class);
        $tokens->shouldReceive('get')->withNoArgs()->once()->andReturn('old-token');
        $tokens->shouldReceive('canRefresh')->once()->andReturn(true);
        $tokens->shouldReceive('forget')->once();
        $tokens->shouldReceive('get')->with(true)->once()->andReturn('new-token');
        Http::fake(['*' => Http::sequence()->push([], 401)->push(['Result' => 'success', 'data' => [
            ['VoucherNo' => 'order_1', 'Amount' => 1186.76],
        ]])]);
        $this->assertSame('found', (new ClubmanPaymentLookup($tokens))->check('D077', 'order_1', 1186.76, '2026-12-10 08:34:09')['status']);
        Http::assertSentCount(2);
    }
}

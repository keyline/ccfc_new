<?php

namespace Tests\Unit;

use App\Services\ClubmanPaymentLookup;
use App\Services\ClubmanPaymentPosting;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class RazorpayClubmanConfirmationTest extends TestCase
{
    public function test_existing_voucher_reuses_reference_without_posting(): void
    {
        $this->mock(ClubmanPaymentLookup::class)->shouldReceive('checkVoucher')
            ->once()->with('M1', 'pay_1', 100.0)
            ->andReturn(['status' => 'found', 'unique_ref_id' => 'REF1']);
        $posting = Mockery::mock(ClubmanPaymentPosting::class)->makePartial();
        $posting->shouldNotReceive('post');
        $this->assertSame('REF1', $posting->confirmRazorpay('M1', 'pay_1', 100));
    }

    public function test_missing_voucher_posts_and_returns_reference(): void
    {
        $this->mock(ClubmanPaymentLookup::class)->shouldReceive('checkVoucher')
            ->once()->andReturn(['status' => 'not_found']);
        $posting = Mockery::mock(ClubmanPaymentPosting::class)->makePartial();
        $posting->shouldReceive('post')->once()
            ->with('M1', 'pay_1', 100.0, 'pay_1', 'Razorpay payment against outstanding', 'Razorpay')
            ->andReturn(['UniqueRefId' => ' REF2 ']);
        $this->assertSame('REF2', $posting->confirmRazorpay('M1', 'pay_1', 100));
    }

    public function test_uncertain_lookup_does_not_post(): void
    {
        $this->mock(ClubmanPaymentLookup::class)->shouldReceive('checkVoucher')
            ->once()->andReturn(['status' => 'unknown']);
        $posting = Mockery::mock(ClubmanPaymentPosting::class)->makePartial();
        $posting->shouldNotReceive('post');
        $this->expectException(RuntimeException::class);
        $posting->confirmRazorpay('M1', 'pay_1', 100);
    }

    public function test_blank_reference_prevents_confirmation(): void
    {
        $this->mock(ClubmanPaymentLookup::class)->shouldReceive('checkVoucher')
            ->once()->andReturn(['status' => 'not_found']);
        $posting = Mockery::mock(ClubmanPaymentPosting::class)->makePartial();
        $posting->shouldReceive('post')->once()->andReturn(['UniqueRefId' => '']);
        $this->expectException(RuntimeException::class);
        $posting->confirmRazorpay('M1', 'pay_1', 100);
    }
}

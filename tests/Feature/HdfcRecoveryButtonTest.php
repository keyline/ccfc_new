<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\PaymentsController;
use App\Services\HdfcPaymentRecovery;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class HdfcRecoveryButtonTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
    }

    public function test_admin_button_requests_check_without_contacting_hdfc(): void
    {
        Gate::shouldReceive('denies')->once()->with('payment_edit')->andReturn(false);
        $this->mock(HdfcPaymentRecovery::class)->shouldNotReceive('recover');
        $response = (new PaymentsController())->recoverHdfc();
        $this->assertTrue(Cache::get('hdfc-recovery-requested'));
        $this->assertSame(route('admin.payments.index'), $response->getTargetUrl());
        $this->assertStringContainsString('No payments will be saved until you confirm', session('hdfc_recovery_notice'));
    }

    public function test_repeated_request_is_not_added_again(): void
    {
        Gate::shouldReceive('denies')->once()->with('payment_edit')->andReturn(false);
        Cache::put('hdfc-recovery-requested', true, 60);
        (new PaymentsController())->recoverHdfc();
        $this->assertStringContainsString('already requested or running', session('hdfc_recovery_notice'));
    }

    public function test_running_check_blocks_another_request(): void
    {
        Gate::shouldReceive('denies')->once()->with('payment_edit')->andReturn(false);
        Cache::put('hdfc-recovery-status', ['state' => 'running'], 60);
        (new PaymentsController())->recoverHdfc();
        $this->assertFalse(Cache::has('hdfc-recovery-requested'));
    }

    public function test_payment_edit_permission_is_required(): void
    {
        Gate::shouldReceive('denies')->once()->with('payment_edit')->andReturn(true);
        try {
            (new PaymentsController())->recoverHdfc();
            $this->fail('Expected forbidden response');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->assertFalse(Cache::has('hdfc-recovery-requested'));
    }

    public function test_recovery_command_publishes_result_counts_and_clears_request(): void
    {
        Cache::put('hdfc-recovery-requested', true, 60);
        $service = $this->mock(HdfcPaymentRecovery::class);
        $service->shouldReceive('recover')->once()
            ->with('order_test', [], true)->andReturn('would-update');
        $service->shouldReceive('preview')->andReturn(null);
        $this->assertSame(0, Artisan::call('payments:recover-hdfc', ['--order' => 'order_test']));
        $this->assertFalse(Cache::has('hdfc-recovery-requested'));
        $status = Cache::get('hdfc-recovery-status');
        $this->assertSame('awaiting-confirmation', $status['state']);
        $this->assertSame(1, $status['counts']['would-update']);
        $this->assertSame(0, $status['errors']);
    }

    public function test_failed_recovery_is_visible_and_releases_lock(): void
    {
        $this->mock(HdfcPaymentRecovery::class)->shouldReceive('recover')->once()
            ->andThrow(new \RuntimeException('HDFC unavailable'));
        Log::shouldReceive('error')->once();
        $this->assertSame(1, Artisan::call('payments:recover-hdfc', ['--order' => 'order_test']));
        $status = Cache::get('hdfc-recovery-status');
        $this->assertSame('awaiting-confirmation', $status['state']);
        $this->assertSame(1, $status['errors']);
        $lock = Cache::lock('hdfc-daily-payment-recovery', 60);
        $this->assertTrue($lock->get());
        $lock->release();
    }

    public function test_button_route_uses_post_and_admin_authentication(): void
    {
        $route = app('router')->getRoutes()->getByName('admin.payments.recoverHdfc');
        $this->assertSame(['POST'], $route->methods());
        $this->assertContains('auth', $route->middleware());
        $this->assertContains('web', $route->middleware());
    }

    public function test_preview_command_stages_review_without_saving(): void
    {
        $service = $this->mock(HdfcPaymentRecovery::class);
        $service->shouldReceive('recover')->once()->with('order_test', [], true)->andReturn('would-update');
        $service->shouldReceive('preview')->andReturn(['display' => ['order_id' => 'order_test'], 'order' => ['secret' => 'server-only']]);
        $this->assertSame(0, Artisan::call('payments:recover-hdfc', ['--order' => 'order_test', '--preview' => true]));
        $this->assertSame('awaiting-confirmation', Cache::get('hdfc-recovery-status')['state']);
        $this->assertCount(1, Cache::get('hdfc-recovery-preview')['items']);
        $service->shouldNotReceive('saveVerified');
    }

    public function test_preview_endpoint_exposes_only_display_fields(): void
    {
        Gate::shouldReceive('denies')->once()->with('payment_edit')->andReturn(false);
        Cache::put('hdfc-recovery-preview', ['id' => 'preview', 'items' => [
            ['display' => ['order_id' => 'order_test'], 'order' => ['secret' => 'server-only'], 'report' => ['private' => 'value']],
        ]], 60);
        $data = (new PaymentsController())->hdfcRecoveryPreview()->getData(true);
        $this->assertSame([['order_id' => 'order_test']], $data['items']);
        $this->assertStringNotContainsString('server-only', json_encode($data));
    }
}

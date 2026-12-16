<?php

namespace App\Console\Commands;

use App\Services\RazorpayPaymentRecovery;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class RecoverRazorpayPayments extends Command
{
    protected $signature = 'payments:recover-razorpay {--days= : Local lookback window} {--report= : CSV file} {--order= : Merchant order ID} {--dry-run : Verify without writes} {--preview : Prepare admin review without saving payments}';
    protected $description = 'Recover verified Razorpay successes, preserving the payment date';

    public function handle(RazorpayPaymentRecovery $recovery)
    {
        $lock = Cache::lock('razorpay-daily-payment-recovery', 86400);
        if (!$lock->get()) {
            $this->warn('Razorpay recovery is already running.');
            return 1;
        }
        $errors = 0;
        $counts = ['inserted' => 0, 'updated' => 0, 'ignored' => 0, 'not-successful' => 0];
        $items = [];
        $seen = [];
        $issues = [];
        $discovered = 0;
        // Recovery writes are available only through the confirmed admin preview.
        $previewMode = !$this->option('dry-run');
        $publishStatus = !$this->option('dry-run');
        if ($publishStatus) {
            Cache::forget('razorpay-recovery-requested');
            if ($previewMode) {
                Cache::forget('razorpay-recovery-preview');
            }
            Cache::put('razorpay-recovery-status', ['state' => 'running', 'started_at' => now()->toIso8601String()], now()->addDay());
        }
        $process = function ($id, $report = []) use ($recovery, &$errors, &$counts, &$items, &$seen, &$issues, $previewMode) {
            if (isset($seen[$id])) {
                return;
            }
            try {
                $result = $recovery->recover($id, $report, true);
                $seen[$id] = true;
                if ($previewMode && $recovery->preview()) {
                    $item = $recovery->preview();
                    $items[$item['display']['order_id']] = $item;
                }
                $counts[$result] = ($counts[$result] ?? 0) + 1;
                $this->line($id . ': ' . $result);
            } catch (\Throwable $e) {
                $errors++;
                if (count($issues) < 100) $issues[] = ['reference' => (string) $id, 'message' => $e->getMessage()];
                $this->error($id . ': ' . $e->getMessage());
                Log::error('Razorpay daily recovery failed', ['order_id' => $id, 'error' => $e->getMessage()]);
            }
        };
        try {
            if ($this->option('order')) {
                $process((string) $this->option('order'));
            } else {
                $files = $this->option('report') ? [$this->option('report')] :
                    (glob(rtrim(config('razorpay_recovery.report_directory'), '/\\') . '/*.csv') ?: []);
                foreach ($files as $file) {
                    foreach ($this->reportRows($file) as $row) {
                        $process($row['order_id'], $row);
                    }
                }
                $days = max(1, (int) ($this->option('days') ?: config('razorpay_recovery.lookback_days', 30)));
                try {
                    foreach ($recovery->capturedPaymentIds($days) as $paymentId) {
                        $discovered++;
                        $process($paymentId);
                    }
                } catch (\Throwable $e) {
                    $errors++;
                    $issues[] = ['reference' => 'Razorpay discovery', 'message' => $e->getMessage()];
                    $this->error('Razorpay discovery failed: ' . $e->getMessage());
                    Log::error('Razorpay discovery failed', ['error' => $e->getMessage()]);
                }
                DB::table('payu_transactions')->whereIn('gateway', ['Razor Pay', 'Razorpay'])->whereNull('deleted_at')
                    ->whereIn('status', ['pending', 'failed', 'invalid'])->where('created_at', '>=', now()->subDays($days))
                    ->orderBy('id')->chunkById(100, function ($rows) use ($process) {
                        foreach ($rows as $row) {
                            $process($row->transaction_id);
                        }
                    });
            }
        } catch (\Throwable $e) {
            $errors++;
            $issues[] = ['reference' => 'Recovery scan', 'message' => $e->getMessage()];
            $this->error($e->getMessage());
        } finally {
            if ($publishStatus) {
                if ($previewMode) {
                    Cache::put('razorpay-recovery-preview', ['id' => (string) \Illuminate\Support\Str::uuid(), 'items' => array_values($items)], now()->addMinutes(30));
                }
                Cache::put('razorpay-recovery-status', ['state' => $previewMode ? 'awaiting-confirmation' : ($errors ? 'completed-with-errors' : 'completed'),
                    'finished_at' => now()->toIso8601String(), 'counts' => $counts, 'errors' => $errors,
                    'discovered' => $discovered, 'issues' => array_slice($issues, 0, 100)], now()->addDays(7));
            }
            $lock->release();
        }
        return $errors ? 1 : 0;
    }

    public function reportRows(string $file): \Generator
    {
        $handle = fopen($file, 'r');
        if (!$handle) {
            throw new RuntimeException('Cannot open Razorpay report.');
        }
        try {
            $header = fgetcsv($handle);
            if (!$header) {
                throw new RuntimeException('Empty Razorpay report.');
            }
            $header = array_map('trim', $header);
            $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]);
            if (count(array_unique($header)) !== count($header) || array_diff(['order_id', 'amount', 'member_code', 'paid_at'], $header)) {
                throw new RuntimeException('CSV requires unique columns: order_id,amount,member_code,paid_at');
            }
            while (($values = fgetcsv($handle)) !== false) {
                if ($values === [null]) {
                    continue;
                }
                if (count($values) !== count($header)) {
                    throw new RuntimeException('Invalid Razorpay report row.');
                }
                $row = array_combine($header, array_map('trim', $values));
                foreach (['order_id', 'amount', 'member_code', 'paid_at'] as $field) {
                    if ($row[$field] === '') {
                        throw new RuntimeException('Razorpay report field missing: ' . $field);
                    }
                }
                yield $row;
            }
        } finally {
            fclose($handle);
        }
    }
}

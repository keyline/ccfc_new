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
    protected $signature = 'payments:recover-razorpay {--days= : Local lookback window} {--from= : Start date YYYY-MM-DD (IST)} {--to= : End date YYYY-MM-DD (IST)} {--report= : CSV file} {--order= : Merchant order ID} {--dry-run : Verify without writes} {--preview : Prepare admin review without saving payments}';
    protected $description = 'Recover verified Razorpay successes, preserving the payment date';

    public function handle(RazorpayPaymentRecovery $recovery)
    {
        $requested = $this->option('dry-run') ? [] : Cache::get('razorpay-recovery-requested', []);
        $input = ($this->option('from') || $this->option('to'))
            ? ['date_from' => $this->option('from'), 'date_to' => $this->option('to')]
            : (is_array($requested) ? $requested : []);
        $days = max(1, (int) ($this->option('days') ?: config('razorpay_recovery.lookback_days', 30)));
        try {
            $range = \App\Services\PaymentRecoveryDateRange::resolve($input, $days);
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->error(implode(' ', $exception->validator->errors()->all()));
            return 1;
        }
        [$rangeFrom, $rangeTo] = \App\Services\PaymentRecoveryDateRange::bounds($range);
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
        $checked = 0;
        $previewId = (string) \Illuminate\Support\Str::uuid();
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
        $publishProgress = function ($reference = 'Fetching Razorpay payments') use (&$items, &$counts, &$errors, &$issues, &$discovered, &$checked, $previewId, $publishStatus) {
            if (!$publishStatus) return;
            Cache::put('razorpay-recovery-preview', ['id' => $previewId, 'items' => array_values($items)], now()->addMinutes(30));
            Cache::put('razorpay-recovery-status', ['state' => 'running', 'heartbeat_at' => now()->toIso8601String(),
                'current_reference' => $reference, 'checked' => $checked, 'discovered' => $discovered,
                'counts' => $counts, 'errors' => $errors, 'issues' => array_slice($issues, 0, 100)], now()->addDay());
        };
        $publishProgress();
        $process = function ($id, $report = []) use ($recovery, &$errors, &$counts, &$items, &$seen, $rangeFrom, $rangeTo, $input, &$issues, &$checked, $publishProgress, $previewMode) {
            if (isset($seen[$id])) {
                return;
            }
            $publishProgress($id);
            try {
                $result = $recovery->recover($id, $report, true);
                $seen[$id] = true;
                if ($input && $recovery->preview()) {
                    $paidAt = \Carbon\Carbon::parse($recovery->preview()['display']['paid_at'], 'Asia/Kolkata');
                    if (!$paidAt->betweenIncluded($rangeFrom, $rangeTo)) return;
                }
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
            } finally {
                $checked++;
                $publishProgress($id);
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
                    foreach ($recovery->capturedPaymentIds($days, $range) as $paymentId) {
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
                    ->whereIn('status', ['pending', 'failed', 'invalid'])->whereBetween('created_at', [$rangeFrom->format('Y-m-d H:i:s'), $rangeTo->format('Y-m-d H:i:s')])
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
                    Cache::put('razorpay-recovery-preview', ['id' => $previewId, 'items' => array_values($items)], now()->addMinutes(30));
                }
                Cache::put('razorpay-recovery-status', ['state' => $previewMode ? 'awaiting-confirmation' : ($errors ? 'completed-with-errors' : 'completed'),
                    'finished_at' => now()->toIso8601String(), 'counts' => $counts, 'errors' => $errors,
                    'discovered' => $discovered, 'checked' => $checked, 'issues' => array_slice($issues, 0, 100)], now()->addDays(7));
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

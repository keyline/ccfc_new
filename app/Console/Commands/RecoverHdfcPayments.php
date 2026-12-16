<?php

namespace App\Console\Commands;

use App\Services\HdfcPaymentRecovery;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class RecoverHdfcPayments extends Command
{
    protected $signature = 'payments:recover-hdfc {--days= : Local lookback window} {--from= : Start date YYYY-MM-DD (IST)} {--to= : End date YYYY-MM-DD (IST)} {--report= : CSV file} {--order= : Merchant order ID} {--dry-run : Verify without writes} {--preview : Prepare admin review without saving payments}';
    protected $description = 'Recover verified HDFC Smart Pay successes, preserving the payment date';

    public function handle(HdfcPaymentRecovery $recovery)
    {
        $requested = $this->option('dry-run') ? [] : Cache::get('hdfc-recovery-requested', []);
        $input = ($this->option('from') || $this->option('to'))
            ? ['date_from' => $this->option('from'), 'date_to' => $this->option('to')]
            : (is_array($requested) ? $requested : []);
        $days = max(1, (int) ($this->option('days') ?: config('hdfc_recovery.lookback_days', 30)));
        try {
            $range = \App\Services\PaymentRecoveryDateRange::resolve($input, $days);
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->error(implode(' ', $exception->validator->errors()->all()));
            return 1;
        }
        [$rangeFrom, $rangeTo] = \App\Services\PaymentRecoveryDateRange::bounds($range);
        $lock = Cache::lock('hdfc-daily-payment-recovery', 86400);
        if (!$lock->get()) {
            $this->warn('HDFC recovery is already running.');
            return 1;
        }
        $errors = 0;
        $counts = ['inserted' => 0, 'updated' => 0, 'ignored' => 0, 'not-successful' => 0];
        $items = [];
        $seen = [];
        // Recovery writes are available only through the confirmed admin preview.
        $previewMode = !$this->option('dry-run');
        $publishStatus = !$this->option('dry-run');
        if ($publishStatus) {
            Cache::forget('hdfc-recovery-requested');
            if ($previewMode) {
                Cache::forget('hdfc-recovery-preview');
            }
            Cache::put('hdfc-recovery-status', ['state' => 'running', 'started_at' => now()->toIso8601String()], now()->addDay());
        }
        $process = function ($id, $report = []) use ($recovery, &$errors, &$counts, &$items, &$seen, $rangeFrom, $rangeTo, $input, $previewMode) {
            if (isset($seen[$id])) {
                return;
            }
            try {
                $result = $recovery->recover($id, $report, true);
                $seen[$id] = true;
                if ($input && $recovery->preview()) {
                    $paidAt = \Carbon\Carbon::parse($recovery->preview()['display']['paid_at'], 'Asia/Kolkata');
                    if (!$paidAt->betweenIncluded($rangeFrom, $rangeTo)) return;
                }
                if ($previewMode && $recovery->preview()) {
                    $items[] = $recovery->preview();
                }
                $counts[$result] = ($counts[$result] ?? 0) + 1;
                $this->line($id . ': ' . $result);
            } catch (\Throwable $e) {
                $errors++;
                $this->error($id . ': ' . $e->getMessage());
                Log::error('HDFC daily recovery failed', ['order_id' => $id, 'error' => $e->getMessage()]);
            }
        };
        try {
            if ($this->option('order')) {
                $process((string) $this->option('order'));
            } else {
                $files = $this->option('report') ? [$this->option('report')] :
                    (glob(rtrim(config('hdfc_recovery.report_directory'), '/\\') . '/*.csv') ?: []);
                foreach ($files as $file) {
                    foreach ($this->reportRows($file) as $row) {
                        $process($row['order_id'], $row);
                    }
                }
                $days = max(1, (int) ($this->option('days') ?: config('hdfc_recovery.lookback_days', 30)));
                DB::table('payu_transactions')->where('gateway', 'HDFC SMART Pay')->whereNull('deleted_at')
                    ->whereIn('status', ['pending', 'failed', 'invalid'])->whereBetween('created_at', [$rangeFrom->format('Y-m-d H:i:s'), $rangeTo->format('Y-m-d H:i:s')])
                    ->orderBy('id')->chunkById(100, function ($rows) use ($process) {
                        foreach ($rows as $row) {
                            $process($row->transaction_id);
                        }
                    });
            }
        } catch (\Throwable $e) {
            $errors++;
            $this->error($e->getMessage());
        } finally {
            if ($publishStatus) {
                if ($previewMode) {
                    Cache::put('hdfc-recovery-preview', ['id' => (string) \Illuminate\Support\Str::uuid(), 'items' => $items], now()->addMinutes(30));
                }
                Cache::put('hdfc-recovery-status', ['state' => $previewMode ? 'awaiting-confirmation' : ($errors ? 'completed-with-errors' : 'completed'),
                    'finished_at' => now()->toIso8601String(), 'counts' => $counts, 'errors' => $errors], now()->addDays(7));
            }
            $lock->release();
        }
        return $errors ? 1 : 0;
    }

    public function reportRows(string $file): \Generator
    {
        $handle = fopen($file, 'r');
        if (!$handle) {
            throw new RuntimeException('Cannot open HDFC report.');
        }
        try {
            $header = fgetcsv($handle);
            if (!$header) {
                throw new RuntimeException('Empty HDFC report.');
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
                    throw new RuntimeException('Invalid HDFC report row.');
                }
                $row = array_combine($header, array_map('trim', $values));
                foreach (['order_id', 'amount', 'member_code', 'paid_at'] as $field) {
                    if ($row[$field] === '') {
                        throw new RuntimeException('HDFC report field missing: ' . $field);
                    }
                }
                yield $row;
            }
        } finally {
            fclose($handle);
        }
    }
}

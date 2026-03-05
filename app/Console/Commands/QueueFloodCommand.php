<?php

namespace App\Console\Commands;

use App\Jobs\Order\GenerateInvoiceJob;
use App\Jobs\Order\ProcessFulfillmentJob;
use App\Jobs\Order\ProcessRefundJob;
use App\Jobs\Order\SendOrderConfirmationJob;
use App\Jobs\Order\WriteAuditLogJob;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;

/**
 * QueueFloodCommand — php artisan queue:flood
 *
 * Sprint 3 / S3.4 — RabbitMQ yük testi için toplu mesaj yayınlar.
 *
 * Kullanım:
 *   php artisan queue:flood                      # 1000 mesaj, karma
 *   php artisan queue:flood --count=50000        # 50k mesaj
 *   php artisan queue:flood --type=audit         # sadece audit job
 *   php artisan queue:flood --type=mixed         # tüm queue'lar
 *   php artisan queue:flood --batch=500 --dry    # dry-run (dispatch etmez)
 *
 * Queue dağılımı (mixed modda):
 *   invoice       → %20
 *   notification  → %20
 *   fulfillment   → %20
 *   refund        → %10
 *   audit         → %30
 */
class QueueFloodCommand extends Command
{
    protected $signature = 'queue:flood
        {--count=1000   : Gönderilecek toplam mesaj sayısı}
        {--type=mixed   : Job tipi (mixed|audit|invoice|notification|fulfillment|refund)}
        {--batch=100    : Tek seferde dispatch edilecek batch boyutu}
        {--dry          : Gerçekte dispatch etme, sadece sayım yap}
        {--sleep=0      : Batch\'ler arası bekleme (ms)}';

    protected $description = 'RabbitMQ yük testi için toplu mesaj yayınlar';

    // Queue dağılımı [0-99] aralığında ağırlıklı rastgele seçim
    private const JOB_WEIGHTS = [
        'invoice'      => 20,
        'notification' => 20,
        'fulfillment'  => 20,
        'refund'       => 10,
        'audit'        => 30,
    ];

    public function handle(): int
    {
        $count  = (int) $this->option('count');
        $type   = $this->option('type');
        $batch  = (int) $this->option('batch');
        $dry    = (bool) $this->option('dry');
        $sleep  = (int) $this->option('sleep');

        // Doğrulama
        if ($count < 1 || $count > 1_000_000) {
            $this->error('--count 1 ile 1.000.000 arasında olmalıdır.');
            return self::FAILURE;
        }

        $validTypes = array_merge(['mixed'], array_keys(self::JOB_WEIGHTS));
        if (! in_array($type, $validTypes)) {
            $this->error("Geçersiz --type. Seçenekler: " . implode(', ', $validTypes));
            return self::FAILURE;
        }

        $this->printHeader($count, $type, $dry);

        $startedAt  = microtime(true);
        $dispatched = 0;
        $batches    = (int) ceil($count / $batch);

        $progress = $this->output->createProgressBar($count);
        $progress->setFormat(
            " %current%/%max% [%bar%] %percent:3s%% | %elapsed:6s% | ~%estimated:-6s% | %memory:6s%\n"
        );
        $progress->start();

        for ($b = 0; $b < $batches; $b++) {
            $batchSize   = min($batch, $count - $dispatched);
            $batchJobs   = [];

            for ($i = 0; $i < $batchSize; $i++) {
                $jobType = ($type === 'mixed') ? $this->pickWeightedType() : $type;
                $job     = $this->makeJob($jobType, $dispatched + $i + 1);

                if (! $dry && $job !== null) {
                    dispatch($job);
                }

                if ($job !== null) {
                    $batchJobs[] = $jobType;
                }

                $progress->advance();
            }

            $dispatched += $batchSize;

            // Batch arası bekleme
            if ($sleep > 0 && $b < $batches - 1) {
                usleep($sleep * 1000);
            }
        }

        $progress->finish();
        $this->newLine(2);

        $elapsed  = round(microtime(true) - $startedAt, 2);
        $msgPerSec = $elapsed > 0 ? round($dispatched / $elapsed, 1) : 0;

        $this->printSummary($dispatched, $elapsed, $msgPerSec, $dry);

        return self::SUCCESS;
    }

    // ── Job fabrikası ─────────────────────────────────────────────────────────

    private function makeJob(string $type, int $seq): ?\Illuminate\Contracts\Queue\ShouldQueue
    {
        $fakeOrderId = $seq % 1000 ?: 1; // 1-1000 arası sahte order ID

        return match ($type) {
            'invoice' => new GenerateInvoiceJob(
                orderId: $fakeOrderId,
            ),

            'notification' => new SendOrderConfirmationJob(
                orderId: $fakeOrderId,
            ),

            'fulfillment' => new ProcessFulfillmentJob(
                orderId:       $fakeOrderId,
                transactionId: 'TXN-FLOOD-' . strtoupper(Str::random(8)),
            ),

            'refund' => new ProcessRefundJob(
                orderId: $fakeOrderId,
                reason:  'load_test_flood_seq_' . $seq,
            ),

            'audit' => new WriteAuditLogJob(
                eventType:  $this->randomAuditEvent(),
                entityType: $this->randomEntityType(),
                entityId:   $fakeOrderId,
                actorId:    random_int(1, 10),
                payload:    [
                    'flood_seq'  => $seq,
                    'test_batch' => true,
                    'source'     => 'queue:flood',
                ],
            ),

            default => null,
        };
    }

    // ── Yardımcılar ───────────────────────────────────────────────────────────

    private function pickWeightedType(): string
    {
        $rand = random_int(0, 99);
        $cumulative = 0;

        foreach (self::JOB_WEIGHTS as $type => $weight) {
            $cumulative += $weight;
            if ($rand < $cumulative) {
                return $type;
            }
        }

        return 'audit'; // fallback
    }

    private function randomAuditEvent(): string
    {
        return collect([
            'order.created', 'order.confirmed', 'order.processing',
            'order.shipped', 'order.delivered', 'order.cancelled',
            'payment.received', 'payment.failed',
            'stock.reserved', 'stock.released',
            'credit.checked', 'invoice.generated',
        ])->random();
    }

    private function randomEntityType(): string
    {
        return collect(['order', 'payment', 'stock', 'invoice', 'dealer'])->random();
    }

    private function printHeader(int $count, string $type, bool $dry): void
    {
        $this->newLine();
        $this->line('  <fg=cyan;options=bold>══════════════════════════════════════════</fg=cyan;options=bold>');
        $this->line('  <fg=cyan;options=bold>  Queue Flood — B2B E-Commerce Sprint 3   </fg=cyan;options=bold>');
        $this->line('  <fg=cyan;options=bold>══════════════════════════════════════════</fg=cyan;options=bold>');
        $this->newLine();
        $this->line("  Mesaj Sayısı  : <fg=yellow>{$count}</fg=yellow>");
        $this->line("  Tip           : <fg=yellow>{$type}</fg=yellow>");
        $this->line("  Mod           : " . ($dry ? '<fg=red>DRY-RUN (dispatch edilmez)</fg=red>' : '<fg=green>CANLI (RabbitMQ\'ya gönderir)</fg=green>'));

        if ($type === 'mixed') {
            $this->newLine();
            $this->line('  <fg=gray>Dağılım:</fg=gray>');
            foreach (self::JOB_WEIGHTS as $t => $w) {
                $bar = str_repeat('▓', (int)($w / 5));
                $this->line("    {$t}: <fg=yellow>{$w}%</fg=yellow> {$bar}");
            }
        }

        $this->newLine();
    }

    private function printSummary(int $dispatched, float $elapsed, float $msgPerSec, bool $dry): void
    {
        $status = $dry ? '<fg=yellow>DRY-RUN</fg=yellow>' : '<fg=green>TAMAMLANDI</fg=green>';

        $this->line("  Durum         : {$status}");
        $this->line("  Dispatch      : <fg=yellow>{$dispatched}</fg=yellow> mesaj");
        $this->line("  Süre          : <fg=yellow>{$elapsed}s</fg=yellow>");
        $this->line("  Hız           : <fg=yellow>{$msgPerSec} msg/s</fg=yellow>");

        if (! $dry) {
            $this->newLine();
            $this->line('  <fg=gray>Queue durumu için:</fg=gray>');
            $this->line('  <fg=cyan>  make queue-status</fg=cyan>');
            $this->line('  <fg=cyan>  make grafana</fg=cyan>  (RabbitMQ paneli)');
        }

        $this->newLine();
    }
}

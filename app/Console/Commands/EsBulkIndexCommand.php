<?php

namespace App\Console\Commands;

use App\Infrastructure\Services\Elasticsearch\ElasticsearchService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * EsBulkIndexCommand — php artisan elasticsearch:bulk-index
 *
 * Sprint 3 / S3.5 — Elasticsearch yazma hızı testi için
 * toplu sahte audit dokümanı yazar.
 *
 * Kullanım:
 *   php artisan elasticsearch:bulk-index                    # 10k dok, batch=1000
 *   php artisan elasticsearch:bulk-index --count=100000     # 100k dok
 *   php artisan elasticsearch:bulk-index --batch=500        # küçük batch
 *   php artisan elasticsearch:bulk-index --dry              # sadece sayım
 *   php artisan elasticsearch:bulk-index --index=my-index   # özel indeks
 */
class EsBulkIndexCommand extends Command
{
    protected $signature = 'elasticsearch:bulk-index
        {--count=10000  : Yazılacak toplam döküman sayısı}
        {--batch=1000   : Bulk request başına döküman sayısı}
        {--index=       : Hedef indeks (default: b2b-audit-YYYY.MM.DD)}
        {--dry          : ES\'e yazmadan performansı ölç}';

    protected $description = 'Elasticsearch bulk indexing hız testi';

    // Audit event tipleri
    private const EVENT_TYPES = [
        'order.created', 'order.confirmed', 'order.processing',
        'order.shipped', 'order.delivered', 'order.cancelled',
        'payment.received', 'payment.failed', 'payment.refunded',
        'stock.reserved', 'stock.released', 'stock.adjusted',
        'credit.checked', 'credit.exceeded', 'invoice.generated',
        'dealer.login', 'dealer.logout', 'admin.action',
    ];

    private const ENTITY_TYPES = ['order', 'payment', 'stock', 'invoice', 'dealer', 'product'];

    private const ACTOR_IDS = [1, 2, 3, 4, 5, 10, 15, 20];

    public function handle(ElasticsearchService $es): int
    {
        $count   = (int) $this->option('count');
        $batch   = (int) $this->option('batch');
        $dry     = (bool) $this->option('dry');
        $index   = $this->option('index') ?: 'b2b-audit-' . now()->format('Y.m.d');

        if ($count < 1 || $count > 10_000_000) {
            $this->error('--count 1 ile 10.000.000 arasında olmalıdır.');
            return self::FAILURE;
        }

        $this->printHeader($count, $batch, $index, $dry);

        $startedAt  = microtime(true);
        $written    = 0;
        $failed     = 0;
        $totalBatches = (int) ceil($count / $batch);

        $progress = $this->output->createProgressBar($count);
        $progress->setFormat(
            ' %current%/%max% [%bar%] %percent:3s%% | %elapsed:6s% | ~%estimated:-6s% | %memory:6s%'
        );
        $progress->start();

        for ($b = 0; $b < $totalBatches; $b++) {
            $batchSize = min($batch, $count - $written - $failed);
            $docs      = $this->generateDocs($batchSize, $written);

            if (! $dry) {
                $ok = $es->bulkIndex($index, $docs);
                if ($ok) {
                    $written += $batchSize;
                } else {
                    $failed += $batchSize;
                    $this->newLine();
                    $this->warn("  Batch #{$b} başarısız (ES hatası veya circuit breaker açık).");
                }
            } else {
                $written += $batchSize;
            }

            $progress->advance($batchSize);
        }

        $progress->finish();
        $this->newLine(2);

        $elapsed   = microtime(true) - $startedAt;
        $docsPerSec = $elapsed > 0 ? round($written / $elapsed, 0) : 0;
        $mbPerSec   = $elapsed > 0
            ? round(($written * $this->estimatedDocSize()) / 1024 / 1024 / $elapsed, 1)
            : 0;

        $this->printSummary($written, $failed, round($elapsed, 2), $docsPerSec, $mbPerSec, $dry, $index);

        // SLO kontrolü: 5000 doc/s hedef
        $sloTarget = 5000;
        if (!$dry && $docsPerSec < $sloTarget) {
            $this->warn("  ⚠️  SLO MISS: {$docsPerSec} doc/s < hedef {$sloTarget} doc/s");
        } elseif (!$dry) {
            $this->info("  ✅ SLO OK : {$docsPerSec} doc/s ≥ hedef {$sloTarget} doc/s");
        }

        return self::SUCCESS;
    }

    // ── Döküman üretici ───────────────────────────────────────────────────────

    private function generateDocs(int $count, int $offset): array
    {
        $docs = [];
        $baseTs = now();

        for ($i = 0; $i < $count; $i++) {
            $seq = $offset + $i + 1;
            $docs[] = [
                '@timestamp'     => $baseTs->copy()->subSeconds(random_int(0, 86400))->toIso8601String(),
                'event_type'     => self::EVENT_TYPES[array_rand(self::EVENT_TYPES)],
                'entity_type'    => self::ENTITY_TYPES[array_rand(self::ENTITY_TYPES)],
                'entity_id'      => random_int(1, 100000),
                'actor_id'       => self::ACTOR_IDS[array_rand(self::ACTOR_IDS)],
                'occurred_at'    => $baseTs->copy()->subSeconds(random_int(0, 86400))->toIso8601String(),
                'correlation_id' => Str::uuid()->toString(),
                'payload'        => [
                    'bulk_seq'    => $seq,
                    'source'      => 'es:bulk-index',
                    'test_run'    => true,
                    'session_id'  => Str::random(16),
                    'ip_address'  => sprintf('%d.%d.%d.%d',
                        random_int(10, 200), random_int(0, 255),
                        random_int(0, 255), random_int(1, 254)),
                    'user_agent'  => 'LoadTest/1.0 (Sprint3)',
                    'extra_data'  => Str::random(random_int(20, 100)),
                ],
            ];
        }

        return $docs;
    }

    // Tahmini döküman boyutu (bayt)
    private function estimatedDocSize(): int
    {
        return 450;
    }

    // ── UI ────────────────────────────────────────────────────────────────────

    private function printHeader(int $count, int $batch, string $index, bool $dry): void
    {
        $this->newLine();
        $this->line('  <fg=magenta;options=bold>══════════════════════════════════════════════</fg=magenta;options=bold>');
        $this->line('  <fg=magenta;options=bold>  ES Bulk Index — B2B E-Commerce Sprint 3     </fg=magenta;options=bold>');
        $this->line('  <fg=magenta;options=bold>══════════════════════════════════════════════</fg=magenta;options=bold>');
        $this->newLine();
        $this->line("  Döküman   : <fg=yellow>{$count}</fg=yellow>");
        $this->line("  Batch     : <fg=yellow>{$batch}</fg=yellow>");
        $this->line("  İndeks    : <fg=yellow>{$index}</fg=yellow>");
        $this->line("  Mod       : " . ($dry
            ? '<fg=red>DRY-RUN</fg=red>'
            : '<fg=green>CANLI (ES\'e yazar)</fg=green>'));
        $this->line("  SLO Hedef : <fg=cyan>> 5.000 doc/s</fg=cyan>");
        $this->newLine();
    }

    private function printSummary(
        int    $written,
        int    $failed,
        float  $elapsed,
        int    $docsPerSec,
        float  $mbPerSec,
        bool   $dry,
        string $index,
    ): void {
        $totalBatches = (int) ceil(($written + $failed) / max(1, ($written > 0 ? $written : 1)));
        $status = $dry ? '<fg=yellow>DRY-RUN</fg=yellow>' : '<fg=green>TAMAMLANDI</fg=green>';

        $this->line("  Durum      : {$status}");
        $this->line("  Yazılan    : <fg=green>{$written}</fg=green> döküman");
        if ($failed > 0) {
            $this->line("  Başarısız  : <fg=red>{$failed}</fg=red> döküman");
        }
        $this->line("  Süre       : <fg=yellow>{$elapsed}s</fg=yellow>");
        $this->line("  Hız        : <fg=yellow>{$docsPerSec} doc/s</fg=yellow>  (~{$mbPerSec} MB/s)");

        if (! $dry) {
            $this->newLine();
            $this->line('  <fg=gray>ES durumu için:</fg=gray>');
            $this->line("  <fg=cyan>  curl http://localhost:9200/{$index}/_count</fg=cyan>");
            $this->line('  <fg=cyan>  make kibana-dashboards</fg=cyan>  → Audit Trail');
        }

        $this->newLine();
    }
}

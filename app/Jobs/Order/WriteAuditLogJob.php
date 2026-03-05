<?php

namespace App\Jobs\Order;

use App\Infrastructure\Services\Elasticsearch\ElasticsearchService;
use App\Queue\ObservableJob;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * WriteAuditLogJob
 *
 * Her sipariş durum değişikliğini hem structured log hem Elasticsearch'e yazar.
 * ES down olduğunda circuit breaker devreye girer, sadece log yazılır (graceful degradation).
 *
 * RabbitMQ Binding:
 *   Exchange : b2b.events (topic)
 *   Queue    : audit.queue  (routing key = queue adı, '%s' format)
 *
 * ES İndeks : b2b-audit-YYYY.MM.DD  (günlük rotation)
 */
class WriteAuditLogJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels, ObservableJob;

    public int $tries   = 5;
    public int $backoff = 10;
    public int $timeout = 30;

    public function __construct(
        public readonly string $eventType,
        public readonly string $entityType,
        public readonly int    $entityId,
        public readonly ?int   $actorId,
        public readonly array  $payload = [],
    ) {
        $this->queue = 'audit.queue';
        $this->captureContext();
    }

    public function handle(ElasticsearchService $es): void
    {
        $this->initObservability();

        $occurredAt = now()->toIso8601String();

        $document = [
            '@timestamp'     => $occurredAt,
            'event_type'     => $this->eventType,
            'entity_type'    => $this->entityType,
            'entity_id'      => $this->entityId,
            'actor_id'       => $this->actorId,
            'occurred_at'    => $occurredAt,
            'correlation_id' => $this->correlationId,
            'payload'        => $this->payload,
        ];

        try {
            // 1) Structured log — Filebeat → ES pipeline (her zaman yazılır)
            Log::info('audit.event', $document + ['trace_parent' => $this->traceParent]);

            // 2) Doğrudan ES yazma — circuit breaker korumalı
            $index   = 'b2b-audit-' . now()->format('Y.m.d');
            $written = $es->index($index, $document);

            if (! $written) {
                Log::warning('audit.es_write_skipped', [
                    'event_type' => $this->eventType,
                    'entity_id'  => $this->entityId,
                    'reason'     => 'circuit_open_or_error',
                ]);
            }

            $this->recordJobSuccess([
                'event_type' => $this->eventType,
                'entity_id'  => $this->entityId,
                'es_written' => $written,
            ]);

        } catch (\Throwable $e) {
            $this->recordJobFailure($e, [
                'event_type' => $this->eventType,
                'entity_id'  => $this->entityId,
            ]);
            throw $e;
        }
    }

    public function failed(\Throwable $e): void
    {
        Log::critical('audit.permanently_failed', [
            'event_type'      => $this->eventType,
            'entity_id'       => $this->entityId,
            'exception_class' => get_class($e),
            'action_required' => 'manual_audit_log_entry',
        ]);
    }
}

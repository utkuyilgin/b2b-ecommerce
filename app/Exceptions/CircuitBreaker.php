<?php

namespace App\Exceptions;

use App\Logging\AlertManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * CircuitBreaker — Harici Servis Devre Kesici
 *
 * 3 DURUM:
 *   CLOSED    → Normal, istekler geçiyor
 *   OPEN      → Devre kesildi, istekler bloke
 *   HALF_OPEN → Test modu, tek deneme
 */
class CircuitBreaker
{
    private const PREFIX = 'circuit_breaker:';

    public const STATE_CLOSED    = 'closed';
    public const STATE_OPEN      = 'open';
    public const STATE_HALF_OPEN = 'half_open';

    public function __construct(
        private readonly string $service,
        private readonly int $failureThreshold = 5,
        private readonly int $recoveryTimeout = 60,
        private readonly int $failureWindowSeconds = 120,
    ) {}

    public function isOpen(): bool
    {
        return $this->getState() === self::STATE_OPEN;
    }

    public function isClosed(): bool
    {
        return $this->getState() === self::STATE_CLOSED;
    }

    public function getState(): string
    {
        $state = Cache::get($this->stateKey(), self::STATE_CLOSED);

        if ($state === self::STATE_OPEN) {
            $openAt = Cache::get($this->openAtKey());
            if ($openAt && (time() - $openAt) >= $this->recoveryTimeout) {
                $this->setState(self::STATE_HALF_OPEN);
                Log::info('CircuitBreaker: yarı açık (test modu)', ['service' => $this->service]);
                return self::STATE_HALF_OPEN;
            }
        }

        return $state;
    }

    public function recordSuccess(): void
    {
        $state = $this->getState();

        if ($state === self::STATE_HALF_OPEN) {
            $this->setState(self::STATE_CLOSED);
            $this->resetFailureCount();
            Log::info('CircuitBreaker: devre kapandı (iyileşti)', ['service' => $this->service]);
        }

        if ($state === self::STATE_CLOSED) {
            $this->decrementFailureCount();
        }
    }

    public function recordFailure(?\Throwable $e = null): void
    {
        $count = $this->incrementFailureCount();

        Log::warning('CircuitBreaker: hata kaydedildi', [
            'service'           => $this->service,
            'failure_count'     => $count,
            'failure_threshold' => $this->failureThreshold,
            'exception'         => $e ? get_class($e) : null,
            'exception_msg'     => $e?->getMessage(),
        ]);

        if ($count >= $this->failureThreshold) {
            $this->tripCircuit();
        }
    }

    /** Instance durum özeti */
    public function getStatusArray(): array
    {
        return [
            'service'       => $this->service,
            'state'         => $this->getState(),
            'failure_count' => (int) Cache::get($this->failureCountKey(), 0),
            'threshold'     => $this->failureThreshold,
            'open_since'    => Cache::get($this->openAtKey()),
        ];
    }

    /** Static: verilen servis için durum özeti — SimulationController'dan çağrılır */
    public static function status(string $service, array $options = []): array
    {
        $cb = new self(
            service:          $service,
            failureThreshold: $options['failure_threshold'] ?? 5,
            recoveryTimeout:  $options['recovery_timeout'] ?? 60,
        );

        return $cb->getStatusArray();
    }

    /** Devreyi zorla aç (simülasyon için) */
    public function forceOpen(): void
    {
        $this->setState(self::STATE_OPEN);
        Cache::put($this->openAtKey(), time(), $this->recoveryTimeout * 2);
        Log::warning('CircuitBreaker: zorla açıldı', ['service' => $this->service]);
    }

    /** Devreyi zorla kapat ve sıfırla (simülasyon için) */
    public function forceClose(): void
    {
        $this->setState(self::STATE_CLOSED);
        $this->resetFailureCount();
        Cache::forget($this->openAtKey());
        Log::info('CircuitBreaker: zorla kapatıldı', ['service' => $this->service]);
    }

    /**
     * CircuitBreaker koruması altında operasyon çalıştırır.
     *
     * @throws \RuntimeException  Devre açıksa
     * @throws \Throwable         Operation exception fırlatırsa
     */
    public static function call(string $service, callable $operation, array $options = []): mixed
    {
        $cb = new self(
            service:          $service,
            failureThreshold: $options['failure_threshold'] ?? 5,
            recoveryTimeout:  $options['recovery_timeout'] ?? 60,
        );

        if ($cb->isOpen()) {
            throw new \RuntimeException(
                "Circuit breaker is OPEN for service [{$service}]. Requests are blocked."
            );
        }

        try {
            $result = $operation();
            $cb->recordSuccess();
            return $result;
        } catch (\Throwable $e) {
            $cb->recordFailure($e);
            throw $e;
        }
    }

    // ── Private Helpers ───────────────────────────────────────────────────────

    private function tripCircuit(): void
    {
        $this->setState(self::STATE_OPEN);
        Cache::put($this->openAtKey(), time(), $this->recoveryTimeout * 2);

        Log::critical('CircuitBreaker: devre açıldı', [
            'service'           => $this->service,
            'failure_threshold' => $this->failureThreshold,
            'recovery_timeout'  => $this->recoveryTimeout . 's',
        ]);

        AlertManager::notify('critical', "CircuitBreaker açıldı: {$this->service}", [
            'service'           => $this->service,
            'failure_threshold' => $this->failureThreshold,
        ]);
    }

    private function setState(string $state): void
    {
        Cache::put($this->stateKey(), $state, $this->recoveryTimeout * 10);
    }

    private function incrementFailureCount(): int
    {
        $key = $this->failureCountKey();
        Cache::add($key, 0, $this->failureWindowSeconds);
        return Cache::increment($key);
    }

    private function decrementFailureCount(): void
    {
        $count = Cache::get($this->failureCountKey(), 0);
        if ($count > 0) {
            Cache::decrement($this->failureCountKey());
        }
    }

    private function resetFailureCount(): void
    {
        Cache::forget($this->failureCountKey());
    }

    private function stateKey(): string    { return self::PREFIX . $this->service . ':state'; }
    private function openAtKey(): string   { return self::PREFIX . $this->service . ':open_at'; }
    private function failureCountKey(): string { return self::PREFIX . $this->service . ':failures'; }
}

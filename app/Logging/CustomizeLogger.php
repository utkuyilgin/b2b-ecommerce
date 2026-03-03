<?php

namespace App\Logging;

use Illuminate\Log\Logger;

/**
 * CustomizeLogger (Tap Sınıfı)
 *
 * Laravel'in "tap" mekanizması ile çalışır.
 * config/logging.php'de 'tap' anahtarına bu sınıfı eklediğinizde,
 * Laravel channel'ı oluşturduktan SONRA bu sınıfın __invoke metodunu çağırır.
 *
 * ÖNEMLİ — Laravel 11 type-hinting farkı:
 * Tap callback'ine gelen nesne Monolog\Logger değil,
 * Illuminate\Log\Logger'dır (Laravel'in Monolog wrapper'ı).
 * getLogger() metodu ile içindeki gerçek Monolog instance'ına erişiyoruz.
 */
class CustomizeLogger
{
    /**
     * Laravel Logger wrapper'ını alıp içindeki Monolog handler'larını
     * JsonFormatter ile donatır.
     *
     * @param  Logger $logger  Laravel'in Monolog wrapper'ı (Illuminate\Log\Logger)
     * @return void
     */
    public function __invoke(Logger $logger): void
    {
        // getLogger() → içindeki Monolog\Logger instance'ını döner.
        // getHandlers() → bu logger'a bağlı tüm Monolog handler'larını listeler.
        // Her handler için formatter'ı bizim JsonFormatter ile değiştiriyoruz.
        foreach ($logger->getLogger()->getHandlers() as $handler) {
            $handler->setFormatter(new JsonFormatter());
        }
    }
}

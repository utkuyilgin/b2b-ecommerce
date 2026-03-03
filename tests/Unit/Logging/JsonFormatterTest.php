<?php

namespace Tests\Unit\Logging;

use App\Logging\JsonFormatter;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class JsonFormatterTest extends TestCase
{
    private JsonFormatter $formatter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->formatter = new JsonFormatter();
    }

    // ── Format / Yapı ─────────────────────────────────────────────────────────

    #[Test]
    public function output_is_valid_json(): void
    {
        $output = $this->formatter->format($this->makeRecord());

        $this->assertNotNull(json_decode($output));
        $this->assertEquals(JSON_ERROR_NONE, json_last_error());
    }

    #[Test]
    public function output_contains_required_fields(): void
    {
        $output = json_decode($this->formatter->format($this->makeRecord('Test mesajı')), true);

        $this->assertArrayHasKey('timestamp', $output);
        $this->assertArrayHasKey('level', $output);
        $this->assertArrayHasKey('message', $output);
        $this->assertArrayHasKey('channel', $output);
        $this->assertEquals('Test mesajı', $output['message']);
        $this->assertEquals('INFO', $output['level']);
    }

    #[Test]
    public function each_record_ends_with_newline(): void
    {
        $output = $this->formatter->format($this->makeRecord());

        $this->assertEquals("\n", substr($output, -1));
    }

    #[Test]
    public function format_batch_returns_concatenated_records(): void
    {
        $records = [
            $this->makeRecord('Birinci'),
            $this->makeRecord('İkinci'),
            $this->makeRecord('Üçüncü'),
        ];

        $output = $this->formatter->formatBatch($records);
        $lines  = array_filter(explode("\n", trim($output)));

        $this->assertCount(3, $lines);
        foreach ($lines as $line) {
            $this->assertNotNull(json_decode($line));
        }
    }

    // ── Maskeleme — KVKK / PCI-DSS ────────────────────────────────────────────

    #[Test]
    #[DataProvider('sensitiveFields')]
    public function sensitive_fields_are_masked(string $field, string $value): void
    {
        $record = $this->makeRecord('Test', [$field => $value]);
        $output = json_decode($this->formatter->format($record), true);

        $this->assertEquals('***MASKED***', $output['context'][$field],
            "Alan '$field' maskelenmemiş!");
    }

    #[Test]
    public function nested_password_is_masked(): void
    {
        $record = $this->makeRecord('Test', ['user' => ['password' => 'gizli123']]);
        $output = json_decode($this->formatter->format($record), true);

        $this->assertEquals('***MASKED***', $output['context']['user']['password']);
    }

    #[Test]
    public function non_sensitive_fields_are_not_masked(): void
    {
        $record = $this->makeRecord('Test', ['order_id' => 42, 'dealer_id' => 7]);
        $output = json_decode($this->formatter->format($record), true);

        $this->assertEquals(42, $output['context']['order_id']);
        $this->assertEquals(7, $output['context']['dealer_id']);
    }

    // ── Tracing alanları asla maskelenmemeli ──────────────────────────────────

    #[Test]
    public function correlation_id_is_never_masked(): void
    {
        $uuid   = 'bf7669b2-f242-43e8-8463-13c3cb1a82d4';
        $record = $this->makeRecord('Test', ['correlation_id' => $uuid]);
        $output = json_decode($this->formatter->format($record), true);

        // correlation_id üst düzeye çıkarılır, context'ten kaldırılır
        $this->assertEquals($uuid, $output['correlation_id']);
    }

    #[Test]
    public function span_id_is_never_masked(): void
    {
        $record = $this->makeRecord('Test', ['span_id' => 'abc123']);
        $output = json_decode($this->formatter->format($record), true);

        $this->assertEquals('abc123', $output['span_id']);
    }

    #[Test]
    public function trace_id_is_never_masked(): void
    {
        $record = $this->makeRecord('Test', ['trace_id' => 'trace-xyz']);
        $output = json_decode($this->formatter->format($record), true);

        $this->assertEquals('trace-xyz', $output['trace_id']);
    }

    // ── Data Providers ────────────────────────────────────────────────────────

    public static function sensitiveFields(): array
    {
        return [
            'password'     => ['password',    'gizli123'],
            'token'        => ['token',        'abc-xyz-token'],
            'api_key'      => ['api_key',      'key-12345'],
            'card_number'  => ['card_number',  '4111111111111111'],
            'cvv'          => ['cvv',          '123'],
            'access_token' => ['access_token', 'bearer-xyz'],
            'secret_key'   => ['secret_key',   'super-secret'],
        ];
    }

    // ── Yardımcı ─────────────────────────────────────────────────────────────

    private function makeRecord(string $message = 'Test log', array $context = []): LogRecord
    {
        return new LogRecord(
            datetime: new \DateTimeImmutable(),
            channel:  'testing',
            level:    Level::Info,
            message:  $message,
            context:  $context,
            extra:    [],
        );
    }
}

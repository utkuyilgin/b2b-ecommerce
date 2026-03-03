<?php

namespace Tests\Unit\Pipelines;

use App\Application\Commands\Order\CreateOrderCommand;
use App\Domain\Dealer\Models\Dealer;
use App\DTOs\Order\CreateOrderDTO;
use App\Exceptions\CreditLimitExceededException;
use App\Pipelines\Order\ValidateCreditLimit;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ValidateCreditLimitTest extends TestCase
{
    private function makeCommand(float $creditLimit, float $usedCredit, float $total): CreateOrderCommand
    {
        $dealer = new Dealer([
            'credit_limit' => $creditLimit,
            'used_credit'  => $usedCredit,
        ]);

        $dto = new CreateOrderDTO(
            dealerId:  1,
            createdBy: 1,
            items:     [],
            currency:  'TRY',
            notes:     null,
        );

        $command                   = new CreateOrderCommand($dto);
        $command->dealer           = $dealer;
        $command->calculatedTotal  = $total;

        return $command;
    }

    #[Test]
    public function passes_when_credit_sufficient(): void
    {
        $command  = $this->makeCommand(creditLimit: 10_000, usedCredit: 0, total: 3_000);
        $pipe     = new ValidateCreditLimit();
        $nextCalled = false;

        $pipe->handle($command, function ($cmd) use (&$nextCalled) {
            $nextCalled = true;
            return $cmd;
        });

        $this->assertTrue($nextCalled);
    }

    #[Test]
    public function throws_when_credit_insufficient(): void
    {
        $command = $this->makeCommand(creditLimit: 1_000, usedCredit: 500, total: 5_000);
        $pipe    = new ValidateCreditLimit();

        $this->expectException(CreditLimitExceededException::class);

        $pipe->handle($command, fn($c) => $c);
    }

    #[Test]
    public function exception_carries_correct_available_and_required(): void
    {
        $command = $this->makeCommand(creditLimit: 1_000, usedCredit: 600, total: 5_000);
        $pipe    = new ValidateCreditLimit();

        try {
            $pipe->handle($command, fn($c) => $c);
            $this->fail('Exception fırlatılmadı');
        } catch (CreditLimitExceededException $e) {
            $this->assertEquals(400.0, $e->available);
            $this->assertEquals(5_000.0, $e->required);
        }
    }

    #[Test]
    public function logs_warning_on_credit_exceeded(): void
    {
        Log::spy();

        $command = $this->makeCommand(creditLimit: 500, usedCredit: 300, total: 5_000);
        $pipe    = new ValidateCreditLimit();

        try {
            $pipe->handle($command, fn($c) => $c);
        } catch (CreditLimitExceededException) {}

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(fn($msg) => $msg === 'order.credit_limit_exceeded');
    }

    #[Test]
    public function passes_for_exact_available_credit(): void
    {
        $command    = $this->makeCommand(creditLimit: 1_000, usedCredit: 0, total: 1_000);
        $pipe       = new ValidateCreditLimit();
        $nextCalled = false;

        $pipe->handle($command, function ($cmd) use (&$nextCalled) {
            $nextCalled = true;
            return $cmd;
        });

        $this->assertTrue($nextCalled);
    }
}

<?php

namespace Tests\Unit\Domain\Dealer;

use App\Domain\Dealer\Models\Dealer;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class DealerCreditTest extends TestCase
{
    #[Test]
    public function available_credit_is_limit_minus_used(): void
    {
        $dealer = new Dealer(['credit_limit' => 1000, 'used_credit' => 300]);

        $this->assertEquals(700.0, $dealer->availableCredit());
    }

    #[Test]
    public function has_enough_credit_returns_true_when_sufficient(): void
    {
        $dealer = new Dealer(['credit_limit' => 1000, 'used_credit' => 500]);

        $this->assertTrue($dealer->hasEnoughCredit(300));
    }

    #[Test]
    public function has_enough_credit_returns_false_when_insufficient(): void
    {
        $dealer = new Dealer(['credit_limit' => 1000, 'used_credit' => 900]);

        $this->assertFalse($dealer->hasEnoughCredit(300));
    }

    #[Test]
    public function has_enough_credit_returns_true_for_exact_amount(): void
    {
        $dealer = new Dealer(['credit_limit' => 1000, 'used_credit' => 500]);

        $this->assertTrue($dealer->hasEnoughCredit(500));
    }

    #[Test]
    public function has_enough_credit_returns_false_when_no_credit_left(): void
    {
        $dealer = new Dealer(['credit_limit' => 500, 'used_credit' => 500]);

        $this->assertFalse($dealer->hasEnoughCredit(1));
    }

    #[Test]
    public function available_credit_returns_full_limit_when_nothing_used(): void
    {
        $dealer = new Dealer(['credit_limit' => 50000, 'used_credit' => 0]);

        $this->assertEquals(50000.0, $dealer->availableCredit());
    }
}

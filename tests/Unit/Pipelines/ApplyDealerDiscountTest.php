<?php

namespace Tests\Unit\Pipelines;

use App\Application\Commands\Order\CreateOrderCommand;
use App\Domain\Catalog\Models\Product;
use App\Domain\Dealer\Models\Dealer;
use App\DTOs\Order\CreateOrderDTO;
use App\DTOs\Order\OrderItemDTO;
use App\Pipelines\Order\ApplyDealerDiscount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ApplyDealerDiscountTest extends TestCase
{
    use RefreshDatabase;

    private function makeCommand(string $priceGroup, float $basePrice, int $quantity = 1): CreateOrderCommand
    {
        $dealer  = Dealer::factory()->create(['price_group' => $priceGroup]);
        $product = Product::factory()->withStock(100)->create(['base_price' => $basePrice]);

        $dto = new CreateOrderDTO(
            dealerId:  $dealer->id,
            createdBy: 1,
            items:     [new OrderItemDTO(productId: $product->id, quantity: $quantity, unitPrice: 0)],
            currency:  'TRY',
            notes:     null,
        );

        $command               = new CreateOrderCommand($dto);
        $command->dealer       = $dealer;
        $command->products     = [$product->id => $product->load('priceGroups')];
        $command->calculatedTotal = $basePrice * $quantity;

        return $command;
    }

    #[Test]
    public function standard_group_has_no_discount(): void
    {
        $command = $this->makeCommand('standard', 1000, 1);
        (new ApplyDealerDiscount())->handle($command, fn($c) => $c);

        $this->assertEquals(0.0, $command->discountAmount);
    }

    #[Test]
    public function premium_group_gets_5_percent_discount(): void
    {
        $command = $this->makeCommand('premium', 1000, 1);
        (new ApplyDealerDiscount())->handle($command, fn($c) => $c);

        $this->assertEqualsWithDelta(50.0, $command->discountAmount, 0.01);
    }

    #[Test]
    public function vip_group_gets_10_percent_discount(): void
    {
        $command = $this->makeCommand('vip', 1000, 1);
        (new ApplyDealerDiscount())->handle($command, fn($c) => $c);

        $this->assertEqualsWithDelta(100.0, $command->discountAmount, 0.01);
    }

    #[Test]
    public function tax_is_18_percent_of_discounted_price(): void
    {
        // premium: subtotal=1000, discount=50, vergi tabanı=950
        $command = $this->makeCommand('premium', 1000, 1);
        (new ApplyDealerDiscount())->handle($command, fn($c) => $c);

        $expectedTax = round(950 * 0.18, 4);
        $this->assertEqualsWithDelta($expectedTax, $command->taxAmount, 0.01);
    }

    #[Test]
    public function calculated_total_is_subtotal_minus_discount_plus_tax(): void
    {
        $command = $this->makeCommand('vip', 1000, 1);
        (new ApplyDealerDiscount())->handle($command, fn($c) => $c);

        $expected = $command->subtotal - $command->discountAmount + $command->taxAmount;
        $this->assertEqualsWithDelta($expected, $command->calculatedTotal, 0.01);
    }

    #[Test]
    public function vip_discount_is_higher_than_premium(): void
    {
        $commandPremium = $this->makeCommand('premium', 1000, 1);
        (new ApplyDealerDiscount())->handle($commandPremium, fn($c) => $c);

        $commandVip = $this->makeCommand('vip', 1000, 1);
        (new ApplyDealerDiscount())->handle($commandVip, fn($c) => $c);

        $this->assertGreaterThan($commandPremium->discountAmount, $commandVip->discountAmount);
    }
}

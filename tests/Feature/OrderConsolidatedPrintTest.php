<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\OrderPrintService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class OrderConsolidatedPrintTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_groups_lines_of_the_same_product_across_orders(): void
    {
        $product = $this->product('Malbec Reserva', 'SKU-1');

        $first = $this->orderWithLine($product, quantity: 3, unitPrice: 10);
        $second = $this->orderWithLine($product, quantity: 5, unitPrice: 10);

        $document = app(OrderPrintService::class)->buildConsolidatedPrintData(
            app(OrderPrintService::class)->findManyForPrint([$first->id, $second->id]),
            withPrices: true,
        );

        $this->assertCount(1, $document['lines']);
        $this->assertSame(8, $document['lines']->first()['quantity']);
        $this->assertSame(80.0, $document['lines']->first()['line_total']);
    }

    public function test_it_keeps_separate_lines_for_different_products(): void
    {
        $malbec = $this->product('Malbec Reserva', 'SKU-1');
        $torrontes = $this->product('Torrontés', 'SKU-2');

        $order = $this->orderWithLine($malbec, quantity: 2, unitPrice: 10);
        $order->orderItems()->create([
            'product_id' => $torrontes->id,
            'quantity' => 4,
            'unit_price' => 8,
            'discount_percent' => 0,
            'total_price' => 32,
        ]);

        $document = app(OrderPrintService::class)->buildConsolidatedPrintData(
            app(OrderPrintService::class)->findManyForPrint([$order->id]),
            withPrices: true,
        );

        $this->assertCount(2, $document['lines']);
    }

    public function test_it_excludes_cancelled_orders(): void
    {
        $product = $this->product('Malbec Reserva', 'SKU-1');

        $pending = $this->orderWithLine($product, quantity: 2, unitPrice: 10);
        $cancelled = $this->orderWithLine($product, quantity: 2, unitPrice: 10);
        $cancelled->update(['status' => 'cancelled']);

        $orders = app(OrderPrintService::class)->findManyForPrint([$pending->id, $cancelled->id]);

        $this->assertCount(1, $orders);
        $this->assertSame($pending->id, $orders->first()->id);
    }

    public function test_consolidated_route_renders_a_pdf_for_the_selected_orders(): void
    {
        $product = $this->product('Malbec Reserva', 'SKU-1');
        $order = $this->orderWithLine($product, quantity: 2, unitPrice: 10);

        $user = User::factory()->create();
        $user->givePermissionTo(Permission::findOrCreate('manage orders', 'web'));

        $response = $this->actingAs($user)->get(route('orders.print.consolidated', [
            'orders' => [$order->id],
            'with_prices' => 1,
        ]));

        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('content-type'));
    }

    private function product(string $name, string $sku): Product
    {
        return Product::create([
            'name' => $name,
            'sku' => $sku,
            'purchase_price' => 5,
            'sale_price' => 10,
            'stock' => 100,
        ]);
    }

    private function orderWithLine(Product $product, int $quantity, float $unitPrice): Order
    {
        $customer = Customer::create([
            'name' => 'Cliente Test',
            'customer_type' => 'individual',
        ]);

        $order = Order::create([
            'customer_id' => $customer->id,
            'status' => 'pending',
            'total_amount' => 0,
            'ordered_at' => now(),
        ]);

        $order->orderItems()->create([
            'product_id' => $product->id,
            'quantity' => $quantity,
            'unit_price' => $unitPrice,
            'discount_percent' => 0,
            'total_price' => $unitPrice * $quantity,
        ]);

        return $order->fresh(['orderItems.product', 'customer']);
    }
}

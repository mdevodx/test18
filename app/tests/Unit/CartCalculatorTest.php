<?php

declare(strict_types=1);

namespace app\tests\Unit;

use app\services\CartCalculator;
use DateTimeImmutable;
use InvalidArgumentException;

final class CartCalculatorTest extends \Codeception\Test\Unit
{
    public function testDiscountsGiftShippingAndPaymentsAreCalculated(): void
    {
        $result = $this->calculator()->calculate([
            'registered_customer' => true,
            'promo_code' => 'welcome10',
            'delivery' => 'shipping1',
            'items' => [
                ['product_id' => 'product-a', 'quantity' => 1],
                ['product_id' => 'product-b', 'quantity' => 1],
            ],
        ]);

        self::assertSame(684, $result['items'][0]['total']);
        self::assertSame('child', $result['items'][0]['discounts']['category_promotion']);
        self::assertSame(1026, $result['items'][1]['total']);
        self::assertNull($result['items'][1]['discounts']['category_promotion']);
        self::assertSame(1710, $result['merchandise_total']);
        self::assertSame(['name' => 'Шейкер', 'quantity' => 1], $result['gift']);
        self::assertSame(450, $result['delivery']['cost']);
        self::assertSame(2160, $result['total']);
        self::assertSame([684, 1476], array_column($result['payments'], 'amount'));
        self::assertSame([0, 450], array_column($result['payments'], 'delivery_amount'));
        self::assertSame(1710, array_sum(array_column($result['items'], 'total')));
        self::assertSame($result['total'], array_sum(array_column($result['payments'], 'amount')));
    }

    public function testExpressShippingIsNeverFree(): void
    {
        $result = $this->calculator()->calculate([
            'items' => [
                ['product_id' => 'expensive', 'quantity' => 1],
            ],
            'delivery' => 'express_price',
        ]);

        self::assertGreaterThanOrEqual(7000, $result['merchandise_total']);
        self::assertSame(900, $result['delivery']['cost']);
    }

    public function testFreeShippingThresholdAppliesToConfiguredShippingOptions(): void
    {
        $result = $this->calculator()->calculate([
            'items' => [
                ['product_id' => 'expensive', 'quantity' => 1],
            ],
            'delivery' => 'shipping1',
        ]);

        self::assertSame(0, $result['delivery']['cost']);
        self::assertSame($result['merchandise_total'], $result['total']);
    }

    public function testExpiredCategorySaleFallsBackToTheNextBestActiveCategory(): void
    {
        $result = $this->calculator('2026-12-10T21:00:00+00:00')->calculate([
            'items' => [
                ['product_id' => 'product-a', 'quantity' => 1],
            ],
        ]);

        self::assertSame('other', $result['items'][0]['discounts']['category_promotion']);
        self::assertSame(850, $result['items'][0]['total']);
    }

    public function testCategoryPromotionIsActiveThroughItsLastMoscowSecond(): void
    {
        $result = $this->calculator('2026-12-10T20:59:59+00:00')->calculate([
            'items' => [
                ['product_id' => 'product-a', 'quantity' => 1],
            ],
        ]);

        self::assertSame('child', $result['items'][0]['discounts']['category_promotion']);
        self::assertSame(800, $result['items'][0]['total']);
    }

    public function testExpiredPromoCodeIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid or expired');
        $this->calculator()->calculate([
            'promo_code' => 'OLD5',
            'items' => [
                ['product_id' => 'product-a', 'quantity' => 1],
            ],
        ]);
    }

    public function testPromoMinimumUsesGoodsAfterAutomaticDiscounts(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('minimum order of 900 RUB');
        $this->calculator()->calculate([
            'registered_customer' => true,
            'promo_code' => 'MIN900',
            'items' => [
                ['product_id' => 'product-a', 'quantity' => 1],
            ],
        ]);
    }

    public function testPromoMinimumIsCheckedBeforeApplyingThePromoDiscount(): void
    {
        $result = $this->calculator()->calculate([
            'registered_customer' => true,
            'promo_code' => 'MIN1800',
            'items' => [
                ['product_id' => 'product-a', 'quantity' => 1],
                ['product_id' => 'product-b', 'quantity' => 1],
            ],
        ]);

        self::assertSame('MIN1800', $result['discounts']['promo_code_applied']);
        self::assertSame(1710, $result['merchandise_total']);
    }

    public function testHalfRublesRoundUpAndLineTotalsReconcile(): void
    {
        $result = $this->calculator()->calculate([
            'registered_customer' => true,
            'delivery' => 'express_price',
            'items' => [
                ['product_id' => 'rounding', 'quantity' => 1],
            ],
        ]);

        self::assertSame(1, $result['items'][0]['discounts']['registered_customer']);
        self::assertSame(9, $result['items'][0]['total']);
        self::assertSame(9, $result['merchandise_total']);
        self::assertSame(909, $result['total']);
        self::assertSame($result['merchandise_total'], array_sum(array_column($result['items'], 'total')));
        self::assertSame($result['total'], array_sum(array_column($result['payments'], 'amount')));
    }

    public function testDeliveryGoesToLexicallyFirstCompanyWhenGoodsAmountsTie(): void
    {
        $result = $this->calculator()->calculate([
            'items' => [
                ['product_id' => 'tie-a', 'quantity' => 1],
                ['product_id' => 'tie-b', 'quantity' => 1],
            ],
        ]);

        self::assertSame([950, 500], array_column($result['payments'], 'amount'));
        self::assertSame([450, 0], array_column($result['payments'], 'delivery_amount'));
        self::assertSame($result['total'], array_sum(array_column($result['payments'], 'amount')));
    }

    public function testCartHasNoFixedItemOrQuantityLimit(): void
    {
        $result = $this->calculator()->calculate([
            'delivery' => 'shipping1',
            'items' => array_fill(0, 51, ['product_id' => 'product-b', 'quantity' => 100]),
        ]);

        self::assertCount(51, $result['items']);
        self::assertSame(100, $result['items'][0]['quantity']);
        self::assertSame(6120000, $result['merchandise_total']);
    }

    public function testCatalogShippingOptionsAreLoadedDynamically(): void
    {
        $catalog = (new \app\services\CatalogRepository())->load();
        $catalog['rules']['shipping']['courier-long-distance'] = 725;
        $rules = $catalog['rules'];
        $productId = $catalog['products'][0]['id'];
        $calculator = new CartCalculator($catalog, new DateTimeImmutable('2026-12-04T12:00:00+03:00'));

        self::assertArrayHasKey('free_from_goods_total', $rules);
        foreach ($rules['shipping'] as $type => $price) {
            $result = $calculator->calculate([
                'delivery' => (string)$type,
                'items' => [['product_id' => $productId, 'quantity' => 1]],
            ]);

            self::assertSame($type, $result['delivery']['type']);
            self::assertSame($price, $result['delivery']['cost']);
        }
    }

    private function calculator(string $now = '2026-12-04T12:00:00+03:00'): CartCalculator
    {
        $catalog = [
            'categories' => [
                ['id' => 'root', 'parent_id' => null, 'visible' => true, 'promotion' => $this->sale(10)],
                ['id' => 'child', 'parent_id' => 'root', 'visible' => true, 'promotion' => $this->sale(20, '2026-12-10T23:59:59+03:00')],
                ['id' => 'other', 'parent_id' => null, 'visible' => true, 'promotion' => $this->sale(15)],
                ['id' => 'hidden', 'parent_id' => null, 'visible' => false, 'promotion' => $this->sale(60)],
            ],
            'products' => [
                ['id' => 'product-a', 'name' => 'Product A', 'price' => 1000, 'category_ids' => ['child', 'other', 'hidden'], 'company_id' => 'company-a'],
                ['id' => 'product-b', 'name' => 'Product B', 'price' => 1200, 'category_ids' => ['hidden'], 'company_id' => 'company-b'],
                ['id' => 'expensive', 'name' => 'Expensive item', 'price' => 10000, 'category_ids' => ['child'], 'company_id' => 'company-a'],
                ['id' => 'rounding', 'name' => 'Rounding item', 'price' => 10, 'category_ids' => ['hidden'], 'company_id' => 'company-a'],
                ['id' => 'tie-a', 'name' => 'Tie A', 'price' => 500, 'category_ids' => ['hidden'], 'company_id' => 'company-a'],
                ['id' => 'tie-b', 'name' => 'Tie B', 'price' => 500, 'category_ids' => ['hidden'], 'company_id' => 'company-b'],
            ],
            'companies' => [
                ['id' => 'company-a', 'name' => 'Company A'],
                ['id' => 'company-b', 'name' => 'Company B'],
            ],
            'promotions' => [
                [
                    'code' => 'WELCOME10',
                    'discount_percent' => 10,
                    'starts_at' => '2026-01-01T00:00:00+03:00',
                    'ends_at' => '2027-01-01T00:00:00+03:00',
                    'minimum_order' => null,
                ],
                [
                    'code' => 'OLD5',
                    'discount_percent' => 5,
                    'starts_at' => '2025-01-01T00:00:00+03:00',
                    'ends_at' => '2025-12-31T23:59:59+03:00',
                    'minimum_order' => null,
                ],
                [
                    'code' => 'MIN900',
                    'discount_percent' => 5,
                    'starts_at' => '2026-01-01T00:00:00+03:00',
                    'ends_at' => '2027-01-01T00:00:00+03:00',
                    'minimum_order' => 900,
                ],
                [
                    'code' => 'MIN1800',
                    'discount_percent' => 10,
                    'starts_at' => '2026-01-01T00:00:00+03:00',
                    'ends_at' => '2027-01-01T00:00:00+03:00',
                    'minimum_order' => 1800,
                ],
            ],
            'rules' => [
                'registered_customer_discount_percent' => 5,
                'gift' => ['minimum_goods_total' => 1700, 'name' => 'Шейкер'],
                'free_from_goods_total' => 1800,
                'shipping' => [
                    'shipping1' => 450,
                    'shipping2' => 600,
                    'express_price' => 900,
                ],
            ],
        ];

        return new CartCalculator(
            $catalog,
            new DateTimeImmutable($now),
        );
    }

    /**
     * @return array<string, int|string>
     */
    private function sale(int $percent, string $endsAt = '2026-12-31T23:59:59+03:00'): array
    {
        return [
            'discount_percent' => $percent,
            'starts_at' => '2026-12-01T00:00:00+03:00',
            'ends_at' => $endsAt,
        ];
    }
}

<?php

declare(strict_types=1);

namespace app\services;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;

final class CartCalculator
{
    private const TIMEZONE = 'Europe/Moscow';

    /** @var array<string, array<string, mixed>> */
    private array $categories = [];

    /** @var array<string, array<string, mixed>> */
    private array $products = [];

    /** @var array<string, array<string, mixed>> */
    private array $companies = [];

    /** @var array<string, array<string, mixed>> */
    private array $promotions = [];

    /** @var array<string, mixed> */
    private array $catalog;

    /**
     * @param array<string, mixed> $catalog
     */
    public function __construct(
        array $catalog,
        private readonly DateTimeImmutable $now,
    ) {
        $this->catalog = $catalog;
        $this->index($catalog['categories'] ?? [], $this->categories, 'category');
        $this->index($catalog['products'] ?? [], $this->products, 'product');
        $this->index($catalog['companies'] ?? [], $this->companies, 'company');
        $this->index($catalog['promotions'] ?? [], $this->promotions, 'promotion', 'code');
    }

    /**
     * @param array<string, mixed> $cart
     * @return array<string, mixed>
     */
    public function calculate(array $cart): array
    {
        $registeredCustomer = $cart['registered_customer'] ?? false;
        if (!is_bool($registeredCustomer)) {
            throw new InvalidArgumentException('registered_customer must be a boolean.');
        }

        $rules = $this->catalogRules();
        $shipping = $this->shippingOptions($rules['shipping'] ?? null);
        $deliveryType = $cart['delivery'] ?? (string)array_key_first($shipping);
        if (!is_string($deliveryType) || !array_key_exists($deliveryType, $shipping)) {
            throw new InvalidArgumentException('delivery must match a shipping option in the catalog.');
        }

        $items = $cart['items'] ?? null;
        if (!is_array($items) || !array_is_list($items) || $items === []) {
            throw new InvalidArgumentException('items must be a non-empty list.');
        }

        $customerPercent = $registeredCustomer
            ? (int)($rules['registered_customer_discount_percent'] ?? 5)
            : 0;
        $lines = [];
        $automaticDiscountedTotal = 0;

        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new InvalidArgumentException('Each item must be an object.');
            }

            $productId = $item['product_id'] ?? null;
            $quantity = $item['quantity'] ?? null;
            if (!is_string($productId) || !isset($this->products[$productId])) {
                throw new InvalidArgumentException('Each item must contain a valid product_id.');
            }
            if (!is_int($quantity) || $quantity < 1) {
                throw new InvalidArgumentException('Item quantity must be a positive integer.');
            }

            $product = $this->products[$productId];
            $companyId = $product['company_id'] ?? null;
            if (!is_string($companyId) || !isset($this->companies[$companyId])) {
                throw new RuntimeException("Product {$productId} has no valid selling company.");
            }

            $unitPrice = $product['price'] ?? null;
            if (!is_int($unitPrice) || $unitPrice < 0) {
                throw new RuntimeException("Product {$productId} has an invalid price.");
            }

            $subtotal = $unitPrice * $quantity;
            $customerDiscount = $this->discount($subtotal, $customerPercent);
            $afterCustomer = $subtotal - $customerDiscount;
            $categoryPromotion = $this->bestCategoryPromotion($product);
            $categoryPercent = $categoryPromotion['discount_percent'] ?? 0;
            $categoryDiscount = $this->discount($afterCustomer, $categoryPercent);
            $beforePromo = $afterCustomer - $categoryDiscount;
            $automaticDiscountedTotal += $beforePromo;

            $lines[] = [
                'product_id' => $productId,
                'name' => $product['name'],
                'company_id' => $companyId,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'subtotal' => $subtotal,
                'discounts' => [
                    'registered_customer' => $customerDiscount,
                    'category' => $categoryDiscount,
                    'category_promotion' => $categoryPromotion['code'] ?? null,
                    'promo_code' => 0,
                ],
                'before_promo' => $beforePromo,
            ];
        }

        $promo = $this->resolvePromo($cart['promo_code'] ?? null, $automaticDiscountedTotal);
        $promoPercent = $promo['discount_percent'] ?? 0;
        $merchandiseTotal = 0;
        $totalCustomerDiscount = 0;
        $totalCategoryDiscount = 0;
        $totalPromoDiscount = 0;
        $companyGoods = [];

        foreach ($lines as &$line) {
            $promoDiscount = $this->discount($line['before_promo'], $promoPercent);
            $line['discounts']['promo_code'] = $promoDiscount;
            $line['total'] = $line['before_promo'] - $promoDiscount;
            unset($line['company_id'], $line['before_promo']);

            $merchandiseTotal += $line['total'];
            $totalCustomerDiscount += $line['discounts']['registered_customer'];
            $totalCategoryDiscount += $line['discounts']['category'];
            $totalPromoDiscount += $promoDiscount;
            $companyId = $this->products[$line['product_id']]['company_id'];
            $companyGoods[$companyId] = ($companyGoods[$companyId] ?? 0) + $line['total'];
        }
        unset($line);

        $gift = null;
        if ($merchandiseTotal >= (int)$rules['gift']['minimum_goods_total']) {
            $gift = [
                'name' => $rules['gift']['name'],
                'quantity' => 1,
            ];
        }

        $deliveryCost = $this->deliveryCost(
            $deliveryType,
            $merchandiseTotal,
            $shipping,
            $rules['free_from_goods_total'] ?? null,
        );
        $deliveryCompanyId = $this->deliveryCompany($companyGoods);
        $payments = $this->payments($companyGoods, $deliveryCompanyId, $deliveryCost);
        $total = $merchandiseTotal + $deliveryCost;

        return [
            'currency' => 'RUB',
            'timezone' => self::TIMEZONE,
            'items' => $lines,
            'discounts' => [
                'registered_customer' => $totalCustomerDiscount,
                'category' => $totalCategoryDiscount,
                'promo_code' => $totalPromoDiscount,
                'promo_code_applied' => $promo['code'] ?? null,
            ],
            'merchandise_total' => $merchandiseTotal,
            'gift' => $gift,
            'delivery' => [
                'type' => $deliveryType,
                'cost' => $deliveryCost,
            ],
            'total' => $total,
            'payments' => $payments,
        ];
    }

    /**
     * @param array<string, mixed> $product
     * @return array<string, mixed>|null
     */
    private function bestCategoryPromotion(array $product): ?array
    {
        $candidates = [];
        foreach ($product['category_ids'] ?? [] as $categoryId) {
            $visited = [];
            while (is_string($categoryId) && isset($this->categories[$categoryId]) && !isset($visited[$categoryId])) {
                $visited[$categoryId] = true;
                $category = $this->categories[$categoryId];
                $promotion = $category['promotion'] ?? null;
                if (
                    ($category['visible'] ?? false) === true
                    && is_array($promotion)
                    && $this->isActive($promotion)
                ) {
                    $candidates[] = [
                        'code' => $categoryId,
                        'discount_percent' => (int)$promotion['discount_percent'],
                    ];
                }
                $categoryId = $category['parent_id'] ?? null;
            }
        }

        usort(
            $candidates,
            static fn(array $left, array $right): int =>
                ($right['discount_percent'] <=> $left['discount_percent'])
                ?: ($left['code'] <=> $right['code']),
        );

        return $candidates[0] ?? null;
    }

    /**
     * @param array<string, mixed>|null $promotion
     */
    private function isActive(?array $promotion): bool
    {
        if ($promotion === null || !isset($promotion['starts_at'], $promotion['ends_at'], $promotion['discount_percent'])) {
            return false;
        }

        $timezone = new DateTimeZone(self::TIMEZONE);
        $now = $this->now->setTimezone($timezone);
        $start = (new DateTimeImmutable((string)$promotion['starts_at'], $timezone))->setTimezone($timezone);
        $end = (new DateTimeImmutable((string)$promotion['ends_at'], $timezone))->setTimezone($timezone);

        return $now >= $start && $now <= $end;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resolvePromo(mixed $code, int $eligibleTotal): ?array
    {
        if ($code === null) {
            return null;
        }
        if (!is_string($code)) {
            throw new InvalidArgumentException('promo_code must be a string.');
        }

        $normalized = strtoupper(trim($code));
        if ($normalized === '') {
            return null;
        }
        if (!isset($this->promotions[$normalized])) {
            throw new InvalidArgumentException('The promo code is invalid or expired.');
        }

        $promotion = $this->promotions[$normalized];
        if (!$this->isActive($promotion)) {
            throw new InvalidArgumentException('The promo code is invalid or expired.');
        }
        $minimum = $promotion['minimum_order'] ?? null;
        if ($minimum !== null && $eligibleTotal < $minimum) {
            throw new InvalidArgumentException(
                sprintf('The promo code requires a minimum order of %d RUB.', $minimum),
            );
        }

        $promotion['code'] = $normalized;

        return $promotion;
    }

    /**
     * @param array<array-key, int> $shipping
     */
    private function deliveryCost(
        string $type,
        int $goodsTotal,
        array $shipping,
        mixed $freeFromGoodsTotal,
    ): int
    {
        if (!is_int($freeFromGoodsTotal) || $freeFromGoodsTotal < 0) {
            throw new RuntimeException('The catalog free delivery threshold must be a non-negative integer.');
        }

        $price = $shipping[$type] ?? null;
        if (!is_int($price)) {
            throw new RuntimeException('The catalog contains an invalid shipping option.');
        }
        if ($type === 'express_price') {
            return $price;
        }

        if ($goodsTotal >= $freeFromGoodsTotal) {
            return 0;
        }

        return $price;
    }

    /**
     * @return array<array-key, int>
     */
    private function shippingOptions(mixed $shipping): array
    {
        if (!is_array($shipping) || $shipping === []) {
            throw new RuntimeException('The catalog must contain at least one shipping option.');
        }

        $options = [];
        foreach ($shipping as $type => $price) {
            $type = (string)$type;
            if ($type === '' || !is_int($price) || $price < 0) {
                throw new RuntimeException('The catalog contains an invalid shipping option.');
            }
            $options[$type] = $price;
        }

        return $options;
    }

    /**
     * @param array<string, int> $companyGoods
     */
    private function deliveryCompany(array $companyGoods): ?string
    {
        if ($companyGoods === []) {
            return null;
        }

        uksort(
            $companyGoods,
            static fn(string $left, string $right): int =>
                ($companyGoods[$right] <=> $companyGoods[$left]) ?: ($left <=> $right),
        );

        return array_key_first($companyGoods);
    }

    /**
     * @param array<string, int> $companyGoods
     * @return array<int, array<string, int|string>>
     */
    private function payments(array $companyGoods, ?string $deliveryCompanyId, int $deliveryCost): array
    {
        ksort($companyGoods);
        $payments = [];
        foreach ($companyGoods as $companyId => $goodsAmount) {
            $deliveryAmount = $companyId === $deliveryCompanyId ? $deliveryCost : 0;
            $payments[] = [
                'company_id' => $companyId,
                'company_name' => $this->companies[$companyId]['name'],
                'goods_amount' => $goodsAmount,
                'delivery_amount' => $deliveryAmount,
                'amount' => $goodsAmount + $deliveryAmount,
            ];
        }

        return $payments;
    }

    /** @return array<string, mixed> */
    private function catalogRules(): array
    {
        return $this->catalog['rules'] ?? [];
    }

    /**
     * @param array<int, array<string, mixed>> $entries
     * @param array<string, array<string, mixed>> $target
     */
    private function index(array $entries, array &$target, string $type, string $key = 'id'): void
    {
        foreach ($entries as $entry) {
            $id = $entry[$key] ?? null;
            if (!is_string($id) || $id === '' || isset($target[$id])) {
                throw new RuntimeException("The catalog contains an invalid {$type} identifier.");
            }
            $target[$id] = $entry;
        }
    }

    private function discount(int $amount, int $percent): int
    {
        if ($percent < 0 || $percent > 100) {
            throw new RuntimeException('A catalog discount must be between 0 and 100 percent.');
        }

        return (int)round($amount * $percent / 100, 0, PHP_ROUND_HALF_UP);
    }
}

<?php

declare(strict_types=1);

namespace app\services;

use JsonException;
use RuntimeException;

final class CatalogRepository
{
    public function __construct(
        private readonly string $path = __DIR__ . '/../data/catalog.json',
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function load(): array
    {
        $json = file_get_contents($this->path);
        if ($json === false) {
            throw new RuntimeException('Cannot read the product catalog.');
        }

        try {
            $catalog = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('The product catalog contains invalid JSON.', 0, $exception);
        }

        if (
            !is_array($catalog)
            || !isset($catalog['categories'], $catalog['products'], $catalog['companies'])
            || !is_array($catalog['categories'])
            || !is_array($catalog['products'])
            || !is_array($catalog['companies'])
        ) {
            throw new RuntimeException('catalog error: missing or invalid keys');
        }

        return $catalog;
    }
}

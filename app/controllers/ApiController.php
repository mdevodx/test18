<?php

declare(strict_types=1);

namespace app\controllers;

use app\services\CartCalculator;
use app\services\CatalogRepository;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use JsonException;
use Yii;
use yii\web\Controller;
use yii\web\Response;

final class ApiController extends Controller
{
    public $enableCsrfValidation = false;

    public function actionCatalog(): array
    {
        Yii::$app->response->format = Response::FORMAT_JSON;

        return (new CatalogRepository())->load();
    }

    /**
     * @return array<string, mixed>
     */
    public function actionCalculate(): array
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $request = Yii::$app->request;

        $contentType = strtolower(trim(explode(';', (string)$request->getContentType(), 2)[0]));
        if ($contentType !== 'application/json') {
            return $this->error(415, 'unsupported_media_type', 'Content-Type must be application/json.');
        }

        try {
            $rawBody = $request->getRawBody();
            $decoded = json_decode($rawBody, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->error(400, 'invalid_json', 'The request body must contain valid JSON.');
        }

        if (!is_object($decoded)) {
            return $this->error(422, 'invalid_cart', 'The JSON body must be an object.');
        }

        try {
            $cart = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
            $catalog = (new CatalogRepository())->load();
            $calculator = new CartCalculator(
                $catalog,
                new DateTimeImmutable('now', new DateTimeZone('Europe/Moscow')),
            );

            return $calculator->calculate($cart);
        } catch (InvalidArgumentException $exception) {
            return $this->error(422, 'invalid_cart', $exception->getMessage());
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function error(int $status, string $code, string $message): array
    {
        Yii::$app->response->statusCode = $status;

        return [
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
        ];
    }
}

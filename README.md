# Yii2 on Docker

Development environment with PHP 8.4 (FPM), Nginx, and MySQL 8.4. The Yii2
application is in `app/`. Published ports are bound to localhost.

## Start

```powershell
Copy-Item .env.example .env
docker compose up -d --build
```

Open [http://localhost:8080](http://localhost:8080). If you change `.env`,
restart the stack with `docker compose up -d`.

The Vue cart page is at [http://localhost:8080/cart.html](http://localhost:8080/cart.html).
It loads products from the catalog API and submits cart calculations to the
same API. Vue is loaded from unpkg, so the browser needs internet access.



## Useful commands

```powershell
docker compose ps
docker compose logs -f
docker compose exec php php yii
docker compose exec php vendor/bin/codecept build
docker compose exec php vendor/bin/codecept run Unit tests/Unit/CartCalculatorTest.php
docker compose down
```

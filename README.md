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

To create a fresh Yii2 app only when `app/` is empty:

```powershell
docker compose run --rm php composer create-project --prefer-dist yiisoft/yii2-app-basic .
```

## Useful commands

```powershell
docker compose ps
docker compose logs -f
docker compose exec php php yii
docker compose down
```

MySQL is available on port `3306`; the application uses the `yii2` database and
credentials from `.env`. The database data is persisted in the `mysql_data`
Docker volume. Default credentials are for local development only.

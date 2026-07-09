---
name: testing-scaffold
description: Bring up the Mzamo Docker stack and verify the app boots end-to-end (health endpoint, 404 routing, migrations, unit tests). Use when testing scaffold/infra changes or verifying the app runs from a fresh clone.
---

# Testing the Mzamo scaffold end-to-end

Mzamo is a PHP 8.2 MVC app (PDO + MySQL 8, Redis 7, no ORM). The runnable scaffold
lives behind an nginx + php-fpm Docker stack. Use this to prove the app boots and
serves requests.

## Bring up the stack
```bash
cd <repo>
docker compose up -d
# wait for MySQL health
for i in $(seq 1 30); do docker exec mzamo_mysql mysqladmin ping -h localhost -uroot -proot >/dev/null 2>&1 && break; sleep 2; done
docker compose exec -T php php bin/migrate.php          # apply migrations
docker compose exec -T php php bin/migrate.php --status # verify 7 applied, 0 pending
```
Ports: nginx **8080**, mysql 3306, redis 6379, mailpit web 8025.

## Golden-path checks (test through the browser at http://localhost:8080)
1. `GET /api/v1/health` → HTTP 200, body:
   `{"success":true,"data":{"status":"ok","database":"up","cache":"up","version":"0.1.0",...}}`
   Proves front controller → DI container → live MySQL + Redis. If `database`/`cache`
   show `down` or you get a 500, bootstrap/DI/connection wiring is broken.
2. `GET /api/v1/nonexistent` → HTTP 404, body:
   `{"success":false,"message":"Not Found","errors":[]}`
   Browser only shows the body — confirm the 404 **status** with
   `curl -s -o /dev/null -w "%{http_code}" http://localhost:8080/api/v1/nonexistent`.

## Regression
```bash
docker compose exec -T php vendor/bin/phpunit --testsuite=Unit
```
Expect `Tests: 74`. 3 tests are flagged "risky" (no assertions) in
`RedisSessionHandlerTest` plus 1 PHPUnit deprecation — these are pre-existing and are
NOT failures (exit code is still 0).

## Gotchas
- After a VM/process restart the containers stop but persist — just `docker compose up -d`
  again; the filesystem is intact, no rebuild needed.
- Inside Docker the app reaches services by name (`DB_HOST=mysql`, `REDIS_HOST=redis`),
  set as env vars on the php service in `docker-compose.yml`. Locally (no Docker) it
  defaults to `127.0.0.1`.
- The composer package for property tests is `giorgiosironi/eris` (NOT `eris/eris`,
  which does not exist on Packagist).
- Feature controllers/services (Auth, Quiz, Exam, etc.) referenced by routes are not
  built yet — only the scaffold + HealthController are testable.

## Devin Secrets Needed
None. Everything runs locally in Docker; no external credentials required.

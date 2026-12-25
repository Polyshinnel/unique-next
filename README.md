# uniqset2.com

Laravel 13 + Next.js 16 приложение в Docker-окружении с монолитным контейнером `app`, внутри которого вместе работают PHP-FPM, nginx, Next.js dev server и Horizon под управлением Supervisor.

## Архитектура

```text
┌─────────────────────────────────────────────────────────────────┐
│ docker compose (uniqset2_local)                                │
│                                                                 │
│ ┌─────────────────────────────────────────────────────────────┐ │
│ │ app                                                        │ │
│ │ nginx :80 -> host :28080                                   │ │
│ │ php-fpm :9000                                              │ │
│ │ next :3000 (только внутри контейнера)                      │ │
│ │ horizon                                                    │ │
│ │ supervisor управляет всеми процессами                      │ │
│ └──────────────────────────┬──────────────────────────────────┘ │
│                            │                                    │
│             ┌──────────────┴──────────────┐                     │
│             │                             │                     │
│       ┌─────┴─────┐                 ┌─────┴─────┐               │
│       │ db        │                 │ redis     │               │
│       │ :23306    │                 │ :26379    │               │
│       └───────────┘                 └───────────┘               │
└─────────────────────────────────────────────────────────────────┘
```

### Контейнеры

- `app` — основной контейнер: PHP 8.4 FPM, nginx, Node.js 22, Next.js, Horizon и Supervisor; наружу публикуется HTTP-порт `28080`
- `scheduler` — отдельный контейнер на том же образе с командой `php artisan schedule:work`
- `db` — MySQL 8.4 с хранением данных в volume `db_data`
- `redis` — Redis 7 с AOF persistence в volume `redis_data`

### Технологический стек

- Laravel 13
- Next.js 16
- React 19
- Mantine UI 9
- MySQL 8.4
- Redis 7
- Docker Compose

### SSR и API

- SSR-запросы из Next.js идут внутри контейнера `app` на `http://127.0.0.1/api` через `BACKEND_URL`
- Браузерные запросы идут на `/api/...` через same-origin nginx
- Health-check доступен по `GET /api/health`

## Быстрый старт

```bash
git clone <repo-url>
cd uniqset2.com

cp .env.example .env

docker compose up -d --build

docker compose exec app php artisan migrate --force

# Открыть в браузере
# http://localhost:28080
```

После старта можно проверить API:

```bash
curl http://localhost:28080/api/health
```

## Полезные команды

```bash
# Контейнеры и логи
docker compose ps
docker compose logs -f app
docker compose logs -f scheduler

# Подключиться к app
docker compose exec app sh

# Artisan
docker compose exec app php artisan migrate
docker compose exec app php artisan tinker
docker compose exec app php artisan cache:clear
docker compose exec app php artisan queue:restart

# Supervisor
docker compose exec app supervisorctl status
docker compose exec app supervisorctl status next

# Frontend
docker compose exec app npm run dev -- --hostname 0.0.0.0 --port 3000
docker compose exec app npm run build

# Проверки
curl http://localhost:28080/api/health
docker compose exec app php artisan tinker --execute="Cache::put('test', 'ok', 60); echo Cache::get('test');"
```

## Ручной запуск Next.js в dev режиме

По умолчанию локальный контейнер `app` поднимает Next.js в production-режиме через `supervisor`. Если нужно вручную включить hot reload и обычный `next dev`, остановите процесс `next` в supervisor и запустите dev server отдельно:

```bash
docker compose up -d
docker compose exec app supervisorctl stop next
docker compose exec app npm run dev -- --hostname 0.0.0.0 --port 3000
```

После этого приложение остается доступным по `http://localhost:28080`, потому что nginx в контейнере продолжает проксировать запросы на порт `3000`.

Если фронтенд нужно поднять с хоста, а не внутри контейнера:

```bash
npm install
npm run dev -- --hostname 0.0.0.0 --port 3000
```

В этом режиме Next.js будет доступен напрямую на `http://localhost:3000`. Его имеет смысл использовать, только если Laravel API и инфраструктура уже подняты отдельно.

## Импорт товаров и заполнение данных

### Импорт и обновление товаров

```bash
# Импорт товаров из XML-фида в очередь
docker compose exec app php artisan catalog:import-products

# Импорт товаров синхронно с выводом прогресса в консоль
docker compose exec app php artisan catalog:import-products --sync

# Импорт товаров с обновлением изменившихся полей существующих записей
docker compose exec app php artisan catalog:import-products --update-existing

# Импорт/обновление из произвольного фида
docker compose exec app php artisan catalog:import-products --url="https://example.com/feed.xml" --sync

# Быстрое обновление существующих товаров: статусы и цены
docker compose exec app php artisan catalog:update-existing-products

# Быстрое обновление существующих товаров синхронно
docker compose exec app php artisan catalog:update-existing-products --sync

# Полное обновление существующих товаров: поля и фото
docker compose exec app php artisan catalog:update-revision-products

# Полное обновление существующих товаров синхронно
docker compose exec app php artisan catalog:update-revision-products --sync
```

### Пользователь для Filament

```bash
docker compose exec app php artisan make:filament-user
```

Команда интерактивно попросит указать имя, email и пароль пользователя для входа в админ-панель Filament.

### Сиды базы данных

```bash
# Запустить все сиды из DatabaseSeeder
docker compose exec app php artisan db:seed

# Пересоздать таблицы, прогнать миграции и заново заполнить данными
docker compose exec app php artisan migrate:fresh --seed
```

## Конструктор товарных фидов

Откройте **Маркетинг → Товарные фиды** в Filament. Создайте фид или выберите существующий.

1. На вкладке **Основное** задайте идентификатор, формат XML или YML, активность и интервал обновления. Пустой интервал отключает запуск по расписанию.
2. На вкладке **Ассортимент** настройте фильтры, индивидуальные включения и исключения, затем нажмите **Подсчитать объявления**. Пустая группа фильтров допускает все значения. Выбор всех ячеек M/L включает все 25 известных пар. Исключения имеют приоритет, а индивидуальное включение обходит общие фильтры только для объявлений из публичного ассортимента. Лимит применяется ко всей выборке после сортировки по ID по возрастанию.
3. На вкладке **Структура** задайте декларацию и DOCTYPE. Выберите узел дерева, добавьте его дочерние элементы и атрибуты. Переставляйте соседние узлы кнопками **Выше** и **Ниже**. Например, для YML создайте `yml_catalog → shop → offers → offer`, а для `offer` выберите коллекцию **Объявления**. Повторяемый `picture` внутри `offer` берёт URL из коллекции **Фотографии**, а `param` из коллекции **Характеристики** получает название в атрибуте `name` и значение в тексте.
4. На вкладке **Поля и значения** добавьте таблицы соответствий. Назначьте таблицу в настройках текста или атрибута выбранного элемента на вкладке **Структура**. Для замены идентификаторов категорий используйте одну таблицу для `category/@id`, `category/@parentId` и `categoryId`. Если площадке требуется корневой `parentId="0"`, задайте подстановку `0` при отсутствии родительской категории.
5. На вкладке **Предпросмотр** выберите объявление из итогового ассортимента или размер выборки от 1 до 10 и нажмите **Сформировать пример**. Предпросмотр берёт текущие настройки формы. Ошибки обязательных значений показываются с путём элемента и ID объявления. Для скачивания площадкой сохраните фид и нажмите **Сформировать** в списке. URL появится после успешной публикации. При ошибке генерации будет доступна последняя корректная версия.

Производитель, модель и страна берутся из распознанных пар в публичных блоках характеристик. Видео извлекаются из публичного описания по поддерживаемым ссылкам YouTube, Rutube и VK Видео. Если в каталоге нет значения, настройте пропуск, подстановку или ошибку. Признак ручной активации «Не задана» соответствует пустому значению, сохранённому в каталоге.

В тестовых профилях ProStanki, TradeDir и РегТорг для атрибута `date` используется системная дата генерации в формате `Y-m-d H:i`. Для TradeDir и РегТорг в примерах также используется `SYSTEM` с идентификатором `shops.dtd`.

Миграция `2026_12_25_000000_provision_marketplace_feeds` создаёт эти три профиля или заполняет пустой профиль с тем же идентификатором. Она сохраняет ранее настроенные фиды и их ссылки. В новых профилях отбираются до 10 объявлений со статусом «В продаже». ProStanki обновляется каждые 40 минут, TradeDir и РегТорг запускаются вручную. Для URL и фотографий используется `APP_URL` окружения.

При развёртывании версии с миграцией обновите кэш конфигурации, если он используется, и перечитайте настройки воркерами Horizon:

```bash
docker compose exec app php artisan migrate --force
docker compose exec app php artisan horizon:terminate
```

Проверка модуля на отдельной базе `uniqset2_testing`:

```bash
docker compose exec app php artisan test tests/Feature/Feed
```

## Переменные окружения и порты

Основные значения для локального запуска уже описаны в `.env.example`.

| Переменная | Значение по умолчанию | Назначение |
|---|---:|---|
| `APP_HTTP_PORT` | `28080` | HTTP nginx на хосте |
| `MYSQL_HOST_PORT` | `23306` | MySQL на хосте |
| `REDIS_HOST_PORT` | `26379` | Redis на хосте |
| `DB_HOST` | `mysql` | имя MySQL-сервиса внутри Docker-сети |
| `REDIS_HOST` | `redis` | имя Redis-сервиса внутри Docker-сети |
| `FRONTEND_URL` | `http://localhost:28080` | frontend origin для Sanctum/CORS |

| Порт | Сервис |
|---|---|
| `28080` | nginx (HTTP) |
| `23306` | MySQL |
| `26379` | Redis |

## Production деплой

Production-конфигурация описана в [`docker-compose.prod.yml`](./docker-compose.prod.yml). Базовый запуск:

```bash
docker compose -f docker-compose.prod.yml up -d --build
```

Особенности production-сборки:

- `app` и `scheduler` используют тот же `Dockerfile`
- статические и runtime-файлы для `storage/app/public` вынесены в volume `storage_public_data`
- наружу публикуется только HTTP-порт приложения

## Что проверить после запуска

- `docker compose ps` показывает `app`, `scheduler`, `db`, `redis` в статусе `Up`
- `docker compose exec app supervisorctl status` показывает `php-fpm`, `nginx`, `next`, `horizon` в статусе `RUNNING`
- `http://localhost:28080` открывает SSR-страницу Next.js
- `http://localhost:28080/api/health` возвращает статус `ok` или диагностический `degraded`

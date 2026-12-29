# Проверка чтения заявок на закупку

Из корня чистого клона установите зависимости по `composer.lock` командой
`composer install --no-scripts`. Для теста нужны PHP 8.4+ с расширениями проекта,
OpenSSL и PDO SQLite, а также внешний PHPUnit 12.5 с его зависимостями.
Укажите путь к PHP-скрипту PHPUnit в первой строке.

```sh
PHPUNIT=/absolute/path/to/vendor/bin/phpunit
env -i PATH="$PATH" APP_ENV=test APP_DEBUG=0 KERNEL_CLASS=App\\Kernel \
  APP_SECRET=test DIRECTORY_URL=http://directory.test DIRECTORY_SERVICE_TOKEN=test \
  MINIO_REGION=test MINIO_ENDPOINT=http://invalid.test MINIO_ACCESS_KEY=test \
  MINIO_SECRET_KEY=test MINIO_PURCHASE_BUCKET=test IMGPROXY_CACHE_BASE_URL=http://invalid.test \
  RABBITMQ_TRANSPORT_DSN=in-memory:// DEFAULT_URI=http://localhost \
  php -d variables_order=EGPCS "$PHPUNIT" --no-configuration --do-not-cache-result \
  --bootstrap vendor/autoload.php tests/PurchaseReadTest.php
```

Команда рассчитана на POSIX shell. Тест сам создаёт пару ключей для JWT
и базу SQLite в памяти, а запросы к справочнику обрабатывает MockHttpClient.
После установки зависимостей тест можно запускать без сети и файлов `.env`.
Проверено на PHP 8.5.8 и PHPUnit 12.5.6, прошёл 1 тест со 106 проверками.

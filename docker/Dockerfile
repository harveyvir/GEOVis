FROM php:8.4-cli-bookworm

# Build with CN_MIRRORS=1 from mainland China: switches apt to the Aliyun
# Debian mirror and Composer to the Aliyun Packagist mirror (deb.debian.org
# and packagist.org are slow/unreliable from there; apt fails with exit 100
# when `apt-get update` cannot fetch its indexes). Default 0 = upstream.
ARG CN_MIRRORS=0

# System packages + PHP extensions GEOVis needs.
RUN set -eux; \
    if [ "$CN_MIRRORS" = "1" ]; then \
      for f in /etc/apt/sources.list.d/debian.sources /etc/apt/sources.list; do \
        [ -f "$f" ] && sed -i 's|https\?://deb.debian.org|https://mirrors.aliyun.com|g; s|https\?://security.debian.org|https://mirrors.aliyun.com|g' "$f"; \
      done; \
    fi; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
      git unzip libpq-dev libzip-dev libpng-dev libicu-dev; \
    docker-php-ext-install pdo_pgsql pgsql zip gd intl bcmath pcntl; \
    pecl install redis; \
    docker-php-ext-enable redis; \
    apt-get clean; rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

RUN if [ "$CN_MIRRORS" = "1" ]; then \
      composer config -g repo.packagist composer https://mirrors.aliyun.com/composer; \
    fi

WORKDIR /var/www/html

# Install PHP dependencies first (better layer caching); the compose file
# bind-mounts the source tree over this at runtime.
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-scripts --prefer-dist \
    && rm -rf /root/.composer/cache

COPY . ./

RUN composer dump-autoload --optimize \
    && php artisan package:discover --ansi || true

# Keep container environment overrides when starting the development server.
CMD ["php", "artisan", "serve", "--host=0.0.0.0", "--port=8000", "--no-reload"]

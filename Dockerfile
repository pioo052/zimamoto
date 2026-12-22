FROM php:8.2-cli

RUN apt-get update && apt-get install -y \
    curl libcurl4-openssl-dev libonig-dev libxml2-dev libzip-dev libsqlite3-dev unzip \
    && curl -fsSL https://nodesource.com | bash - \
    && apt-get install -y nodejs \
    && docker-php-ext-install pdo pdo_mysql pdo_sqlite curl mbstring xml zip \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

WORKDIR /app
COPY . .
RUN npm install && npm run build
RUN mkdir -p /app/server/data/uploads /app/server/data/logs && chmod -R 777 /app/server/data

CMD ["sh", "-c", "php -S 0.0.0.0:${PORT:-10000} router.php"]

FROM php:8.2-apache

# Install system deps needed to compile pdo_pgsql
RUN apt-get update && apt-get install -y --no-install-recommends \
    libpq-dev \
  && docker-php-ext-install pdo_pgsql \
  && apt-get purge -y --auto-remove \
  && rm -rf /var/lib/apt/lists/*

# Copy project
COPY . /var/www/html/

EXPOSE 80

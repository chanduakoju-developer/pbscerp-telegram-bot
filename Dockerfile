FROM php:8.4-apache

RUN apt-get update && apt-get install -y \
    libcurl4-openssl-dev \
    libxml2-dev \
    libpng-dev \
    libjpeg62-turbo-dev \
    libfreetype6-dev \
    fonts-dejavu-core \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install \
       curl \
       dom \
       gd \
       mysqli \
       pdo \
       pdo_mysql \
    && rm -rf /var/lib/apt/lists/*

RUN sed -i 's/^Listen 80$/Listen 10000/' /etc/apache2/ports.conf \
 && sed -i 's/<VirtualHost \*:80>/<VirtualHost *:10000>/' /etc/apache2/sites-available/000-default.conf

WORKDIR /var/www/html
COPY . /var/www/html/

RUN mkdir -p /var/www/tmp && chown -R www-data:www-data /var/www/tmp /var/www/html

EXPOSE 10000
CMD ["apache2-foreground"]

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
if (isset($_GET['cron']) && $_GET['cron'] === '1') {
    if (!defined('WEBHOOK_SECRET') || WEBHOOK_SECRET === '' ||
        !hash_equals((string)WEBHOOK_SECRET, (string)($_GET['token'] ?? ''))) {
        http_response_code(403);
        exit('Forbidden');
    }
    if (!is_dir(BOT_DIR)) mkdir(BOT_DIR, 0700, true);
    $lock = fopen(BOT_DIR . '/monitor.lock', 'c');
    if ($lock && flock($lock, LOCK_EX | LOCK_NB)) {
        checkAllStudents();
        flock($lock, LOCK_UN);
        fclose($lock);
    }
    exit('OK');
}
RUN mkdir -p /var/www/tmp && chown -R www-data:www-data /var/www/tmp /var/www/html

EXPOSE 10000
CMD ["apache2-foreground"]

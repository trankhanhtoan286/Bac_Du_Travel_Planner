FROM php:8.2-apache

# Cài đặt extension PDO MySQL, PDO SQLite
RUN apt-get update && apt-get install -y \
    libsqlite3-dev \
    libzip-dev \
    zip \
    && docker-php-ext-install pdo pdo_mysql pdo_sqlite \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

# Cấu hình Apache nhận DocumentRoot và bật AllowOverride All cho quy tắc bảo vệ .htaccess
ENV APACHE_DOCUMENT_ROOT=/var/www/html
ENV DB_DRIVER=sqlite
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf
RUN sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf \
    && sed -ri -e 's/AllowOverride None/AllowOverride All/g' /etc/apache2/apache2.conf

# Nâng giới hạn upload ảnh đại diện lên 8MB/10MB đồng bộ với quy định 5MB trên ứng dụng
RUN printf "upload_max_filesize = 8M\npost_max_size = 10M\n" > /usr/local/etc/php/conf.d/uploads.ini

WORKDIR /var/www/html
COPY . /var/www/html/

# Cấp quyền ghi cho thư mục uploads và database (chứa SQLite runtime nếu không dùng MySQL)
RUN mkdir -p /var/www/html/uploads/avatars /var/www/html/database \
    && chown -R www-data:www-data /var/www/html \
    && chmod -R 775 /var/www/html/uploads \
    && chmod -R 775 /var/www/html/database

# Script khởi động tự động bind port theo biến môi trường $PORT (tương thích Render / Railway / Local)
RUN echo '#!/bin/bash\n\
PORT="${PORT:-80}"\n\
sed -i "s/Listen 80/Listen $PORT/" /etc/apache2/ports.conf\n\
sed -i "s/:80/:$PORT/" /etc/apache2/sites-available/*.conf\n\
exec apache2-foreground\n' > /usr/local/bin/start-app.sh \
    && chmod +x /usr/local/bin/start-app.sh

EXPOSE 80 10000

CMD ["/usr/local/bin/start-app.sh"]

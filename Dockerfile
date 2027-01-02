FROM php:8.3-apache
RUN docker-php-ext-install pdo_mysql && a2enmod rewrite remoteip
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
 && printf '<Directory /var/www/html/public>\n  AllowOverride All\n  Require all granted\n</Directory>\n' >> /etc/apache2/apache2.conf
# Behind Railway's proxy, count tries per visitor and not for everyone together
RUN printf 'RemoteIPHeader X-Real-IP\nRemoteIPInternalProxy 100.64.0.0/10\n' > /etc/apache2/conf-available/proxy.conf && a2enconf proxy
COPY . /var/www/html
CMD ["sh", "/var/www/html/docker-start.sh"]

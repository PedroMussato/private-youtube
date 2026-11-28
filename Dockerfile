# My Videos - private YouTube offline library
# One image, used by both the web service and the scheduler service.
FROM php:8.3-apache
# (curl, mbstring, pdo_sqlite and simplexml are already built into this image)

ENV DEBIAN_FRONTEND=noninteractive

RUN apt-get update \
 && apt-get install -y --no-install-recommends \
      ffmpeg ca-certificates curl \
 && a2enmod rewrite headers \
 && rm -rf /var/lib/apt/lists/*

# yt-dlp: standalone binary (no Python needed). Found automatically in /usr/local/bin.
RUN curl -fsSL https://github.com/yt-dlp/yt-dlp/releases/latest/download/yt-dlp_linux \
      -o /usr/local/bin/yt-dlp \
 && chmod 755 /usr/local/bin/yt-dlp \
 && /usr/local/bin/yt-dlp --version

# App lives OUTSIDE the web root, exactly like on shared hosting.
COPY app/    /var/www/app/
COPY public/ /var/www/html/

# TLS is handled outside the container (reverse proxy), so drop the HTTPS redirect.
# Secure cookies still work when the proxy sends X-Forwarded-Proto: https.
RUN sed -i '/# Force HTTPS/,/^$/d' /var/www/html/.htaccess \
 && head -5 /var/www/html/.htaccess

COPY docker/apache.conf  /etc/apache2/conf-available/ytlib.conf
COPY docker/php.ini      /usr/local/etc/php/conf.d/ytlib.ini
COPY docker/scheduler.sh /usr/local/bin/ytlib-scheduler
RUN a2enconf ytlib \
 && chmod 755 /usr/local/bin/ytlib-scheduler \
 && mkdir -p /var/www/app/data/storage /var/www/app/data/tmp /var/www/app/data/sessions /var/www/app/data/bin \
 && chown -R www-data:www-data /var/www/app/data \
 && chmod 700 /var/www/app/data/sessions

VOLUME /var/www/app/data
EXPOSE 80

HEALTHCHECK --interval=30s --timeout=5s --start-period=10s \
  CMD curl -fsS -o /dev/null http://127.0.0.1/robots.txt || exit 1

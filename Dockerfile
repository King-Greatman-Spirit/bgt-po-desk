FROM php:8.3-cli

# Tools the app can use when present: pdftotext (poppler) and OCR (tesseract).
RUN apt-get update \
    && apt-get install -y --no-install-recommends poppler-utils tesseract-ocr \
    && docker-php-ext-install pdo_mysql \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /app
COPY . /app

# Render (and similar hosts) pass the port in $PORT.
# SQLite demo data is seeded on first boot. With BGT_DB_DRIVER=mysql the
# database is expected to be provisioned separately (see README), so the
# demo reset is not run automatically.
CMD ["sh", "-c", "if [ \"$BGT_DB_DRIVER\" != \"mysql\" ] && [ ! -f storage/bgt.sqlite ]; then php seed.php; fi; php -S 0.0.0.0:${PORT:-8080} -t public"]

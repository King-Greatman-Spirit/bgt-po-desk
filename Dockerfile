FROM php:8.3-cli

# Tools the app can use when present: pdftotext (poppler) and OCR (tesseract).
RUN apt-get update \
    && apt-get install -y --no-install-recommends poppler-utils tesseract-ocr \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /app
COPY . /app

# Render (and similar hosts) pass the port in $PORT.
# The database is seeded with demo data on first boot.
CMD ["sh", "-c", "[ -f storage/bgt.sqlite ] || php seed.php; php -S 0.0.0.0:${PORT:-8080} -t public"]

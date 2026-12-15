FROM python:3.12-slim

WORKDIR /app

RUN apt-get update && apt-get install -y --no-install-recommends \
    libgl1 libglib2.0-0 curl \
    && rm -rf /var/lib/apt/lists/* \
    && useradd -m -u 10001 -s /bin/bash tideuser

COPY ai-service/requirements.txt ./
RUN pip install --no-cache-dir -r requirements.txt

COPY ai-service/ ./
RUN mkdir -p /app/shared_uploads && chown -R tideuser:tideuser /app

USER tideuser
EXPOSE 8001
HEALTHCHECK --interval=15s --timeout=5s --retries=3 CMD curl -f http://127.0.0.1:8001/health || exit 1
CMD ["uvicorn", "app.main:app", "--host", "0.0.0.0", "--port", "8001"]

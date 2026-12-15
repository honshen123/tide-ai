from pathlib import Path
from pydantic_settings import BaseSettings, SettingsConfigDict

ROOT_DIR = Path(__file__).resolve().parents[3]
ENV_PATH = ROOT_DIR / ".env" if (ROOT_DIR / ".env").exists() else ROOT_DIR / ".env.example"


class Settings(BaseSettings):
    model_config = SettingsConfigDict(env_file=str(ENV_PATH), extra="ignore")

    APP_ENV: str = "development"
    REDIS_HOST: str = "127.0.0.1"
    REDIS_PORT: int = 6379
    REDIS_PASSWORD: str = ""
    REDIS_DB: int = 0
    REDIS_QUEUE_PREFIX: str = "tide:queue:"

    STORAGE_LOCAL_ROOT: str = str(ROOT_DIR / "backend" / "storage" / "uploads")
    INTERNAL_WEBHOOK_SECRET: str = "tide-internal-hmac-secret-change-me-2026"
    BACKEND_CALLBACK_URL: str = "http://127.0.0.1:8000/api/v1/internal/worker/callback"

    WORKER_ID: str = "worker-01"
    WORKER_CONCURRENCY: int = 4
    WORKER_GLOBAL_MAX_CONCURRENCY: int = 20
    WORKER_DEFAULT_USER_CONCURRENCY: int = 3
    WORKER_DEFAULT_MODEL_CONCURRENCY: int = 10
    WORKER_TASK_TIMEOUT_SECONDS: int = 180
    WORKER_MAX_RETRIES: int = 3


settings = Settings()

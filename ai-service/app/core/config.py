from __future__ import annotations

from pathlib import Path
from typing import List
from pydantic_settings import BaseSettings, SettingsConfigDict

ROOT_DIR = Path(__file__).resolve().parents[3]
# P0-001: 仅当真实 .env 存在时加载；CI/测试环境下严禁隐式回退加载含 /var/www 路径的 .env.example
ENV_PATH = ROOT_DIR / ".env" if (ROOT_DIR / ".env").exists() else None

WEAK_SECRET_MARKERS = ("change-me", "change_me", "default", "secret-key", "example")


class Settings(BaseSettings):
    model_config = SettingsConfigDict(
        env_file=str(ENV_PATH) if ENV_PATH is not None else None,
        extra="ignore",
    )

    APP_ENV: str = "development"
    REDIS_HOST: str = "127.0.0.1"
    REDIS_PORT: int = 6379
    REDIS_PASSWORD: str = ""
    REDIS_DB: int = 0
    REDIS_QUEUE_PREFIX: str = "tide:queue:"

    STORAGE_LOCAL_ROOT: str = str(ROOT_DIR / "backend" / "storage" / "uploads")

    # P0-001 / P0-005: 独立内部服务 HMAC 签名密钥（支持密钥轮换）
    INTERNAL_SERVICE_SECRET: str = ""
    INTERNAL_SERVICE_SECRET_PREVIOUS: str = ""
    INTERNAL_WEBHOOK_SECRET: str = ""
    INTERNAL_ALLOWED_SERVICES: str = "tide-php-backend,tide-ai-worker"
    INTERNAL_TIMESTAMP_WINDOW_SECONDS: int = 300
    INTERNAL_RATE_LIMIT_PER_MIN: int = 600

    # P0-003: SSRF 域名白名单与超时/响应大小限制
    AI_PROVIDER_ALLOWED_DOMAINS: str = (
        "ark.cn-beijing.volces.com,ark.ap-southeast.bytepluses.com,"
        "api.openai.com,dashscope.aliyuncs.com,api.deepseek.com,"
        "api.klingai.com,api.runwayml.com"
    )
    SSRF_MAX_RESPONSE_BYTES: int = 20 * 1024 * 1024  # 20MB
    SSRF_CONNECT_TIMEOUT_SECONDS: float = 10.0

    # P0-004: 图片最大大小与解压像素上限（防解压炸弹）
    MAX_IMAGE_FILE_BYTES: int = 30 * 1024 * 1024
    MAX_IMAGE_PIXELS: int = 40_000_000

    BACKEND_CALLBACK_URL: str = "http://127.0.0.1:8000/api/v1/internal/worker/callback"

    WORKER_ID: str = "worker-01"
    WORKER_CONCURRENCY: int = 4
    WORKER_GLOBAL_MAX_CONCURRENCY: int = 20
    WORKER_DEFAULT_USER_CONCURRENCY: int = 3
    WORKER_DEFAULT_MODEL_CONCURRENCY: int = 10
    WORKER_TASK_TIMEOUT_SECONDS: int = 180
    WORKER_LEASE_TTL_SECONDS: int = 60
    WORKER_LEASE_RENEW_INTERVAL_SECONDS: int = 20
    WORKER_MAX_RETRIES: int = 3
    WORKER_OUTBOX_DB_PATH: str = ""
    WORKER_OUTBOX_MIN_FREE_MB: int = 100

    def active_service_secret(self) -> str:
        return (self.INTERNAL_SERVICE_SECRET or self.INTERNAL_WEBHOOK_SECRET or "").strip()

    def allowed_services(self) -> List[str]:
        return [s.strip() for s in self.INTERNAL_ALLOWED_SERVICES.split(",") if s.strip()]

    def allowed_provider_domains(self) -> List[str]:
        return [d.strip().lower() for d in self.AI_PROVIDER_ALLOWED_DOMAINS.split(",") if d.strip()]

    def validate_production_security(self) -> None:
        """P0-001 & P0-005: 生产环境缺失密钥或使用弱默认密钥时拒绝启动"""
        secret = self.active_service_secret()
        if self.APP_ENV.lower() == "production":
            if not secret or len(secret) < 32:
                raise RuntimeError(
                    "FATAL: INTERNAL_SERVICE_SECRET must be set and >= 32 chars in production"
                )
            lower = secret.lower()
            if any(m in lower for m in WEAK_SECRET_MARKERS):
                raise RuntimeError(
                    "FATAL: INTERNAL_SERVICE_SECRET contains weak/default placeholder in production"
                )


settings = Settings()
settings.validate_production_security()

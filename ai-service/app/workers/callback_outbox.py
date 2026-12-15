from __future__ import annotations

import json
import secrets
import shutil
import sqlite3
import time
from pathlib import Path
from typing import Any, Dict, List, Optional
from urllib.parse import urlparse

from app.core.config import settings


class CallbackOutboxStore:
    """
    P1-018 & P1-019: 统一 Worker 回调持久化 Outbox（唯一真实数据源：SQLite WAL）
    架构说明：
    - 适用于单机 / 单宿主 Docker Compose 共享持久化卷部署（ai-service 与 ai-worker 共享同一命名卷）。
    - 严禁在未经验证的跨主机 NFS/SMB 共享目录部署 SQLite WAL；多主机横向扩展需迁移至共享 RDBMS。
    核心保障：
    - 独立于 Redis 与 PHP 进程，支持 PHP/Redis 临时不可用或 Worker 强杀后的断点续传
    - 全局唯一 event_id 去重
    - P1-019 严格锁所有权（lock_token）：领取生成唯一 token，续租/成功/失败均校验 token，旧 Worker 绝不可覆盖新 Worker 状态
    - 指数退避、死信状态 (dead_letter) 与人工恢复完整历史保留 (recovery_history)
    - 内置磁盘空间监控、WAL 健康检查与在线热备份/恢复能力
    """

    def __init__(self, db_path: Optional[str] = None):
        if db_path:
            self.db_path = Path(db_path)
        elif settings.WORKER_OUTBOX_DB_PATH:
            self.db_path = Path(settings.WORKER_OUTBOX_DB_PATH)
        else:
            root = Path(settings.STORAGE_LOCAL_ROOT)
            root.mkdir(parents=True, exist_ok=True)
            self.db_path = root / ".worker_callback_outbox.db"
        self.db_path.parent.mkdir(parents=True, exist_ok=True)
        self._init_schema()

    def _connect(self) -> sqlite3.Connection:
        conn = sqlite3.connect(str(self.db_path), timeout=15.0, isolation_level=None)
        conn.row_factory = sqlite3.Row
        conn.execute("PRAGMA journal_mode=WAL;")
        conn.execute("PRAGMA synchronous=NORMAL;")
        conn.execute("PRAGMA busy_timeout=10000;")
        return conn

    def _init_schema(self) -> None:
        with self._connect() as conn:
            conn.execute(
                """
                CREATE TABLE IF NOT EXISTS ai_worker_callback_outbox (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    event_id TEXT NOT NULL UNIQUE,
                    task_no TEXT NOT NULL,
                    subtask_no TEXT,
                    target_service TEXT NOT NULL DEFAULT 'tide-php-backend',
                    request_path TEXT NOT NULL,
                    target_url TEXT NOT NULL,
                    payload TEXT NOT NULL,
                    status TEXT NOT NULL DEFAULT 'pending',
                    retry_count INTEGER NOT NULL DEFAULT 0,
                    max_retries INTEGER NOT NULL DEFAULT 8,
                    next_retry_at REAL NOT NULL,
                    locked_by TEXT,
                    lock_token TEXT,
                    locked_until REAL,
                    last_error TEXT,
                    recovery_history TEXT NOT NULL DEFAULT '[]',
                    succeeded_at REAL,
                    created_at REAL NOT NULL,
                    updated_at REAL NOT NULL
                )
                """
            )
            # 兼容既有 V1.1.1 SQLite 库在线补齐 V1.1.2 列
            cols = {r["name"] for r in conn.execute("PRAGMA table_info(ai_worker_callback_outbox)").fetchall()}
            if "lock_token" not in cols:
                conn.execute("ALTER TABLE ai_worker_callback_outbox ADD COLUMN lock_token TEXT")
            if "recovery_history" not in cols:
                conn.execute("ALTER TABLE ai_worker_callback_outbox ADD COLUMN recovery_history TEXT NOT NULL DEFAULT '[]'")
            conn.execute(
                "CREATE INDEX IF NOT EXISTS idx_wcb_status_retry ON ai_worker_callback_outbox(status, next_retry_at)"
            )

    def check_disk_space(self, min_free_mb: Optional[int] = None) -> Dict[str, Any]:
        """P1-018: 监控 Outbox 所在磁盘剩余空间"""
        threshold = min_free_mb if min_free_mb is not None else settings.WORKER_OUTBOX_MIN_FREE_MB
        usage = shutil.disk_usage(str(self.db_path.parent))
        free_mb = round(usage.free / (1024 * 1024), 2)
        total_mb = round(usage.total / (1024 * 1024), 2)
        return {
            "path": str(self.db_path.parent),
            "free_mb": free_mb,
            "total_mb": total_mb,
            "min_free_mb": threshold,
            "healthy": free_mb >= threshold,
        }

    def check_wal_health(self) -> Dict[str, Any]:
        """P1-018: 执行 SQLite WAL 完整性检查与被动 Checkpoint 维护"""
        with self._connect() as conn:
            mode = str(conn.execute("PRAGMA journal_mode;").fetchone()[0])
            quick = str(conn.execute("PRAGMA quick_check;").fetchone()[0])
            ckpt = conn.execute("PRAGMA wal_checkpoint(PASSIVE);").fetchone()
            return {
                "journal_mode": mode,
                "quick_check": quick,
                "checkpoint_busy": int(ckpt[0]) if ckpt else 0,
                "checkpoint_log_frames": int(ckpt[1]) if ckpt else 0,
                "checkpoint_done_frames": int(ckpt[2]) if ckpt else 0,
                "healthy": quick.lower() == "ok" and mode.lower() == "wal",
            }

    def backup_to(self, dest_path: str) -> str:
        """P1-018: 使用 SQLite Online Backup API 原子热备份"""
        target = Path(dest_path)
        target.parent.mkdir(parents=True, exist_ok=True)
        src = self._connect()
        dst = sqlite3.connect(str(target))
        try:
            src.backup(dst)
        finally:
            dst.close()
            src.close()
        return str(target)

    def restore_from(self, src_path: str) -> bool:
        """P1-018: 从已验证的 SQLite 备份文件恢复 Outbox 数据库"""
        source = Path(src_path)
        if not source.is_file():
            raise FileNotFoundError(f"Backup file not found: {src_path}")
        src = sqlite3.connect(str(source))
        try:
            check = str(src.execute("PRAGMA quick_check;").fetchone()[0])
            if check.lower() != "ok":
                raise RuntimeError(f"Backup integrity check failed: {check}")
            dst = self._connect()
            try:
                src.backup(dst)
            finally:
                dst.close()
        finally:
            src.close()
        return True

    def enqueue(
        self,
        event_id: str,
        task_no: str,
        target_url: str,
        payload: Dict[str, Any],
        subtask_no: Optional[str] = None,
        target_service: str = "tide-php-backend",
        max_retries: int = 8,
    ) -> bool:
        """幂等写入持久化回调事件；相同 event_id 返回 False 而不重复插入"""
        disk = self.check_disk_space()
        if not disk["healthy"]:
            raise OSError(f"Insufficient disk space for outbox: {disk['free_mb']}MB < {disk['min_free_mb']}MB")
        now = time.time()
        path = urlparse(target_url).path or "/api/v1/internal/worker/callback"
        raw = json.dumps(payload, ensure_ascii=False, separators=(",", ":"))
        with self._connect() as conn:
            try:
                conn.execute(
                    """
                    INSERT INTO ai_worker_callback_outbox
                      (event_id, task_no, subtask_no, target_service, request_path, target_url, payload,
                       status, retry_count, max_retries, next_retry_at, recovery_history, created_at, updated_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, 'pending', 0, ?, ?, '[]', ?, ?)
                    """,
                    (event_id, task_no, subtask_no, target_service, path, target_url, raw, max_retries, now, now, now),
                )
                return True
            except sqlite3.IntegrityError:
                return False

    def claim_due(self, worker_id: str, limit: int = 10, lock_seconds: int = 30) -> List[Dict[str, Any]]:
        """P1-019: 原子领取到期回调事件，并为每次领取签发全局唯一 lock_token"""
        now = time.time()
        lock_until = now + lock_seconds
        claimed: List[Dict[str, Any]] = []
        conn = self._connect()
        try:
            conn.execute("BEGIN IMMEDIATE")
            rows = conn.execute(
                """
                SELECT * FROM ai_worker_callback_outbox
                WHERE (status = 'pending' AND next_retry_at <= ?)
                   OR (status = 'processing' AND locked_until IS NOT NULL AND locked_until <= ?)
                ORDER BY next_retry_at ASC, id ASC
                LIMIT ?
                """,
                (now, now, limit),
            ).fetchall()
            for r in rows:
                token = f"{worker_id}:{secrets.token_hex(12)}"
                conn.execute(
                    """
                    UPDATE ai_worker_callback_outbox
                    SET status = 'processing', locked_by = ?, lock_token = ?, locked_until = ?, updated_at = ?
                    WHERE id = ?
                    """,
                    (worker_id, token, lock_until, now, r["id"]),
                )
                item = dict(r)
                item["status"] = "processing"
                item["locked_by"] = worker_id
                item["lock_token"] = token
                item["locked_until"] = lock_until
                claimed.append(item)
            conn.execute("COMMIT")
        except Exception:
            conn.execute("ROLLBACK")
            raise
        finally:
            conn.close()
        return claimed

    def renew_lock(self, event_id: str, lock_token: str, extend_seconds: int = 30) -> bool:
        """P1-023: 续租必须严格校验 event_id + lock_token + status='processing' + 锁未过期 (locked_until > now)"""
        if not lock_token or not isinstance(lock_token, str):
            raise ValueError("lock_token is required")
        now = time.time()
        new_until = now + extend_seconds
        with self._connect() as conn:
            cur = conn.execute(
                """
                UPDATE ai_worker_callback_outbox
                SET locked_until = ?, updated_at = ?
                WHERE event_id = ? AND lock_token = ? AND status = 'processing'
                  AND locked_until IS NOT NULL AND locked_until > ?
                """,
                (new_until, now, event_id, lock_token, now),
            )
            return cur.rowcount > 0

    def mark_succeeded(self, event_id: str, lock_token: str) -> bool:
        """P1-023: 成功提交必须校验 event_id + lock_token + status='processing' + 锁未过期"""
        if not lock_token or not isinstance(lock_token, str):
            raise ValueError("lock_token is required")
        now = time.time()
        with self._connect() as conn:
            cur = conn.execute(
                """
                UPDATE ai_worker_callback_outbox
                SET status = 'succeeded', locked_by = NULL, lock_token = NULL, locked_until = NULL,
                    last_error = NULL, succeeded_at = ?, updated_at = ?
                WHERE event_id = ? AND lock_token = ? AND status = 'processing'
                  AND locked_until IS NOT NULL AND locked_until > ?
                """,
                (now, now, event_id, lock_token, now),
            )
            return cur.rowcount > 0

    def mark_failed(self, event_id: str, error_message: str, lock_token: str) -> str:
        """P1-023: 强制校验必填 lock_token + status='processing' + 锁未过期；禁止 None 绕过"""
        if not lock_token or not isinstance(lock_token, str):
            raise ValueError("lock_token is required and cannot be empty or None")
        now = time.time()
        conn = self._connect()
        try:
            conn.execute("BEGIN IMMEDIATE")
            row = conn.execute(
                "SELECT retry_count, max_retries, status, lock_token, locked_until FROM ai_worker_callback_outbox WHERE event_id = ?",
                (event_id,),
            ).fetchone()
            if not row:
                conn.execute("COMMIT")
                return "missing"
            if (
                row["lock_token"] != lock_token
                or row["status"] != "processing"
                or row["locked_until"] is None
                or float(row["locked_until"]) <= now
            ):
                conn.execute("COMMIT")
                return "stale_token"
            retry = int(row["retry_count"]) + 1
            max_r = int(row["max_retries"])
            new_status = "dead_letter" if retry >= max_r else "pending"
            backoff = min(300, 2 ** retry)
            conn.execute(
                """
                UPDATE ai_worker_callback_outbox
                SET status = ?, retry_count = ?, next_retry_at = ?,
                    locked_by = NULL, lock_token = NULL, locked_until = NULL, last_error = ?, updated_at = ?
                WHERE event_id = ? AND lock_token = ? AND status = 'processing'
                """,
                (new_status, retry, now + backoff, error_message[:500], now, event_id, lock_token),
            )
            conn.execute("COMMIT")
            return new_status
        except Exception:
            conn.execute("ROLLBACK")
            raise
        finally:
            conn.close()

    def recover_dead_letter(self, event_id: str, operator: str = "system", reason: str = "manual_recovery") -> bool:
        """P1-019: 人工恢复死信回调事件重新进入 pending，同时完整保留历史恢复审计记录"""
        now = time.time()
        conn = self._connect()
        try:
            conn.execute("BEGIN IMMEDIATE")
            row = conn.execute(
                "SELECT status, retry_count, last_error, recovery_history FROM ai_worker_callback_outbox WHERE event_id = ?",
                (event_id,),
            ).fetchone()
            if not row or row["status"] != "dead_letter":
                conn.execute("COMMIT")
                return False
            try:
                history = json.loads(row["recovery_history"] or "[]")
            except Exception:
                history = []
            history.append(
                {
                    "recovered_at": now,
                    "operator": operator,
                    "reason": reason,
                    "previous_retry_count": int(row["retry_count"]),
                    "previous_error": row["last_error"],
                }
            )
            cur = conn.execute(
                """
                UPDATE ai_worker_callback_outbox
                SET status = 'pending', retry_count = 0, next_retry_at = ?,
                    locked_by = NULL, lock_token = NULL, locked_until = NULL,
                    recovery_history = ?, updated_at = ?
                WHERE event_id = ? AND status = 'dead_letter'
                """,
                (now, json.dumps(history, ensure_ascii=False), now, event_id),
            )
            conn.execute("COMMIT")
            return cur.rowcount > 0
        except Exception:
            conn.execute("ROLLBACK")
            raise
        finally:
            conn.close()

    def get_by_event_id(self, event_id: str) -> Optional[Dict[str, Any]]:
        with self._connect() as conn:
            r = conn.execute("SELECT * FROM ai_worker_callback_outbox WHERE event_id = ?", (event_id,)).fetchone()
            return dict(r) if r else None

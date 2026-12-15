from __future__ import annotations

import json
import sqlite3
import time
from pathlib import Path
from typing import Any, Dict, List, Optional
from urllib.parse import urlparse

from app.core.config import settings


class CallbackOutboxStore:
    """
    P1-013: 持久化 Worker 回调 Outbox（独立于 Redis 与 PHP 的本地 WAL 持久存储）
    - 支持 PHP 不可用 / Redis 不可用 / Worker 强杀后的断点续传
    - 全局唯一 event_id 去重
    - 多 Worker 原子领取锁 (BEGIN IMMEDIATE + locked_by/locked_until)，防止并发重复恢复同一回调
    - 指数退避、死信状态 (dead_letter) 与人工恢复 (recover_event)
    """

    def __init__(self, db_path: Optional[str] = None):
        if db_path:
            self.db_path = Path(db_path)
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
                    locked_until REAL,
                    last_error TEXT,
                    succeeded_at REAL,
                    created_at REAL NOT NULL,
                    updated_at REAL NOT NULL
                )
                """
            )
            conn.execute(
                "CREATE INDEX IF NOT EXISTS idx_wcb_status_retry ON ai_worker_callback_outbox(status, next_retry_at)"
            )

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
        now = time.time()
        path = urlparse(target_url).path or "/api/v1/internal/worker/callback"
        raw = json.dumps(payload, ensure_ascii=False, separators=(",", ":"))
        with self._connect() as conn:
            try:
                conn.execute(
                    """
                    INSERT INTO ai_worker_callback_outbox
                      (event_id, task_no, subtask_no, target_service, request_path, target_url, payload,
                       status, retry_count, max_retries, next_retry_at, created_at, updated_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, 'pending', 0, ?, ?, ?, ?)
                    """,
                    (event_id, task_no, subtask_no, target_service, path, target_url, raw, max_retries, now, now, now),
                )
                return True
            except sqlite3.IntegrityError:
                return False

    def claim_due(self, worker_id: str, limit: int = 10, lock_seconds: int = 30) -> List[Dict[str, Any]]:
        """原子领取到期回调事件，防止两个 Worker 同时恢复发送同一条回调"""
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
                conn.execute(
                    """
                    UPDATE ai_worker_callback_outbox
                    SET status = 'processing', locked_by = ?, locked_until = ?, updated_at = ?
                    WHERE id = ?
                    """,
                    (worker_id, lock_until, now, r["id"]),
                )
                claimed.append(dict(r))
            conn.execute("COMMIT")
        except Exception:
            conn.execute("ROLLBACK")
            raise
        finally:
            conn.close()
        return claimed

    def mark_succeeded(self, event_id: str) -> None:
        now = time.time()
        with self._connect() as conn:
            conn.execute(
                """
                UPDATE ai_worker_callback_outbox
                SET status = 'succeeded', locked_by = NULL, locked_until = NULL,
                    last_error = NULL, succeeded_at = ?, updated_at = ?
                WHERE event_id = ?
                """,
                (now, now, event_id),
            )

    def mark_failed(self, event_id: str, error_message: str) -> str:
        now = time.time()
        conn = self._connect()
        try:
            conn.execute("BEGIN IMMEDIATE")
            row = conn.execute(
                "SELECT retry_count, max_retries FROM ai_worker_callback_outbox WHERE event_id = ?",
                (event_id,),
            ).fetchone()
            if not row:
                conn.execute("COMMIT")
                return "missing"
            retry = int(row["retry_count"]) + 1
            max_r = int(row["max_retries"])
            new_status = "dead_letter" if retry >= max_r else "pending"
            backoff = min(300, 2 ** retry)
            conn.execute(
                """
                UPDATE ai_worker_callback_outbox
                SET status = ?, retry_count = ?, next_retry_at = ?,
                    locked_by = NULL, locked_until = NULL, last_error = ?, updated_at = ?
                WHERE event_id = ?
                """,
                (new_status, retry, now + backoff, error_message[:500], now, event_id),
            )
            conn.execute("COMMIT")
            return new_status
        except Exception:
            conn.execute("ROLLBACK")
            raise
        finally:
            conn.close()

    def recover_dead_letter(self, event_id: str) -> bool:
        """人工恢复死信回调事件重新进入 pending"""
        now = time.time()
        with self._connect() as conn:
            cur = conn.execute(
                """
                UPDATE ai_worker_callback_outbox
                SET status = 'pending', retry_count = 0, next_retry_at = ?,
                    locked_by = NULL, locked_until = NULL, updated_at = ?
                WHERE event_id = ? AND status = 'dead_letter'
                """,
                (now, now, event_id),
            )
            return cur.rowcount > 0

    def get_by_event_id(self, event_id: str) -> Optional[Dict[str, Any]]:
        with self._connect() as conn:
            r = conn.execute("SELECT * FROM ai_worker_callback_outbox WHERE event_id = ?", (event_id,)).fetchone()
            return dict(r) if r else None

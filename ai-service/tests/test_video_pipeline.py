from __future__ import annotations

import base64
from pathlib import Path
from typing import Any, Dict, List

import pytest

from app.core.config import settings
from app.core.ssrf import SSRFViolationError
from app.providers.base import ProviderError, ProviderRuntimeConfig
from app.providers.video import VideoGenericProvider
from app.workers.queue_worker import TideQueueWorker


class _FakeVideoProvider:
    def __init__(self, payload: bytes) -> None:
        self._payload = payload

    def download_video_bytes(self, video_url=None, remote_task_id=None) -> bytes:
        return self._payload


class _FakeResponse:
    def __init__(self, status_code: int = 200, json_data: Dict[str, Any] | None = None, content: bytes = b"", headers: Dict[str, str] | None = None) -> None:
        self.status_code = status_code
        self._json = json_data or {}
        self.content = content
        self.text = str(self._json)
        self.headers = headers or {}

    def __enter__(self):
        return self

    def __exit__(self, exc_type, exc, tb):
        return False

    def iter_bytes(self):
        if self.content:
            yield self.content

    def json(self) -> Dict[str, Any]:
        return self._json

    def raise_for_status(self) -> None:
        if self.status_code >= 400:
            raise RuntimeError(f"HTTP {self.status_code}")


def test_save_video_file_writes_to_storage_local_root(tmp_path: Path, monkeypatch: pytest.MonkeyPatch) -> None:
    monkeypatch.setattr(settings, "STORAGE_LOCAL_ROOT", str(tmp_path))
    worker = TideQueueWorker.__new__(TideQueueWorker)
    fake_mp4 = b"\x00\x00\x00\x18ftypmp42" + b"video-payload-bytes"

    saved = worker._save_video_file(
        provider=_FakeVideoProvider(fake_mp4),
        video_url="https://cdn.example.com/demo.mp4",
        remote_task_id="vid_123",
        tenant_id=7,
        subtask_no="SUB_VID_001",
    )

    assert saved["file_size"] == len(fake_mp4)
    assert saved["storage_key"].startswith("tenant_7/")
    assert saved["storage_key"].endswith("/SUB_VID_001.mp4")

    dest = tmp_path / saved["storage_key"]
    assert dest.is_file()
    assert dest.read_bytes() == fake_mp4


def test_save_video_file_rejects_empty_bytes(tmp_path: Path, monkeypatch: pytest.MonkeyPatch) -> None:
    monkeypatch.setattr(settings, "STORAGE_LOCAL_ROOT", str(tmp_path))
    worker = TideQueueWorker.__new__(TideQueueWorker)

    with pytest.raises(ProviderError) as exc_info:
        worker._save_video_file(
            provider=_FakeVideoProvider(b""),
            video_url="https://cdn.example.com/empty.mp4",
            remote_task_id="vid_empty",
            tenant_id=7,
            subtask_no="SUB_VID_EMPTY",
        )

    assert exc_info.value.error_code == "EMPTY_VIDEO_OUTPUT"
    assert exc_info.value.http_status == 502
    assert exc_info.value.retryable is True


def test_seedance_adapter_payload_and_endpoints(tmp_path: Path, monkeypatch: pytest.MonkeyPatch) -> None:
    ref_img = tmp_path / "first_frame.png"
    raw_img = b"\x89PNG\r\n\x1a\nfake-png-bytes"
    ref_img.write_bytes(raw_img)

    captured: List[Dict[str, Any]] = []

    class _MockClient:
        def __enter__(self):
            return self

        def __exit__(self, exc_type, exc, tb):
            return False

        def post(self, url: str, json: Dict[str, Any] | None = None, headers: Dict[str, str] | None = None):
            captured.append({"method": "POST", "url": url, "json": json, "headers": headers})
            return _FakeResponse(200, {"id": "cgt-seedance-001", "status": "queued"})

        def get(self, url: str, headers: Dict[str, str] | None = None):
            captured.append({"method": "GET", "url": url, "headers": headers})
            return _FakeResponse(200, {"id": "cgt-seedance-001", "status": "succeeded", "content": {"video_url": "https://tos.example.com/out.mp4"}})

        def delete(self, url: str, headers: Dict[str, str] | None = None):
            captured.append({"method": "DELETE", "url": url, "headers": headers})
            return _FakeResponse(204, {}, content=b"")

    monkeypatch.setattr("app.providers.video.validate_outbound_url", lambda url, **kwargs: url)
    monkeypatch.setattr("app.providers.video.create_safe_httpx_client", lambda read_timeout=60.0: _MockClient())

    provider = VideoGenericProvider(
        ProviderRuntimeConfig(
            provider_code="volcengine",
            adapter_class="video_generic",
            api_base_url="https://ark.cn-beijing.volces.com/api/v3",
            api_key="test-ark-key",
            provider_model_name="doubao-seedance-1-0-pro",
            model_type="video_gen",
        )
    )

    res = provider.generate_video(
        prompt="镜头缓慢推近展示商品高光质感",
        ref_image_paths=[str(ref_img)],
        duration=5,
        aspect_ratio="9:16",
        resolution="720p",
    )
    assert res["id"] == "cgt-seedance-001"

    poll_res = provider.poll_task("cgt-seedance-001")
    assert poll_res["status"] == "succeeded"

    cancel_res = provider.cancel_task("cgt-seedance-001")
    assert cancel_res["status"] == "cancelled"

    assert len(captured) == 3
    post_call, get_call, del_call = captured
    assert post_call["method"] == "POST"
    assert post_call["url"] == "https://ark.cn-beijing.volces.com/api/v3/contents/generations/tasks"
    content = post_call["json"]["content"]
    assert isinstance(content, list) and len(content) == 2
    assert content[0] == {"type": "text", "text": "镜头缓慢推近展示商品高光质感"}
    expected_b64 = base64.b64encode(raw_img).decode("ascii")
    assert content[1] == {
        "type": "image_url",
        "image_url": {"url": f"data:image/png;base64,{expected_b64}"},
    }

    assert get_call["method"] == "GET"
    assert get_call["url"] == "https://ark.cn-beijing.volces.com/api/v3/contents/generations/tasks/cgt-seedance-001"

    assert del_call["method"] == "DELETE"
    assert del_call["url"] == "https://ark.cn-beijing.volces.com/api/v3/contents/generations/tasks/cgt-seedance-001"


def test_download_video_bytes_blocks_loopback_ssrf() -> None:
    provider = VideoGenericProvider(
        ProviderRuntimeConfig(
            provider_code="volcengine",
            adapter_class="video_generic",
            api_base_url="https://ark.cn-beijing.volces.com/api/v3",
            api_key="test-key",
            provider_model_name="doubao-seedance-1-0-pro",
            model_type="video_gen",
        )
    )
    with pytest.raises(SSRFViolationError):
        provider.download_video_bytes(video_url="http://127.0.0.1/a.mp4")


def test_download_video_bytes_allows_safe_redirects_and_blocks_internal_redirect(monkeypatch: pytest.MonkeyPatch) -> None:
    validated_urls: List[str] = []

    def _fake_validate(url: str, allowed_domains=None, require_https: bool = True) -> str:
        assert allowed_domains == []
        validated_urls.append(url)
        if "127.0.0.1" in url or url.startswith("http://"):
            raise SSRFViolationError("blocked internal redirect")
        return url

    seen_headers: List[Dict[str, str]] = []

    class _RedirectClient:
        def __init__(self, responses: List[_FakeResponse]) -> None:
            self._responses = list(responses)

        def __enter__(self):
            return self

        def __exit__(self, exc_type, exc, tb):
            return False

        def stream(self, method: str, url: str, headers: Dict[str, str] | None = None):
            assert method == "GET"
            seen_headers.append(dict(headers or {}))
            return self._responses.pop(0)

    provider = VideoGenericProvider(
        ProviderRuntimeConfig(
            provider_code="volcengine",
            adapter_class="video_generic",
            api_base_url="https://ark.cn-beijing.volces.com/api/v3",
            api_key="test-key",
            provider_model_name="doubao-seedance-1-0-pro",
            model_type="video_gen",
        )
    )

    monkeypatch.setattr("app.providers.video.validate_outbound_url", _fake_validate)
    monkeypatch.setattr(
        "app.providers.video.create_safe_httpx_client",
        lambda read_timeout=120.0: _RedirectClient(
            [
                _FakeResponse(302, headers={"location": "https://ark.cn-beijing.volces.com.attacker.com/final.mp4"}),
                _FakeResponse(200, content=b"mp4-binary-ok"),
            ]
        ),
    )

    data = provider.download_video_bytes(video_url="https://tos-cn-beijing.volces.com/tmp.mp4")
    assert data == b"mp4-binary-ok"
    assert validated_urls == [
        "https://tos-cn-beijing.volces.com/tmp.mp4",
        "https://ark.cn-beijing.volces.com.attacker.com/final.mp4",
    ]
    assert all("Authorization" not in h for h in seen_headers)

    monkeypatch.setattr(
        "app.providers.video.create_safe_httpx_client",
        lambda read_timeout=120.0: _RedirectClient(
            [_FakeResponse(302, headers={"location": "http://127.0.0.1/secret.mp4"})]
        ),
    )
    with pytest.raises(SSRFViolationError):
        provider.download_video_bytes(video_url="https://tos-cn-beijing.volces.com/evil.mp4")

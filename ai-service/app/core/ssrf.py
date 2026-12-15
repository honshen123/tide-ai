from __future__ import annotations

import ipaddress
import logging
import socket
from typing import Iterable, Optional
from urllib.parse import urlparse

import httpx

from app.core.config import settings

sec_logger = logging.getLogger("tide.security")


class SSRFViolationError(ValueError):
    """请求目标违反 SSRF 安全策略"""


def _is_forbidden_ip(ip_str: str) -> bool:
    try:
        ip_obj = ipaddress.ip_address(ip_str)
    except ValueError:
        return True
    # 处理 IPv4-mapped IPv6 (例如 ::ffff:127.0.0.1)
    if isinstance(ip_obj, ipaddress.IPv6Address) and ip_obj.ipv4_mapped is not None:
        ip_obj = ip_obj.ipv4_mapped
    return (
        ip_obj.is_private
        or ip_obj.is_loopback
        or ip_obj.is_link_local
        or ip_obj.is_multicast
        or ip_obj.is_reserved
        or ip_obj.is_unspecified
    )


def validate_outbound_url(
    url: str,
    allowed_domains: Optional[Iterable[str]] = None,
    require_https: bool = True,
) -> str:
    """
    P0-003 严格 SSRF 防护校验：
    1. 仅允许 HTTPS（禁用 file://, gopher://, http:// 等）
    2. 校验域名是否在后台白名单内
    3. 拒绝 localhost / IP 字面量私有地址 / 链路本地 (169.254.169.254)
    4. 执行实时 DNS 解析并对所有解析出的 A / AAAA 记录再次执行私网/回环/元数据地址拦截
    """
    raw = (url or "").strip()
    if not raw:
        raise SSRFViolationError("URL 不能为空")

    parsed = urlparse(raw)
    scheme = (parsed.scheme or "").lower()
    if require_https and scheme != "https":
        sec_logger.warning("SSRF_BLOCK_SCHEME url=%s scheme=%s", raw, scheme)
        raise SSRFViolationError(f"安全策略仅允许 HTTPS 协议，拒绝使用 {scheme or 'unknown'}://")

    if parsed.username or parsed.password:
        sec_logger.warning("SSRF_BLOCK_USERINFO url=%s", raw)
        raise SSRFViolationError("URL 不允许包含内嵌认证凭据")

    host = (parsed.hostname or "").strip().lower().rstrip(".")
    if not host:
        raise SSRFViolationError("URL 缺少有效主机名")

    if host in ("localhost", "localhost.localdomain", "metadata.google.internal"):
        sec_logger.warning("SSRF_BLOCK_HOST host=%s", host)
        raise SSRFViolationError(f"禁止访问本地或云元数据主机: {host}")

    # 如果直接是 IP 字面量，先拒绝所有非公网 IP
    try:
        ipaddress.ip_address(host)
        sec_logger.warning("SSRF_BLOCK_RAW_IP host=%s", host)
        raise SSRFViolationError("安全策略禁止直接使用 IP 地址作为模型服务商端点，请使用白名单 HTTPS 域名")
    except ValueError:
        pass

    # 白名单域名匹配（支持精确域名或 *.domain 后缀）
    whitelist = [d.strip().lower() for d in (allowed_domains if allowed_domains is not None else settings.allowed_provider_domains()) if d.strip()]
    if whitelist:
        matched = any(host == d or host.endswith("." + d) for d in whitelist)
        if not matched:
            sec_logger.warning("SSRF_BLOCK_DOMAIN host=%s", host)
            raise SSRFViolationError(f"域名 {host} 不在平台允许的模型服务商白名单内")

    # DNS 解析后校验全部目标 IP（防止 DNS Rebinding / 内网域名解析到 127.0.0.1 或 169.254.169.254）
    port = parsed.port or 443
    try:
        infos = socket.getaddrinfo(host, port, proto=socket.IPPROTO_TCP)
    except socket.gaierror as exc:
        raise SSRFViolationError(f"域名 DNS 解析失败: {host} ({exc})") from exc

    if not infos:
        raise SSRFViolationError(f"域名未解析到有效 IP: {host}")

    for info in infos:
        sockaddr = info[4]
        ip_str = sockaddr[0]
        if _is_forbidden_ip(ip_str):
            sec_logger.warning("SSRF_BLOCK_RESOLVED_IP host=%s ip=%s", host, ip_str)
            raise SSRFViolationError(f"安全拦截：域名 {host} 解析到受禁私网/回环/元数据地址 ({ip_str})")

    return raw


def create_safe_httpx_client(read_timeout: float = 60.0) -> httpx.Client:
    """创建禁用代理、禁用自动重定向、限制超时的安全 HTTP 客户端"""
    return httpx.Client(
        timeout=httpx.Timeout(
            connect=settings.SSRF_CONNECT_TIMEOUT_SECONDS,
            read=min(float(read_timeout), 180.0),
            write=30.0,
            pool=10.0,
        ),
        follow_redirects=False,
        trust_env=False,
    )


def read_limited_bytes(response: httpx.Response, max_bytes: Optional[int] = None) -> bytes:
    """读取响应体并严格限制最大字节数，防止 OOM 放大攻击"""
    limit = max_bytes if max_bytes is not None else settings.SSRF_MAX_RESPONSE_BYTES
    content_length = response.headers.get("content-length")
    if content_length and content_length.isdigit() and int(content_length) > limit:
        raise SSRFViolationError(f"上游响应大小超出安全上限 ({limit} bytes)")
    chunks = bytearray()
    for chunk in response.iter_bytes():
        chunks.extend(chunk)
        if len(chunks) > limit:
            raise SSRFViolationError(f"上游响应流超出安全上限 ({limit} bytes)")
    return bytes(chunks)

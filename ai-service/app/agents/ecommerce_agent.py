from __future__ import annotations

import json
import re
import time
from typing import Any, Dict, List, Optional

from app.core.storage_guard import StorageAccessError, safe_resolve_storage_path
from app.image.processor import analyze_image_cv
from app.providers.registry import build_provider

ALLOWED_AGENT_TOOLS = {
    "analyze_product_image",
    "extract_selling_points",
    "plan_product_set",
    "optimize_prompt",
    "translate_marketing_copy",
    "create_generation_task",
}

PLATFORM_KEYWORDS = [
    ("TikTok Shop", ["tiktok", "tik tok", "海外抖音"]),
    ("Shopee", ["shopee", "虾皮"]),
    ("Lazada", ["lazada", "来赞达"]),
    ("淘宝", ["淘宝", "taobao"]),
    ("天猫", ["天猫", "tmall"]),
    ("拼多多", ["拼多多", "pdd"]),
    ("抖音", ["抖音", "douyin"]),
    ("京东", ["京东", "jd"]),
]

MARKET_KEYWORDS = [
    ("印尼", "印尼语", ["印尼", "印度尼西亚", "indonesia", "id"]),
    ("泰国", "泰语", ["泰国", "thailand", "th"]),
    ("越南", "越南语", ["越南", "vietnam", "vn"]),
    ("马来西亚", "马来语", ["马来", "马来西亚", "malaysia", "my"]),
    ("菲律宾", "英文", ["菲律宾", "philippines"]),
    ("新加坡", "英文", ["新加坡", "singapore"]),
    ("美国", "英文", ["美国", "欧美", "us", "usa"]),
    ("中国", "中文", ["中国", "国内", "中文"]),
]

STYLE_KEYWORDS = [
    ("高级轻奢", ["轻奢", "高级", "奢华", "高端", "简约"]),
    ("极简商务", ["极简", "商务", "专业", "白底"]),
    ("电商促销", ["促销", "大促", "爆款", "折扣", "双11"]),
    ("科技未来", ["科技", "未来", "赛博", "数码", "3c"]),
    ("ins 风", ["ins", "网红", "氛围", "街拍"]),
    ("日系清新", ["日系", "清新", "自然", "森系"]),
    ("欧美时尚", ["欧美", "时尚", "杂志", "大片"]),
    ("生活场景", ["生活", "居家", "场景", "实用"]),
]


def _detect_entities(message: str, skill_code: Optional[str] = None) -> Dict[str, Any]:
    lower = message.lower()

    platform = "TikTok Shop"
    for label, kws in PLATFORM_KEYWORDS:
        if any(k in lower for k in kws):
            platform = label
            break

    market, language = "中国", "中文"
    for m_label, lang, kws in MARKET_KEYWORDS:
        if any(k in lower for k in kws):
            market, language = m_label, lang
            break

    style = "高级轻奢"
    for s_label, kws in STYLE_KEYWORDS:
        if any(k in lower for k in kws):
            style = s_label
            break

    # 识别商品类型
    product_type = "通用电商商品"
    for p_type, kws in [
        ("女士服装", ["女装", "连衣裙", "女士服装", "衬衫", "外套", "裙"]),
        ("美妆护肤", ["美妆", "口红", "精华", "护肤", "面膜", "香水"]),
        ("3C数码配件", ["耳机", "充电", "手机", "数码", "音箱", "键盘", "3c"]),
        ("鞋包配饰", ["包", "鞋", "项链", "饰品", "手表", "墨镜"]),
        ("家居百货", ["家居", "水杯", "台灯", "收纳", "抱枕", "家电"]),
    ]:
        if any(k in lower for k in kws):
            product_type = p_type
            break

    # 识别任务类型与套图槽位
    task_type = "image_gen"
    if skill_code == "product_set" or any(k in lower for k in ["套图", "一套", "主图", "卖点图", "场景图", "模特", "促销图"]):
        task_type = "product_set"
    elif skill_code == "detail_page" or any(k in lower for k in ["详情", "长图", "详情页"]):
        task_type = "detail_page"
    elif skill_code == "sku_batch" or "sku" in lower:
        task_type = "sku_batch"
    elif skill_code == "viral_replicate" or any(k in lower for k in ["复刻", "反推", "拆解"]):
        task_type = "replicate"

    # 识别图片数量
    count_match = re.search(r"(\d+)\s*张", message)
    aspect_ratio = "3:4" if platform in ("TikTok Shop", "抖音", "Shopee") else "1:1"
    for r in ["9:16", "16:9", "3:4", "4:3", "1:1"]:
        if r in message:
            aspect_ratio = r
            break

    slots: List[Dict[str, str]] = []
    if task_type == "product_set":
        slot_defs = [
            ("main", "主图", ["主图"]),
            ("selling_point", "卖点图", ["卖点"]),
            ("scene", "场景图", ["场景"]),
            ("model", "模特展示图", ["模特"]),
            ("feature", "功能展示图", ["功能", "细节", "材质"]),
            ("promo", "促销图", ["促销", "海报", "活动"]),
        ]
        matched = [s for s in slot_defs if any(k in lower for k in s[2])]
        selected = matched if matched else slot_defs[:5]
        for s_type, s_label, _ in selected:
            slots.append({
                "slot_type": s_type,
                "slot_label": s_label,
                "aspect_ratio": aspect_ratio,
                "prompt": f"{product_type}，{s_label}，适配{platform} {market}市场，{style}商业视觉风格，{language}营销排版留白，细节精致、自然棚拍布光，严格保持原商品核心轮廓一致",
            })

    image_count = len(slots) if slots else (int(count_match.group(1)) if count_match else 2)
    image_count = max(1, min(10, image_count))

    return {
        "product_type": product_type,
        "platform": platform,
        "market": market,
        "language": language,
        "style": style,
        "aspect_ratio": aspect_ratio,
        "resolution": "2K",
        "image_count": image_count,
        "recommended_task_type": task_type,
        "slots": slots,
    }


def _try_llm_text(model_runtime: Optional[Dict[str, Any]], system_prompt: str, user_prompt: str) -> Optional[str]:
    if not model_runtime or not model_runtime.get("api_key"):
        return None
    try:
        provider = build_provider(model_runtime)
        return provider.generate_text(user_prompt, system_prompt=system_prompt)
    except Exception:
        return None


def run_agent_plan(request_data: Dict[str, Any]) -> Dict[str, Any]:
    message = str(request_data.get("message") or "").strip()
    skill_code = request_data.get("skill_code")
    assets = request_data.get("assets") or []
    available_models = request_data.get("available_models") or []
    model_runtime = request_data.get("model_runtime")

    tool_calls: List[Dict[str, Any]] = []
    visual_notes: List[Dict[str, Any]] = []

    tenant_id = request_data.get("tenant_id")
    # 1. 白名单工具调用：OpenCV 真实分析已上传的参考素材（通过安全存储路径解析，严禁读取任意绝对路径）
    for asset in assets[:4]:
        skey = asset.get("storage_key")
        if skey:
            try:
                resolved = safe_resolve_storage_path(str(skey), tenant_id=int(tenant_id) if tenant_id else None, require_image=True)
                cv_info = analyze_image_cv(str(resolved))
            except StorageAccessError:
                cv_info = {"ok": False}
            if cv_info.get("ok"):
                visual_notes.append({"asset_name": asset.get("name"), **cv_info})
                tool_calls.append({
                    "tool": "analyze_product_image",
                    "status": "ok",
                    "summary": f"{asset.get('name')}: {cv_info['width']}x{cv_info['height']} ({cv_info['aspect_ratio']}), 主色调 {', '.join(cv_info['dominant_colors'][:3])}",
                })

    # 2. 实体识别与任务结构规划
    entities = _detect_entities(message, skill_code)
    tool_calls.append({
        "tool": "plan_product_set" if entities["recommended_task_type"] == "product_set" else "optimize_prompt",
        "status": "ok",
        "summary": f"识别商品={entities['product_type']}, 平台={entities['platform']}, 市场={entities['market']}, 风格={entities['style']}, 数量={entities['image_count']}张",
    })

    # 选择推荐生图模型（优先已配置的真实生图模型，否则提示配置）
    rec_model_code = "seedream-5.0-pro"
    rec_model_name = "Seedream 5.0 Pro"
    for m in available_models:
        if m.get("is_configured") and not m.get("is_sandbox"):
            rec_model_code = m["model_code"]
            rec_model_name = m["display_name"]
            break

    selling_points = [
        f"精选高品质工艺材质，适配{entities['market']}消费审美",
        f"{entities['style']}视觉质感，突出{entities['product_type']}核心版型与细节",
        f"针对{entities['platform']}首屏点击率优化，主体占比清晰突出",
    ]
    master_prompt = (
        f"商业电商视觉摄影，{entities['product_type']}，目标平台 {entities['platform']}（{entities['market']}市场），"
        f"{entities['style']}风格，柔和商业布光，高转化构图，{entities['language']}促销视觉留白，8K超清材质细节。"
        f"用户核心要求：{message}"
    )
    if visual_notes:
        colors = ", ".join(visual_notes[0].get("dominant_colors", [])[:3])
        master_prompt += f" 参考原图主色调({colors})并严格保持商品主体外观一致。"

    plan = {
        **entities,
        "selling_points": selling_points,
        "recommended_model_code": rec_model_code,
        "recommended_model_name": rec_model_name,
        "task_title": f"[{entities['platform']}-{entities['market']}] {entities['product_type']}视觉方案",
        "master_prompt": master_prompt,
        "visual_analysis": visual_notes,
    }

    # 3. 若配置了真实文本大模型 API Key，则调用大模型生成更丰富的自然语言策划建议
    llm_reply = _try_llm_text(
        model_runtime,
        "你是 TIDE 潮汐 AI 电商内容工作台的资深视觉策划 Agent，请基于结构化规划用简洁专业的中文回复商家。",
        f"商家需求：{message}\n结构化识别结果：{json.dumps(plan, ensure_ascii=False)}\n请给出清晰的执行方案说明和每张图的设计重点。",
    )
    llm_used = llm_reply is not None

    if llm_reply:
        reply = llm_reply
    else:
        slots_desc = ""
        if plan["slots"]:
            slots_desc = "\n".join([f"- **{idx + 1}. {s['slot_label']}**：{s['prompt']}" for idx, s in enumerate(plan["slots"])])
        else:
            slots_desc = f"- **视觉提示词**：{master_prompt}"
        reply = (
            f"已为您完成 **{entities['platform']} · {entities['market']}市场** 的 AI 电商视觉策划：\n\n"
            f"- **识别商品类目**：{entities['product_type']}\n"
            f"- **目标平台与市场**：{entities['platform']} / {entities['market']}（文案语言：{entities['language']}）\n"
            f"- **视觉风格与比例**：{entities['style']} / {entities['aspect_ratio']} / {entities['resolution']}\n"
            f"- **建议产出**：{entities['image_count']} 张（推荐模型：{rec_model_name}）\n\n"
            f"### 分镜执行方案\n{slots_desc}\n\n"
            "> 提示：当前为基础规则解析结果，如需更深入的智能策划可稍后重试。"
        )

    return {
        "reply": reply,
        "plan": plan,
        "tool_calls": tool_calls,
        "llm_used": llm_used,
    }


def run_assist_action(request_data: Dict[str, Any]) -> Dict[str, Any]:
    action = str(request_data.get("action") or "optimize_prompt")
    payload = request_data.get("payload") or {}
    assets = request_data.get("assets") or []
    model_runtime = request_data.get("model_runtime")

    if action == "optimize_prompt":
        raw = str(payload.get("prompt") or "").strip()
        style = str(payload.get("style") or "高级极简商业风")
        platform = str(payload.get("platform") or "电商平台")
        llm_out = _try_llm_text(
            model_runtime,
            "你是资深电商视觉提示词工程师，将用户简短描述扩写为可直接用于 Seedream 的高转化商业摄影提示词，只返回优化后的提示词。",
            f"原始描述：{raw}\n目标平台：{platform}\n视觉风格：{style}",
        )
        optimized = llm_out or (
            f"{raw}，{platform}爆款商业商品主图摄影，{style}，产品主体居中占比65%，细腻棚拍柔和侧逆光，真实自然投影，高级质感展台与干净留白，微距清晰材质纹理，无杂物无水印，8K商业精修"
        )
        return {"optimized_prompt": optimized, "llm_used": llm_out is not None}

    if action == "write_selling_points":
        name = str(payload.get("product_name") or "商品")
        category = str(payload.get("category") or "电商好物")
        market = str(payload.get("market") or "中国")
        language = str(payload.get("language") or "中文")
        platform = str(payload.get("platform") or "TikTok Shop")
        llm_out = _try_llm_text(
            model_runtime,
            "你是资深跨境电商文案专家，请生成高转化商品标题和5条核心卖点，输出纯JSON: {\"title\":\"...\",\"selling_points\":[\"...\"]}",
            f"商品：{name}，品类：{category}，平台：{platform}，市场：{market}，语言：{language}",
        )
        if llm_out:
            try:
                parsed = json.loads(llm_out.strip().strip("```json").strip("```"))
                return {**parsed, "llm_used": True}
            except Exception:
                pass
        return {
            "title": f"【{platform}热销】{name} {category} 高颜值品质优选 ({market}专享)",
            "selling_points": [
                f"精选升级材质工艺，突出 {name} 细腻质感与耐用体验",
                f"专为 {market} 消费者打造，兼顾高颜值与日常实用场景",
                "细节打磨严控品控，提升开箱质感与复购口碑",
                "百搭耐看视觉设计，轻松适配多场景穿搭/使用需求",
                f"适配 {platform} 高转化首图卖点表达（语言：{language}）",
            ],
            "llm_used": False,
        }

    if action == "analyze_reference":
        # 爆款复刻合规拆解（严格仅分析构图、光影、色彩与排版结构，绝不提供去水印或复制受保护商标功能）
        cv_info: Dict[str, Any] = {}
        tenant_id = request_data.get("tenant_id")
        if assets and assets[0].get("storage_key"):
            try:
                resolved = safe_resolve_storage_path(str(assets[0]["storage_key"]), tenant_id=int(tenant_id) if tenant_id else None, require_image=True)
                cv_info = analyze_image_cv(str(resolved))
            except StorageAccessError:
                cv_info = {}
        elif assets and assets[0].get("local_path"):
            cv_info = analyze_image_cv(assets[0]["local_path"])
        colors = cv_info.get("dominant_colors") or ["#F5F6F9", "#405CFF", "#20232B"]
        lighting = cv_info.get("lighting_style") or "柔和商业棚拍光"
        comp = cv_info.get("composition_style") or "居中聚焦主体构图"
        ratio = cv_info.get("aspect_ratio") or "3:4"

        reverse_prompt = (
            f"原创商业电商主图摄影，参考{comp}与{lighting}层次，色彩搭配以 {', '.join(colors[:3])} 为主基调，"
            f"突出商家自有商品主体轮廓与材质质感，干净现代电商排版留白，高转化视觉焦点，严禁包含任何第三方水印或受保护品牌标识"
        )
        return {
            "compliance_notice": "本功能仅对参考图的构图、光影、色彩与排版结构进行原创风格拆解，请确保上传自有或获授权素材，平台不提供去水印或仿冒受保护品牌标识能力。",
            "cv_metrics": cv_info,
            "structure_analysis": {
                "subject_layout": comp,
                "lighting": lighting,
                "color_palette": colors,
                "aspect_ratio": ratio,
                "marketing_layout": "顶部标题留白区(18%) + 中部商品核心视觉区(62%) + 底部核心卖点角标区(20%)",
            },
            "reverse_prompt": reverse_prompt,
            "llm_used": False,
        }

    if action == "trend_insights":
        platform = str(payload.get("platform") or "").strip() or "综合电商平台"
        market = str(payload.get("market") or "").strip() or "东南亚及国内综合市场"
        market_label = market if market.endswith("市场") else f"{market}市场"
        category_raw = str(payload.get("category") or "").strip()
        category_names = {
            "image_gen": "商品主图",
            "product_set": "商品套图",
            "detail_page": "详情长图",
            "replicate": "爆款复刻",
        }
        category_label = category_names.get(category_raw, category_raw or "全品类电商视觉")
        generated_at = time.strftime("%Y-%m-%d %H:%M:%S")

        system_prompt = (
            "你是资深跨平台电商视觉增长顾问。请根据给定的电商平台、目标国家/地区市场与视觉创作类型，"
            "输出严格合法的纯 JSON（禁止包含 Markdown 代码块或任何多余说明），格式如下：\n"
            "{\n"
            "  \"keywords\": [\n"
            "    {\"keyword\": \"视觉关键词\", \"heat_index\": 92, \"growth\": \"+26%\", \"scene\": \"适用类目/场景\", \"recommended_prompt\": \"可直接用于AI生图的中文商业摄影提示词\"}\n"
            "  ],\n"
            "  \"visual_analysis\": [\n"
            "    {\"title\": \"爆款视觉结构名称\", \"ratio\": \"3:4 竖屏\", \"lighting\": \"布光特征\", \"composition\": \"构图与留白比例\", \"palette\": [\"#F6F1EA\",\"#D8B998\",\"#3E5BFF\",\"#20232B\"], \"recommended_prompt\": \"可直接用于AI生图的中文商业摄影提示词\"}\n"
            "  ]\n"
            "}\n"
            "要求：keywords 必须恰好 5 条，heat_index 为 75~98 的整数，visual_analysis 必须恰好 2 条，内容必须紧扣目标平台与国家市场的真实审美与点击率规律。"
        )
        user_prompt = (
            f"目标电商平台：{platform}\n"
            f"目标国家/地区市场：{market}\n"
            f"视觉创作类型：{category_label}\n"
            "请结合当前该平台与市场的电商首图/转化视觉趋势输出 JSON。"
        )

        llm_out = _try_llm_text(model_runtime, system_prompt, user_prompt)
        if llm_out:
            try:
                cleaned = llm_out.strip()
                if cleaned.startswith("```"):
                    cleaned = cleaned.strip("`")
                    if cleaned.lower().startswith("json"):
                        cleaned = cleaned[4:].strip()
                parsed = json.loads(cleaned)
                kws = parsed.get("keywords")
                vas = parsed.get("visual_analysis")
                if isinstance(kws, list) and len(kws) >= 3 and isinstance(vas, list) and len(vas) >= 1:
                    return {
                        "is_ai_prediction": True,
                        "llm_used": True,
                        "source": "llm_realtime",
                        "generated_at": generated_at,
                        "platform": platform,
                        "market": market,
                        "category": category_label,
                        "disclaimer": "由平台已配置大模型基于所选平台与市场特征实时生成，供选品与视觉策划参考。",
                        "keywords": kws[:5],
                        "visual_analysis": vas[:2],
                    }
            except Exception:
                pass

        # 平台 + 市场 + 创作类型差异化策略引擎（未配置文本大模型 API Key 时的动态基准）
        platform_profiles: Dict[str, Dict[str, Any]] = {
            "TikTok Shop": {
                "ratio": "3:4 竖屏",
                "style_kw": "强情绪真人实拍感",
                "lighting": "高反差自然窗光 + 肤质高光提亮",
                "palette": ["#FFF5EB", "#F4A261", "#1D2433", "#E76F51"],
                "kw_seed": [
                    ("真人手持实拍特写", 96, "+42%", "美妆/个护/快消"),
                    ("前后效果对比分屏", 93, "+38%", "清洁/护肤/小工具"),
                    ("热带自然光生活场景", 90, "+31%", "服饰/配饰/户外"),
                    ("高饱和卖点贴纸首图", 88, "+27%", "日用百货/爆品"),
                    ("开箱质感微距镜头", 85, "+22%", "3C配件/礼盒"),
                ],
            },
            "天猫": {
                "ratio": "1:1 方形",
                "style_kw": "品牌杂志级极简棚拍",
                "lighting": "柔光箱漫反射 + 精致轮廓勾边",
                "palette": ["#F7F6F2", "#D6CFC2", "#1F242D", "#B88A58"],
                "kw_seed": [
                    ("高级极简杂志棚拍", 95, "+26%", "品牌服饰/箱包"),
                    ("天然石材展台静物", 92, "+24%", "美妆/香氛/护肤"),
                    ("微距面料工艺特写", 89, "+21%", "轻奢女装/家纺"),
                    ("低饱和莫兰迪留白", 86, "+18%", "家居/母婴/大牌"),
                    ("金属光泽工业美学", 84, "+19%", "家电/3C数码"),
                ],
            },
            "淘宝": {
                "ratio": "3:4 竖屏",
                "style_kw": "高点击氛围感种草图",
                "lighting": "午后暖调自然光 + 柔和生活投影",
                "palette": ["#FAF5EE", "#E6CCB2", "#3D405B", "#E07A5F"],
                "kw_seed": [
                    ("韩系氛围感穿搭街拍", 94, "+33%", "女装/鞋靴/配饰"),
                    ("奶油风居家实景陈列", 91, "+29%", "家居收纳/灯饰"),
                    ("多色SKU整齐阵列", 88, "+25%", "基础款服饰/文创"),
                    ("清晰利益点角标构图", 86, "+20%", "标品/食品零食"),
                    ("桌面美学场景搭配", 83, "+17%", "数码周边/茶具"),
                ],
            },
            "京东": {
                "ratio": "1:1 方形",
                "style_kw": "硬核参数质感商业精修",
                "lighting": "冷白硬光塑形 + 暗调金属轮廓光",
                "palette": ["#121826", "#3E5BFF", "#E5E8F0", "#F59E0B"],
                "kw_seed": [
                    ("暗调金属轮廓光精修", 95, "+28%", "3C数码/电脑外设"),
                    ("核心参数爆炸结构图", 92, "+25%", "大家电/厨电"),
                    ("纯净白底高锐度主体", 89, "+19%", "标品/医药保健"),
                    ("科技蓝光悬浮透视", 87, "+23%", "智能穿戴/影音"),
                    ("礼盒套装全景展示", 84, "+16%", "酒水/滋补礼盒"),
                ],
            },
            "抖音": {
                "ratio": "3:4 竖屏",
                "style_kw": "强吸睛高对比转化主图",
                "lighting": "环形补光高亮主体 + 背景浅景深虚化",
                "palette": ["#FFF8F0", "#FF4D4F", "#1A1D24", "#FBBF24"],
                "kw_seed": [
                    ("高反差痛点场景首图", 96, "+41%", "家居日用/清洁"),
                    ("主播同款实景上身图", 93, "+36%", "服饰/美妆爆品"),
                    ("大字利益点顶部留白", 90, "+29%", "食品生鲜/零食"),
                    ("水花飞溅动态质感", 87, "+24%", "饮品/个护洗护"),
                    ("多件组合超值全家福", 85, "+21%", "组合装/囤货装"),
                ],
            },
            "Shopee": {
                "ratio": "1:1 方形",
                "style_kw": "明快高性价比促销视觉",
                "lighting": "明亮均匀商业棚拍 + 清晰主体边缘",
                "palette": ["#FFF7ED", "#FB923C", "#1E293B", "#10B981"],
                "kw_seed": [
                    ("明快高饱和促销边框", 94, "+34%", "东南亚百货/快消"),
                    ("多规格组合一目了然", 91, "+30%", "美妆小样/日用品"),
                    ("清爽热带居家实拍", 88, "+26%", "家居/风扇/夏装"),
                    ("实物质感细节放大镜", 86, "+22%", "鞋包/3C配件"),
                    ("赠品利益点清晰呈现", 83, "+19%", "组合套组/母婴"),
                ],
            },
            "Lazada": {
                "ratio": "1:1 方形",
                "style_kw": "品牌商城品质信任视觉",
                "lighting": "柔和影棚主光 + 干净大理石/木纹展台",
                "palette": ["#F5F7FF", "#3E5BFF", "#1F2937", "#F43F5E"],
                "kw_seed": [
                    ("LazMall 品牌极简展台", 93, "+27%", "品牌美妆/护肤"),
                    ("英文卖点留白排版", 90, "+24%", "跨境小家电/3C"),
                    ("品质认证图标视觉区", 87, "+20%", "母婴/个护/保健"),
                    ("高级暖调生活方式图", 85, "+18%", "家居/时尚配饰"),
                    ("精致礼盒开箱视角", 82, "+15%", "节日礼赠/香氛"),
                ],
            },
        }
        profile = platform_profiles.get(platform, platform_profiles["TikTok Shop"])
        keywords = []
        for kw, score, growth, scene in profile["kw_seed"]:
            keywords.append({
                "keyword": kw,
                "heat_index": score,
                "growth": growth,
                "scene": f"{market} · {scene}",
                "recommended_prompt": (
                    f"{market_label}{platform}{category_label}，采用「{kw}」视觉风格，"
                    f"适配{scene}，{profile['lighting']}，主体居中突出材质细节，预留干净文案空间，8K商业精修"
                ),
            })

        visual_analysis = [
            {
                "title": f"{platform} · {market}高点击{category_label}结构",
                "ratio": profile["ratio"],
                "lighting": profile["lighting"],
                "composition": f"主体占比 62% 居中聚焦 + 顶部 18% {platform}核心卖点留白区",
                "palette": profile["palette"],
                "recommended_prompt": (
                    f"{platform} {market_label}爆款{category_label}，{profile['style_kw']}，{profile['lighting']}，"
                    f"画面比例{profile['ratio']}，商品主体居中占比62%，顶部预留18%干净标题留白，细腻材质质感，商业级光影层次"
                ),
            },
            {
                "title": f"{category_label} · 细节转化与卖点强化构图",
                "ratio": "1:1 方形" if profile["ratio"] != "1:1 方形" else "3:4 竖屏",
                "lighting": "45° 立体塑形侧光 + 底部微距倒影",
                "composition": "核心主体偏左 55% + 右侧/底部核心卖点与材质特写区",
                "palette": list(reversed(profile["palette"])),
                "recommended_prompt": (
                    f"{market}电商{category_label}转化细节图，45度立体塑形侧光与微距材质特写，"
                    f"主体偏左占比55%，右侧预留核心卖点排版留白，干净背景无杂物，高质感商业精修"
                ),
            },
        ]

        return {
            "is_ai_prediction": True,
            "llm_used": False,
            "source": "rule_baseline",
            "generated_at": generated_at,
            "platform": platform,
            "market": market,
            "category": category_label,
            "disclaimer": "当前展示基于所选平台与市场特征生成的策略基准，供选品与视觉策划参考。",
            "keywords": keywords,
            "visual_analysis": visual_analysis,
        }

    return {"message": f"未识别的辅助动作: {action}"}

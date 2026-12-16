<template>
  <div class="min-h-screen bg-white text-[#0F172A] selection:bg-[#405CFF]/15 selection:text-[#405CFF]">
    <!-- 顶部毛玻璃导航栏 -->
    <header class="sticky top-0 z-40 border-b border-slate-200/70 bg-white/85 backdrop-blur-md">
      <div class="mx-auto flex h-16 max-w-7xl items-center justify-between px-5 lg:px-8">
        <router-link to="/" class="flex items-center gap-2.5">
          <div class="flex h-9 w-9 items-center justify-center rounded-xl bg-gradient-to-br from-[#2B44E7] to-[#5B74FF] text-base font-black text-white shadow-md shadow-[#405CFF]/25">
            T
          </div>
          <div class="leading-tight">
            <span class="text-lg font-extrabold tracking-tight text-[#0F172A]">TIDE 潮汐 AI</span>
            <span class="ml-1.5 hidden rounded-full bg-[#EEF2FF] px-2 py-0.5 text-[10px] font-semibold text-[#405CFF] sm:inline-block">电商内容工作台</span>
          </div>
        </router-link>

        <nav class="hidden items-center gap-6 text-sm font-medium text-slate-600 md:flex">
          <a href="#cases" class="transition hover:text-[#405CFF]">出图案例</a>
          <a href="#solutions" class="transition hover:text-[#405CFF]">卖家方案</a>
          <a href="#features" class="transition hover:text-[#405CFF]">核心能力</a>
          <a href="#roi" class="transition hover:text-[#405CFF]">ROI 省钱测算</a>
          <a href="#plans" class="transition hover:text-[#405CFF]">套餐价格</a>
          <a href="#faq" class="transition hover:text-[#405CFF]">常见问题</a>
        </nav>

        <div class="flex items-center gap-2.5">
          <template v-if="authStore.isAuthenticated">
            <router-link
              to="/home"
              class="inline-flex items-center gap-1.5 rounded-xl bg-[#405CFF] px-4 py-2 text-sm font-semibold text-white shadow-md shadow-[#405CFF]/25 transition hover:bg-[#314CE0]"
            >
              <span>进入工作台</span>
              <el-icon :size="14"><ArrowRight /></el-icon>
            </router-link>
          </template>
          <template v-else>
            <router-link
              to="/login"
              class="rounded-xl px-4 py-2 text-sm font-semibold text-slate-700 transition hover:bg-slate-100"
            >
              登录
            </router-link>
            <router-link
              to="/login"
              class="inline-flex items-center gap-1.5 rounded-xl bg-[#405CFF] px-4 py-2 text-sm font-semibold text-white shadow-md shadow-[#405CFF]/25 transition hover:bg-[#314CE0]"
            >
              <span>免费试用</span>
              <el-icon :size="14"><ArrowRight /></el-icon>
            </router-link>
          </template>
        </div>
      </div>
    </header>

    <!-- Hero 主视觉首屏（含交互式 Before/After 拖拽对比滑块） -->
    <section class="relative overflow-hidden bg-gradient-to-b from-[#F4F7FF] via-white to-white pt-14 pb-20 lg:pt-20 lg:pb-24">
      <div class="pointer-events-none absolute -top-24 left-1/2 h-[480px] w-[880px] -translate-x-1/2 rounded-full bg-gradient-to-r from-[#405CFF]/15 via-[#818CF8]/15 to-[#38BDF8]/15 blur-3xl" />

      <div class="relative mx-auto max-w-7xl px-5 lg:px-8">
        <div class="grid items-center gap-12 lg:grid-cols-12">
          <!-- 左侧价值主张 -->
          <div class="lg:col-span-6 space-y-6">
            <div class="inline-flex items-center gap-2 rounded-full border border-[#405CFF]/20 bg-white/90 px-3.5 py-1.5 text-xs font-semibold text-[#405CFF] shadow-xs">
              <span class="h-2 w-2 rounded-full bg-emerald-500 animate-pulse" />
              <span>面向淘宝 · 天猫 · 抖音 · TikTok Shop · Shopee · Lazada 商家</span>
            </div>

            <h1 class="text-4xl font-black tracking-tight text-[#0F172A] sm:text-5xl lg:text-[50px] lg:leading-[1.15]">
              一张商品实拍图<br />
              <span class="bg-gradient-to-r from-[#2B44E7] via-[#405CFF] to-[#0EA5E9] bg-clip-text text-transparent">
                5 分钟出齐整套高转化视觉
              </span>
            </h1>

            <p class="max-w-xl text-base leading-relaxed text-slate-600 sm:text-lg">
              AI 出大片 + 在线矢量文字排版零乱码 + 失败自动全额退积分。上传手机实拍图，一键生成电商主图、跨境多语言套图、详情长图与 Excel 批量 SKU 图，让上新测款成本直降 90%。
            </p>

            <div class="flex flex-wrap items-center gap-3.5 pt-1">
              <router-link
                to="/login"
                class="inline-flex items-center gap-2 rounded-2xl bg-[#405CFF] px-7 py-3.5 text-base font-semibold text-white shadow-lg shadow-[#405CFF]/30 transition hover:-translate-y-0.5 hover:bg-[#314CE0]"
              >
                <span>免费注册测自家商品</span>
                <el-icon :size="16"><ArrowRight /></el-icon>
              </router-link>
              <a
                href="#roi"
                class="inline-flex items-center gap-2 rounded-2xl border border-slate-200 bg-white px-7 py-3.5 text-base font-semibold text-slate-700 shadow-xs transition hover:border-[#405CFF]/40 hover:text-[#405CFF]"
              >
                <el-icon :size="16"><DataAnalysis /></el-icon>
                <span>测算每月能省多少钱</span>
              </a>
            </div>

            <!-- 信任与核心指标条 -->
            <div class="grid grid-cols-3 gap-4 border-t border-slate-200/80 pt-6">
              <div>
                <div class="text-2xl font-black text-[#0F172A]">90%<span class="text-[#405CFF]">+</span></div>
                <div class="mt-0.5 text-xs text-slate-500">单套视觉制作成本直降</div>
              </div>
              <div>
                <div class="text-2xl font-black text-[#0F172A]">7 大<span class="text-[#405CFF]">平台</span></div>
                <div class="mt-0.5 text-xs text-slate-500">国内 + 东南亚 + 欧美适配</div>
              </div>
              <div>
                <div class="text-2xl font-black text-[#0F172A]">100<span class="text-[#405CFF]">%</span></div>
                <div class="mt-0.5 text-xs text-slate-500">生成失败自动全额退积分</div>
              </div>
            </div>
          </div>

          <!-- 右侧：交互式拖拽 Before / After 对比滑块 -->
          <div class="lg:col-span-6">
            <div class="rounded-3xl border border-slate-200/90 bg-white p-5 shadow-2xl shadow-slate-900/10">
              <div class="flex items-center justify-between border-b border-slate-100 pb-3">
                <div class="flex items-center gap-1.5">
                  <span class="h-2.5 w-2.5 rounded-full bg-rose-400" />
                  <span class="h-2.5 w-2.5 rounded-full bg-amber-400" />
                  <span class="h-2.5 w-2.5 rounded-full bg-emerald-400" />
                  <span class="ml-2 text-xs font-semibold text-slate-500">左右拖动滑块 · 实时对比实拍与 AI 商业大片</span>
                </div>
                <span class="inline-flex items-center gap-1 rounded-full bg-emerald-50 px-2.5 py-0.5 text-[11px] font-semibold text-emerald-700">
                  <el-icon :size="12"><CircleCheckFilled /></el-icon>
                  主体保真
                </span>
              </div>

              <!-- 品类切换胶囊 -->
              <div class="mt-3.5 flex flex-wrap items-center justify-between gap-2">
                <div class="flex flex-wrap gap-1.5">
                  <button
                    v-for="sc in showcaseTabs"
                    :key="sc.key"
                    class="inline-flex items-center gap-1.5 rounded-xl px-3 py-1.5 text-xs font-semibold transition"
                    :class="activeShowcase === sc.key ? 'bg-[#405CFF] text-white shadow-xs' : 'bg-slate-100 text-slate-600 hover:bg-slate-200'"
                    @click="selectShowcase(sc.key)"
                  >
                    <el-icon :size="13"><component :is="sc.icon" /></el-icon>
                    <span>{{ sc.label }}</span>
                  </button>
                </div>
                <span class="text-[11px] font-medium text-slate-400">{{ currentShowcase.platform }} · {{ currentShowcase.time }}</span>
              </div>

              <!-- 交互式 Before/After Split Slider -->
              <div
                ref="sliderContainerRef"
                class="relative mt-3.5 aspect-[4/3] w-full select-none overflow-hidden rounded-2xl border border-slate-200 bg-slate-100 cursor-ew-resize touch-none"
                @pointerdown="startSplitDrag"
                @pointermove="onSplitDrag"
                @pointerup="endSplitDrag"
                @pointercancel="endSplitDrag"
              >
                <!-- 底层：After AI 商业成图 -->
                <img
                  :src="currentShowcase.aiImage"
                  :alt="`${currentShowcase.product} AI 商业成图`"
                  class="h-full w-full object-cover pointer-events-none"
                />

                <!-- 顶层裁剪：Before 手机实拍原图 -->
                <img
                  :src="currentShowcase.rawImage"
                  :alt="`${currentShowcase.product} 实拍原图`"
                  class="absolute inset-0 h-full w-full object-cover pointer-events-none"
                  :style="{ clipPath: `inset(0 ${100 - splitPos}% 0 0)` }"
                />

                <!-- 角标标签 -->
                <span class="pointer-events-none absolute top-3 left-3 rounded-lg bg-slate-900/75 px-2.5 py-1 text-[11px] font-semibold text-white backdrop-blur">
                  Before · 手机实拍原图
                </span>
                <span class="pointer-events-none absolute top-3 right-3 rounded-lg bg-[#405CFF]/90 px-2.5 py-1 text-[11px] font-semibold text-white backdrop-blur">
                  After · TIDE AI 商业棚拍
                </span>

                <!-- 分割线与拖动圆柄 -->
                <div
                  class="pointer-events-none absolute inset-y-0 w-0.5 bg-white shadow-[0_0_12px_rgba(0,0,0,0.45)]"
                  :style="{ left: `${splitPos}%` }"
                >
                  <div class="absolute top-1/2 left-1/2 flex h-10 w-10 -translate-x-1/2 -translate-y-1/2 items-center justify-center rounded-full border-2 border-white bg-[#405CFF] text-white shadow-lg">
                    <el-icon :size="16"><DCaret class="rotate-90" /></el-icon>
                  </div>
                </div>
              </div>

              <!-- 底部滑块精调 + 交付信息 -->
              <div class="mt-3 flex items-center justify-between gap-3 rounded-xl bg-slate-900 px-3.5 py-2.5 text-[11px] text-white">
                <div class="flex items-center gap-2 min-w-0">
                  <el-icon :size="14" class="shrink-0 text-sky-400"><EditPen /></el-icon>
                  <span class="truncate">{{ currentShowcase.product }} · {{ currentShowcase.outputs[0].desc }}</span>
                </div>
                <span class="shrink-0 font-semibold text-sky-300">支持在线文字排版 &amp; ZIP 导出</span>
              </div>
            </div>
          </div>
        </div>

        <!-- 适配电商平台横幅 -->
        <div class="mt-16 border-t border-slate-200/70 pt-8">
          <p class="text-center text-xs font-semibold uppercase tracking-widest text-slate-400">
            全面适配国内外主流电商与跨境平台视觉规范
          </p>
          <div class="mt-5 flex flex-wrap items-center justify-center gap-3 sm:gap-4">
            <span
              v-for="plat in supportedPlatforms"
              :key="plat"
              class="inline-flex items-center gap-1.5 rounded-xl border border-slate-200/80 bg-white px-4 py-2 text-sm font-bold text-slate-700 shadow-2xs"
            >
              <el-icon :size="14" class="text-[#405CFF]"><Shop /></el-icon>
              <span>{{ plat }}</span>
            </span>
          </div>
        </div>
      </div>
    </section>

    <!-- 精选出图案例画廊（Before → After 真实视觉展示） -->
    <section id="cases" class="bg-[#F8FAFC] py-20 lg:py-24 border-y border-slate-200/70">
      <div class="mx-auto max-w-7xl px-5 lg:px-8">
        <div class="mx-auto max-w-2xl text-center">
          <span class="text-xs font-bold uppercase tracking-widest text-[#405CFF]">VISUAL SHOWCASE</span>
          <h2 class="mt-2 text-3xl font-black tracking-tight text-[#0F172A] sm:text-4xl">
            手机随手拍 → 商业棚拍级电商视觉对比
          </h2>
          <p class="mt-3 text-base text-slate-600">
            覆盖女装服饰、美妆个护、家居百货等高频电商品类，点击任意图片可放大查看高清细节。
          </p>
        </div>

        <div class="mt-12 grid gap-6 lg:grid-cols-3">
          <article
            v-for="item in caseGallery"
            :key="item.key"
            class="overflow-hidden rounded-3xl border border-slate-200/90 bg-white shadow-sm transition hover:-translate-y-1 hover:shadow-xl hover:shadow-slate-900/8"
          >
            <div class="grid grid-cols-2 gap-1 bg-slate-100 p-1.5">
              <div class="relative overflow-hidden rounded-2xl bg-white aspect-square">
                <el-image
                  :src="item.rawImage"
                  :preview-src-list="[item.rawImage, item.aiImage]"
                  fit="cover"
                  class="h-full w-full"
                />
                <span class="pointer-events-none absolute top-2 left-2 rounded-lg bg-slate-900/75 px-2 py-0.5 text-[10px] font-semibold text-white backdrop-blur">
                  Before · 实拍原图
                </span>
              </div>
              <div class="relative overflow-hidden rounded-2xl bg-white aspect-square">
                <el-image
                  :src="item.aiImage"
                  :preview-src-list="[item.aiImage, item.rawImage]"
                  fit="cover"
                  class="h-full w-full"
                />
                <span class="pointer-events-none absolute top-2 left-2 rounded-lg bg-[#405CFF]/90 px-2 py-0.5 text-[10px] font-semibold text-white backdrop-blur">
                  After · AI 商业成图
                </span>
              </div>
            </div>
            <div class="p-5">
              <div class="flex items-center justify-between gap-2">
                <h3 class="text-base font-bold text-[#0F172A]">{{ item.title }}</h3>
                <span class="rounded-full bg-[#EEF2FF] px-2.5 py-0.5 text-[11px] font-semibold text-[#405CFF]">{{ item.platform }}</span>
              </div>
              <p class="mt-2 text-xs leading-relaxed text-slate-600">{{ item.summary }}</p>
              <div class="mt-4 flex items-center justify-between border-t border-slate-100 pt-3 text-xs">
                <span class="font-medium text-emerald-600">{{ item.metric }}</span>
                <router-link to="/login" class="inline-flex items-center gap-1 font-semibold text-[#405CFF] hover:underline">
                  <span>生成同款</span>
                  <el-icon :size="12"><ArrowRight /></el-icon>
                </router-link>
              </div>
            </div>
          </article>
        </div>
      </div>
    </section>

    <!-- 升级 3：4 类核心电商角色解决方案 Tab -->
    <section id="solutions" class="py-20 lg:py-24">
      <div class="mx-auto max-w-7xl px-5 lg:px-8">
        <div class="mx-auto max-w-2xl text-center">
          <span class="text-xs font-bold uppercase tracking-widest text-[#405CFF]">SOLUTIONS BY ROLE</span>
          <h2 class="mt-2 text-3xl font-black tracking-tight text-[#0F172A] sm:text-4xl">
            无论你是哪种电商团队，都有专属提效方案
          </h2>
          <p class="mt-3 text-base text-slate-600">
            点击切换你的业务形态，查看 TIDE 潮汐 AI 如何直击你的核心经营痛点。
          </p>
        </div>

        <!-- 4 类角色切换按钮 -->
        <div class="mt-10 flex flex-wrap justify-center gap-2.5">
          <button
            v-for="role in roleSolutions"
            :key="role.key"
            class="inline-flex items-center gap-2 rounded-2xl px-5 py-3 text-sm font-bold transition"
            :class="
              activeRole === role.key
                ? 'bg-[#405CFF] text-white shadow-lg shadow-[#405CFF]/25'
                : 'border border-slate-200 bg-white text-slate-700 hover:border-[#405CFF]/40 hover:text-[#405CFF]'
            "
            @click="activeRole = role.key"
          >
            <el-icon :size="16"><component :is="role.icon" /></el-icon>
            <span>{{ role.label }}</span>
          </button>
        </div>

        <!-- 当前选中角色方案详情卡 -->
        <div class="mt-8 grid items-stretch gap-6 rounded-3xl border border-slate-200 bg-gradient-to-br from-[#F8FAFF] via-white to-white p-7 shadow-lg shadow-slate-900/5 lg:grid-cols-12 lg:p-10">
          <div class="lg:col-span-7 space-y-5 flex flex-col justify-between">
            <div class="space-y-4">
              <div class="inline-flex items-center gap-2 rounded-full bg-[#EEF2FF] px-3 py-1 text-xs font-bold text-[#405CFF]">
                <el-icon :size="13"><component :is="currentRole.icon" /></el-icon>
                <span>{{ currentRole.badge }}</span>
              </div>
              <h3 class="text-2xl font-black text-[#0F172A]">{{ currentRole.headline }}</h3>
              <p class="text-sm leading-relaxed text-slate-600">{{ currentRole.pain }}</p>

              <div class="grid gap-3 sm:grid-cols-2 pt-2">
                <div
                  v-for="feat in currentRole.combo"
                  :key="feat.name"
                  class="rounded-2xl border border-slate-200/80 bg-white p-4"
                >
                  <div class="flex items-center gap-2 text-sm font-bold text-[#0F172A]">
                    <el-icon :size="15" class="text-[#405CFF]"><Select /></el-icon>
                    <span>{{ feat.name }}</span>
                  </div>
                  <p class="mt-1 text-xs text-slate-500 leading-relaxed">{{ feat.desc }}</p>
                </div>
              </div>
            </div>

            <div class="pt-2">
              <router-link
                to="/login"
                class="inline-flex items-center gap-2 rounded-2xl bg-[#405CFF] px-6 py-3 text-sm font-semibold text-white shadow-md shadow-[#405CFF]/25 transition hover:bg-[#314CE0]"
              >
                <span>立即启用「{{ currentRole.label }}」工作流</span>
                <el-icon :size="14"><ArrowRight /></el-icon>
              </router-link>
            </div>
          </div>

          <!-- 右侧预期经营成果卡片 -->
          <div class="lg:col-span-5 rounded-2xl bg-[#0F172A] p-6 text-white flex flex-col justify-between">
            <div>
              <div class="text-xs font-semibold uppercase tracking-wider text-sky-400">典型业务提效参考</div>
              <div class="mt-5 space-y-4">
                <div
                  v-for="m in currentRole.metrics"
                  :key="m.label"
                  class="rounded-2xl border border-white/10 bg-white/5 p-4"
                >
                  <div class="text-xs text-slate-300">{{ m.label }}</div>
                  <div class="mt-1 text-2xl font-black text-white">{{ m.value }}</div>
                </div>
              </div>
            </div>
            <p class="mt-5 text-[11px] text-slate-400">
              * 以上数据为典型电商业务测算参考，具体效果取决于商品原图清晰度与所选模型规格。
            </p>
          </div>
        </div>
      </div>
    </section>

    <!-- 升级 2：电商视觉 ROI 省钱计算器 + 降本对比 -->
    <section id="roi" class="bg-[#F8FAFC] py-20 lg:py-24 border-y border-slate-200/70">
      <div class="mx-auto max-w-7xl px-5 lg:px-8">
        <div class="mx-auto max-w-2xl text-center">
          <span class="text-xs font-bold uppercase tracking-widest text-[#405CFF]">ROI CALCULATOR</span>
          <h2 class="mt-2 text-3xl font-black tracking-tight text-[#0F172A] sm:text-4xl">
            算一笔明白账：用 TIDE 每月能省多少钱？
          </h2>
          <p class="mt-3 text-base text-slate-600">
            拖动下方滑块输入你的月度上新规模，实时测算视觉外包节省成本与排期提速。
          </p>
        </div>

        <!-- 交互式 ROI 计算器卡片 -->
        <div class="mt-10 grid items-center gap-8 rounded-3xl border border-slate-200 bg-white p-7 shadow-xl shadow-slate-900/5 lg:grid-cols-12 lg:p-10">
          <div class="lg:col-span-7 space-y-7">
            <div>
              <div class="flex items-center justify-between text-sm font-bold text-[#0F172A]">
                <span>每月上新商品 / SKU 数量</span>
                <span class="rounded-lg bg-[#EEF2FF] px-3 py-1 font-mono text-base text-[#405CFF]">{{ roiSkuCount }} 款 / 月</span>
              </div>
              <el-slider v-model="roiSkuCount" :min="5" :max="200" :step="5" class="mt-3" />
              <div class="flex justify-between text-[11px] text-slate-400"><span>5 款（个人店）</span><span>50 款（成长店）</span><span>200 款（代运营/大卖）</span></div>
            </div>

            <div>
              <div class="flex items-center justify-between text-sm font-bold text-[#0F172A]">
                <span>传统单款拍摄 + 精修美工成本</span>
                <span class="rounded-lg bg-slate-100 px-3 py-1 font-mono text-base text-slate-800">¥{{ roiCostPerSku.toLocaleString() }} / 款</span>
              </div>
              <el-slider v-model="roiCostPerSku" :min="500" :max="5000" :step="100" class="mt-3" />
              <div class="flex justify-between text-[11px] text-slate-400"><span>¥500（基础平拍）</span><span>¥2,000（标准棚拍套图）</span><span>¥5,000（模特外景精修）</span></div>
            </div>

            <div class="grid grid-cols-2 gap-3 pt-1 text-xs">
              <div class="rounded-2xl border border-slate-200/80 bg-slate-50 p-3.5">
                <div class="text-slate-500">传统月度外包预算</div>
                <div class="mt-1 text-xl font-black text-slate-700 line-through decoration-rose-400">¥{{ roiTraditionalCost.toLocaleString() }}</div>
              </div>
              <div class="rounded-2xl border border-[#405CFF]/25 bg-[#F4F7FF] p-3.5">
                <div class="text-[#405CFF] font-medium">TIDE AI 预估月度投入（{{ roiRecommendedPlan }}）</div>
                <div class="mt-1 text-xl font-black text-[#405CFF]">¥{{ roiTideCost.toLocaleString() }}</div>
              </div>
            </div>
          </div>

          <div class="lg:col-span-5 rounded-3xl bg-gradient-to-br from-[#1E3A8A] via-[#3B5BFF] to-[#2563EB] p-7 text-white shadow-xl shadow-[#405CFF]/25">
            <div class="text-xs font-semibold uppercase tracking-wider text-sky-200">预计每月为您净省视觉成本</div>
            <div class="mt-2 text-4xl font-black tracking-tight sm:text-5xl">
              ¥{{ roiMonthlySavings.toLocaleString() }}
            </div>
            <div class="mt-4 grid grid-cols-2 gap-3 border-t border-white/15 pt-4 text-xs">
              <div>
                <div class="text-white/70">年度累计可节省</div>
                <div class="mt-0.5 text-lg font-extrabold text-amber-300">¥{{ (roiMonthlySavings * 12).toLocaleString() }}</div>
              </div>
              <div>
                <div class="text-white/70">上新周期预计提速</div>
                <div class="mt-0.5 text-lg font-extrabold text-emerald-300">省 {{ roiSavedDays }} 天/月</div>
              </div>
            </div>
            <router-link
              to="/login"
              class="mt-6 flex w-full items-center justify-center gap-2 rounded-2xl bg-white py-3.5 text-sm font-bold text-[#2B44E7] shadow-lg transition hover:bg-slate-50"
            >
              <span>立即免费注册，实测自家商品</span>
              <el-icon :size="15"><ArrowRight /></el-icon>
            </router-link>
          </div>
        </div>

        <!-- 传统方式 vs TIDE 详细对比 -->
        <div class="mt-10 grid gap-6 lg:grid-cols-2">
          <div class="rounded-3xl border border-slate-200 bg-white p-7">
            <div class="flex items-center justify-between">
              <h3 class="text-base font-bold text-slate-700">传统摄影棚拍 + 外包美工</h3>
              <span class="rounded-full bg-slate-100 px-3 py-1 text-xs font-semibold text-slate-500">高成本 · 慢交付</span>
            </div>
            <ul class="mt-5 space-y-3.5 text-sm text-slate-600">
              <li v-for="row in traditionalPains" :key="row.title" class="flex items-start gap-3">
                <span class="mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-rose-50 text-rose-500">
                  <el-icon :size="12"><Close /></el-icon>
                </span>
                <div><strong>{{ row.title }}</strong>：{{ row.desc }}</div>
              </li>
            </ul>
          </div>

          <div class="rounded-3xl border-2 border-[#405CFF] bg-gradient-to-br from-[#F4F7FF] via-white to-white p-7 shadow-lg shadow-[#405CFF]/8">
            <div class="flex items-center justify-between">
              <h3 class="text-base font-bold text-[#0F172A]">TIDE 潮汐 AI 电商内容工作台</h3>
              <span class="rounded-full bg-[#405CFF] px-3 py-1 text-xs font-semibold text-white">快 20 倍 · 省 90%</span>
            </div>
            <ul class="mt-5 space-y-3.5 text-sm text-slate-700">
              <li v-for="row in tideAdvantages" :key="row.title" class="flex items-start gap-3">
                <span class="mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-emerald-100 text-emerald-700">
                  <el-icon :size="12"><Check /></el-icon>
                </span>
                <div><strong>{{ row.title }}</strong>：{{ row.desc }}</div>
              </li>
            </ul>
          </div>
        </div>
      </div>
    </section>

    <!-- 核心能力矩阵（6 大商业卖点） -->
    <section id="features" class="py-20 lg:py-24">
      <div class="mx-auto max-w-7xl px-5 lg:px-8">
        <div class="mx-auto max-w-2xl text-center">
          <span class="text-xs font-bold uppercase tracking-widest text-[#405CFF]">CORE CAPABILITIES</span>
          <h2 class="mt-2 text-3xl font-black tracking-tight text-[#0F172A] sm:text-4xl">
            专为电商转化而生的全链路 AI 视觉引擎
          </h2>
          <p class="mt-3 text-base text-slate-600">
            不只是“画一张好看的图”，而是从单品测款、多语言套图到详情排版与团队协作的完整商业闭环。
          </p>
        </div>

        <div class="mt-14 grid gap-6 sm:grid-cols-2 lg:grid-cols-3">
          <article
            v-for="item in coreFeatures"
            :key="item.title"
            class="group rounded-3xl border border-slate-200/90 bg-white p-7 transition hover:-translate-y-1 hover:border-[#405CFF]/40 hover:shadow-xl hover:shadow-[#405CFF]/8"
          >
            <div
              class="flex h-12 w-12 items-center justify-center rounded-2xl text-white shadow-md transition group-hover:scale-105"
              :class="item.iconBg"
            >
              <el-icon :size="22"><component :is="item.icon" /></el-icon>
            </div>
            <div class="mt-5 flex items-center justify-between gap-2">
              <h3 class="text-lg font-bold text-[#0F172A]">{{ item.title }}</h3>
              <span class="rounded-full bg-slate-100 px-2.5 py-0.5 text-[11px] font-semibold text-slate-600">{{ item.tag }}</span>
            </div>
            <p class="mt-2.5 text-sm leading-relaxed text-slate-600">{{ item.desc }}</p>
            <ul class="mt-4 space-y-2 border-t border-slate-100 pt-4 text-xs text-slate-500">
              <li v-for="pt in item.points" :key="pt" class="flex items-center gap-2">
                <el-icon :size="14" class="shrink-0 text-[#405CFF]"><Select /></el-icon>
                <span>{{ pt }}</span>
              </li>
            </ul>
          </article>
        </div>
      </div>
    </section>

    <!-- 升级 4：典型应用场景成果墙 -->
    <section class="bg-[#0F172A] py-20 text-white">
      <div class="mx-auto max-w-7xl px-5 lg:px-8">
        <div class="mx-auto max-w-2xl text-center">
          <span class="text-xs font-bold uppercase tracking-widest text-sky-400">BUSINESS IMPACT</span>
          <h2 class="mt-2 text-3xl font-black tracking-tight sm:text-4xl">
            真实商业场景下的视觉提效表现
          </h2>
          <p class="mt-2 text-xs text-slate-400">以下为典型电商类目应用场景参考数据，帮助您评估团队导入预期收益</p>
        </div>

        <div class="mt-12 grid gap-6 lg:grid-cols-3">
          <div
            v-for="story in customerStories"
            :key="story.team"
            class="rounded-3xl border border-white/10 bg-white/5 p-7 flex flex-col justify-between backdrop-blur"
          >
            <div>
              <div class="flex items-center justify-between">
                <span class="rounded-full bg-sky-500/20 px-3 py-1 text-xs font-semibold text-sky-300">{{ story.industry }}</span>
                <span class="text-xs font-bold text-emerald-400">{{ story.highlight }}</span>
              </div>
              <p class="mt-4 text-sm leading-relaxed text-slate-200">“{{ story.quote }}”</p>
            </div>
            <div class="mt-6 flex items-center justify-between border-t border-white/10 pt-4 text-xs">
              <div>
                <div class="font-bold text-white">{{ story.team }}</div>
                <div class="text-slate-400 mt-0.5">{{ story.role }}</div>
              </div>
              <span class="rounded-lg bg-white/10 px-2.5 py-1 font-mono text-[11px] text-sky-200">{{ story.plan }}</span>
            </div>
          </div>
        </div>
      </div>
    </section>

    <!-- 实时套餐价格 + 4 大商业保障徽章条 -->
    <section id="plans" class="bg-[#F8FAFC] py-20 lg:py-24 border-b border-slate-200/70">
      <div class="mx-auto max-w-7xl px-5 lg:px-8">
        <!-- 4 大商业信任保障徽章条 -->
        <div class="mb-14 grid gap-4 rounded-3xl border border-slate-200 bg-white p-5 shadow-xs sm:grid-cols-2 lg:grid-cols-4">
          <div v-for="badge in trustBadges" :key="badge.title" class="flex items-center gap-3.5 px-2 py-1">
            <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-[#EEF2FF] text-[#405CFF]">
              <el-icon :size="18"><component :is="badge.icon" /></el-icon>
            </div>
            <div>
              <div class="text-xs font-bold text-[#0F172A]">{{ badge.title }}</div>
              <div class="text-[11px] text-slate-500 mt-0.5">{{ badge.desc }}</div>
            </div>
          </div>
        </div>

        <div class="flex flex-col items-center justify-between gap-4 md:flex-row">
          <div>
            <span class="text-xs font-bold uppercase tracking-widest text-[#405CFF]">PRICING</span>
            <h2 class="mt-1 text-3xl font-black tracking-tight text-[#0F172A] sm:text-4xl">透明灵活的商家订阅套餐</h2>
            <p class="mt-2 text-sm text-slate-500">支持按月/按年订阅与积分加油包，已支付订单支持在线申请企业增值税电子发票。</p>
          </div>
          <div class="flex items-center gap-2 rounded-2xl border border-slate-200 bg-white p-1.5 shadow-xs">
            <button
              class="rounded-xl px-4 py-2 text-xs font-semibold transition"
              :class="billingCycle === 'monthly' ? 'bg-[#405CFF] text-white' : 'text-slate-600 hover:text-slate-900'"
              @click="billingCycle = 'monthly'"
            >
              按月付费
            </button>
            <button
              class="rounded-xl px-4 py-2 text-xs font-semibold transition"
              :class="billingCycle === 'yearly' ? 'bg-[#405CFF] text-white' : 'text-slate-600 hover:text-slate-900'"
              @click="billingCycle = 'yearly'"
            >
              按年付费 <span class="ml-1 rounded bg-emerald-500/20 px-1.5 py-0.5 text-[10px]">省 2 个月</span>
            </button>
          </div>
        </div>

        <div v-if="loading" class="py-16 text-center text-sm text-slate-500">正在加载实时套餐价格...</div>
        <div v-else-if="error" class="py-12 text-center">
          <p class="text-sm text-amber-700">实时套餐暂不可读取，请点击重试或进入工作台查看。</p>
          <button class="mt-3 inline-flex items-center gap-1.5 rounded-xl border border-slate-300 bg-white px-4 py-2 text-xs font-semibold" @click="loadPlans">
            <el-icon :size="13"><Refresh /></el-icon>
            <span>重新加载</span>
          </button>
        </div>
        <div v-else class="mt-10 grid gap-6 sm:grid-cols-2 lg:grid-cols-4">
          <article
            v-for="plan in plans"
            :key="plan.id"
            class="relative flex flex-col rounded-3xl p-6 transition"
            :class="
              plan.code === 'pro'
                ? 'border-2 border-[#405CFF] bg-white shadow-2xl shadow-[#405CFF]/12'
                : 'border border-slate-200 bg-white hover:border-slate-300'
            "
          >
            <span
              v-if="plan.code === 'pro'"
              class="absolute -top-3 right-6 rounded-full bg-[#405CFF] px-3 py-1 text-[11px] font-bold text-white shadow-sm"
            >
              跨境商家首选
            </span>

            <div>
              <h3 class="text-lg font-bold text-[#0F172A]">{{ plan.name }}</h3>
              <p class="mt-1.5 text-xs text-slate-500 min-h-[32px]">{{ plan.description }}</p>
              <div class="mt-5 flex items-baseline gap-1">
                <span class="text-4xl font-black text-[#0F172A]">
                  ¥{{ Number(billingCycle === 'yearly' ? plan.price_yearly : plan.price_monthly).toFixed(0) }}
                </span>
                <span class="text-xs text-slate-500">/ {{ billingCycle === 'yearly' ? '年' : '月' }}</span>
              </div>
            </div>

            <ul class="mt-6 grow space-y-2.5 border-t border-slate-100 pt-5 text-xs text-slate-600">
              <li class="flex items-center gap-2">
                <el-icon :size="14" class="text-[#405CFF]"><Select /></el-icon>
                <span>每月含 <strong>{{ plan.monthly_credits }}</strong> 积分额度</span>
              </li>
              <li class="flex items-center gap-2">
                <el-icon :size="14" class="text-[#405CFF]"><Select /></el-icon>
                <span>最大并发任务 <strong>{{ plan.max_concurrency }}</strong> 路</span>
              </li>
              <li class="flex items-center gap-2">
                <el-icon :size="14" class="text-[#405CFF]"><Select /></el-icon>
                <span>团队协作席位 <strong>{{ plan.max_team_members }}</strong> 人</span>
              </li>
              <li class="flex items-center gap-2">
                <el-icon :size="14" class="text-[#405CFF]"><Select /></el-icon>
                <span>专属私有资产库 <strong>{{ plan.storage_quota_gb }} GB</strong></span>
              </li>
              <li v-for="(feat, i) in (plan.features || []).slice(0, 3)" :key="i" class="flex items-center gap-2">
                <el-icon :size="14" class="text-[#405CFF]"><Select /></el-icon>
                <span>{{ feat }}</span>
              </li>
            </ul>

            <router-link
              to="/login"
              class="mt-6 block rounded-2xl py-3 text-center text-sm font-semibold transition"
              :class="
                plan.code === 'pro'
                  ? 'bg-[#405CFF] text-white shadow-md shadow-[#405CFF]/25 hover:bg-[#314CE0]'
                  : 'bg-slate-100 text-slate-800 hover:bg-slate-200'
              "
            >
              {{ Number(plan.price_monthly) === 0 ? '免费注册开通' : '立即订阅 / 升级' }}
            </router-link>
            <button
              v-if="plan.code === 'enterprise'"
              class="mt-2 block w-full rounded-2xl border border-[#405CFF]/30 bg-[#F4F7FF] py-2.5 text-center text-xs font-semibold text-[#405CFF] transition hover:bg-[#E8EEFF]"
              @click="openLeadDialog('企业版私有化 / 定制报价')"
            >
              预约 1v1 演示 / 获取定制报价
            </button>
          </article>
        </div>
      </div>
    </section>

    <!-- 常见问题 FAQ -->
    <section id="faq" class="py-20 lg:py-24">
      <div class="mx-auto max-w-4xl px-5 lg:px-8">
        <div class="text-center">
          <span class="text-xs font-bold uppercase tracking-widest text-[#405CFF]">FAQ</span>
          <h2 class="mt-2 text-3xl font-black tracking-tight text-[#0F172A]">商家常见问题解答</h2>
        </div>

        <div class="mt-10 space-y-3">
          <div
            v-for="(item, idx) in faqs"
            :key="item.q"
            class="rounded-2xl border border-slate-200 bg-white overflow-hidden transition"
          >
            <button
              class="flex w-full items-center justify-between px-6 py-4 text-left text-sm font-bold text-[#0F172A] hover:bg-slate-50"
              @click="openFaq = openFaq === idx ? -1 : idx"
            >
              <span>{{ item.q }}</span>
              <el-icon :size="16" class="ml-4 shrink-0 text-slate-400">
                <Minus v-if="openFaq === idx" />
                <Plus v-else />
              </el-icon>
            </button>
            <div v-if="openFaq === idx" class="border-t border-slate-100 px-6 py-4 text-sm leading-relaxed text-slate-600">
              {{ item.a }}
            </div>
          </div>
        </div>
      </div>
    </section>

    <!-- 底部强转化 CTA Banner -->
    <section class="mx-auto max-w-7xl px-5 pb-20 lg:px-8">
      <div class="relative overflow-hidden rounded-3xl bg-gradient-to-r from-[#1E3A8A] via-[#3B5BFF] to-[#2563EB] px-8 py-14 text-center text-white shadow-2xl shadow-[#405CFF]/25 sm:px-14">
        <h2 class="text-3xl font-black tracking-tight sm:text-4xl">准备好升级你的电商视觉生产线了吗？</h2>
        <p class="mx-auto mt-3 max-w-xl text-sm text-white/85 sm:text-base">
          立即注册 TIDE 潮汐 AI 工作台，上传你的第一张商品实拍图，5 分钟体验 AI 主图、套图与在线文字排版。
        </p>
        <div class="mt-8 flex flex-wrap justify-center gap-3.5">
          <router-link
            to="/login"
            class="inline-flex items-center gap-2 rounded-2xl bg-white px-8 py-3.5 text-sm font-bold text-[#2B44E7] shadow-lg transition hover:bg-slate-50"
          >
            <span>免费开通商家空间</span>
            <el-icon :size="15"><ArrowRight /></el-icon>
          </router-link>
          <button
            class="rounded-2xl border border-white/30 bg-white/10 px-8 py-3.5 text-sm font-semibold text-white backdrop-blur transition hover:bg-white/20"
            @click="openLeadDialog('预约 1v1 产品演示')"
          >
            预约企业 1v1 演示
          </button>
        </div>
      </div>
    </section>

    <!-- 官网页脚 -->
    <footer class="border-t border-slate-200 bg-[#F8FAFC] py-10">
      <div class="mx-auto flex max-w-7xl flex-col items-center justify-between gap-4 px-5 text-xs text-slate-500 sm:flex-row lg:px-8">
        <div class="flex items-center gap-2 font-semibold text-slate-700">
          <span class="flex h-6 w-6 items-center justify-center rounded-lg bg-[#405CFF] text-xs font-black text-white">T</span>
          <span>TIDE 潮汐 AI 电商内容工作台</span>
          <span class="text-slate-400">· © 2026 All Rights Reserved</span>
        </div>
        <div class="flex items-center gap-5">
          <button class="hover:text-[#405CFF]" @click="openLegal('terms')">用户服务协议</button>
          <button class="hover:text-[#405CFF]" @click="openLegal('privacy')">隐私保护政策</button>
          <router-link to="/login" class="font-semibold text-[#405CFF] hover:underline">进入商家工作台</router-link>
        </div>
      </div>
    </footer>

    <!-- 服务协议 / 隐私政策弹窗 -->
    <el-dialog v-model="legalVisible" :title="legalTitle" width="600px">
      <div class="whitespace-pre-line text-sm leading-7 text-slate-700 max-h-[420px] overflow-y-auto pr-2">
        {{ legalContent }}
      </div>
      <template #footer>
        <el-button type="primary" @click="legalVisible = false">关闭</el-button>
      </template>
    </el-dialog>

    <!-- 企业版定制报价 / 预约 1v1 演示弹窗 -->
    <el-dialog v-model="leadVisible" :title="leadDialogTitle" width="500px">
      <el-form :model="leadForm" label-position="top" size="default">
        <div class="grid grid-cols-2 gap-3">
          <el-form-item label="您的称呼" required>
            <el-input v-model="leadForm.contact_name" placeholder="例如：陈总监" />
          </el-form-item>
          <el-form-item label="手机号或微信号" required>
            <el-input v-model="leadForm.contact_info" placeholder="方便专属顾问联系" />
          </el-form-item>
        </div>
        <el-form-item label="企业 / 店铺名称" required>
          <el-input v-model="leadForm.company_name" placeholder="例如：星海跨境服饰有限公司" />
        </el-form-item>
        <div class="grid grid-cols-2 gap-3">
          <el-form-item label="企业邮箱（选填）">
            <el-input v-model="leadForm.email" placeholder="name@company.com" />
          </el-form-item>
          <el-form-item label="每月上新/出图规模">
            <el-select v-model="leadForm.monthly_volume" class="w-full">
              <el-option label="500 张以下 / 月" value="500张以下/月" />
              <el-option label="500 – 3,000 张 / 月" value="500-3000张/月" />
              <el-option label="3,000 – 10,000 张 / 月" value="3000-10000张/月" />
              <el-option label="10,000 张以上 / 私有化部署" value="10000张以上/私有化" />
            </el-select>
          </el-form-item>
        </div>
        <el-form-item label="核心需求说明（选填）">
          <el-input
            v-model="leadForm.requirements"
            type="textarea"
            :rows="3"
            placeholder="例如：主要经营 TikTok Shop 印尼女装，需要 10 人团队协作与企业专票"
          />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="leadVisible = false">取消</el-button>
        <el-button type="primary" :loading="submittingLead" @click="submitLead">提交预约，获取定制方案</el-button>
      </template>
    </el-dialog>

    <!-- 底部滚动轻量化转化浮条（滚过首屏后自动浮现，可随时关闭） -->
    <transition name="el-fade-in-linear">
      <div
        v-if="showStickyBar && !stickyDismissed"
        class="fixed inset-x-0 bottom-4 z-40 mx-auto max-w-4xl px-4"
      >
        <div class="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-slate-200/90 bg-white/95 px-5 py-3 shadow-2xl shadow-slate-900/15 backdrop-blur-md">
          <div class="flex items-center gap-3">
            <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-xl bg-[#405CFF] text-xs font-black text-white">T</span>
            <div class="text-xs sm:text-sm">
              <span class="font-bold text-[#0F172A]">上传你的商品原图，5 分钟免费体验高转化套图</span>
              <span class="ml-2 hidden text-xs text-slate-500 md:inline">失败自动退积分 · 支持企业专票</span>
            </div>
          </div>
          <div class="flex items-center gap-2">
            <button
              class="rounded-xl border border-[#405CFF]/30 bg-[#F4F7FF] px-3.5 py-2 text-xs font-semibold text-[#405CFF] transition hover:bg-[#E8EEFF]"
              @click="openLeadDialog('预约企业 1v1 演示')"
            >
              企业咨询
            </button>
            <router-link
              to="/login"
              class="inline-flex items-center gap-1 rounded-xl bg-[#405CFF] px-4 py-2 text-xs font-semibold text-white shadow-sm transition hover:bg-[#314CE0]"
            >
              <span>立即免费体验</span>
              <el-icon :size="12"><ArrowRight /></el-icon>
            </router-link>
            <button
              class="ml-1 flex h-7 w-7 items-center justify-center rounded-lg text-slate-400 hover:bg-slate-100 hover:text-slate-600"
              aria-label="关闭提示条"
              @click="stickyDismissed = true"
            >
              <el-icon :size="14"><Close /></el-icon>
            </button>
          </div>
        </div>
      </div>
    </transition>
  </div>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue'
import { ElMessage } from 'element-plus'
import {
  ArrowRight,
  Brush,
  Check,
  CircleCheckFilled,
  Close,
  Cpu,
  CreditCard,
  DataAnalysis,
  DCaret,
  EditPen,
  Goods,
  Grid,
  Lock,
  MagicStick,
  Minus,
  Plus,
  PriceTag,
  Refresh,
  Select,
  Shop,
  Tickets,
  UserFilled,
} from '@element-plus/icons-vue'
import { authApi, billingApi } from '@/api'
import { useAuthStore } from '@/stores/auth'

const authStore = useAuthStore()

const billingCycle = ref<'monthly' | 'yearly'>('monthly')
const activeShowcase = ref<'apparel' | 'beauty' | 'home'>('apparel')
const activeRole = ref<'crossborder' | 'factory' | 'brand' | 'agency'>('crossborder')
const openFaq = ref<number>(0)

// Hero Before/After 交互式拖拽滑块状态
const splitPos = ref(46)
const sliderContainerRef = ref<HTMLElement | null>(null)
let draggingSplit = false

function updateSplitFromClientX(clientX: number) {
  const el = sliderContainerRef.value
  if (!el) return
  const rect = el.getBoundingClientRect()
  const pct = ((clientX - rect.left) / (rect.width || 1)) * 100
  splitPos.value = Math.max(8, Math.min(92, Math.round(pct)))
}

function startSplitDrag(e: PointerEvent) {
  draggingSplit = true
  updateSplitFromClientX(e.clientX)
}

function onSplitDrag(e: PointerEvent) {
  if (!draggingSplit) return
  updateSplitFromClientX(e.clientX)
}

function endSplitDrag() {
  draggingSplit = false
}

function selectShowcase(key: 'apparel' | 'beauty' | 'home') {
  activeShowcase.value = key
  splitPos.value = 46
}

// ROI 省钱计算器
const roiSkuCount = ref(20)
const roiCostPerSku = ref(2000)
const roiTraditionalCost = computed(() => roiSkuCount.value * roiCostPerSku.value)
const roiRecommendedPlan = computed(() => {
  if (roiSkuCount.value <= 15) return '基础版'
  if (roiSkuCount.value <= 60) return '专业版'
  return '企业版'
})
const roiTideCost = computed(() => {
  if (roiSkuCount.value <= 15) return 99
  if (roiSkuCount.value <= 60) return 299
  return 999 + Math.max(0, roiSkuCount.value - 100) * 8
})
const roiMonthlySavings = computed(() => Math.max(0, roiTraditionalCost.value - roiTideCost.value))
const roiSavedDays = computed(() => Math.max(2, Math.min(28, Math.round(roiSkuCount.value * 0.45))))

const supportedPlatforms = ['淘宝 / 天猫', '抖音电商', '拼多多', '京东', 'TikTok Shop', 'Shopee', 'Lazada']

const showcaseTabs = [
  { key: 'apparel' as const, label: '女装跨境套图', icon: Goods },
  { key: 'beauty' as const, label: '美妆高转化主图', icon: MagicStick },
  { key: 'home' as const, label: '家居详情长图', icon: Grid },
]

const showcaseData = {
  apparel: {
    product: '法式真丝连衣裙',
    platform: 'TikTok Shop 印尼',
    time: '约 2 分钟',
    rawImage: '/images/welcome/apparel-raw.jpg',
    aiImage: '/images/welcome/apparel-ai.jpg',
    outputs: [
      { name: '奢华影棚主图', ratio: '1:1', desc: '暖阳光影 + 大理石质感背景' },
      { name: '面料细节套图', ratio: '3:4', desc: '真丝光泽与立体垂坠感保真' },
    ],
  },
  beauty: {
    product: '玻尿酸精华液',
    platform: '天猫 / 抖音小店',
    time: '约 90 秒',
    rawImage: '/images/welcome/beauty-raw.jpg',
    aiImage: '/images/welcome/beauty-ai.jpg',
    outputs: [
      { name: '清透水感主图', ratio: '1:1', desc: '动态水花 + 晶透折射质感' },
      { name: '成分卖点长图', ratio: '3:4', desc: '无字底图 + 矢量中文排版' },
    ],
  },
  home: {
    product: '316 不锈钢保温杯',
    platform: 'Shopee / 拼多多',
    time: '约 3 分钟',
    rawImage: '/images/welcome/home-raw.jpg',
    aiImage: '/images/welcome/home-ai.jpg',
    outputs: [
      { name: '北欧桌面场景', ratio: '1:1', desc: '清晨阳光实木办公氛围融合' },
      { name: 'SKU 批量多色', ratio: '1:1', desc: 'Excel 导入自动命名打包' },
    ],
  },
}

const currentShowcase = computed(() => showcaseData[activeShowcase.value])

const caseGallery = [
  {
    key: 'apparel',
    title: '女装服饰 · 法式真丝连衣裙',
    platform: 'TikTok Shop',
    rawImage: '/images/welcome/apparel-raw.jpg',
    aiImage: '/images/welcome/apparel-ai.jpg',
    summary: '手机平铺实拍直接转为高端买手店大理石棚拍主图，完整保留领口褶皱与面料纹理。',
    metric: '点击率提升 +42% · 成本降低 94%',
  },
  {
    key: 'beauty',
    title: '美妆个护 · 玻尿酸保湿精华',
    platform: '天猫 / 抖音',
    rawImage: '/images/welcome/beauty-raw.jpg',
    aiImage: '/images/welcome/beauty-ai.jpg',
    summary: '普通办公桌素拍瓶身升级为水花飞溅与高光折射商业大片，适配详情页首屏与信息流投放。',
    metric: '90 秒出图 · 零布景租赁费',
  },
  {
    key: 'home',
    title: '家居百货 · 316 保温随行杯',
    platform: 'Shopee / 拼多多',
    rawImage: '/images/welcome/home-raw.jpg',
    aiImage: '/images/welcome/home-ai.jpg',
    summary: '一键置入北欧清晨暖光实木办公场景，并可配合 Excel 批量生成多色 SKU 规格图。',
    metric: '5 色 SKU 同步交付 · 支持 ZIP 打包',
  },
]

const roleSolutions = [
  {
    key: 'crossborder' as const,
    label: '跨境出海卖家',
    icon: Shop,
    badge: 'TikTok Shop · Shopee · Lazada',
    headline: '1 套商品图同步适配东南亚 & 欧美多语言市场',
    pain: '跨境测款节奏极快，传统找外模拍摄与多语言翻译改图动辄一周，等图做好爆款热度早已过去。',
    combo: [
      { name: '多语言商品套图', desc: '一键切换印尼/泰/越/马来/英语卖点与本土化场景氛围' },
      { name: '爆款风格复刻', desc: '分析竞品构图光影，合规原创重绘高点击主图' },
      { name: 'AI Agent 自动编排', desc: '自然语言说出目标国家与风格，自动拆分全套分镜' },
      { name: 'ZIP 一键打包上架', desc: '按平台比例自动命名，直接导入店铺后台' },
    ],
    metrics: [
      { label: '新品跨境上架周期', value: '7 天 → 1 小时' },
      { label: '多语言改图人力节省', value: '降低 85%' },
      { label: '单品测款视觉投入', value: '¥2,000 → ¥15' },
    ],
  },
  {
    key: 'factory' as const,
    label: '国内店群 / 源头工厂',
    icon: PriceTag,
    badge: '淘宝 · 拼多多 · 1688 批量铺货',
    headline: 'Excel 表格导入，百款多色 SKU 一键批量出图',
    pain: '工厂款多色多、SKU 动辄几十个，请摄影师逐色拍摄成本高得离谱，手机直拍又完全没有点击率。',
    combo: [
      { name: 'SKU Excel 批量流水线', desc: '导入 SKU 编号、颜色与规格，自动校验错误行并批量出图' },
      { name: '外观一致性锁定', desc: '严格保持商品主体轮廓与配色，按 SKU 编号自动命名' },
      { name: '异步并发任务中心', desc: '批量任务拆分子任务执行，单张失败不影响整批交付' },
      { name: '失败子任务单张重试', desc: '只重跑失败项并按实际成功数精确结算积分' },
    ],
    metrics: [
      { label: '50 个 SKU 批量出图耗时', value: '约 12 分钟' },
      { label: '单张 SKU 图平均成本', value: '低至 ¥1–3' },
      { label: '失败浪费风险', value: '0 元（自动退积分）' },
    ],
  },
  {
    key: 'brand' as const,
    label: '品牌旗舰店 / 抖音带货',
    icon: EditPen,
    badge: '天猫 · 京东 · 抖音高转化详情页',
    headline: 'AI 高级无字底图 + 在线矢量文字排版，零乱码直出详情页',
    pain: '市面上普通 AI 工具直接出图经常出现中文错别字与价格变形，导致成图根本没法直接挂上天猫和抖音。',
    combo: [
      { name: '详情长图分屏生成', desc: '自定义品牌首屏、卖点拆解、材质微距与售后模块顺序' },
      { name: '在线文字图层编辑器', desc: '矢量拖拽添加标题/卖点/大促价格贴纸，100% 杜绝乱码' },
      { name: 'Canvas 局部重绘蒙版', desc: '画笔涂抹、橡皮擦与一键反选，精准修补局部瑕疵' },
      { name: '多图并排对比与版本回溯', desc: '随时回看历史版本参数，择优定稿入资产库' },
    ],
    metrics: [
      { label: '详情页中文乱码率', value: '100% 归零' },
      { label: '大促临时改价改图速度', value: '30 秒完成' },
      { label: '美工日常出图人效', value: '提升 5–8 倍' },
    ],
  },
  {
    key: 'agency' as const,
    label: '代运营公司 / MCN 机构',
    icon: UserFilled,
    badge: '多店铺协作 · 企业财务合规',
    headline: '团队多席位权限协作 + 私有资产库 + 企业电子专票',
    pain: '代运营服务几十个品牌客户，需要严格隔离各店素材、控制运营人员额度，并需要正规对公发票入账。',
    combo: [
      { name: '多租户私有资产隔离', desc: '原始新品图默认私有存储，一次性短时凭证防泄密' },
      { name: '团队成员与 RBAC 权限', desc: '邀请运营/美工加入空间，精细控制操作与设备会话' },
      { name: '不可篡改积分对账账本', desc: '每笔消耗与退款可追溯至具体任务与操作人' },
      { name: '企业增值税电子专票', desc: '支持支付宝/微信/对公充值，在线一键申请开票' },
    ],
    metrics: [
      { label: '单名美工日均承接店铺数', value: '2 家 → 10 家' },
      { label: '财务对账与开票耗时', value: '在线 1 分钟申请' },
      { label: '多店铺素材泄露风险', value: '租户级强隔离' },
    ],
  },
]

const currentRole = computed(() => roleSolutions.find((r) => r.key === activeRole.value) || roleSolutions[0])

const coreFeatures = [
  {
    icon: Brush,
    iconBg: 'bg-gradient-to-br from-[#3E5BFF] to-[#6366F1]',
    title: 'AI 主图与 Canvas 局部重绘',
    tag: '高频刚需',
    desc: '支持 1K/2K/4K 多比例主图生成，内置画笔涂抹、橡皮擦、20 步撤销与反选蒙版，精准替换背景或修补局部细节。',
    points: ['自然分辨率标准黑白蒙版导出', '一键反选保护商品主体换背景', '多图并排对比与历史版本回溯'],
  },
  {
    icon: Grid,
    iconBg: 'bg-gradient-to-br from-[#0EA5E9] to-[#2563EB]',
    title: '多平台跨境商品套图',
    tag: '出海利器',
    desc: '一键选择目标平台、国家市场与文案语言，AI 自动规划主图、卖点图、场景图、模特图与促销图整套分镜。',
    points: ['覆盖中/英/印尼/泰/越/马来语', '智能配置 + 自定义分镜排序', '支持单张局部重绘不浪费整套积分'],
  },
  {
    icon: EditPen,
    iconBg: 'bg-gradient-to-br from-[#10B981] to-[#059669]',
    title: '详情长图 + 在线文字图层编辑器',
    tag: '杜绝乱码',
    desc: 'AI 专注生成干净高级的无字视觉底图，主标题、卖点副标、促销角标与价格贴纸通过前端 Canvas 矢量图层自由拖拽叠加。',
    points: ['支持字体大小、描边、投影与圆角底框', '一键套用首屏海报与大促直降排版', '无损 PNG 下载或直存素材资产库'],
  },
  {
    icon: PriceTag,
    iconBg: 'bg-gradient-to-br from-[#F59E0B] to-[#EA580C]',
    title: 'SKU 批量图 Excel 流水线',
    tag: '效率倍增',
    desc: '下载标准 Excel 模板，批量导入 SKU 编号、颜色、尺码与规格，自动校验错误行并按 SKU 编号批量生成与打包下载。',
    points: ['严格锁定商品外观与颜色一致性', '错误行精准定位与错误清单导出', '按 SKU 编号自动命名 ZIP 打包'],
  },
  {
    icon: Cpu,
    iconBg: 'bg-gradient-to-br from-[#8B5CF6] to-[#6D28D9]',
    title: 'AI Agent 编排与爆款复刻',
    tag: '智能提效',
    desc: '用自然语言描述带货需求，AI Agent 自动拆解商品卖点与任务参数；支持参考爆款结构分析与原创风格重绘。',
    points: ['自动识别目标平台、受众与视觉风格', '内置 8 大电商提示词优化与卖点帮写技能', '合规安全审核拦截，拒绝侵权与去水印'],
  },
  {
    icon: Lock,
    iconBg: 'bg-gradient-to-br from-[#334155] to-[#0F172A]',
    title: '企业级多租户与透明积分账本',
    tag: '商业保障',
    desc: '私有素材租户级强隔离，任务提交前精准估价冻结，生成失败自动全额退还积分；支持团队协作、设备管理与企业开票。',
    points: ['不可篡改积分流水与多轮重试一致结算', '支持支付宝 / 微信支付 / Stripe 动态配置', '已支付订单在线申请普票/专票电子发票'],
  },
]

const customerStories = [
  {
    industry: '女装跨境 · TikTok Shop',
    highlight: '月省外包 ¥32,000+',
    quote: '以前上新 20 款夏装要寄样拍一周、花三四万。现在手机平铺拍完丢进 TIDE，1 小时就能出齐印尼站主图和场景套图，测出爆款再补精拍，试错成本几乎归零。',
    team: '杭州星海跨境女装团队',
    role: '视觉运营负责人（典型场景参考）',
    plan: '专业版 · 5 席位',
  },
  {
    industry: '家居百货 · 拼多多 & Shopee',
    highlight: '上新提速 15 倍',
    quote: '我们的保温杯和餐具动辄 8 个颜色，用 Excel 批量 SKU 功能一次导入，颜色材质稳得住，生成的图片按 SKU 编号直接打包好，运营同学自己就能搞定上新。',
    team: '义乌云帆家居源头厂店',
    role: '电商业务主管（典型场景参考）',
    plan: '专业版 · 批量 SKU',
  },
  {
    industry: '美妆品牌 · 天猫 & 抖音',
    highlight: '详情页零乱码',
    quote: '最惊喜的是在线文字图层编辑器，AI 只负责出质感爆棚的无字水花底图，大促价格贴纸和中文卖点我们直接拖拽叠加，双 11 临时改活动价 30 秒就能换完图。',
    team: '广州清研美妆代运营团队',
    role: '资深视觉总监（典型场景参考）',
    plan: '企业版 · 开具专票',
  },
]

const trustBadges = [
  { icon: Lock, title: '多租户私有素材隔离', desc: '新品原图默认私有加密存储' },
  { icon: Refresh, title: '失败 100% 自动退积分', desc: '事务账本保障，绝不冤枉扣费' },
  { icon: CreditCard, title: '多渠道安全收银台', desc: '支持支付宝 / 微信支付 / Stripe' },
  { icon: Tickets, title: '支持企业电子专票/普票', desc: '已支付订单在线一键申请开票' },
]

const traditionalPains = [
  { title: '周期长达 5–10 天', desc: '寄样、预约模特摄影师、精修排期，错过爆款窗口期。' },
  { title: '单套成本 ¥1,500 – ¥5,000', desc: '新品测款风险极高，动辄上万元沉没成本。' },
  { title: '跨境多语言改图痛苦', desc: '印尼语、泰语、英文版详情页需要美工逐张重做。' },
  { title: 'SKU 多色拍摄繁琐', desc: '每多一个颜色/规格就要重新布光、拍摄与抠图。' },
]

const tideAdvantages = [
  { title: '5 分钟出齐整套商品图', desc: '上传原图即可并发生成主图、场景图、卖点图与详情长图。' },
  { title: '单张低至几角至数元', desc: '按真实积分透明计费，生成失败自动全额退还积分。' },
  { title: 'AI 出干净底图 + 在线文字图层编辑', desc: '自由拖拽标题/卖点/价格贴纸，彻底告别 AI 中文乱码。' },
  { title: 'Excel 一键批量生产 SKU 图', desc: '导入颜色尺码表格自动批量出图、命名与 ZIP 打包下载。' },
]

const faqs = [
  {
    q: '生成的商品图片如果失败了，会扣除我的积分吗？',
    a: '不会。平台采用「提交冻结、按实际成功结算」的严格事务账本机制。若整单失败或批量任务中部分子任务失败，未成功部分对应的冻结积分将自动全额退还至您的可用余额，所有流水均可在【套餐与积分】中追溯。',
  },
  {
    q: 'AI 生成中文详情图经常出现乱码，TIDE 是如何解决的？',
    a: 'TIDE 内置了「详情长图在线文字图层编辑器」。推荐让 AI 生成干净无字的高级视觉底图，再在编辑器中用矢量图层自由拖拽添加中文主标题、卖点标签与价格贴纸，导出无损高清 PNG，100% 杜绝文字乱码。',
  },
  {
    q: '我们上传的商品未发布新品原图，会泄露给其他商家吗？',
    a: '绝对不会。平台底层强制执行多租户数据隔离，您上传的所有商品素材默认私有存储，下载与预览均需校验租户归属与短时一次性授权凭证，不同商家之间完全不可见。',
  },
  {
    q: '企业采购套餐或充值积分后，可以开具发票吗？',
    a: '支持。在【套餐与积分 → 充值与套餐订单】中，所有已支付订单均可在线提交电子发票申请，支持增值税电子普通发票与增值税专用发票，平台财务审核后将通过站内信与收票邮箱同步交付。',
  },
]

const plans = ref<any[]>([])
const loading = ref(false)
const error = ref(false)
const legalVisible = ref(false)
const legalTab = ref<'terms' | 'privacy'>('terms')
const legalDocs = ref<any>(null)

// 滚动底部转化浮条 & 企业定制留资弹窗
const showStickyBar = ref(false)
const stickyDismissed = ref(false)
const leadVisible = ref(false)
const leadDialogTitle = ref('预约 1v1 演示 / 获取定制报价')
const submittingLead = ref(false)
const leadForm = reactive({
  contact_name: '',
  company_name: '',
  contact_info: '',
  email: '',
  monthly_volume: '500-3000张/月',
  requirements: '',
})

function onWindowScroll() {
  showStickyBar.value = window.scrollY > 520
}

function openLeadDialog(title: string) {
  leadDialogTitle.value = title
  leadVisible.value = true
}

async function submitLead() {
  if (!leadForm.contact_name.trim() || !leadForm.company_name.trim() || !leadForm.contact_info.trim()) {
    ElMessage.warning('请填写您的称呼、企业/店铺名称与手机号或微信号')
    return
  }
  submittingLead.value = true
  try {
    await authApi.submitEnterpriseLead({ ...leadForm })
    ElMessage.success('预约信息已提交，专属顾问将在 1 个工作日内联系您！')
    leadVisible.value = false
    leadForm.contact_name = ''
    leadForm.company_name = ''
    leadForm.contact_info = ''
    leadForm.email = ''
    leadForm.requirements = ''
  } finally {
    submittingLead.value = false
  }
}

const legalTitle = computed(() =>
  legalTab.value === 'terms'
    ? legalDocs.value?.terms?.title || '用户服务协议'
    : legalDocs.value?.privacy?.title || '隐私保护政策'
)
const legalContent = computed(() =>
  legalTab.value === 'terms'
    ? legalDocs.value?.terms?.content || '正在加载协议内容...'
    : legalDocs.value?.privacy?.content || '正在加载隐私政策内容...'
)

async function openLegal(kind: 'terms' | 'privacy') {
  legalTab.value = kind
  legalVisible.value = true
  if (!legalDocs.value) {
    try {
      legalDocs.value = await authApi.legalDocuments()
    } catch {
      // ignore
    }
  }
}

async function loadPlans() {
  loading.value = true
  error.value = false
  try {
    const result = await billingApi.plans()
    plans.value = result.plans || []
  } catch {
    error.value = true
  } finally {
    loading.value = false
  }
}

onMounted(() => {
  loadPlans()
  window.addEventListener('scroll', onWindowScroll, { passive: true })
})

onBeforeUnmount(() => {
  window.removeEventListener('scroll', onWindowScroll)
})
</script>

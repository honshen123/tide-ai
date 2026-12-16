<template>
  <div class="welcome-root min-h-screen bg-white text-[#0F172A] selection:bg-[#405CFF]/15 selection:text-[#405CFF]">
    <!-- 顶部毛玻璃导航栏 + 2px 品牌蓝阅读进度条 -->
    <header class="sticky top-0 z-40 border-b border-slate-200/70 bg-white/80 backdrop-blur-xl">
      <div class="mx-auto flex h-16 max-w-7xl items-center justify-between px-5 lg:px-8">
        <router-link to="/" class="flex items-center gap-2.5 group">
          <div class="flex h-9 w-9 items-center justify-center rounded-xl bg-gradient-to-br from-[#2B44E7] via-[#405CFF] to-[#0EA5E9] text-base font-black text-white shadow-md shadow-[#405CFF]/30 transition group-hover:scale-105">
            T
          </div>
          <div class="leading-tight">
            <span class="text-lg font-extrabold tracking-tight text-[#0F172A]">TIDE 潮汐 AI</span>
            <span class="ml-1.5 hidden rounded-full border border-[#405CFF]/20 bg-[#EEF2FF] px-2 py-0.5 text-[10px] font-semibold text-[#405CFF] sm:inline-block">商业视觉引擎</span>
          </div>
        </router-link>

        <nav class="hidden items-center gap-6 text-sm font-medium text-slate-600 md:flex">
          <a
            v-for="nav in navItems"
            :key="nav.id"
            :href="`#${nav.id}`"
            class="relative py-1 transition hover:text-[#405CFF]"
            :class="activeSection === nav.id ? 'font-bold text-[#405CFF]' : ''"
          >
            {{ nav.label }}
            <span
              v-if="activeSection === nav.id"
              class="absolute inset-x-0 -bottom-0.5 h-0.5 rounded-full bg-gradient-to-r from-[#405CFF] to-[#0EA5E9]"
            />
          </a>
        </nav>

        <div class="flex items-center gap-2.5">
          <template v-if="authStore.isAuthenticated">
            <router-link
              to="/home"
              class="btn-shimmer inline-flex items-center gap-1.5 rounded-xl bg-[#405CFF] px-4 py-2 text-sm font-semibold text-white shadow-md shadow-[#405CFF]/25 transition hover:bg-[#314CE0]"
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
              class="btn-shimmer inline-flex items-center gap-1.5 rounded-xl bg-[#405CFF] px-4 py-2 text-sm font-semibold text-white shadow-md shadow-[#405CFF]/25 transition hover:bg-[#314CE0]"
            >
              <span>免费试用</span>
              <el-icon :size="14"><ArrowRight /></el-icon>
            </router-link>
          </template>
        </div>
      </div>

      <!-- 2px 顶部阅读进度条 -->
      <div class="h-[2px] w-full bg-transparent">
        <div
          class="h-full bg-gradient-to-r from-[#2B44E7] via-[#405CFF] to-[#0EA5E9] transition-[width] duration-150"
          :style="{ width: `${scrollProgress}%` }"
        />
      </div>
    </header>

    <!-- 1. Hero 主视觉首屏（极光点阵背景 + 3D 悬浮微玻璃气泡 + 自动演示拖拽对比滑块） -->
    <section class="hero-dot-grid relative overflow-hidden bg-gradient-to-b from-[#F4F7FF] via-white to-white pt-16 pb-20 lg:pt-24 lg:pb-28">
      <!-- 动态呼吸双色环境光晕 -->
      <div class="aurora-orb pointer-events-none absolute -top-28 left-1/3 h-[520px] w-[620px] -translate-x-1/2 rounded-full bg-gradient-to-r from-[#405CFF]/20 via-[#6366F1]/15 to-transparent blur-3xl" />
      <div class="aurora-orb-delayed pointer-events-none absolute top-12 right-0 h-[440px] w-[520px] rounded-full bg-gradient-to-l from-[#0EA5E9]/15 via-[#818CF8]/12 to-transparent blur-3xl" />

      <div class="relative mx-auto max-w-7xl px-5 lg:px-8">
        <div class="grid items-center gap-14 lg:grid-cols-12">
          <!-- 左侧价值主张 -->
          <div class="lg:col-span-6 space-y-7">
            <div class="inline-flex items-center gap-2 rounded-full border border-[#405CFF]/25 bg-white/90 px-4 py-1.5 text-xs font-semibold text-[#314CE0] shadow-sm backdrop-blur">
              <span class="relative flex h-2 w-2">
                <span class="absolute inline-flex h-full w-full animate-ping rounded-full bg-emerald-400 opacity-75" />
                <span class="relative inline-flex h-2 w-2 rounded-full bg-emerald-500" />
              </span>
              <span>新一代商业级 AI 电商视觉生产线 · 支持国内外 7 大平台</span>
            </div>

            <h1 class="text-4xl font-black tracking-[-0.03em] text-[#0F172A] sm:text-5xl lg:text-[54px] lg:leading-[1.12]">
              一张商品实拍图<br />
              <span class="bg-gradient-to-r from-[#2B44E7] via-[#405CFF] to-[#0EA5E9] bg-clip-text text-transparent">
                5 分钟出齐整套高转化视觉
              </span>
            </h1>

            <p class="max-w-xl text-base leading-[1.75] text-slate-600 sm:text-lg">
              AI 棚拍级大片 + 在线矢量文字排版零乱码 + 生成失败自动全额退积分。告别高昂寄样棚拍与漫长美工排期，让新品测款与跨境上架速度提升 20 倍。
            </p>

            <div class="flex flex-wrap items-center gap-4 pt-1">
              <router-link
                to="/login"
                class="btn-shimmer inline-flex items-center gap-2 rounded-2xl bg-[#405CFF] px-8 py-4 text-base font-semibold text-white shadow-xl shadow-[#405CFF]/30 transition hover:-translate-y-0.5 hover:bg-[#314CE0] active:scale-[0.98]"
              >
                <span>免费注册测自家商品</span>
                <el-icon :size="16"><ArrowRight /></el-icon>
              </router-link>
              <a
                href="#roi"
                class="inline-flex items-center gap-2 rounded-2xl border border-slate-200/90 bg-white/90 px-7 py-4 text-base font-semibold text-slate-700 shadow-xs backdrop-blur transition hover:-translate-y-0.5 hover:border-[#405CFF]/40 hover:text-[#405CFF]"
              >
                <el-icon :size="16"><DataAnalysis /></el-icon>
                <span>算算每月能省多少钱</span>
              </a>
            </div>

            <!-- 核心量化指标条（等宽数字） -->
            <div class="grid grid-cols-3 gap-5 border-t border-slate-200/80 pt-7">
              <div>
                <div class="text-2xl sm:text-3xl font-black tracking-tight tabular-nums text-[#0F172A]">90%<span class="text-[#405CFF]">+</span></div>
                <div class="mt-1 text-xs text-slate-500">单套视觉外包成本直降</div>
              </div>
              <div>
                <div class="text-2xl sm:text-3xl font-black tracking-tight tabular-nums text-[#0F172A]">20<span class="text-[#405CFF]">×</span></div>
                <div class="mt-1 text-xs text-slate-500">新品上新测款效率提速</div>
              </div>
              <div>
                <div class="text-2xl sm:text-3xl font-black tracking-tight tabular-nums text-[#0F172A]">100<span class="text-[#405CFF]">%</span></div>
                <div class="mt-1 text-xs text-slate-500">失败任务自动全额退积分</div>
              </div>
            </div>
          </div>

          <!-- 右侧：3D 质感交互对比卡片 + 悬浮微玻璃气泡 -->
          <div class="lg:col-span-6 relative">
            <!-- 悬浮微玻璃气泡 1（左上） -->
            <div class="float-slow pointer-events-none absolute -top-5 -left-3 z-20 hidden items-center gap-2 rounded-2xl border border-white/80 bg-white/90 px-3.5 py-2 text-xs font-bold text-slate-800 shadow-xl shadow-slate-900/10 backdrop-blur-md sm:flex">
              <span class="flex h-6 w-6 items-center justify-center rounded-lg bg-emerald-500/15 text-emerald-600">
                <el-icon :size="14"><CircleCheckFilled /></el-icon>
              </span>
              <span>主体一致性锁定 <strong class="tabular-nums text-emerald-600">98.6%</strong></span>
            </div>

            <!-- 悬浮微玻璃气泡 2（右下） -->
            <div class="float-delayed pointer-events-none absolute -bottom-5 -right-2 z-20 hidden items-center gap-2 rounded-2xl border border-white/80 bg-slate-900/90 px-4 py-2.5 text-xs font-semibold text-white shadow-2xl shadow-slate-900/25 backdrop-blur-md sm:flex">
              <span class="h-2 w-2 rounded-full bg-sky-400 animate-pulse" />
              <span class="tabular-nums">4K 出图耗时 18.4s · 失败自动退积分</span>
            </div>

            <div class="rounded-[28px] border border-slate-200/90 bg-white/95 p-5 shadow-[0_24px_70px_-20px_rgba(15,23,42,0.18)] backdrop-blur">
              <div class="flex items-center justify-between border-b border-slate-100 pb-3">
                <div class="flex items-center gap-1.5">
                  <span class="h-2.5 w-2.5 rounded-full bg-rose-400" />
                  <span class="h-2.5 w-2.5 rounded-full bg-amber-400" />
                  <span class="h-2.5 w-2.5 rounded-full bg-emerald-400" />
                  <span class="ml-2 text-xs font-semibold text-slate-500">左右拖动滑块 · 实时对比实拍与 AI 商业大片</span>
                </div>
                <span class="rounded-full bg-[#EEF2FF] px-2.5 py-0.5 text-[11px] font-bold text-[#405CFF]">4K 商业棚拍</span>
              </div>

              <!-- 品类切换胶囊 -->
              <div class="mt-3.5 flex flex-wrap items-center justify-between gap-2">
                <div class="flex flex-wrap gap-1.5">
                  <button
                    v-for="sc in showcaseTabs"
                    :key="sc.key"
                    class="inline-flex items-center gap-1.5 rounded-xl px-3 py-1.5 text-xs font-semibold transition"
                    :class="activeShowcase === sc.key ? 'bg-[#405CFF] text-white shadow-sm shadow-[#405CFF]/25' : 'bg-slate-100 text-slate-600 hover:bg-slate-200'"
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
                <img
                  :src="currentShowcase.aiImage"
                  :alt="`${currentShowcase.product} AI 商业成图`"
                  class="h-full w-full object-cover pointer-events-none"
                />
                <img
                  :src="currentShowcase.rawImage"
                  :alt="`${currentShowcase.product} 实拍原图`"
                  class="absolute inset-0 h-full w-full object-cover pointer-events-none"
                  :style="{ clipPath: `inset(0 ${100 - splitPos}% 0 0)` }"
                />

                <span class="pointer-events-none absolute top-3 left-3 rounded-lg bg-slate-900/75 px-2.5 py-1 text-[11px] font-semibold text-white backdrop-blur">
                  Before · 手机实拍原图
                </span>
                <span class="pointer-events-none absolute top-3 right-3 rounded-lg bg-[#405CFF]/90 px-2.5 py-1 text-[11px] font-semibold text-white backdrop-blur">
                  After · TIDE AI 商业大片
                </span>

                <div
                  class="pointer-events-none absolute inset-y-0 w-0.5 bg-white shadow-[0_0_16px_rgba(0,0,0,0.5)]"
                  :style="{ left: `${splitPos}%` }"
                >
                  <div class="absolute top-1/2 left-1/2 flex h-11 w-11 -translate-x-1/2 -translate-y-1/2 items-center justify-center rounded-full border-2 border-white bg-[#405CFF] text-white shadow-xl ring-4 ring-[#405CFF]/20">
                    <el-icon :size="16"><DCaret class="rotate-90" /></el-icon>
                  </div>
                </div>
              </div>

              <div class="mt-3 flex items-center justify-between gap-3 rounded-xl bg-slate-50 border border-slate-100 px-3.5 py-2.5 text-[11px] text-slate-600">
                <div class="flex items-center gap-2 min-w-0">
                  <el-icon :size="14" class="shrink-0 text-[#405CFF]"><EditPen /></el-icon>
                  <span class="truncate font-medium">{{ currentShowcase.product }} · {{ currentShowcase.outputs[0].desc }}</span>
                </div>
                <span class="shrink-0 font-bold text-[#405CFF]">在线文字排版 · ZIP</span>
              </div>
            </div>
          </div>
        </div>

        <!-- 2. 全渠道电商生态适配区（升级玻璃态容器 + 品牌色平台徽章 + 语义图标能力流） -->
        <div class="mt-20 rounded-3xl border border-slate-200/80 bg-white/85 p-6 shadow-[0_14px_45px_-20px_rgba(15,23,42,0.1)] backdrop-blur-md sm:p-7">
          <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 pb-5">
            <div>
              <div class="flex items-center gap-2">
                <span class="h-1.5 w-1.5 rounded-full bg-[#405CFF]" />
                <span class="text-[11px] font-bold uppercase tracking-[0.2em] text-[#405CFF]">FULL-CHANNEL E-COMMERCE ECOSYSTEM</span>
              </div>
              <p class="mt-1 text-sm font-bold text-[#0F172A]">
                全面适配国内外主流电商与跨境平台视觉规范
              </p>
            </div>
            <div class="flex flex-wrap items-center gap-2 text-xs">
              <span class="rounded-full border border-slate-200 bg-slate-50 px-3 py-1 font-semibold text-slate-700">7 大主流平台</span>
              <span class="rounded-full border border-[#405CFF]/20 bg-[#EEF2FF] px-3 py-1 font-semibold text-[#405CFF]">6 国跨境语言</span>
              <span class="rounded-full border border-emerald-200 bg-emerald-50 px-3 py-1 font-semibold text-emerald-700">1:1 · 3:4 · 9:16 全比例</span>
            </div>
          </div>

          <div class="mt-5 space-y-3.5">
            <!-- 上排：7 大电商平台专属品牌图标卡片流 -->
            <div class="marquee-mask relative overflow-hidden py-1">
              <div class="marquee-track flex w-max gap-3.5">
                <div
                  v-for="(plat, idx) in [...supportedPlatforms, ...supportedPlatforms]"
                  :key="`p-${idx}`"
                  class="inline-flex items-center gap-3 rounded-2xl border border-slate-200/85 bg-white px-4 py-2.5 shadow-2xs transition hover:border-[#405CFF]/40 hover:shadow-md hover:shadow-[#405CFF]/10"
                >
                  <span
                    class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl text-white shadow-sm"
                    :style="{ background: plat.color }"
                  >
                    <!-- 淘宝 / 天猫：购物袋与猫耳轮廓图标 -->
                    <svg v-if="plat.key === 'taobao'" viewBox="0 0 24 24" class="h-5 w-5" fill="none">
                      <path d="M5.5 8.5L7 5.5L9.8 7.5H14.2L17 5.5L18.5 8.5V17.5C18.5 18.88 17.38 20 16 20H8C6.62 20 5.5 18.88 5.5 17.5V8.5Z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" />
                      <circle cx="9.6" cy="13.2" r="1.15" fill="currentColor" />
                      <circle cx="14.4" cy="13.2" r="1.15" fill="currentColor" />
                      <path d="M10.2 16C11.1 16.8 12.9 16.8 13.8 16" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" />
                    </svg>
                    <!-- 抖音电商：经典青红重影音符图标 -->
                    <svg v-else-if="plat.key === 'douyin'" viewBox="0 0 24 24" class="h-5 w-5" fill="none">
                      <path d="M14.8 4.5V14.4C14.8 16.6 13.1 18.4 10.9 18.4C8.7 18.4 7 16.6 7 14.4C7 12.2 8.7 10.5 10.9 10.5C11.4 10.5 11.9 10.6 12.3 10.8V13.2C11.9 12.9 11.4 12.8 10.9 12.8C9.9 12.8 9.2 13.5 9.2 14.4C9.2 15.4 9.9 16.1 10.9 16.1C11.9 16.1 12.6 15.4 12.6 14.4V4.5H14.8Z" fill="#25F4EE" transform="translate(-0.8,-0.5)" />
                      <path d="M14.8 4.5C15.1 6.7 16.6 8.3 18.8 8.6V10.9C17.2 10.8 15.8 10.2 14.8 9.3V14.4C14.8 16.6 13.1 18.4 10.9 18.4C8.7 18.4 7 16.6 7 14.4C7 12.2 8.7 10.5 10.9 10.5C11.4 10.5 11.9 10.6 12.3 10.8V13.2C11.9 12.9 11.4 12.8 10.9 12.8C9.9 12.8 9.2 13.5 9.2 14.4C9.2 15.4 9.9 16.1 10.9 16.1C11.9 16.1 12.6 15.4 12.6 14.4V4.5H14.8Z" fill="#FE2C55" transform="translate(0.7,0.5)" />
                      <path d="M14.8 4.5C15.1 6.7 16.6 8.3 18.8 8.6V10.9C17.2 10.8 15.8 10.2 14.8 9.3V14.4C14.8 16.6 13.1 18.4 10.9 18.4C8.7 18.4 7 16.6 7 14.4C7 12.2 8.7 10.5 10.9 10.5C11.4 10.5 11.9 10.6 12.3 10.8V13.2C11.9 12.9 11.4 12.8 10.9 12.8C9.9 12.8 9.2 13.5 9.2 14.4C9.2 15.4 9.9 16.1 10.9 16.1C11.9 16.1 12.6 15.4 12.6 14.4V4.5H14.8Z" fill="#FFFFFF" />
                    </svg>
                    <!-- 拼多多：拼团爱心购物徽标 -->
                    <svg v-else-if="plat.key === 'pdd'" viewBox="0 0 24 24" class="h-5 w-5" fill="none">
                      <path d="M12 19.6C12 19.6 4.8 15.1 4.8 9.9C4.8 7.5 6.6 5.8 8.8 5.8C10.2 5.8 11.4 6.5 12 7.6C12.6 6.5 13.8 5.8 15.2 5.8C17.4 5.8 19.2 7.5 19.2 9.9C19.2 15.1 12 19.6 12 19.6Z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" />
                      <path d="M9.5 11.5L11.3 13.3L14.8 9.8" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" />
                    </svg>
                    <!-- 京东：速度感品牌盾徽图标 -->
                    <svg v-else-if="plat.key === 'jd'" viewBox="0 0 24 24" class="h-5 w-5" fill="none">
                      <path d="M7.5 7.5V14.2C7.5 16 6.3 17 4.7 17" stroke="currentColor" stroke-width="2" stroke-linecap="round" />
                      <path d="M11.5 7.5H14.5C17.2 7.5 19 9.3 19 12.2C19 15.1 17.2 16.9 14.5 16.9H11.5V7.5Z" stroke="currentColor" stroke-width="2" stroke-linejoin="round" />
                      <circle cx="14.5" cy="12.2" r="1.4" fill="currentColor" />
                    </svg>
                    <!-- TikTok Shop：短视频音符 + 电商提袋图标 -->
                    <svg v-else-if="plat.key === 'tiktok'" viewBox="0 0 24 24" class="h-5 w-5" fill="none">
                      <path d="M6 8.5H18L17.2 19C17.1 19.6 16.6 20 16 20H8C7.4 20 6.9 19.6 6.8 19L6 8.5Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round" />
                      <path d="M9 8.5V7C9 5.3 10.3 4 12 4C13.7 4 15 5.3 15 7V8.5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" />
                      <path d="M13 11V15.3C13 16.3 12.2 17 11.2 17C10.3 17 9.6 16.3 9.6 15.4C9.6 14.5 10.3 13.8 11.2 13.8" stroke="#38BDF8" stroke-width="1.7" stroke-linecap="round" />
                      <path d="M13 11.5C13.6 12.3 14.5 12.7 15.4 12.7" stroke="#FB7185" stroke-width="1.7" stroke-linecap="round" />
                    </svg>
                    <!-- Shopee：经典橙色购物袋 + S 标志 -->
                    <svg v-else-if="plat.key === 'shopee'" viewBox="0 0 24 24" class="h-5 w-5" fill="none">
                      <path d="M5.5 8.5H18.5L17.6 19.2C17.5 19.7 17.1 20 16.6 20H7.4C6.9 20 6.5 19.7 6.4 19.2L5.5 8.5Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round" />
                      <path d="M8.8 8.5V7C8.8 5.2 10.2 4 12 4C13.8 4 15.2 5.2 15.2 7V8.5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" />
                      <path d="M14.1 12.1C13.6 11.5 12.8 11.2 11.9 11.2C10.7 11.2 9.9 11.8 9.9 12.6C9.9 13.5 10.8 13.8 12 14.1C13.3 14.4 14.2 14.8 14.2 15.8C14.2 16.8 13.2 17.5 11.9 17.5C10.8 17.5 10 17.1 9.5 16.5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" />
                    </svg>
                    <!-- Lazada：折纸立体爱心图标 -->
                    <svg v-else viewBox="0 0 24 24" class="h-5 w-5" fill="none">
                      <path d="M12 19.5L4.5 13.2L6.2 6.8L12 10.2L17.8 6.8L19.5 13.2L12 19.5Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round" />
                      <path d="M12 10.2V19.5" stroke="currentColor" stroke-width="1.5" />
                      <path d="M4.5 13.2L12 10.2L19.5 13.2" stroke="#F472B6" stroke-width="1.5" stroke-linejoin="round" />
                    </svg>
                  </span>
                  <div class="leading-tight">
                    <div class="text-sm font-bold text-[#0F172A]">{{ plat.name }}</div>
                    <div class="text-[10px] font-medium text-slate-400">{{ plat.region }}</div>
                  </div>
                </div>
              </div>
            </div>

            <!-- 下排：语义图标能力胶囊流 -->
            <div class="marquee-mask relative overflow-hidden py-1">
              <div class="marquee-track-reverse flex w-max gap-2.5">
                <span
                  v-for="(cap, idx) in [...capabilityPills, ...capabilityPills]"
                  :key="`c-${idx}`"
                  class="inline-flex items-center gap-2 rounded-full border border-slate-200/80 bg-[#F8FAFC] px-4 py-1.5 text-xs font-semibold text-slate-600 transition hover:border-[#405CFF]/35 hover:bg-[#EEF2FF] hover:text-[#405CFF]"
                >
                  <el-icon :size="13" class="text-[#405CFF]"><component :is="cap.icon" /></el-icon>
                  <span>{{ cap.label }}</span>
                </span>
              </div>
            </div>
          </div>
        </div>
      </div>
    </section>

    <!-- 3. 精选出图案例画廊（Before → After 真实视觉对比） -->
    <section id="cases" class="reveal-block bg-[#F8FAFC] py-24 border-y border-slate-200/70">
      <div class="mx-auto max-w-7xl px-5 lg:px-8">
        <div class="mx-auto max-w-2xl text-center">
          <span class="inline-block rounded-full border border-[#405CFF]/20 bg-[#EEF2FF] px-3.5 py-1 text-[11px] font-bold uppercase tracking-widest text-[#405CFF]">VISUAL SHOWCASE</span>
          <h2 class="mt-3 text-3xl font-black tracking-[-0.025em] text-[#0F172A] sm:text-4xl">
            手机随手拍 → 商业棚拍级电商视觉对比
          </h2>
          <p class="mt-3 text-base text-slate-600">
            覆盖女装服饰、美妆个护、家居百货等高频电商品类，点击任意图片可放大查看高清细节。
          </p>
        </div>

        <div class="mt-14 grid gap-7 lg:grid-cols-3">
          <article
            v-for="item in caseGallery"
            :key="item.key"
            class="bento-card overflow-hidden rounded-3xl border border-slate-200/90 bg-white shadow-sm"
          >
            <div class="grid grid-cols-2 gap-1.5 bg-slate-100/90 p-2">
              <div class="relative overflow-hidden rounded-2xl bg-white aspect-square">
                <el-image
                  :src="item.rawImage"
                  :preview-src-list="[item.rawImage, item.aiImage]"
                  fit="cover"
                  class="h-full w-full"
                />
                <span class="pointer-events-none absolute top-2 left-2 rounded-lg bg-slate-900/75 px-2 py-0.5 text-[10px] font-semibold text-white backdrop-blur">
                  Before · 原图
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
                  After · AI 成图
                </span>
              </div>
            </div>
            <div class="p-6">
              <div class="flex items-center justify-between gap-2">
                <h3 class="text-base font-bold text-[#0F172A]">{{ item.title }}</h3>
                <span class="rounded-full bg-[#EEF2FF] px-2.5 py-0.5 text-[11px] font-semibold text-[#405CFF]">{{ item.platform }}</span>
              </div>
              <p class="mt-2.5 text-xs leading-[1.7] text-slate-600">{{ item.summary }}</p>
              <div class="mt-4 flex items-center justify-between border-t border-slate-100 pt-3.5 text-xs">
                <span class="font-semibold text-emerald-600">{{ item.metric }}</span>
                <router-link to="/login" class="inline-flex items-center gap-1 font-bold text-[#405CFF] hover:underline">
                  <span>生成同款</span>
                  <el-icon :size="12"><ArrowRight /></el-icon>
                </router-link>
              </div>
            </div>
          </article>
        </div>
      </div>
    </section>

    <!-- 4. Apple 风格不对称 Bento Grid 核心能力矩阵 -->
    <section id="features" class="reveal-block py-24">
      <div class="mx-auto max-w-7xl px-5 lg:px-8">
        <div class="mx-auto max-w-2xl text-center">
          <span class="inline-block rounded-full border border-[#405CFF]/20 bg-[#EEF2FF] px-3.5 py-1 text-[11px] font-bold uppercase tracking-widest text-[#405CFF]">CORE CAPABILITIES</span>
          <h2 class="mt-3 text-3xl font-black tracking-[-0.025em] text-[#0F172A] sm:text-4xl">
            专为电商转化而生的全链路 AI 视觉引擎
          </h2>
          <p class="mt-3 text-base text-slate-600">
            不只是“画一张好看的图”，而是从单品测款、多语言套图到详情排版与团队协作的完整商业闭环。
          </p>
        </div>

        <!-- Bento Grid：上排 2 张旗舰大卡（各占 6 列），下排 4 张精炼小卡（各占 3 列） -->
        <div class="mt-14 grid gap-6 lg:grid-cols-12">
          <!-- 旗舰大卡 1：详情长图 + 在线文字图层编辑器（带迷你排版 UI 示意） -->
          <article class="bento-card lg:col-span-6 rounded-3xl border border-slate-200/90 bg-gradient-to-br from-[#F6F9FF] via-white to-white p-7 flex flex-col justify-between">
            <div class="grid gap-5 sm:grid-cols-12 items-center">
              <div class="sm:col-span-7 space-y-3">
                <div class="inline-flex h-11 w-11 items-center justify-center rounded-2xl bg-gradient-to-br from-[#10B981] to-[#059669] text-white shadow-md">
                  <el-icon :size="20"><EditPen /></el-icon>
                </div>
                <div class="flex items-center gap-2">
                  <h3 class="text-xl font-black text-[#0F172A]">详情长图 + 在线文字图层编辑</h3>
                </div>
                <p class="text-sm leading-relaxed text-slate-600">
                  AI 专注生成干净高级的无字视觉底图，中文主标题、卖点副标与大促价格贴纸通过矢量图层自由拖拽叠加，<strong>100% 杜绝 AI 汉字乱码</strong>。
                </p>
                <div class="flex flex-wrap gap-1.5 pt-1">
                  <span class="rounded-lg bg-emerald-50 px-2.5 py-1 text-[11px] font-semibold text-emerald-700">自由拖拽排版</span>
                  <span class="rounded-lg bg-slate-100 px-2.5 py-1 text-[11px] font-semibold text-slate-600">无损 PNG 直存资产库</span>
                </div>
              </div>
              <!-- 迷你可视化排版示意图 -->
              <div class="sm:col-span-5">
                <div class="relative overflow-hidden rounded-2xl border border-slate-200 bg-slate-900 p-2.5 shadow-lg">
                  <img src="/images/welcome/beauty-ai.jpg" alt="底图排版示意" class="h-44 w-full rounded-xl object-cover opacity-90" />
                  <span class="absolute top-4 left-4 rounded-full bg-rose-500 px-2.5 py-0.5 text-[10px] font-bold text-white shadow">大促直降</span>
                  <div class="absolute inset-x-4 top-12 rounded-lg border border-dashed border-[#405CFF] bg-slate-900/65 px-2.5 py-1.5 text-center backdrop-blur-xs">
                    <div class="text-xs font-black text-white">深层补水 · 晶透焕亮</div>
                    <div class="text-[9px] text-sky-200">矢量文字图层 · 可随时改字</div>
                  </div>
                  <span class="absolute bottom-4 right-4 rounded-xl bg-[#405CFF] px-2.5 py-1 text-xs font-black text-white shadow-lg">到手价 ¥169</span>
                </div>
              </div>
            </div>
          </article>

          <!-- 旗舰大卡 2：Canvas 局部重绘蒙版 + SKU Excel 批量流水线 -->
          <article class="bento-card lg:col-span-6 rounded-3xl border border-slate-200/90 bg-gradient-to-br from-[#F8F5FF] via-white to-white p-7 flex flex-col justify-between">
            <div class="grid gap-5 sm:grid-cols-12 items-center">
              <div class="sm:col-span-7 space-y-3">
                <div class="inline-flex h-11 w-11 items-center justify-center rounded-2xl bg-gradient-to-br from-[#3E5BFF] to-[#7C3AED] text-white shadow-md">
                  <el-icon :size="20"><Brush /></el-icon>
                </div>
                <h3 class="text-xl font-black text-[#0F172A]">Canvas 蒙版精修 &amp; SKU 批量生产</h3>
                <p class="text-sm leading-relaxed text-slate-600">
                  画笔涂抹、橡皮擦、20 步撤销与一键反选保护主体换背景；支持 Excel 导入百款多色 SKU，自动锁定商品外观一致性并打包下载。
                </p>
                <div class="flex flex-wrap gap-1.5 pt-1">
                  <span class="rounded-lg bg-[#EEF2FF] px-2.5 py-1 text-[11px] font-semibold text-[#405CFF]">自然分辨率黑白蒙版</span>
                  <span class="rounded-lg bg-amber-50 px-2.5 py-1 text-[11px] font-semibold text-amber-700">Excel 校验定位</span>
                </div>
              </div>
              <!-- 迷你 SKU 流水线示意 -->
              <div class="sm:col-span-5">
                <div class="rounded-2xl border border-slate-200 bg-white p-3.5 shadow-md space-y-2">
                  <div class="flex items-center justify-between text-[11px] font-bold text-slate-700">
                    <span>SKU 批量任务进度</span>
                    <span class="text-emerald-600 tabular-nums">5/5 完成</span>
                  </div>
                  <div v-for="sku in ['SKU-01 藏青 500ml', 'SKU-02 象牙白 500ml', 'SKU-03 雾霾蓝 500ml']" :key="sku" class="flex items-center justify-between rounded-lg bg-slate-50 px-2.5 py-1.5 text-[11px]">
                    <span class="font-medium text-slate-700 truncate">{{ sku }}</span>
                    <span class="rounded bg-emerald-100 px-1.5 py-0.5 text-[10px] font-bold text-emerald-700">✓ 已入库</span>
                  </div>
                  <div class="rounded-lg bg-[#EEF2FF] px-2.5 py-1.5 text-center text-[11px] font-bold text-[#405CFF]">
                    按 SKU 自动命名 · 一键 ZIP 导出
                  </div>
                </div>
              </div>
            </div>
          </article>

          <!-- 下排 4 张精炼小卡 -->
          <article
            v-for="item in compactFeatures"
            :key="item.title"
            class="bento-card lg:col-span-3 rounded-3xl border border-slate-200/90 bg-white p-6 flex flex-col justify-between"
          >
            <div>
              <div class="flex items-center justify-between">
                <div class="flex h-11 w-11 items-center justify-center rounded-2xl text-white shadow-sm" :class="item.iconBg">
                  <el-icon :size="20"><component :is="item.icon" /></el-icon>
                </div>
                <span class="rounded-full bg-slate-100 px-2.5 py-0.5 text-[10px] font-bold text-slate-600">{{ item.tag }}</span>
              </div>
              <h3 class="mt-4 text-base font-bold text-[#0F172A]">{{ item.title }}</h3>
              <p class="mt-2 text-xs leading-[1.7] text-slate-600">{{ item.desc }}</p>
            </div>
            <ul class="mt-4 space-y-1.5 border-t border-slate-100 pt-3.5 text-[11px] text-slate-500">
              <li v-for="pt in item.points" :key="pt" class="flex items-center gap-1.5">
                <el-icon :size="12" class="shrink-0 text-[#405CFF]"><Select /></el-icon>
                <span>{{ pt }}</span>
              </li>
            </ul>
          </article>
        </div>
      </div>
    </section>

    <!-- 5. 4 类核心电商角色解决方案 Tab -->
    <section id="solutions" class="reveal-block bg-[#F8FAFC] py-24 border-y border-slate-200/70">
      <div class="mx-auto max-w-7xl px-5 lg:px-8">
        <div class="mx-auto max-w-2xl text-center">
          <span class="inline-block rounded-full border border-[#405CFF]/20 bg-[#EEF2FF] px-3.5 py-1 text-[11px] font-bold uppercase tracking-widest text-[#405CFF]">SOLUTIONS BY ROLE</span>
          <h2 class="mt-3 text-3xl font-black tracking-[-0.025em] text-[#0F172A] sm:text-4xl">
            无论你是哪种电商团队，都有专属提效方案
          </h2>
          <p class="mt-3 text-base text-slate-600">
            点击切换你的业务形态，查看 TIDE 潮汐 AI 如何直击你的核心经营痛点。
          </p>
        </div>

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

        <div class="mt-8 grid items-stretch gap-6 rounded-3xl border border-slate-200 bg-white p-7 shadow-xl shadow-slate-900/5 lg:grid-cols-12 lg:p-10">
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
                  class="rounded-2xl border border-slate-200/80 bg-[#FAFBFD] p-4"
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
                class="btn-shimmer inline-flex items-center gap-2 rounded-2xl bg-[#405CFF] px-6 py-3 text-sm font-semibold text-white shadow-md shadow-[#405CFF]/25 transition hover:bg-[#314CE0]"
              >
                <span>立即启用「{{ currentRole.label }}」工作流</span>
                <el-icon :size="14"><ArrowRight /></el-icon>
              </router-link>
            </div>
          </div>

          <div class="lg:col-span-5 rounded-2xl bg-[#070B14] p-6 text-white flex flex-col justify-between border border-white/10">
            <div>
              <div class="text-xs font-semibold uppercase tracking-wider text-sky-400">典型业务提效参考</div>
              <div class="mt-5 space-y-4">
                <div
                  v-for="m in currentRole.metrics"
                  :key="m.label"
                  class="rounded-2xl border border-white/10 bg-white/5 p-4"
                >
                  <div class="text-xs text-slate-300">{{ m.label }}</div>
                  <div class="mt-1 text-2xl font-black tabular-nums text-white">{{ m.value }}</div>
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

    <!-- 6. 深空暗色旗舰区：ROI 省钱计算器 + 典型商业场景成果墙（强烈明暗节奏对比） -->
    <section id="roi" class="reveal-block relative overflow-hidden bg-[#070B14] py-24 text-white">
      <div class="pointer-events-none absolute top-0 left-1/2 h-[420px] w-[780px] -translate-x-1/2 rounded-full bg-gradient-to-b from-[#405CFF]/25 via-[#6366F1]/10 to-transparent blur-3xl" />

      <div class="relative mx-auto max-w-7xl px-5 lg:px-8">
        <div class="mx-auto max-w-2xl text-center">
          <span class="inline-block rounded-full border border-sky-400/30 bg-sky-500/10 px-3.5 py-1 text-[11px] font-bold uppercase tracking-widest text-sky-300">ROI CALCULATOR &amp; IMPACT</span>
          <h2 class="mt-3 text-3xl font-black tracking-[-0.025em] sm:text-4xl">
            算一笔明白账：用 TIDE 每月能省多少钱？
          </h2>
          <p class="mt-3 text-sm sm:text-base text-slate-400">
            拖动下方滑块输入你的月度上新规模，实时测算视觉外包节省成本与排期提速。
          </p>
        </div>

        <!-- 深空玻璃态 ROI 计算器 -->
        <div class="mt-12 grid items-center gap-8 rounded-3xl border border-white/10 bg-white/[0.04] p-7 shadow-2xl backdrop-blur-md lg:grid-cols-12 lg:p-10">
          <div class="lg:col-span-7 space-y-7">
            <div>
              <div class="flex items-center justify-between text-sm font-bold text-white">
                <span>每月上新商品 / SKU 数量</span>
                <span class="rounded-lg border border-sky-400/30 bg-sky-500/15 px-3 py-1 font-mono text-base tabular-nums text-sky-300">{{ roiSkuCount }} 款 / 月</span>
              </div>
              <el-slider v-model="roiSkuCount" :min="5" :max="200" :step="5" class="mt-3" />
              <div class="flex justify-between text-[11px] text-slate-400"><span>5 款（个人店）</span><span>50 款（成长店）</span><span>200 款（代运营/大卖）</span></div>
            </div>

            <div>
              <div class="flex items-center justify-between text-sm font-bold text-white">
                <span>传统单款拍摄 + 精修美工成本</span>
                <span class="rounded-lg border border-white/15 bg-white/10 px-3 py-1 font-mono text-base tabular-nums text-white">¥{{ roiCostPerSku.toLocaleString() }} / 款</span>
              </div>
              <el-slider v-model="roiCostPerSku" :min="500" :max="5000" :step="100" class="mt-3" />
              <div class="flex justify-between text-[11px] text-slate-400"><span>¥500（基础平拍）</span><span>¥2,000（标准棚拍套图）</span><span>¥5,000（模特外景精修）</span></div>
            </div>

            <div class="grid grid-cols-2 gap-3 pt-1 text-xs">
              <div class="rounded-2xl border border-white/10 bg-white/5 p-4">
                <div class="text-slate-400">传统月度外包预算</div>
                <div class="mt-1 text-xl font-black tabular-nums text-slate-300 line-through decoration-rose-400">¥{{ roiTraditionalCost.toLocaleString() }}</div>
              </div>
              <div class="rounded-2xl border border-sky-400/30 bg-sky-500/10 p-4">
                <div class="text-sky-300 font-medium">TIDE AI 预估投入（{{ roiRecommendedPlan }}）</div>
                <div class="mt-1 text-xl font-black tabular-nums text-white">¥{{ roiTideCost.toLocaleString() }}</div>
              </div>
            </div>
          </div>

          <div class="lg:col-span-5 rounded-3xl border border-white/20 bg-gradient-to-br from-[#2B44E7] via-[#405CFF] to-[#0EA5E9] p-7 text-white shadow-2xl shadow-[#405CFF]/30">
            <div class="text-xs font-semibold uppercase tracking-wider text-white/80">预计每月为您净省视觉成本</div>
            <div class="mt-2 text-4xl font-black tracking-tight tabular-nums sm:text-5xl">
              ¥{{ roiMonthlySavings.toLocaleString() }}
            </div>
            <div class="mt-5 grid grid-cols-2 gap-3 border-t border-white/20 pt-4 text-xs">
              <div>
                <div class="text-white/75">年度累计可节省</div>
                <div class="mt-0.5 text-lg font-extrabold tabular-nums text-amber-300">¥{{ (roiMonthlySavings * 12).toLocaleString() }}</div>
              </div>
              <div>
                <div class="text-white/75">上新周期预计提速</div>
                <div class="mt-0.5 text-lg font-extrabold tabular-nums text-emerald-300">省 {{ roiSavedDays }} 天/月</div>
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

        <!-- 典型商业场景成果墙（同在暗色区，形成视觉高潮） -->
        <div class="mt-14 grid gap-6 lg:grid-cols-3">
          <div
            v-for="story in customerStories"
            :key="story.team"
            class="rounded-3xl border border-white/10 bg-white/[0.04] p-7 flex flex-col justify-between backdrop-blur transition hover:border-sky-400/40 hover:bg-white/[0.07]"
          >
            <div>
              <div class="flex items-center justify-between">
                <span class="rounded-full bg-sky-500/20 px-3 py-1 text-xs font-semibold text-sky-300">{{ story.industry }}</span>
                <span class="text-xs font-bold tabular-nums text-emerald-400">{{ story.highlight }}</span>
              </div>
              <p class="mt-4 text-sm leading-[1.75] text-slate-200">“{{ story.quote }}”</p>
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

    <!-- 7. 实时套餐价格 + 4 大商业保障徽章条 -->
    <section id="plans" class="reveal-block bg-[#F8FAFC] py-24 border-b border-slate-200/70">
      <div class="mx-auto max-w-7xl px-5 lg:px-8">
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
            <span class="inline-block rounded-full border border-[#405CFF]/20 bg-[#EEF2FF] px-3 py-0.5 text-[11px] font-bold uppercase tracking-widest text-[#405CFF]">PRICING</span>
            <h2 class="mt-2 text-3xl font-black tracking-[-0.025em] text-[#0F172A] sm:text-4xl">透明灵活的商家订阅套餐</h2>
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
            class="bento-card relative flex flex-col rounded-3xl p-6"
            :class="
              plan.code === 'pro'
                ? 'border-2 border-[#405CFF] bg-white shadow-2xl shadow-[#405CFF]/12'
                : 'border border-slate-200 bg-white'
            "
          >
            <span
              v-if="plan.code === 'pro'"
              class="absolute -top-3 right-6 rounded-full bg-gradient-to-r from-[#2B44E7] to-[#0EA5E9] px-3 py-1 text-[11px] font-bold text-white shadow-md"
            >
              跨境商家首选
            </span>

            <div>
              <h3 class="text-lg font-bold text-[#0F172A]">{{ plan.name }}</h3>
              <p class="mt-1.5 text-xs text-slate-500 min-h-[32px]">{{ plan.description }}</p>
              <div class="mt-5 flex items-baseline gap-1">
                <span class="text-4xl font-black tabular-nums text-[#0F172A]">
                  ¥{{ Number(billingCycle === 'yearly' ? plan.price_yearly : plan.price_monthly).toFixed(0) }}
                </span>
                <span class="text-xs text-slate-500">/ {{ billingCycle === 'yearly' ? '年' : '月' }}</span>
              </div>
            </div>

            <ul class="mt-6 grow space-y-2.5 border-t border-slate-100 pt-5 text-xs text-slate-600">
              <li class="flex items-center gap-2">
                <el-icon :size="14" class="text-[#405CFF]"><Select /></el-icon>
                <span>每月含 <strong class="tabular-nums">{{ plan.monthly_credits }}</strong> 积分额度</span>
              </li>
              <li class="flex items-center gap-2">
                <el-icon :size="14" class="text-[#405CFF]"><Select /></el-icon>
                <span>最大并发任务 <strong class="tabular-nums">{{ plan.max_concurrency }}</strong> 路</span>
              </li>
              <li class="flex items-center gap-2">
                <el-icon :size="14" class="text-[#405CFF]"><Select /></el-icon>
                <span>团队协作席位 <strong class="tabular-nums">{{ plan.max_team_members }}</strong> 人</span>
              </li>
              <li class="flex items-center gap-2">
                <el-icon :size="14" class="text-[#405CFF]"><Select /></el-icon>
                <span>专属私有资产库 <strong class="tabular-nums">{{ plan.storage_quota_gb }} GB</strong></span>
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
                  ? 'btn-shimmer bg-[#405CFF] text-white shadow-md shadow-[#405CFF]/25 hover:bg-[#314CE0]'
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

    <!-- 8. 常见问题 FAQ（双栏旗舰级布局：左侧粘性导览与 1v1 咨询卡 + 右侧编号手风琴） -->
    <section id="faq" class="reveal-block bg-white py-24">
      <div class="mx-auto max-w-7xl px-5 lg:px-8">
        <div class="grid items-start gap-10 lg:grid-cols-12 lg:gap-14">
          <!-- 左侧：标题导览 + 分类筛选 + 1v1 顾问卡片 -->
          <div class="lg:col-span-5 lg:sticky lg:top-24 space-y-6">
            <div>
              <span class="inline-block rounded-full border border-[#405CFF]/20 bg-[#EEF2FF] px-3.5 py-1 text-[11px] font-bold uppercase tracking-widest text-[#405CFF]">
                FAQ · 商家答疑
              </span>
              <h2 class="mt-3 text-3xl font-black tracking-[-0.025em] text-[#0F172A] sm:text-4xl">
                商家常见问题解答
              </h2>
              <p class="mt-3 text-sm leading-[1.75] text-slate-600">
                围绕积分计费、出图画质、新品隐私保护与企业开票等核心商业关切，为您提供透明直白的解答。
              </p>
            </div>

            <!-- 分类筛选胶囊 -->
            <div class="flex flex-wrap gap-2">
              <button
                v-for="cat in faqCategories"
                :key="cat.key"
                class="rounded-xl px-3.5 py-2 text-xs font-semibold transition"
                :class="
                  activeFaqCat === cat.key
                    ? 'bg-[#405CFF] text-white shadow-sm shadow-[#405CFF]/25'
                    : 'border border-slate-200 bg-slate-50 text-slate-600 hover:border-[#405CFF]/40 hover:text-[#405CFF]'
                "
                @click="selectFaqCat(cat.key)"
              >
                {{ cat.label }}
              </button>
            </div>

            <!-- 1v1 专属顾问卡片 -->
            <div class="rounded-3xl border border-slate-200/90 bg-gradient-to-br from-[#F4F7FF] via-white to-white p-6 shadow-sm">
              <div class="flex items-start gap-3.5">
                <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-2xl bg-gradient-to-br from-[#2B44E7] to-[#0EA5E9] text-white shadow-md shadow-[#405CFF]/25">
                  <el-icon :size="20"><UserFilled /></el-icon>
                </div>
                <div class="space-y-1">
                  <div class="text-sm font-bold text-[#0F172A]">还有其他业务或定制疑问？</div>
                  <p class="text-xs leading-relaxed text-slate-500">
                    大促高并发扩容、私有化部署或代运营多店方案，欢迎预约专属解决方案顾问 1v1 解答。
                  </p>
                </div>
              </div>
              <button
                class="mt-5 flex w-full items-center justify-center gap-1.5 rounded-2xl bg-[#0F172A] py-3 text-xs font-semibold text-white transition hover:bg-[#1E293B]"
                @click="openLeadDialog('预约解决方案顾问 1v1 解答')"
              >
                <span>预约 1v1 顾问咨询</span>
                <el-icon :size="13"><ArrowRight /></el-icon>
              </button>
            </div>
          </div>

          <!-- 右侧：编号卡片式手风琴 -->
          <div class="lg:col-span-7 space-y-3.5">
            <div
              v-for="(item, idx) in filteredFaqs"
              :key="item.q"
              class="group relative overflow-hidden rounded-2xl border transition-all duration-300"
              :class="
                openFaqKey === item.q
                  ? 'border-[#405CFF]/45 bg-[#F8FAFF] shadow-lg shadow-[#405CFF]/8'
                  : 'border-slate-200/90 bg-white hover:border-[#405CFF]/30 hover:shadow-md hover:shadow-slate-900/4'
              "
            >
              <!-- 展开态左侧品牌蓝光条 -->
              <span
                class="absolute inset-y-0 left-0 w-1 bg-gradient-to-b from-[#2B44E7] to-[#0EA5E9] transition-opacity duration-300"
                :class="openFaqKey === item.q ? 'opacity-100' : 'opacity-0'"
              />

              <button
                class="flex w-full items-center justify-between gap-4 px-6 py-5 text-left"
                @click="openFaqKey = openFaqKey === item.q ? '' : item.q"
              >
                <div class="flex items-center gap-3.5 min-w-0">
                  <span
                    class="flex h-7 w-7 shrink-0 items-center justify-center rounded-lg font-mono text-xs font-bold tabular-nums transition"
                    :class="
                      openFaqKey === item.q
                        ? 'bg-[#405CFF] text-white'
                        : 'bg-slate-100 text-slate-500 group-hover:bg-[#EEF2FF] group-hover:text-[#405CFF]'
                    "
                  >
                    0{{ idx + 1 }}
                  </span>
                  <div class="min-w-0">
                    <span class="block text-[15px] font-bold text-[#0F172A] leading-snug">{{ item.q }}</span>
                  </div>
                </div>
                <span
                  class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full border transition-all duration-300"
                  :class="
                    openFaqKey === item.q
                      ? 'border-[#405CFF]/30 bg-[#405CFF] text-white rotate-45'
                      : 'border-slate-200 bg-white text-slate-400 group-hover:border-[#405CFF]/40 group-hover:text-[#405CFF]'
                  "
                >
                  <el-icon :size="14"><Plus /></el-icon>
                </span>
              </button>

              <div v-if="openFaqKey === item.q" class="px-6 pb-5 pl-[66px]">
                <p class="text-sm leading-[1.8] text-slate-600">{{ item.a }}</p>
                <div class="mt-3 flex items-center gap-2">
                  <span class="rounded-full bg-white border border-slate-200 px-2.5 py-0.5 text-[11px] font-semibold text-slate-500">
                    {{ item.tag }}
                  </span>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>
    </section>

    <!-- 9. 底部强转化 CTA Banner -->
    <section class="reveal-block mx-auto max-w-7xl px-5 pb-24 lg:px-8">
      <div class="relative overflow-hidden rounded-[32px] bg-gradient-to-r from-[#0F172A] via-[#2B44E7] to-[#0EA5E9] px-8 py-16 text-center text-white shadow-2xl shadow-[#405CFF]/25 sm:px-14">
        <div class="pointer-events-none absolute -top-24 -right-24 h-72 w-72 rounded-full bg-white/15 blur-3xl" />
        <h2 class="relative text-3xl font-black tracking-[-0.02em] sm:text-4xl">准备好升级你的电商视觉生产线了吗？</h2>
        <p class="relative mx-auto mt-3 max-w-xl text-sm text-white/85 sm:text-base">
          立即注册 TIDE 潮汐 AI 工作台，上传你的第一张商品实拍图，5 分钟体验 AI 主图、套图与在线文字排版。
        </p>
        <div class="relative mt-8 flex flex-wrap justify-center gap-4">
          <router-link
            to="/login"
            class="inline-flex items-center gap-2 rounded-2xl bg-white px-8 py-4 text-sm font-bold text-[#2B44E7] shadow-xl transition hover:-translate-y-0.5 hover:bg-slate-50"
          >
            <span>免费开通商家空间</span>
            <el-icon :size="15"><ArrowRight /></el-icon>
          </router-link>
          <button
            class="rounded-2xl border border-white/30 bg-white/10 px-8 py-4 text-sm font-semibold text-white backdrop-blur transition hover:bg-white/20"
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
          <router-link :to="authStore.isAuthenticated ? '/home' : '/login'" class="font-semibold text-[#405CFF] hover:underline">
            进入商家工作台
          </router-link>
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

    <!-- 底部滚动轻量化转化浮条 -->
    <transition name="el-fade-in-linear">
      <div
        v-if="showStickyBar && !stickyDismissed"
        class="fixed inset-x-0 bottom-4 z-40 mx-auto max-w-4xl px-4"
      >
        <div class="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-slate-200/90 bg-white/95 px-5 py-3 shadow-2xl shadow-slate-900/15 backdrop-blur-xl">
          <div class="flex items-center gap-3">
            <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-xl bg-gradient-to-br from-[#2B44E7] to-[#0EA5E9] text-xs font-black text-white">T</span>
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
              :to="authStore.isAuthenticated ? '/home' : '/login'"
              class="btn-shimmer inline-flex items-center gap-1 rounded-xl bg-[#405CFF] px-4 py-2 text-xs font-semibold text-white shadow-sm transition hover:bg-[#314CE0]"
            >
              <span>{{ authStore.isAuthenticated ? '进入工作台' : '立即免费体验' }}</span>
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

const navItems = [
  { id: 'cases', label: '出图案例' },
  { id: 'features', label: '核心能力' },
  { id: 'solutions', label: '卖家方案' },
  { id: 'roi', label: 'ROI 测算' },
  { id: 'plans', label: '套餐价格' },
  { id: 'faq', label: '常见问题' },
]
const activeSection = ref('cases')
const scrollProgress = ref(0)

const billingCycle = ref<'monthly' | 'yearly'>('monthly')
const activeShowcase = ref<'apparel' | 'beauty' | 'home'>('apparel')
const activeRole = ref<'crossborder' | 'factory' | 'brand' | 'agency'>('crossborder')
const activeFaqCat = ref<'all' | 'billing' | 'visual'>('all')
const openFaqKey = ref<string>('生成的商品图片如果失败了，会扣除我的积分吗？')

// Hero Before/After 交互式拖拽滑块 + 首次入场丝滑演示动画
const splitPos = ref(46)
const sliderContainerRef = ref<HTMLElement | null>(null)
let draggingSplit = false
let userInteractedSplit = false
let demoRafId: number | null = null

function updateSplitFromClientX(clientX: number) {
  const el = sliderContainerRef.value
  if (!el) return
  const rect = el.getBoundingClientRect()
  const pct = ((clientX - rect.left) / (rect.width || 1)) * 100
  splitPos.value = Math.max(8, Math.min(92, Math.round(pct)))
}

function startSplitDrag(e: PointerEvent) {
  userInteractedSplit = true
  if (demoRafId) cancelAnimationFrame(demoRafId)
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
  userInteractedSplit = true
  activeShowcase.value = key
  splitPos.value = 46
}

function runIntroSplitDemo() {
  const start = performance.now()
  const duration = 2200
  const tick = (now: number) => {
    if (userInteractedSplit) return
    const t = Math.min(1, (now - start) / duration)
    // 46% -> 66% -> 34% -> 48% 轻柔引导一次
    const wave = Math.sin(t * Math.PI * 2) * (1 - t * 0.4) * 18
    splitPos.value = Math.round(48 + wave)
    if (t < 1) {
      demoRafId = requestAnimationFrame(tick)
    } else {
      splitPos.value = 48
    }
  }
  demoRafId = requestAnimationFrame(tick)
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

const supportedPlatforms = [
  { key: 'taobao', name: '淘宝 / 天猫', region: '国内综合电商', color: 'linear-gradient(135deg, #FF5000, #FF8000)' },
  { key: 'douyin', name: '抖音电商', region: '兴趣内容带货', color: 'linear-gradient(135deg, #111827, #27272A)' },
  { key: 'pdd', name: '拼多多', region: '高性价比爆款', color: 'linear-gradient(135deg, #E02E24, #F43F5E)' },
  { key: 'jd', name: '京东', region: '品质品牌自营', color: 'linear-gradient(135deg, #DC2626, #B91C1C)' },
  { key: 'tiktok', name: 'TikTok Shop', region: '全球短视频出海', color: 'linear-gradient(135deg, #0F172A, #1E293B)' },
  { key: 'shopee', name: 'Shopee', region: '东南亚及拉美', color: 'linear-gradient(135deg, #EE4D2D, #FB923C)' },
  { key: 'lazada', name: 'Lazada', region: '东南亚品牌出海', color: 'linear-gradient(135deg, #1D4ED8, #6D28D9)' },
]
const capabilityPills = [
  { icon: Grid, label: '中 / 英 / 印尼 / 泰 / 越 / 马来语本地化' },
  { icon: MagicStick, label: '1K / 2K / 4K 超清商业棚拍出图' },
  { icon: Brush, label: 'Canvas 局部重绘黑白蒙版' },
  { icon: EditPen, label: '详情页矢量文字图层零乱码' },
  { icon: PriceTag, label: 'SKU Excel 批量导入与 ZIP 打包' },
  { icon: Lock, label: '多租户私有素材强隔离' },
  { icon: Refresh, label: '生成失败 100% 自动退积分' },
  { icon: Tickets, label: '企业增值税电子专票 / 普票' },
]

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

const compactFeatures = [
  {
    icon: Grid,
    iconBg: 'bg-gradient-to-br from-[#0EA5E9] to-[#2563EB]',
    title: '多平台跨境套图',
    tag: '出海利器',
    desc: '一键切换中/英/印尼/泰/越/马来语卖点与本土化场景分镜。',
    points: ['智能配置 + 自定义排序', '单张重绘不浪费整套积分'],
  },
  {
    icon: Cpu,
    iconBg: 'bg-gradient-to-br from-[#8B5CF6] to-[#6D28D9]',
    title: 'AI Agent & 爆款复刻',
    tag: '智能编排',
    desc: '自然语言描述需求自动拆解任务参数，支持合规原创风格重绘。',
    points: ['8 大电商提示词优化技能', '内容安全审核零违规'],
  },
  {
    icon: Lock,
    iconBg: 'bg-gradient-to-br from-[#334155] to-[#0F172A]',
    title: '私有素材强隔离',
    tag: '商业安全',
    desc: '未发布新品原图默认私有存储，短时一次性下载凭证防泄密。',
    points: ['多租户数据完全隔离', '团队成员与设备会话管理'],
  },
  {
    icon: Tickets,
    iconBg: 'bg-gradient-to-br from-[#F59E0B] to-[#EA580C]',
    title: '透明账本与专票',
    tag: '财务合规',
    desc: '提交冻结、按成功结算、失败自动退积分，支持支付宝/微信/专票。',
    points: ['不可篡改积分对账流水', '已付订单在线申请电子发票'],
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

const faqCategories = [
  { key: 'all' as const, label: '全部问题 (6)' },
  { key: 'billing' as const, label: '计费与开票' },
  { key: 'visual' as const, label: '出图与安全' },
]

const faqs = [
  {
    cat: 'billing' as const,
    tag: '计费保障',
    q: '生成的商品图片如果失败了，会扣除我的积分吗？',
    a: '不会。平台采用「提交冻结、按实际成功结算」的严格事务账本机制。若整单失败或批量任务中部分子任务失败，未成功部分对应的冻结积分将自动全额退还至您的可用余额，所有流水均可在【套餐与积分】中追溯。',
  },
  {
    cat: 'visual' as const,
    tag: '排版画质',
    q: 'AI 生成中文详情图经常出现乱码，TIDE 是如何解决的？',
    a: 'TIDE 内置了「详情长图在线文字图层编辑器」。推荐让 AI 生成干净无字的高级视觉底图，再在编辑器中用矢量图层自由拖拽添加中文主标题、卖点标签与价格贴纸，导出无损高清 PNG，100% 杜绝文字乱码。',
  },
  {
    cat: 'visual' as const,
    tag: '数据隐私',
    q: '我们上传的商品未发布新品原图，会泄露给其他商家吗？',
    a: '绝对不会。平台底层强制执行多租户数据隔离，您上传的所有商品素材默认私有存储，下载与预览均需校验租户归属与短时一次性授权凭证，不同商家之间完全不可见。',
  },
  {
    cat: 'billing' as const,
    tag: '企业开票',
    q: '企业采购套餐或充值积分后，可以开具发票吗？',
    a: '支持。在【套餐与积分 → 充值与套餐订单】中，所有已支付订单均可在线提交电子发票申请，支持增值税电子普通发票与增值税专用发票，平台财务审核后将通过站内信与收票邮箱同步交付。',
  },
  {
    cat: 'visual' as const,
    tag: '跨境适配',
    q: '支持哪些跨境电商平台与多语言卖点文案？',
    a: '全面适配淘宝、天猫、拼多多、京东、抖音、TikTok Shop、Shopee、Lazada 等平台比例与视觉规范，内置中文、英文、印尼语、泰语、越南语、马来语等多语言卖点与套图方案生成。',
  },
  {
    cat: 'billing' as const,
    tag: '团队协作',
    q: '支持公司多个美工和运营人员同时登录协作吗？',
    a: '支持。专业版与企业版支持多席位团队成员管理、精细化 RBAC 角色授权与在线设备会话管理，共享租户积分池与私有素材资产库，管理员可随时查看操作审计日志。',
  },
]

const filteredFaqs = computed(() =>
  activeFaqCat.value === 'all' ? faqs : faqs.filter((f) => f.cat === activeFaqCat.value)
)

function selectFaqCat(cat: 'all' | 'billing' | 'visual') {
  activeFaqCat.value = cat
  const first = cat === 'all' ? faqs[0] : faqs.find((f) => f.cat === cat)
  openFaqKey.value = first ? first.q : ''
}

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

let revealObserver: IntersectionObserver | null = null

function onWindowScroll() {
  const scrollTop = window.scrollY
  const docHeight = document.documentElement.scrollHeight - window.innerHeight
  scrollProgress.value = docHeight > 0 ? Math.min(100, Math.round((scrollTop / docHeight) * 100)) : 0
  showStickyBar.value = scrollTop > 520

  for (let i = navItems.length - 1; i >= 0; i--) {
    const el = document.getElementById(navItems[i].id)
    if (el && el.getBoundingClientRect().top <= 140) {
      activeSection.value = navItems[i].id
      break
    }
  }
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
  setTimeout(runIntroSplitDemo, 650)

  if (typeof IntersectionObserver !== 'undefined') {
    revealObserver = new IntersectionObserver(
      (entries) => {
        entries.forEach((entry) => {
          if (entry.isIntersecting) {
            entry.target.classList.add('is-visible')
            revealObserver?.unobserve(entry.target)
          }
        })
      },
      { threshold: 0.08 }
    )
    document.querySelectorAll('.reveal-block').forEach((el) => revealObserver?.observe(el))
  } else {
    document.querySelectorAll('.reveal-block').forEach((el) => el.classList.add('is-visible'))
  }
})

onBeforeUnmount(() => {
  window.removeEventListener('scroll', onWindowScroll)
  if (demoRafId) cancelAnimationFrame(demoRafId)
  revealObserver?.disconnect()
})
</script>

<style scoped>
.welcome-root {
  scroll-behavior: smooth;
}

.hero-dot-grid {
  background-image: radial-gradient(rgba(64, 92, 255, 0.12) 1px, transparent 1px);
  background-size: 26px 26px;
}

@keyframes auroraBreath {
  0%, 100% { transform: translate(-50%, 0) scale(1); opacity: 0.85; }
  50% { transform: translate(-48%, 12px) scale(1.06); opacity: 1; }
}
.aurora-orb {
  animation: auroraBreath 9s ease-in-out infinite;
}
.aurora-orb-delayed {
  animation: auroraBreath 11s ease-in-out 2s infinite;
}

@keyframes floatGentle {
  0%, 100% { transform: translateY(0px); }
  50% { transform: translateY(-7px); }
}
.float-slow {
  animation: floatGentle 4.8s ease-in-out infinite;
}
.float-delayed {
  animation: floatGentle 5.4s ease-in-out 1.2s infinite;
}

@keyframes marqueeLeft {
  0% { transform: translateX(0); }
  100% { transform: translateX(-50%); }
}
@keyframes marqueeRight {
  0% { transform: translateX(-50%); }
  100% { transform: translateX(0); }
}
.marquee-mask {
  mask-image: linear-gradient(to right, transparent, black 10%, black 90%, transparent);
  -webkit-mask-image: linear-gradient(to right, transparent, black 10%, black 90%, transparent);
}
.marquee-track {
  animation: marqueeLeft 28s linear infinite;
}
.marquee-track:hover,
.marquee-track-reverse:hover {
  animation-play-state: paused;
}
.marquee-track-reverse {
  animation: marqueeRight 36s linear infinite;
}

.bento-card {
  transition: transform 0.35s cubic-bezier(0.16, 1, 0.3, 1), box-shadow 0.35s cubic-bezier(0.16, 1, 0.3, 1), border-color 0.3s ease;
}
.bento-card:hover {
  transform: translateY(-4px);
  border-color: rgba(64, 92, 255, 0.38);
  box-shadow: 0 20px 44px -16px rgba(64, 92, 255, 0.16);
}

.btn-shimmer {
  position: relative;
  overflow: hidden;
}
.btn-shimmer::after {
  content: '';
  position: absolute;
  inset: 0;
  transform: translateX(-120%) skewX(-20deg);
  background: linear-gradient(90deg, transparent, rgba(255, 255, 255, 0.28), transparent);
  transition: transform 0.65s ease;
}
.btn-shimmer:hover::after {
  transform: translateX(130%) skewX(-20deg);
}

.reveal-block {
  opacity: 0;
  transform: translateY(24px);
  transition: opacity 0.65s cubic-bezier(0.16, 1, 0.3, 1), transform 0.65s cubic-bezier(0.16, 1, 0.3, 1);
}
.reveal-block.is-visible {
  opacity: 1;
  transform: translateY(0);
}
</style>

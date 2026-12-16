<template>
  <div class="min-h-screen bg-[#f8fafc] text-[#192638]">
    <header class="mx-auto flex max-w-6xl flex-wrap items-center justify-between gap-4 px-5 py-6">
      <router-link to="/welcome" class="flex items-center gap-2 font-bold text-xl text-[#1745b5]">
        <span class="rounded-xl bg-[#1745b5] px-3 py-1.5 text-white">T</span> TIDE 潮汐 AI
      </router-link>
      <nav class="flex items-center gap-4 text-sm">
        <a href="#workflow">产品能力</a><a href="#plans">会员套餐</a>
        <router-link class="rounded-lg bg-[#1745b5] px-4 py-2 text-white" to="/login">登录 / 注册</router-link>
      </nav>
    </header>
    <main class="mx-auto max-w-6xl px-5">
      <section class="grid items-center gap-10 py-16 md:grid-cols-2">
        <div>
          <p class="mb-4 text-sm font-medium text-[#1745b5]">AI 电商商品视觉工作台</p>
          <h1 class="text-4xl font-bold leading-tight md:text-5xl">从一张商品图<br>到完整商品视觉素材</h1>
          <p class="mt-5 max-w-xl text-lg leading-relaxed text-slate-600">建立可复用的商品与品牌档案，统一规划主图、套图和 SKU 素材。按生产批次确认积分，逐图验收后交付。</p>
          <div class="mt-8 flex flex-wrap gap-3">
            <router-link to="/login" class="rounded-xl bg-[#1745b5] px-6 py-3 font-semibold text-white">进入工作台</router-link>
            <a href="#plans" class="rounded-xl border border-slate-300 bg-white px-6 py-3 font-semibold">查看会员套餐</a>
          </div>
          <p class="mt-5 text-sm text-slate-500">真实模型可用性、生成费用及支付渠道以工作台实时配置为准。</p>
        </div>
        <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
          <p class="mb-4 text-sm font-semibold">商品素材生产流程</p>
          <div v-for="(step, i) in steps" :key="step.title" class="mb-3 flex items-center gap-4 rounded-xl border border-slate-100 bg-slate-50 p-4">
            <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-blue-100 font-bold text-[#1745b5]">{{ i + 1 }}</span>
            <div><p class="font-semibold">{{ step.title }}</p><p class="mt-1 text-sm text-slate-500">{{ step.detail }}</p></div>
          </div>
        </div>
      </section>
      <section id="workflow" class="border-t border-slate-200 py-12">
        <h2 class="text-3xl font-bold">一站式商品素材生产</h2>
        <div class="mt-7 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
          <article v-for="feature in features" :key="feature.title" class="rounded-2xl border border-slate-200 bg-white p-5">
            <h3 class="font-bold">{{ feature.title }}</h3><p class="mt-2 text-sm leading-relaxed text-slate-600">{{ feature.detail }}</p>
          </article>
        </div>
      </section>
      <section id="plans" class="border-t border-slate-200 py-12">
        <div class="flex flex-wrap items-center justify-between gap-3"><h2 class="text-3xl font-bold">会员套餐</h2>
          <button class="rounded-lg border bg-white px-4 py-2 text-sm" @click="loadPlans">刷新价格</button>
        </div>
        <p class="mt-3 text-sm text-slate-500">以下价格来自实时套餐接口。图片和视频按模型及分辨率计费，不承诺不限量生成。</p>
        <p v-if="loading" class="py-8 text-slate-500">正在读取套餐…</p>
        <p v-else-if="error" class="py-8 text-amber-700">套餐暂不可读取，请稍后刷新或进入工作台查看。</p>
        <div v-else class="mt-7 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
          <article v-for="plan in plans" :key="plan.id" class="flex flex-col rounded-2xl border border-slate-200 bg-white p-5">
            <h3 class="text-lg font-bold">{{plan.name}}</h3>
            <p class="mt-4 text-3xl font-bold text-[#1745b5]">¥{{ Number(plan.price_monthly).toFixed(0) }}<span class="text-sm font-normal text-slate-500"> / 月</span></p>
            <p class="mt-2 text-sm text-slate-600">{{ plan.monthly_credits }} 积分额度 · {{plan.max_team_members}} 个团队席位</p>
            <p class="mt-2 grow text-sm leading-relaxed text-slate-600">{{ plan.description }}</p>
            <router-link to="/login" class="mt-5 rounded-lg border border-blue-200 px-4 py-2 text-center font-medium text-[#1745b5]">查看详情</router-link>
          </article>
        </div>
      </section>
    </main>
    <footer class="mt-8 border-t border-slate-200 px-5 py-8 text-center text-sm text-slate-500">© TIDE 潮汐 AI · 电商内容工作台</footer>
  </div>
</template>

<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { billingApi } from '@/api'

const steps = [
  {title: '建立商品档案', detail: '真实参考图、商品事实与品牌规范'},
  {title: '规划视觉生产', detail: '单商品套图或多商品批次'},
  {title: '确认整批积分', detail: '方案版本确认、异步生产与独立结算'},
  {title: '审核与交付', detail: '技术质检、人工验收与正式交付包'},
]
const features = [
  {title: '商品与品牌规范库', detail: '复用已核实的商品资料和品牌视觉规则。'},
  {title: '专业视觉生产', detail: '规划不同场景、材质细节和卖点视觉分镜。'},
  {title: '多商品批次生产', detail: '整批确认报价，按 SKU 追踪独立任务和积分。'},
  {title: '质检与交付', detail: '审查技术规格与商品事实，按商品下载通过审核的成果。'},
]
const plans = ref<any[]>([])
const loading = ref(false)
const error = ref(false)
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
onMounted(loadPlans)
</script>

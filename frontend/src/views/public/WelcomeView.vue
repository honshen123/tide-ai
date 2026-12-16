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
          <p class="mt-5 max-w-xl text-lg leading-relaxed text-slate-600">统一管理商品参考图，规划主图、套图、详情图和 SKU 素材。按任务查看进度、积分预估与交付结果。</p>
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
  {title: '上传商品参考素材', detail: '商品图、品牌要求与卖点'},
  {title: '选择生成任务', detail: '套图、详情图或批量 SKU'},
  {title: '确认积分和提交', detail: '服务端估价与异步生成'},
  {title: '审核与下载', detail: '查看结果、重试失败项并整理资产'},
]
const features = [
  {title: '商品套图', detail: '规划不同场景与卖点的商品视觉分镜。'},
  {title: '详情长图', detail: '按商品信息组织详情模块，支持切片下载。'},
  {title: 'SKU 批量图', detail: '导入规格清单，按任务处理并整理结果。'},
  {title: '素材与任务管理', detail: '统一收纳资产、查看进度、记录积分流水。'},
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

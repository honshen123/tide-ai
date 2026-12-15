<template>
  <div class="min-h-screen flex bg-[#F5F6F9]">
    <!-- 左侧品牌视觉展示 -->
    <div class="hidden lg:flex lg:w-[46%] bg-gradient-to-br from-[#2B44E7] via-[#405CFF] to-[#6880FF] text-white p-12 flex-col justify-between">
      <div class="flex items-center gap-3">
        <div class="w-10 h-10 rounded-xl bg-white/20 backdrop-blur flex items-center justify-center font-bold text-xl">T</div>
        <div>
          <div class="text-xl font-bold tracking-wide">TIDE 潮汐 AI</div>
          <div class="text-xs text-white/80">商业级 AI 电商内容生产 SaaS 平台</div>
        </div>
      </div>

      <div class="space-y-6 max-w-lg">
        <h1 class="text-4xl font-bold leading-snug">
          开启你的 AI 带货模式<br />一站式商品视觉内容工作台
        </h1>
        <p class="text-white/85 text-sm leading-relaxed">
          面向淘宝、天猫、拼多多、抖音、TikTok Shop、Shopee、Lazada 商家。上传商品图与卖点，即可自动生成高转化主图、商品套图、详情长图、SKU 批量图、爆款复刻与带货视频。
        </p>
        <div class="grid grid-cols-2 gap-3 pt-2">
          <div class="bg-white/10 backdrop-blur rounded-xl p-3.5 border border-white/15">
            <div class="font-semibold text-sm">AI Agent 智能编排</div>
            <div class="text-xs text-white/75 mt-1">自然语言自动识别平台、市场、风格与分镜套图</div>
          </div>
          <div class="bg-white/10 backdrop-blur rounded-xl p-3.5 border border-white/15">
            <div class="font-semibold text-sm">多租户事务积分引擎</div>
            <div class="text-xs text-white/75 mt-1">预估冻结、失败自动退款、完整不可篡改流水</div>
          </div>
        </div>
      </div>

      <div class="text-xs text-white/65">© 2026 TIDE AI E-Commerce Content Workbench</div>
    </div>

    <!-- 右侧登录/注册表单 -->
    <div class="flex-1 flex items-center justify-center p-6">
      <div class="w-full max-w-[440px] bg-white rounded-2xl border border-[#E8EAF0] shadow-sm p-8">
        <div class="flex items-center justify-between mb-6">
          <div>
            <h2 class="text-2xl font-bold text-[#20232B]">{{ mode === 'login' ? '欢迎回来' : '注册商家工作空间' }}</h2>
            <p class="text-xs text-[#9096A5] mt-1">
              {{ mode === 'login' ? '登录 TIDE 潮汐 AI 电商内容工作台' : '注册即赠 200 体验积分，立即开始 AI 商品视觉创作' }}
            </p>
          </div>
        </div>

        <el-tabs v-model="mode" stretch class="mb-4">
          <el-tab-pane label="账号登录" name="login" />
          <el-tab-pane label="商家注册" name="register" />
        </el-tabs>

        <el-form v-if="mode === 'login'" ref="loginRef" :model="loginForm" :rules="loginRules" label-position="top" @submit.prevent="submitLogin">
          <el-form-item label="用户名或邮箱" prop="username">
            <el-input v-model="loginForm.username" size="large" placeholder="请输入用户名或邮箱" />
          </el-form-item>
          <el-form-item label="登录密码" prop="password">
            <el-input v-model="loginForm.password" size="large" type="password" show-password placeholder="请输入密码" @keyup.enter="submitLogin" />
          </el-form-item>
          <el-button type="primary" size="large" class="w-full !rounded-xl !h-11 font-semibold" :loading="submitting" @click="submitLogin">
            立即登录工作台
          </el-button>

          <div class="mt-5 p-3.5 rounded-xl bg-[#F5F6F9] border border-[#E8EAF0] text-xs space-y-2">
            <div class="font-medium text-[#20232B]">演示与验收账号（点击快速填充）：</div>
            <div class="flex flex-wrap gap-2">
              <el-button size="small" plain @click="fillDemo('merchant', 'Merchant@123456')">商家体验号 (merchant)</el-button>
              <el-button size="small" type="primary" plain @click="fillDemo('admin', 'Admin@123456')">平台管理员 (admin)</el-button>
            </div>
          </div>
        </el-form>

        <el-form v-else ref="regRef" :model="regForm" :rules="regRules" label-position="top" @submit.prevent="submitRegister">
          <el-alert v-if="regForm.invite_code" type="success" show-icon :closable="false" class="!mb-3" :title="`您正通过团队邀请码 (${regForm.invite_code}) 加入商家空间`" />
          <el-form-item v-if="!regForm.invite_code" label="店铺/企业名称" prop="company_name">
            <el-input v-model="regForm.company_name" size="large" placeholder="例如：星海女装跨境旗舰店" />
          </el-form-item>
          <el-form-item label="登录用户名" prop="username">
            <el-input v-model="regForm.username" size="large" placeholder="3-32位字母/数字/下划线" />
          </el-form-item>
          <el-form-item label="企业邮箱" prop="email">
            <el-input v-model="regForm.email" size="large" placeholder="name@company.com" />
          </el-form-item>
          <el-form-item label="设置密码（至少 8 位）" prop="password">
            <el-input v-model="regForm.password" size="large" type="password" show-password placeholder="请输入至少 8 位密码" />
          </el-form-item>
          <el-button type="primary" size="large" class="w-full !rounded-xl !h-11 font-semibold" :loading="submitting" @click="submitRegister">
            创建商家工作空间（赠 200 积分）
          </el-button>
        </el-form>
      </div>
    </div>
  </div>
</template>

<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ElMessage, type FormInstance } from 'element-plus'
import { authApi } from '@/api'
import { useAuthStore } from '@/stores/auth'

const route = useRoute()
const router = useRouter()
const authStore = useAuthStore()

const mode = ref<'login' | 'register'>('login')
const submitting = ref(false)
const loginRef = ref<FormInstance>()
const regRef = ref<FormInstance>()

const loginForm = reactive({ username: '', password: '' })
const regForm = reactive({ company_name: '', username: '', email: '', password: '', invite_code: '' })

onMounted(() => {
  const qInv = route?.query?.invite
  const inv = typeof qInv === 'string' ? qInv.trim() : ''
  if (inv) {
    regForm.invite_code = inv
    mode.value = 'register'
  }
})

const loginRules = {
  username: [{ required: true, message: '请输入用户名或邮箱', trigger: 'blur' }],
  password: [{ required: true, message: '请输入密码', trigger: 'blur' }],
}
const regRules = {
  company_name: [{ required: true, message: '请输入店铺或企业名称', trigger: 'blur' }],
  username: [{ required: true, min: 3, message: '用户名至少 3 位', trigger: 'blur' }],
  email: [{ required: true, type: 'email', message: '请输入有效邮箱', trigger: 'blur' }],
  password: [{ required: true, min: 8, message: '密码至少 8 位', trigger: 'blur' }],
}

function fillDemo(username: string, password: string) {
  loginForm.username = username
  loginForm.password = password
}

async function submitLogin() {
  if (!loginRef.value) return
  await loginRef.value.validate()
  submitting.value = true
  try {
    const res = await authApi.login(loginForm)
    authStore.setAuth(res.access_token, res.profile)
    ElMessage.success('登录成功')
    router.push('/home')
  } finally {
    submitting.value = false
  }
}

async function submitRegister() {
  if (!regRef.value) return
  await regRef.value.validate()
  submitting.value = true
  try {
    const res = await authApi.register(regForm)
    authStore.setAuth(res.access_token, res.profile)
    ElMessage.success('商家空间注册成功，已赠送 200 体验积分！')
    router.push('/home')
  } finally {
    submitting.value = false
  }
}
</script>

<template>
  <div class="min-h-screen flex bg-[#F5F6F9]">
    <!-- 左侧品牌视觉展示 -->
    <div class="hidden lg:flex lg:w-[46%] bg-gradient-to-br from-[#2B44E7] via-[#405CFF] to-[#6880FF] text-white p-12 flex-col justify-between">
      <div class="flex items-center gap-3">
        <img
          v-if="siteStore.hasCustomLogo"
          :src="siteStore.siteLogo"
          :alt="siteStore.siteName"
          class="h-10 max-w-[180px] object-contain rounded-lg bg-white/95 px-2.5 py-1"
          @error="siteStore.logoFailed = true"
        />
        <template v-else>
          <div class="w-10 h-10 rounded-xl bg-white/20 backdrop-blur flex items-center justify-center font-bold text-xl">T</div>
          <div>
            <div class="text-xl font-bold tracking-wide">{{ siteStore.shortBrandName }}</div>
            <div class="text-xs text-white/80">商业级 AI 电商内容生产 SaaS 平台</div>
          </div>
        </template>
      </div>

      <div class="space-y-6 max-w-lg">
        <h1 class="text-4xl font-bold leading-snug">
          {{ siteStore.siteSlogan }}<br />一站式商品视觉内容工作台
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

    <!-- 右侧登录/注册/找回密码表单 -->
    <div class="flex-1 flex items-center justify-center p-6">
      <div class="w-full max-w-[450px] bg-white rounded-2xl border border-[#E8EAF0] shadow-sm p-8">
        <div class="flex items-center justify-between mb-6">
          <div>
            <h2 class="text-2xl font-bold text-[#20232B]">
              {{ mode === 'login' ? '欢迎回来' : mode === 'register' ? '注册商家工作空间' : '找回登录密码' }}
            </h2>
            <p class="text-xs text-[#9096A5] mt-1">
              {{
                mode === 'login'
                  ? '登录 TIDE 潮汐 AI 电商内容工作台'
                  : mode === 'register'
                    ? '验证邮箱并同意协议，立即开通 AI 商品视觉工作台'
                    : '通过注册邮箱获取 6 位验证码，重置后旧设备将自动下线'
              }}
            </p>
          </div>
        </div>

        <el-tabs v-if="mode !== 'reset'" v-model="mode" stretch class="mb-4">
          <el-tab-pane label="账号登录" name="login" />
          <el-tab-pane label="商家注册" name="register" />
        </el-tabs>

        <!-- 登录表单 -->
        <el-form v-if="mode === 'login'" ref="loginRef" :model="loginForm" :rules="loginRules" label-position="top" @submit.prevent="submitLogin">
          <el-alert
            v-if="loginError"
            type="error"
            show-icon
            closable
            class="!mb-4"
            :title="loginError"
            @close="loginError = ''"
          />
          <el-form-item label="用户名或邮箱" prop="username">
            <el-input v-model="loginForm.username" size="large" placeholder="请输入用户名或邮箱" @input="loginError = ''" />
          </el-form-item>
          <el-form-item label="登录密码" prop="password">
            <el-input v-model="loginForm.password" size="large" type="password" show-password placeholder="请输入密码" @input="loginError = ''" @keyup.enter="submitLogin" />
          </el-form-item>
          <div class="flex items-center justify-between mb-4 text-xs">
            <span class="text-[#9096A5]">登录即表示遵守平台安全与合规规范</span>
            <el-button link type="primary" size="small" @click="mode = 'reset'">忘记密码？</el-button>
          </div>
          <el-button type="primary" size="large" class="w-full !rounded-xl !h-11 font-semibold" :loading="submitting" @click="submitLogin">
            立即登录工作台
          </el-button>
          <router-link to="/welcome" class="mt-4 block text-center text-sm text-[#405CFF]">了解产品与套餐</router-link>
        </el-form>

        <!-- 商家注册表单（邮箱验证码 + 服务协议勾选） -->
        <el-form v-else-if="mode === 'register'" ref="regRef" :model="regForm" :rules="regRules" label-position="top" @submit.prevent="submitRegister">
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
          <el-form-item label="邮箱验证码" prop="verify_code">
            <div class="flex gap-2 w-full">
              <el-input v-model="regForm.verify_code" size="large" maxlength="6" placeholder="6 位数字验证码" />
              <el-button
                size="large"
                class="shrink-0 !rounded-lg"
                :loading="sendingCode"
                :disabled="regCooldown > 0"
                @click="sendVerifyCode('register')"
              >
                {{ regCooldown > 0 ? `${regCooldown}s 后重发` : '获取验证码' }}
              </el-button>
            </div>
          </el-form-item>
          <el-alert v-if="devPreviewCode && mode === 'register'" type="info" show-icon :closable="false" class="!mb-3" :title="`开发模式预览验证码：${devPreviewCode}（生产环境将通过 SMTP 邮件发送）`" />
          <el-form-item label="设置密码（至少 8 位）" prop="password">
            <el-input v-model="regForm.password" size="large" type="password" show-password placeholder="请输入至少 8 位密码" />
          </el-form-item>
          <el-form-item prop="agree_terms" class="!mb-4">
            <el-checkbox v-model="regForm.agree_terms">
              <span class="text-xs text-[#666E80]">
                我已阅读并同意
                <a href="javascript:void(0)" class="text-[#405CFF] hover:underline" @click.stop="openLegal('terms')">《用户服务协议》</a>
                与
                <a href="javascript:void(0)" class="text-[#405CFF] hover:underline" @click.stop="openLegal('privacy')">《隐私保护政策》</a>
              </span>
            </el-checkbox>
          </el-form-item>
          <el-button type="primary" size="large" class="w-full !rounded-xl !h-11 font-semibold" :loading="submitting" @click="submitRegister">
            创建商家工作空间（赠 200 积分）
          </el-button>
        </el-form>

        <!-- 忘记密码重置表单 -->
        <el-form v-else ref="resetRef" :model="resetForm" :rules="resetRules" label-position="top" @submit.prevent="submitResetPassword">
          <el-form-item label="注册邮箱" prop="email">
            <el-input v-model="resetForm.email" size="large" placeholder="请输入注册时使用的邮箱" />
          </el-form-item>
          <el-form-item label="邮箱验证码" prop="verify_code">
            <div class="flex gap-2 w-full">
              <el-input v-model="resetForm.verify_code" size="large" maxlength="6" placeholder="6 位数字验证码" />
              <el-button
                size="large"
                class="shrink-0 !rounded-lg"
                :loading="sendingCode"
                :disabled="resetCooldown > 0"
                @click="sendVerifyCode('reset_password')"
              >
                {{ resetCooldown > 0 ? `${resetCooldown}s 后重发` : '发送验证码' }}
              </el-button>
            </div>
          </el-form-item>
          <el-alert v-if="devPreviewCode && mode === 'reset'" type="info" show-icon :closable="false" class="!mb-3" :title="`开发模式预览验证码：${devPreviewCode}（生产环境将通过 SMTP 邮件发送）`" />
          <el-form-item label="新登录密码（至少 8 位）" prop="new_password">
            <el-input v-model="resetForm.new_password" size="large" type="password" show-password placeholder="请输入新密码" />
          </el-form-item>
          <el-button type="primary" size="large" class="w-full !rounded-xl !h-11 font-semibold" :loading="submitting" @click="submitResetPassword">
            确认重置密码
          </el-button>
          <el-button link class="w-full !mt-3 text-[#666E80]" @click="mode = 'login'">返回账号登录</el-button>
        </el-form>
      </div>
    </div>

    <!-- 用户服务协议 / 隐私政策弹窗 -->
    <el-dialog v-model="legalDialogVisible" :title="activeLegalTitle" width="600px">
      <div class="text-xs text-[#9096A5] mb-3" v-if="legalDocs?.version">
        版本号：v{{ legalDocs.version }} · 更新日期：{{ legalDocs.updated_at }}
      </div>
      <div class="whitespace-pre-line text-sm leading-7 text-[#2C313D] max-h-[420px] overflow-y-auto pr-2">
        {{ activeLegalContent }}
      </div>
      <template #footer>
        <el-button type="primary" @click="legalDialogVisible = false">我已知晓</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ElMessage, ElNotification, type FormInstance } from 'element-plus'
import { authApi } from '@/api'
import { useAuthStore } from '@/stores/auth'
import { useSiteStore } from '@/stores/site'

const route = useRoute()
const router = useRouter()
const authStore = useAuthStore()
const siteStore = useSiteStore()

const mode = ref<'login' | 'register' | 'reset'>('login')
const submitting = ref(false)
const loginError = ref('')
const sendingCode = ref(false)
const devPreviewCode = ref('')
const regCooldown = ref(0)
const resetCooldown = ref(0)
let timer: ReturnType<typeof setInterval> | null = null

const loginRef = ref<FormInstance>()
const regRef = ref<FormInstance>()
const resetRef = ref<FormInstance>()

const loginForm = reactive({ username: '', password: '' })
const regForm = reactive({
  company_name: '',
  username: '',
  email: '',
  verify_code: '',
  password: '',
  invite_code: '',
  agree_terms: false,
})
const resetForm = reactive({
  email: '',
  verify_code: '',
  new_password: '',
})

const legalDialogVisible = ref(false)
const legalTab = ref<'terms' | 'privacy'>('terms')
const legalDocs = ref<any>(null)

const activeLegalTitle = computed(() =>
  legalTab.value === 'terms'
    ? legalDocs.value?.terms?.title || '用户服务协议'
    : legalDocs.value?.privacy?.title || '隐私保护政策'
)
const activeLegalContent = computed(() =>
  legalTab.value === 'terms'
    ? legalDocs.value?.terms?.content || '正在加载协议内容...'
    : legalDocs.value?.privacy?.content || '正在加载隐私政策内容...'
)

onMounted(() => {
  siteStore.load()
  const qInv = route?.query?.invite
  const inv = typeof qInv === 'string' ? qInv.trim() : ''
  if (inv) {
    regForm.invite_code = inv
    mode.value = 'register'
  }
  timer = setInterval(() => {
    if (regCooldown.value > 0) regCooldown.value -= 1
    if (resetCooldown.value > 0) resetCooldown.value -= 1
  }, 1000)
})

onBeforeUnmount(() => {
  if (timer) clearInterval(timer)
})

const loginRules = {
  username: [{ required: true, message: '请输入用户名或邮箱', trigger: 'blur' }],
  password: [{ required: true, message: '请输入密码', trigger: 'blur' }],
}
const regRules = {
  company_name: [{ required: true, message: '请输入店铺或企业名称', trigger: 'blur' }],
  username: [{ required: true, min: 3, message: '用户名至少 3 位', trigger: 'blur' }],
  email: [{ required: true, type: 'email', message: '请输入有效邮箱', trigger: 'blur' }],
  verify_code: [{ required: true, pattern: /^\d{6}$/, message: '请输入 6 位数字验证码', trigger: 'blur' }],
  password: [{ required: true, min: 8, message: '密码至少 8 位', trigger: 'blur' }],
  agree_terms: [
    {
      validator: (_rule: any, value: boolean, cb: (err?: Error) => void) => {
        if (!value) cb(new Error('请先阅读并勾选同意《用户服务协议》与《隐私保护政策》'))
        else cb()
      },
      trigger: 'change',
    },
  ],
}
const resetRules = {
  email: [{ required: true, type: 'email', message: '请输入有效的注册邮箱', trigger: 'blur' }],
  verify_code: [{ required: true, pattern: /^\d{6}$/, message: '请输入 6 位数字验证码', trigger: 'blur' }],
  new_password: [{ required: true, min: 8, message: '新密码至少 8 位', trigger: 'blur' }],
}

async function openLegal(type: 'terms' | 'privacy') {
  legalTab.value = type
  legalDialogVisible.value = true
  if (!legalDocs.value) {
    try {
      legalDocs.value = await authApi.legalDocuments()
    } catch {
      ElMessage.error('加载协议内容失败，请稍后重试')
    }
  }
}

async function sendVerifyCode(purpose: 'register' | 'reset_password') {
  const email = (purpose === 'register' ? regForm.email : resetForm.email).trim()
  if (!email || !email.includes('@')) {
    ElMessage.warning('请先填写有效的电子邮箱')
    return
  }
  sendingCode.value = true
  try {
    const res = await authApi.sendCode({ email, purpose })
    devPreviewCode.value = res.dev_preview_code || ''
    if (purpose === 'register') regCooldown.value = res.cooldown_seconds || 60
    else resetCooldown.value = res.cooldown_seconds || 60
    ElMessage.success(res.dev_preview_code ? '验证码已生成（开发模式已显示预览码）' : '验证码已发送至您的邮箱，请注意查收')
  } finally {
    sendingCode.value = false
  }
}

async function submitLogin() {
  if (!loginRef.value) return
  await loginRef.value.validate()
  loginError.value = ''
  submitting.value = true
  try {
    const res = await authApi.login(loginForm)
    authStore.setAuth(res.access_token, res.profile)
    ElMessage.success('登录成功')
    if (res.recent_failed_logins?.count > 0) {
      ElNotification({
        title: '账号安全提醒',
        type: 'warning',
        duration: 8000,
        message: `检测到您上次登录后有 ${res.recent_failed_logins.count} 次登录失败记录（最近 IP：${res.recent_failed_logins.latest_ip}，时间：${res.recent_failed_logins.latest_at}），如非本人操作请前往【设备管理】检查并修改密码。`,
      })
    }
    const rawRedirect = typeof route.query.redirect === 'string' ? route.query.redirect : ''
    const safeRedirect = rawRedirect.startsWith('/') && !rawRedirect.startsWith('//') && !rawRedirect.startsWith('/login') ? rawRedirect : '/home'
    router.push(safeRedirect)
  } catch (err: any) {
    loginError.value = err?.response?.data?.message || err?.message || '登录失败，请检查账号或密码后重试'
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
    ElMessage.success('商家空间注册成功！')
    router.push('/home')
  } finally {
    submitting.value = false
  }
}

async function submitResetPassword() {
  if (!resetRef.value) return
  await resetRef.value.validate()
  submitting.value = true
  try {
    await authApi.resetPassword(resetForm)
    ElMessage.success('密码重置成功，请使用新密码登录')
    loginForm.username = resetForm.email
    loginForm.password = ''
    resetForm.verify_code = ''
    resetForm.new_password = ''
    devPreviewCode.value = ''
    mode.value = 'login'
  } finally {
    submitting.value = false
  }
}
</script>

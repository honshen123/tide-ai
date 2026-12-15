<template>
  <div class="space-y-5">
    <!-- 1. 团队账号管理（新增/编辑/角色分配/禁用/删除/配额） -->
    <div v-if="section === 'accounts'" class="tide-card p-5 space-y-4">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h2 class="text-base font-semibold">商家团队与账号管理</h2>
          <p class="text-xs text-[#9096A5]">
            当前租户：{{ authStore.tenant?.name }} · 成员配额 {{ members.length }} / {{ authStore.tenant?.max_members || 5 }}
          </p>
        </div>
        <el-button type="primary" size="small" @click="memberDialog = true">+ 新增团队成员</el-button>
      </div>

      <el-table :data="members" stripe size="small">
        <el-table-column prop="username" label="账号" width="140" />
        <el-table-column prop="nickname" label="昵称" width="140" />
        <el-table-column prop="email" label="邮箱" />
        <el-table-column label="角色" width="120">
          <template #default="{ row }">
            <el-tag size="small" :type="row.is_owner ? 'primary' : 'info'">{{ row.member_role }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="状态" width="85">
          <template #default="{ row }">
            <el-tag size="small" :type="row.status === 1 ? 'success' : 'danger'">{{ row.status === 1 ? '正常' : '禁用' }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column prop="last_login_at" label="最近登录" width="160" />
        <el-table-column label="操作" width="150">
          <template #default="{ row }">
            <template v-if="!row.is_owner">
              <el-button text size="small" type="warning" @click="toggleMemberStatus(row)">
                {{ row.status === 1 ? '禁用' : '启用' }}
              </el-button>
              <el-button text size="small" type="danger" @click="removeMember(row)">删除</el-button>
            </template>
            <span v-else class="text-xs text-[#9096A5]">租户主账号</span>
          </template>
        </el-table-column>
      </el-table>

      <el-dialog v-model="memberDialog" title="新增团队成员" width="440px">
        <el-form :model="memberForm" label-position="top">
          <el-form-item label="登录用户名"><el-input v-model="memberForm.username" placeholder="至少3位字母/数字" /></el-form-item>
          <el-form-item label="邮箱"><el-input v-model="memberForm.email" placeholder="member@company.com" /></el-form-item>
          <el-form-item label="昵称"><el-input v-model="memberForm.nickname" placeholder="成员显示名称" /></el-form-item>
          <el-form-item label="初始密码（首次登录强制修改）"><el-input v-model="memberForm.password" type="password" show-password /></el-form-item>
          <el-form-item label="团队角色">
            <el-select v-model="memberForm.member_role" class="w-full">
              <el-option label="管理员 (admin)" value="admin" />
              <el-option label="运营人员 (operator)" value="operator" />
              <el-option label="普通成员 (member)" value="member" />
            </el-select>
          </el-form-item>
        </el-form>
        <template #footer>
          <el-button @click="memberDialog = false">取消</el-button>
          <el-button type="primary" :loading="savingMember" @click="submitCreateMember">确认新增</el-button>
        </template>
      </el-dialog>
    </div>

    <!-- 2. 设备与在线会话管理（支持强制下线） -->
    <div v-else-if="section === 'devices'" class="space-y-5">
      <div class="tide-card p-5 space-y-3">
        <div class="flex items-center justify-between">
          <div>
            <h2 class="text-base font-semibold">在线设备会话</h2>
            <p class="text-xs text-[#9096A5]">可随时强制下线异常终端，撤销其访问令牌</p>
          </div>
          <el-button size="small" @click="loadData">刷新</el-button>
        </div>
        <el-table :data="sessions" stripe size="small">
          <el-table-column prop="device_info" label="设备终端" width="140" />
          <el-table-column prop="ip" label="登录 IP" width="130" />
          <el-table-column prop="created_at" label="登录时间" width="165" />
          <el-table-column prop="expires_at" label="会话过期" width="165" />
          <el-table-column label="操作" width="110">
            <template #default="{ row }">
              <el-button text type="danger" size="small" @click="kickSession(row.jti)">强制下线</el-button>
            </template>
          </el-table-column>
        </el-table>
      </div>

      <div class="tide-card p-5 space-y-3">
        <h3 class="text-sm font-semibold">历史登录与安全审计日志</h3>
        <el-table :data="devices" stripe size="small">
          <el-table-column prop="username" label="账号" width="130" />
          <el-table-column prop="device_info" label="设备终端" width="140" />
          <el-table-column prop="ip" label="登录 IP" width="130" />
          <el-table-column label="状态" width="90">
            <template #default="{ row }">
              <el-tag size="small" :type="row.login_status === 'success' ? 'success' : 'danger'">{{ row.login_status }}</el-tag>
            </template>
          </el-table-column>
          <el-table-column prop="message" label="说明" width="150" />
          <el-table-column prop="created_at" label="时间" width="165" />
        </el-table>
      </div>
    </div>

    <!-- 3. 爆款趋势（严格区分真实平台模板引用数据与 AI 趋势预测建议） -->
    <div v-else class="space-y-4">
      <div class="tide-card p-5 flex flex-wrap items-center justify-between gap-3">
        <div>
          <h2 class="text-base font-semibold">跨平台爆款视觉趋势分析</h2>
          <p class="text-xs text-[#9096A5] mt-0.5">真实平台模板引用数据与 AI 趋势预测分开展示，绝不混淆</p>
        </div>
        <div class="flex items-center gap-2">
          <el-select v-model="trendFilter.platform" placeholder="全部平台" clearable size="small" style="width: 135px">
            <el-option v-for="p in ['TikTok Shop', '天猫', '淘宝', '京东', '抖音', 'Shopee']" :key="p" :label="p" :value="p" />
          </el-select>
          <el-select v-model="trendFilter.style" placeholder="全部风格" clearable size="small" style="width: 130px">
            <el-option v-for="s in ['高级轻奢', '极简商务', 'ins风', '科技未来', '日系清新']" :key="s" :label="s" :value="s" />
          </el-select>
        </div>
      </div>

      <!-- 真实平台统计数据 -->
      <div class="space-y-2">
        <div class="flex items-center gap-2">
          <el-tag size="small" type="success">真实平台统计数据</el-tag>
          <span class="text-xs text-[#9096A5]">基于本平台真实模板库与商家调用计数</span>
        </div>
        <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
          <div v-for="tpl in filteredTrends" :key="tpl.id" class="tide-card p-4 flex flex-col justify-between">
            <div>
              <div class="flex items-center justify-between mb-2">
                <span class="font-semibold text-sm">{{ tpl.title }}</span>
                <el-tag size="small">{{ tpl.platform_tag || '全平台' }}</el-tag>
              </div>
              <p class="text-xs text-[#666E80] leading-relaxed">{{ tpl.description }}</p>
              <div class="text-xs text-[#9096A5] mt-2 bg-[#F8F9FC] p-2.5 rounded-lg line-clamp-3">{{ tpl.prompt_content }}</div>
            </div>
            <div class="flex items-center justify-between mt-3 pt-2 border-t border-[#F0F2F7] text-xs">
              <span class="text-[#9096A5]">真实引用 {{ tpl.usage_count }} 次</span>
              <el-button text type="primary" size="small" @click="router.push('/ai-image')">一键复刻 →</el-button>
            </div>
          </div>
        </div>
      </div>

      <!-- AI 趋势预测建议（明确标识为 AI 预测） -->
      <div class="tide-card p-5 space-y-2 border-dashed">
        <div class="flex items-center gap-2">
          <el-tag size="small" type="warning">AI 趋势预测参考（非真实销量统计）</el-tag>
        </div>
        <div class="grid grid-cols-1 md:grid-cols-3 gap-3 text-xs text-[#4B5263] pt-1">
          <div class="p-3 rounded-xl bg-[#FAFBFD] border">
            <strong>东南亚 TikTok Shop 女装：</strong>3:4 竖屏自然阳光外景 + 轻奢极简留白构图点击率预期更高。
          </div>
          <div class="p-3 rounded-xl bg-[#FAFBFD] border">
            <strong>国内天猫/京东 3C 数码：</strong>暗调微距轮廓光 + 参数卖点卡片组合更利于首屏停留。
          </div>
          <div class="p-3 rounded-xl bg-[#FAFBFD] border">
            <strong>家居/母婴详情长图：</strong>6 屏结构化分段（痛点→卖点→材质→场景→参数→售后）转化路径更清晰。
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ElMessage, ElMessageBox } from 'element-plus'
import { authApi, generationApi } from '@/api'
import { useAuthStore } from '@/stores/auth'

const route = useRoute()
const router = useRouter()
const authStore = useAuthStore()

const section = computed(() => {
  if (route.path.includes('devices')) return 'devices'
  if (route.path.includes('trends')) return 'trends'
  return 'accounts'
})

const members = ref<any[]>([])
const devices = ref<any[]>([])
const sessions = ref<any[]>([])
const trends = ref<any[]>([])

const memberDialog = ref(false)
const savingMember = ref(false)
const memberForm = reactive({ username: '', email: '', nickname: '', password: '', member_role: 'member' })
const trendFilter = reactive({ platform: '', style: '' })

const filteredTrends = computed(() =>
  trends.value.filter((t) => {
    if (trendFilter.platform && t.platform_tag !== trendFilter.platform) return false
    if (trendFilter.style && t.style_tag !== trendFilter.style) return false
    return true
  })
)

async function loadData() {
  if (section.value === 'accounts') {
    members.value = await authApi.team()
  } else if (section.value === 'devices') {
    const [d, s] = await Promise.all([authApi.devices(), authApi.sessions()])
    devices.value = d || []
    sessions.value = s || []
  } else {
    trends.value = await generationApi.templates()
  }
}

async function submitCreateMember() {
  savingMember.value = true
  try {
    await authApi.createTeamMember(memberForm)
    ElMessage.success('团队成员已新增')
    memberDialog.value = false
    Object.assign(memberForm, { username: '', email: '', nickname: '', password: '', member_role: 'member' })
    loadData()
  } finally {
    savingMember.value = false
  }
}

async function toggleMemberStatus(row: any) {
  await authApi.updateTeamMember(row.id, { status: row.status === 1 ? 0 : 1 })
  ElMessage.success('成员状态已更新')
  loadData()
}

async function removeMember(row: any) {
  await ElMessageBox.confirm(`确认移除成员 ${row.username}？`, '删除确认', { type: 'warning' })
  await authApi.deleteTeamMember(row.id)
  ElMessage.success('成员已移除')
  loadData()
}

async function kickSession(jti: string) {
  await ElMessageBox.confirm('确认强制下线该设备会话？', '安全确认', { type: 'warning' })
  await authApi.revokeSession(jti)
  ElMessage.success('已强制下线')
  loadData()
}

watch(section, loadData)
onMounted(loadData)
</script>

<template>
  <div class="space-y-5">
    <!-- 1. 团队账号管理（新增/编辑/邀请/角色分配/禁用/删除/配额） -->
    <div v-if="section === 'accounts'" class="space-y-5">
      <div class="tide-card p-5 space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-3">
          <div>
            <h2 class="text-base font-semibold">商家团队与账号管理</h2>
            <p class="text-xs text-[#9096A5] mt-0.5">
              当前租户：{{ authStore.tenant?.name }} · 成员数量配额 {{ members.length }} / {{ authStore.tenant?.max_members || 5 }}
            </p>
          </div>
          <div class="flex items-center gap-2">
            <el-button size="small" plain @click="inviteDialog = true">
              <span class="inline-flex items-center gap-1">
                <TideIcon name="mail" :size="13" />
                <span>邀请成员</span>
              </span>
            </el-button>
            <el-button type="primary" size="small" @click="memberDialog = true">+ 新增成员</el-button>
          </div>
        </div>

        <el-table :data="membersPager.paged.value" stripe size="small">
          <el-table-column prop="username" label="账号" width="135" />
          <el-table-column prop="nickname" label="昵称" width="135" />
          <el-table-column prop="email" label="邮箱" />
          <el-table-column label="团队角色" width="115">
            <template #default="{ row }">
              <el-tag size="small" :type="row.is_owner ? 'primary' : 'info'">{{ row.member_role }}</el-tag>
            </template>
          </el-table-column>
          <el-table-column label="状态" width="80">
            <template #default="{ row }">
              <el-tag size="small" :type="row.status === 1 ? 'success' : 'danger'">{{ row.status === 1 ? '正常' : '禁用' }}</el-tag>
            </template>
          </el-table-column>
          <el-table-column prop="last_login_at" label="最近登录" width="155" />
          <el-table-column label="操作" width="250">
            <template #default="{ row }">
              <el-button text size="small" type="info" @click="openViewMember(row)">查看</el-button>
              <template v-if="!row.is_owner">
                <el-button text size="small" type="primary" @click="openEditMember(row)">编辑</el-button>
                <el-button text size="small" type="warning" @click="toggleMemberStatus(row)">
                  {{ row.status === 1 ? '禁用' : '启用' }}
                </el-button>
                <el-button text size="small" type="danger" @click="removeMember(row)">删除</el-button>
              </template>
              <template v-else>
                <el-button text size="small" type="primary" @click="openEditOwner(row)">编辑</el-button>
                <el-tag size="small" type="info" class="ml-1">主账号</el-tag>
              </template>
            </template>
          </el-table-column>
        </el-table>
        <div class="flex justify-end pt-1">
          <el-pagination
            v-model:current-page="membersPager.page.value"
            v-model:page-size="membersPager.pageSize.value"
            :page-sizes="[10, 20, 50]"
            :total="membersPager.total.value"
            layout="total, sizes, prev, pager, next"
            small
          />
        </div>
      </div>

      <!-- 邀请记录列表 -->
      <div class="tide-card p-5 space-y-3">
        <h3 class="text-sm font-semibold">成员邀请记录</h3>
        <el-table :data="invitationsPager.paged.value" size="small" stripe>
          <el-table-column prop="email" label="被邀请邮箱" />
          <el-table-column prop="member_role" label="预分配角色" width="110" />
          <el-table-column prop="invite_code" label="邀请码" width="200" />
          <el-table-column prop="status" label="状态" width="95" />
          <el-table-column prop="expires_at" label="有效期至" width="160" />
          <el-table-column label="操作" width="100">
            <template #default="{ row }">
              <el-button v-if="row.status === 'pending'" text type="danger" size="small" @click="revokeInvite(row.id)">撤销</el-button>
            </template>
          </el-table-column>
        </el-table>
        <div class="flex justify-end pt-1">
          <el-pagination
            v-model:current-page="invitationsPager.page.value"
            v-model:page-size="invitationsPager.pageSize.value"
            :page-sizes="[10, 20, 50]"
            :total="invitationsPager.total.value"
            layout="total, sizes, prev, pager, next"
            small
          />
        </div>
      </div>

      <!-- 新增成员弹窗 -->
      <el-dialog v-model="memberDialog" title="新增团队成员" width="440px">
        <el-form :model="memberForm" label-position="top">
          <el-form-item label="登录用户名"><el-input v-model="memberForm.username" placeholder="至少3位字母/数字" /></el-form-item>
          <el-form-item label="邮箱"><el-input v-model="memberForm.email" placeholder="member@company.com" /></el-form-item>
          <el-form-item label="昵称"><el-input v-model="memberForm.nickname" placeholder="成员显示名称" /></el-form-item>
          <el-form-item label="初始密码（首次登录强制修改）"><el-input v-model="memberForm.password" type="password" show-password /></el-form-item>
          <el-form-item label="角色分配">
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

      <!-- 编辑成员与角色分配弹窗 -->
      <el-dialog v-model="editDialog" title="编辑成员信息与角色分配" width="420px">
        <el-form :model="editForm" label-position="top">
          <el-form-item label="成员昵称"><el-input v-model="editForm.nickname" /></el-form-item>
          <el-form-item v-if="!editForm.is_owner" label="团队角色">
            <el-select v-model="editForm.member_role" class="w-full">
              <el-option label="管理员 (admin)" value="admin" />
              <el-option label="运营人员 (operator)" value="operator" />
              <el-option label="普通成员 (member)" value="member" />
            </el-select>
          </el-form-item>
        </el-form>
        <template #footer>
          <el-button @click="editDialog = false">取消</el-button>
          <el-button type="primary" @click="submitEditMember">保存修改</el-button>
        </template>
      </el-dialog>

      <!-- 查看成员详情弹窗 -->
      <el-drawer v-model="viewMemberDrawer" title="成员账号详情" size="420px">
        <div v-if="viewingMember" class="space-y-4 text-sm">
          <el-descriptions :column="1" border size="small">
            <el-descriptions-item label="账号">{{ viewingMember.username }}</el-descriptions-item>
            <el-descriptions-item label="昵称">{{ viewingMember.nickname }}</el-descriptions-item>
            <el-descriptions-item label="邮箱">{{ viewingMember.email }}</el-descriptions-item>
            <el-descriptions-item label="团队角色">
              <el-tag size="small" :type="viewingMember.is_owner ? 'primary' : 'info'">{{ viewingMember.member_role }}</el-tag>
            </el-descriptions-item>
            <el-descriptions-item label="账号状态">
              <el-tag size="small" :type="viewingMember.status === 1 ? 'success' : 'danger'">{{ viewingMember.status === 1 ? '正常' : '禁用' }}</el-tag>
            </el-descriptions-item>
            <el-descriptions-item label="最近登录">{{ viewingMember.last_login_at || '暂无记录' }}</el-descriptions-item>
            <el-descriptions-item label="所属租户">{{ authStore.tenant?.name }}</el-descriptions-item>
          </el-descriptions>
        </div>
      </el-drawer>

      <!-- 邀请成员弹窗 -->
      <el-dialog v-model="inviteDialog" title="邀请团队成员加入空间" width="440px">
        <el-form :model="inviteForm" label-position="top">
          <el-form-item label="被邀请人邮箱"><el-input v-model="inviteForm.email" placeholder="colleague@company.com" /></el-form-item>
          <el-form-item label="预分配角色">
            <el-select v-model="inviteForm.member_role" class="w-full">
              <el-option label="管理员 (admin)" value="admin" />
              <el-option label="运营人员 (operator)" value="operator" />
              <el-option label="普通成员 (member)" value="member" />
            </el-select>
          </el-form-item>
        </el-form>
        <div v-if="latestInviteLink" class="p-3 rounded-xl bg-[#F4F6FF] border border-[#DCE3FF] text-xs space-y-1">
          <div class="font-semibold text-[#3E5BFF]">邀请链接已生成（7天有效）：</div>
          <div class="break-all font-mono">{{ latestInviteLink }}</div>
        </div>
        <template #footer>
          <el-button @click="inviteDialog = false">关闭</el-button>
          <el-button type="primary" @click="submitInvite">生成邀请链接</el-button>
        </template>
      </el-dialog>
    </div>

    <!-- 2. 设备与登录管理（在线设备/强制下线/登录异常/会话管理/登录历史） -->
    <div v-else-if="section === 'devices'" class="space-y-5">
      <div class="tide-card p-5 space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <div>
            <h2 class="text-base font-semibold">在线设备与会话管理</h2>
            <p class="text-xs text-[#9096A5]">实时查看活跃登录会话，支持单设备强制下线或一键注销全部其他设备</p>
          </div>
          <div class="flex gap-2">
            <el-button size="small" type="danger" plain @click="kickOtherSessions">一键下线其他设备</el-button>
            <el-button size="small" @click="loadData">刷新</el-button>
          </div>
        </div>
        <el-table :data="sessionsPager.paged.value" stripe size="small">
          <el-table-column label="设备终端" width="180">
            <template #default="{ row }">
              <span>{{ row.device_info }}</span>
              <el-tag v-if="row.is_current" size="small" type="success" class="ml-1.5">当前设备</el-tag>
            </template>
          </el-table-column>
          <el-table-column prop="ip" label="登录 IP" width="125" />
          <el-table-column prop="last_active_at" label="最近活跃" width="160" />
          <el-table-column prop="created_at" label="登录时间" width="160" />
          <el-table-column prop="expires_at" label="会话过期" width="165" />
          <el-table-column label="操作" width="110">
            <template #default="{ row }">
              <el-button v-if="!row.is_current" text type="danger" size="small" @click="kickSession(row.jti)">强制下线</el-button>
              <span v-else class="text-xs text-[#9096A5]">当前会话</span>
            </template>
          </el-table-column>
        </el-table>
        <div class="flex justify-end pt-1">
          <el-pagination
            v-model:current-page="sessionsPager.page.value"
            v-model:page-size="sessionsPager.pageSize.value"
            :page-sizes="[10, 20, 50]"
            :total="sessionsPager.total.value"
            layout="total, sizes, prev, pager, next"
            small
          />
        </div>
      </div>

      <!-- 登录异常告警面板 -->
      <div class="tide-card p-5 space-y-3">
        <div class="flex items-center gap-2">
          <h3 class="text-sm font-semibold">登录异常监测</h3>
          <el-tag size="small" :type="abnormalEvents.length > 0 ? 'danger' : 'success'">
            {{ abnormalEvents.length > 0 ? `发现 ${abnormalEvents.length} 条异常记录` : '当前无异常登录' }}
          </el-tag>
        </div>
        <el-table v-if="abnormalEvents.length > 0" :data="abnormalEvents" size="small" border>
          <el-table-column label="级别" width="80">
            <template #default="{ row }">
              <el-tag size="small" :type="row.severity === 'high' ? 'danger' : 'warning'">{{ row.severity }}</el-tag>
            </template>
          </el-table-column>
          <el-table-column prop="username" label="账号" width="120" />
          <el-table-column prop="ip" label="IP" width="125" />
          <el-table-column prop="reason" label="异常原因" />
          <el-table-column prop="created_at" label="时间" width="160" />
        </el-table>
      </div>

      <div class="tide-card p-5 space-y-3">
        <h3 class="text-sm font-semibold">登录历史记录</h3>
        <el-table :data="devicesPager.paged.value" stripe size="small">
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
        <div class="flex justify-end pt-1">
          <el-pagination
            v-model:current-page="devicesPager.page.value"
            v-model:page-size="devicesPager.pageSize.value"
            :page-sizes="[10, 20, 50]"
            :total="devicesPager.total.value"
            layout="total, sizes, prev, pager, next"
            small
          />
        </div>
      </div>
    </div>

    <!-- 3. 爆款趋势 -->
    <div v-else class="space-y-5">
      <div class="tide-card p-5 flex flex-wrap items-center justify-between gap-3">
        <div>
          <h2 class="text-base font-semibold">跨平台爆款视觉趋势中心</h2>
          <p class="text-xs text-[#9096A5] mt-0.5">严格分离【真实平台数据】与【AI 趋势预测洞察】</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
          <el-select v-model="trendFilter.platform" placeholder="全部平台" clearable size="small" style="width: 130px" @change="() => loadTrends(false)">
            <el-option v-for="p in ['TikTok Shop', '天猫', '淘宝', '京东', '抖音', 'Shopee', 'Lazada']" :key="p" :label="p" :value="p" />
          </el-select>
          <el-select v-model="trendFilter.market" placeholder="国家市场" clearable size="small" style="width: 120px" @change="() => loadTrends(false)">
            <el-option v-for="m in ['印尼', '中国', '泰国', '越南', '马来西亚', '新加坡', '美国']" :key="m" :label="m" :value="m" />
          </el-select>
          <el-select v-model="trendFilter.category" placeholder="商品/创作分类" clearable size="small" style="width: 130px" @change="() => loadTrends(false)">
            <el-option label="商品主图" value="image_gen" />
            <el-option label="商品套图" value="product_set" />
            <el-option label="详情长图" value="detail_page" />
            <el-option label="爆款复刻" value="replicate" />
          </el-select>
        </div>
      </div>

      <!-- 区块 A：真实平台数据（热度趋势图 + 模板真实引用排行） -->
      <div class="tide-card p-5 space-y-4">
        <div class="flex items-center gap-2">
          <el-tag size="small" type="success">真实平台统计数据</el-tag>
          <span class="text-xs text-[#9096A5]">来源于本平台真实任务日志与模板引用统计</span>
        </div>
        <div ref="heatChartRef" class="h-56 w-full" />

        <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
          <div v-for="tpl in realTemplates" :key="tpl.id" class="p-4 rounded-xl border border-[#E8EAF0] flex flex-col justify-between bg-[#FAFBFD]">
            <div>
              <div class="flex items-center justify-between mb-1.5">
                <span class="font-semibold text-sm">{{ tpl.title }}</span>
                <el-tag size="small">{{ tpl.platform_tag || '全平台' }}</el-tag>
              </div>
              <p class="text-xs text-[#666E80] line-clamp-2">{{ tpl.description }}</p>
            </div>
            <div class="flex items-center justify-between mt-3 pt-2 border-t border-[#ECEEF4] text-xs">
              <span class="text-[#9096A5]">真实引用 {{ tpl.usage_count }} 次</span>
              <el-button text type="primary" size="small" @click="goGenerateWithPrompt(tpl.prompt_content)">
                <span class="inline-flex items-center gap-1">
                  <span>立即使用</span>
                  <TideIcon name="arrow-right" :size="12" />
                </span>
              </el-button>
            </div>
          </div>
        </div>
      </div>

      <!-- 区块 B：AI 趋势预测洞察（关键词分析 + 爆款视觉分析） -->
      <div v-loading="loadingTrends" class="tide-card p-5 space-y-4 border-dashed">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <div class="flex flex-wrap items-center gap-2">
            <el-tag size="small" :type="aiPredictions.llm_used ? 'success' : 'warning'">
              {{ aiPredictions.llm_used ? 'AI 大模型实时洞察' : '平台策略趋势分析' }}
            </el-tag>
            <span class="text-xs text-[#9096A5]">{{ aiPredictions.disclaimer }}</span>
            <span v-if="aiPredictions.generated_at" class="text-[11px] text-[#9096A5]">更新于 {{ aiPredictions.generated_at }}</span>
          </div>
          <el-button size="small" plain :loading="loadingTrends" @click="loadTrends(true)">重新分析</el-button>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
          <!-- 关键词分析 -->
          <div class="space-y-2">
            <div class="text-xs font-semibold text-[#20232B]">高潜力视觉关键词分析（{{ aiPredictions.platform || '综合平台' }} · {{ aiPredictions.market || '综合市场' }}）</div>
            <el-table :data="aiPredictions.keywords || []" size="small" border>
              <el-table-column prop="keyword" label="关键词" min-width="115" />
              <el-table-column prop="heat_index" label="热度" width="62" />
              <el-table-column prop="growth" label="增幅" width="68" />
              <el-table-column prop="scene" label="适用场景" min-width="115" show-overflow-tooltip />
              <el-table-column label="操作" width="90" fixed="right">
                <template #default="{ row }">
                  <el-button text type="primary" size="small" @click="goGenerateWithPrompt(row.recommended_prompt || row.keyword)">
                    带入生图
                  </el-button>
                </template>
              </el-table-column>
            </el-table>
          </div>

          <!-- 爆款视觉分析 -->
          <div class="space-y-2">
            <div class="text-xs font-semibold text-[#20232B]">爆款视觉结构分析</div>
            <div v-for="(v, idx) in aiPredictions.visual_analysis || []" :key="idx" class="p-3.5 rounded-xl border border-[#E8EAF0] bg-[#FAFBFD] text-xs space-y-2">
              <div class="font-semibold text-[#20232B] flex items-center justify-between gap-2">
                <span>{{ v.title }}</span>
                <el-tag size="small" effect="plain">{{ v.ratio }}</el-tag>
              </div>
              <div class="text-[#5B6275]"><strong>光影：</strong>{{ v.lighting }} · <strong>构图：</strong>{{ v.composition }}</div>
              <div class="flex items-center justify-between gap-2 pt-1">
                <div class="flex items-center gap-1.5">
                  <span class="text-[#9096A5]">主色板：</span>
                  <span v-for="c in v.palette" :key="c" class="w-4 h-4 rounded-full border inline-block" :style="{ backgroundColor: c }" :title="c" />
                </div>
                <el-button text type="primary" size="small" @click="goGenerateWithPrompt(v.recommended_prompt || v.title)">
                  一键带入生图
                </el-button>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed, nextTick, onMounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import * as echarts from 'echarts'
import { ElMessage, ElMessageBox } from 'element-plus'
import { authApi } from '@/api'
import { useAuthStore } from '@/stores/auth'
import { useClientPager } from '@/composables/usePager'
import TideIcon from '@/components/TideIcon.vue'

const route = useRoute()
const router = useRouter()
const authStore = useAuthStore()

const section = computed(() => {
  if (route.path.includes('devices')) return 'devices'
  if (route.path.includes('trends')) return 'trends'
  return 'accounts'
})

const members = ref<any[]>([])
const invitations = ref<any[]>([])
const devices = ref<any[]>([])
const abnormalEvents = ref<any[]>([])
const sessions = ref<any[]>([])
const membersPager = useClientPager(members, 10)
const invitationsPager = useClientPager(invitations, 10)
const sessionsPager = useClientPager(sessions, 10)
const devicesPager = useClientPager(devices, 10)
const realTemplates = ref<any[]>([])
const heatTrend = ref<any[]>([])
const aiPredictions = ref<any>({})
const heatChartRef = ref<HTMLElement>()

const memberDialog = ref(false)
const editDialog = ref(false)
const viewMemberDrawer = ref(false)
const viewingMember = ref<any>(null)
const inviteDialog = ref(false)
const savingMember = ref(false)
const latestInviteLink = ref('')

const memberForm = reactive({ username: '', email: '', nickname: '', password: '', member_role: 'member' })
const editForm = reactive({ id: 0, nickname: '', member_role: 'member', is_owner: false })
const inviteForm = reactive({ email: '', member_role: 'member' })
const trendFilter = reactive({ platform: '', market: '', category: '' })
const loadingTrends = ref(false)

function goGenerateWithPrompt(prompt?: string) {
  const text = String(prompt || '').trim()
  if (text) {
    router.push({ path: '/ai-image', query: { tab: 'image', prompt: text } })
  } else {
    router.push('/ai-image')
  }
}

async function loadTrends(forceRefresh = false) {
  loadingTrends.value = true
  try {
    const res = await authApi.trends({
      platform: trendFilter.platform || undefined,
      market: trendFilter.market || undefined,
      category: trendFilter.category || undefined,
      refresh: forceRefresh === true ? 1 : undefined,
    })
    realTemplates.value = res?.real_data?.templates || []
    heatTrend.value = res?.real_data?.heat_trend_7d || []
    aiPredictions.value = res?.ai_predictions || {}
    await nextTick()
    if (heatChartRef.value) {
      const chart = echarts.getInstanceByDom(heatChartRef.value) || echarts.init(heatChartRef.value)
      chart.setOption({
        tooltip: { trigger: 'axis' },
        legend: { data: ['每日任务量', '生成图片数'] },
        grid: { left: 38, right: 20, top: 32, bottom: 24 },
        xAxis: { type: 'category', data: heatTrend.value.map((x: any) => x.stat_date) },
        yAxis: { type: 'value' },
        series: [
          { name: '每日任务量', type: 'bar', data: heatTrend.value.map((x: any) => x.tasks_total), itemStyle: { color: '#3E5BFF' } },
          { name: '生成图片数', type: 'line', smooth: true, data: heatTrend.value.map((x: any) => x.images_generated), itemStyle: { color: '#10B981' } },
        ],
      })
    }
    if (forceRefresh === true) {
      ElMessage.success('已更新最新趋势洞察')
    }
  } finally {
    loadingTrends.value = false
  }
}

async function loadData() {
  if (section.value === 'accounts') {
    const [m, inv] = await Promise.all([authApi.team(), authApi.invitations()])
    members.value = m || []
    invitations.value = inv || []
  } else if (section.value === 'devices') {
    const [d, s] = await Promise.all([authApi.devices(), authApi.sessions()])
    devices.value = d?.logs || d || []
    abnormalEvents.value = d?.abnormal_events || []
    sessions.value = s || []
  } else {
    await loadTrends()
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

function openViewMember(row: any) {
  viewingMember.value = row
  viewMemberDrawer.value = true
}

function openEditMember(row: any) {
  editForm.id = row.id
  editForm.nickname = row.nickname
  editForm.member_role = row.member_role
  editForm.is_owner = false
  editDialog.value = true
}

function openEditOwner(row: any) {
  editForm.id = row.id
  editForm.nickname = row.nickname
  editForm.member_role = row.member_role
  editForm.is_owner = true
  editDialog.value = true
}

async function submitEditMember() {
  if (editForm.is_owner) {
    await authApi.updateProfile({ nickname: editForm.nickname })
    await authStore.fetchProfile()
  } else {
    await authApi.updateTeamMember(editForm.id, { nickname: editForm.nickname, member_role: editForm.member_role })
  }
  ElMessage.success('成员信息已更新')
  editDialog.value = false
  loadData()
}

async function submitInvite() {
  const res = await authApi.createInvitation(inviteForm)
  latestInviteLink.value = res.invite_link || res.invite_code
  ElMessage.success('邀请链接已生成')
  loadData()
}

async function revokeInvite(id: number) {
  await authApi.revokeInvitation(id)
  ElMessage.success('邀请已撤销')
  loadData()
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

async function kickOtherSessions() {
  await ElMessageBox.confirm('确认一键下线除当前设备外的所有其他会话？', '安全确认', { type: 'warning' })
  await authApi.revokeOtherSessions()
  ElMessage.success('已强制下线其他全部设备')
  loadData()
}

watch(section, loadData)
onMounted(loadData)
</script>

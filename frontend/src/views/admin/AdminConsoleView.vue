<template>
  <div class="space-y-5">
    <div class="flex items-center justify-between">
      <div>
        <h2 class="text-lg font-bold text-[#20232B]">{{ sectionTitle }}</h2>
      </div>
    </div>

    <!-- 1. 控制台看板 (ECharts) -->
    <div v-if="tab === 'dashboard'" class="space-y-5">
      <div class="grid grid-cols-2 md:grid-cols-4 gap-4">
        <div v-for="kpi in kpis" :key="kpi.label" class="tide-card p-4">
          <div class="text-xs text-[#9096A5]">{{ kpi.label }}</div>
          <div class="text-2xl font-bold mt-1 tide-num" :class="kpi.accent || 'text-[#20232B]'">{{ kpi.value }}</div>
          <div class="text-[11px] text-[#9096A5] mt-1">{{ kpi.sub }}</div>
        </div>
      </div>

      <!-- 毛利健康度与资金巡检条 -->
      <div class="tide-card p-4 flex flex-wrap items-center justify-between gap-3">
        <div class="flex flex-wrap items-center gap-3 text-xs">
          <span class="font-semibold text-[#20232B]">经营风控巡检</span>
          <el-tag
            v-if="marginAudit"
            size="small"
            :type="marginAudit.healthy ? 'success' : 'danger'"
          >
            {{ marginAudit.healthy ? `最低毛利率 ${(Number(marginAudit.min_observed_margin || 0) * 100).toFixed(2)}%（达标）` : `毛利预警：${marginAudit.violation_count} 组低于 35%` }}
          </el-tag>
          <span v-if="marginAudit" class="text-[#7D8496] tide-num">
            已校验 {{ marginAudit.checked_combinations }} 组套餐×模型定价
          </span>
          <el-tag
            v-if="lastReconcileResult?.ledger_audit"
            size="small"
            :type="lastReconcileResult.ledger_audit.healthy ? 'success' : 'danger'"
          >
            {{ lastReconcileResult.ledger_audit.healthy ? '积分账本一致' : `账本异常 (${lastReconcileResult.ledger_audit.mismatch_count})` }}
          </el-tag>
        </div>
        <div class="flex items-center gap-2">
          <el-button size="small" :loading="loadingMarginAudit" @click="runMarginAudit">刷新毛利测算</el-button>
          <el-button size="small" type="primary" plain :loading="reconcilingOrders" @click="runReconcilePending">巡检待处理订单</el-button>
        </div>
      </div>

      <div class="grid grid-cols-1 lg:grid-cols-2 gap-5">
        <div class="tide-card p-5">
          <h3 class="text-sm font-semibold mb-3">近 7 日生成任务与积分消费趋势</h3>
          <div ref="trendChartRef" class="h-64 w-full" />
        </div>
        <div class="tide-card p-5">
          <h3 class="text-sm font-semibold mb-3">各模型调用量与成本统计</h3>
          <el-table :data="stats.model_costs || []" size="small" border>
            <el-table-column prop="model_code" label="模型编码" />
            <el-table-column prop="calls" label="调用次" width="80" />
            <el-table-column prop="successes" label="成功次" width="80" />
            <el-table-column prop="total_cost" label="成本(¥)" width="95" />
            <el-table-column prop="avg_latency" label="平均耗时(ms)" width="110" />
          </el-table>
        </div>
      </div>
    </div>

    <!-- 2. 商家管理 + 官网企业定制咨询线索 -->
    <div v-else-if="tab === 'tenants'" class="space-y-5">
      <div class="tide-card p-5 space-y-4">
        <div class="flex flex-wrap justify-between items-center gap-2">
          <h3 class="text-base font-semibold">商家管理</h3>
          <div class="flex flex-wrap items-center gap-2">
            <el-input
              v-model="tenantKeyword"
              size="small"
              clearable
              placeholder="搜索商家名称 / 编码"
              style="width: 190px"
              @keyup.enter="() => { tenantPage = 1; loadTab('tenants') }"
              @clear="() => { tenantPage = 1; loadTab('tenants') }"
            />
            <el-button size="small" @click="() => { tenantPage = 1; loadTab('tenants') }">查询</el-button>
            <el-button v-if="authStore.hasPermission('admin:tenant:create')" size="small" type="primary" @click="openTenantCreate">新增商家</el-button>
          </div>
        </div>
        <div class="flex flex-wrap items-center justify-between gap-2">
          <div class="inline-flex flex-wrap items-center gap-1.5 p-1 rounded-xl bg-[#F2F4F8] text-xs">
            <button
              v-for="seg in tenantSegments"
              :key="seg.value"
              class="px-3 py-1 rounded-lg transition tide-num"
              :class="tenantSegment === seg.value ? 'bg-white text-[#20232B] font-semibold shadow-2xs' : 'text-[#6D7485] hover:text-[#20232B]'"
              @click="tenantSegment = seg.value"
            >
              {{ seg.label }} ({{ seg.count }})
            </button>
          </div>
          <span class="text-[11px] text-[#9096A5]">基于当前页商家数据实时分层</span>
        </div>
        <el-table :data="segmentedTenants" size="small" stripe>
        <el-table-column prop="id" label="ID" width="60" />
        <el-table-column prop="tenant_code" label="租户编码" width="140" />
        <el-table-column prop="name" label="商家名称" min-width="180" />
        <el-table-column prop="plan_name" label="套餐" width="110" />
        <el-table-column label="到期时间" width="115">
          <template #default="{ row }">
            <span class="text-xs tide-num" :class="isTenantExpiringSoon(row) ? 'text-amber-600 font-medium' : 'text-[#5B6275]'">
              {{ row.plan_expire_at ? String(row.plan_expire_at).slice(0, 10) : '长期有效' }}
            </span>
          </template>
        </el-table-column>
        <el-table-column prop="available_credits" label="可用积分" width="100" />
        <el-table-column prop="max_concurrency" label="并发数" width="80" />
        <el-table-column label="审核状态" width="100">
          <template #default="{ row }">
            <el-tag size="small" :type="row.audit_status === 'approved' ? 'success' : row.audit_status === 'rejected' ? 'danger' : 'warning'">
              {{ auditStatusLabel(row.audit_status) }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="状态" width="80">
          <template #default="{ row }">
            <el-tag size="small" :type="row.status === 1 ? 'success' : 'danger'">{{ row.status === 1 ? '正常' : '禁用' }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="240" fixed="right">
          <template #default="{ row }">
            <el-button text size="small" type="info" @click="openTenantDetail(row.id)">详情</el-button>
            <el-button text size="small" type="primary" @click="openTenantEdit(row)">编辑</el-button>
            <el-button text size="small" type="primary" @click="openAdjustCredit(row.id, row.name)">调积分</el-button>
            <el-button
              text
              size="small"
              :type="row.status === 1 ? 'danger' : 'success'"
              @click="toggleTenantStatus(row)"
            >
              {{ row.status === 1 ? '禁用' : '解禁' }}
            </el-button>
          </template>
        </el-table-column>
      </el-table>
      <div class="flex justify-end pt-2">
        <el-pagination
          v-model:current-page="tenantPage"
          v-model:page-size="tenantPageSize"
          :page-sizes="[10, 20, 50]"
          :total="tenantTotal"
          layout="total, sizes, prev, pager, next"
          small
          @current-change="loadTab('tenants')"
          @size-change="() => { tenantPage = 1; loadTab('tenants') }"
        />
      </div>
      </div>

      <div class="tide-card p-5 space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <div>
            <h3 class="text-base font-semibold">官网企业定制咨询留资线索</h3>
            <p class="text-xs text-[#9096A5] mt-0.5">来自产品官网「预约 1v1 演示 / 获取定制报价」表单的高意向企业客户</p>
          </div>
          <div class="flex items-center gap-2">
            <el-button size="small" plain :loading="checkingMembership" @click="runMembershipCheck">
              巡检会员到期
            </el-button>
            <el-button size="small" @click="loadTab('tenants')">刷新线索</el-button>
          </div>
        </div>
        <div v-if="leadSummary" class="grid grid-cols-2 sm:grid-cols-5 gap-2.5">
          <div class="p-3 rounded-xl bg-[#FAFBFD] border border-[#ECEEF4]">
            <div class="text-[11px] text-[#8C93A4]">累计线索</div>
            <div class="text-lg font-bold text-[#1A1D24] mt-0.5">{{ leadSummary.total }}</div>
          </div>
          <div class="p-3 rounded-xl bg-[#FAFBFD] border border-[#ECEEF4]">
            <div class="text-[11px] text-[#8C93A4]">待跟进</div>
            <div class="text-lg font-bold text-amber-600 mt-0.5">{{ leadSummary.new }}</div>
          </div>
          <div class="p-3 rounded-xl bg-[#FAFBFD] border border-[#ECEEF4]">
            <div class="text-[11px] text-[#8C93A4]">已联系</div>
            <div class="text-lg font-bold text-[#3E5BFF] mt-0.5">{{ leadSummary.contacted }}</div>
          </div>
          <div class="p-3 rounded-xl bg-[#FAFBFD] border border-[#ECEEF4]">
            <div class="text-[11px] text-[#8C93A4]">已签约转化</div>
            <div class="text-lg font-bold text-emerald-600 mt-0.5">{{ leadSummary.converted }}</div>
          </div>
          <div class="p-3 rounded-xl bg-[#FAFBFD] border border-[#ECEEF4]">
            <div class="text-[11px] text-[#8C93A4]">线索转化率</div>
            <div class="text-lg font-bold text-[#1A1D24] mt-0.5">{{ leadSummary.conversion_rate }}%</div>
          </div>
        </div>
        <el-table :data="leadsPager.paged.value" size="small" stripe empty-text="暂无企业咨询线索">
          <el-table-column prop="lead_no" label="线索编号" width="185" />
          <el-table-column prop="company_name" label="企业/店铺名称" min-width="150" />
          <el-table-column prop="contact_name" label="联系人" width="100" />
          <el-table-column prop="contact_info" label="手机/微信" width="140" />
          <el-table-column prop="monthly_volume" label="月出图规模" width="130" />
          <el-table-column prop="requirements" label="需求说明" min-width="170" show-overflow-tooltip />
          <el-table-column label="状态" width="95">
            <template #default="{ row }">
              <el-tag
                size="small"
                :type="row.status === 'converted' ? 'success' : row.status === 'contacted' ? 'primary' : row.status === 'closed' ? 'info' : 'warning'"
              >
                {{ row.status === 'new' ? '待跟进' : row.status === 'contacted' ? '已联系' : row.status === 'converted' ? '已签约' : '已关闭' }}
              </el-tag>
            </template>
          </el-table-column>
          <el-table-column prop="created_at" label="提交时间" width="160" />
          <el-table-column label="操作" width="140" fixed="right">
            <template #default="{ row }">
              <el-button v-if="row.status === 'new'" text type="primary" size="small" @click="updateLeadStatus(row, 'contacted')">标记已联系</el-button>
              <el-button v-else-if="row.status === 'contacted'" text type="success" size="small" @click="updateLeadStatus(row, 'converted')">标记签约</el-button>
              <span v-else class="text-xs text-[#9096A5]">{{ row.follow_up_note || '已完结' }}</span>
            </template>
          </el-table-column>
        </el-table>
        <div class="flex justify-end pt-1">
          <el-pagination
            v-model:current-page="leadsPager.page.value"
            v-model:page-size="leadsPager.pageSize.value"
            :page-sizes="[10, 20, 50]"
            :total="leadsPager.total.value"
            layout="total, sizes, prev, pager, next"
            small
          />
        </div>
      </div>
    </div>

    <!-- 3. 用户管理 -->
    <div v-else-if="tab === 'users'" class="tide-card p-5 space-y-4">
      <div class="flex flex-wrap justify-between items-center gap-2">
        <h3 class="text-base font-semibold">平台用户管理</h3>
        <div class="flex flex-wrap items-center gap-2">
          <el-input
            v-model="userKeyword"
            size="small"
            clearable
            placeholder="搜索账号 / 昵称 / 邮箱"
            style="width: 200px"
            @keyup.enter="() => { userPage = 1; loadTab('users') }"
            @clear="() => { userPage = 1; loadTab('users') }"
          />
          <el-button size="small" @click="() => { userPage = 1; loadTab('users') }">查询</el-button>
          <el-button v-if="authStore.hasPermission('admin:user:create')" size="small" type="primary" @click="openUserCreate">新增用户</el-button>
        </div>
      </div>
      <el-table :data="users" size="small" stripe>
        <el-table-column prop="id" label="ID" width="60" />
        <el-table-column prop="username" label="用户名" width="125" />
        <el-table-column prop="nickname" label="昵称" width="125" />
        <el-table-column prop="email" label="邮箱" min-width="170" />
        <el-table-column prop="tenant_name" label="所属商家" min-width="140" />
        <el-table-column label="角色" min-width="140">
          <template #default="{ row }">
            <el-tag v-for="rn in row.role_names || []" :key="rn" size="small" class="mr-1 mb-0.5">{{ rn }}</el-tag>
            <span v-if="!(row.role_names || []).length" class="text-xs text-[#9096A5]">未分配</span>
          </template>
        </el-table-column>
        <el-table-column label="状态" width="75">
          <template #default="{ row }">
            <el-tag size="small" :type="row.status === 1 ? 'success' : 'danger'">{{ row.status === 1 ? '正常' : '禁用' }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="220" fixed="right">
          <template #default="{ row }">
            <el-button text size="small" type="info" @click="openUserDetail(row.id)">查看</el-button>
            <el-button text size="small" type="primary" @click="openUserEdit(row)">编辑</el-button>
            <template v-if="!row.is_super_admin">
              <el-button text size="small" type="warning" @click="toggleUserStatus(row)">
                {{ row.status === 1 ? '禁用' : '启用' }}
              </el-button>
              <el-button text size="small" type="danger" @click="removeUser(row)">删除</el-button>
            </template>
          </template>
        </el-table-column>
      </el-table>
      <div class="flex justify-end pt-2">
        <el-pagination
          v-model:current-page="userPage"
          v-model:page-size="userPageSize"
          :page-sizes="[10, 20, 50]"
          :total="userTotal"
          layout="total, sizes, prev, pager, next"
          small
          @current-change="loadTab('users')"
          @size-change="() => { userPage = 1; loadTab('users') }"
        />
      </div>
    </div>

    <!-- 3.5 角色管理 -->
    <div v-else-if="tab === 'roles'" class="tide-card p-5 space-y-4">
      <div class="flex justify-between items-center">
        <div>
          <h3 class="text-base font-semibold">角色与权限</h3>
          <p class="text-xs text-[#9096A5] mt-0.5">支持新增自定义角色、按模块细粒度勾选后台接口权限码并实时生效</p>
        </div>
        <div class="flex gap-2">
          <el-button size="small" @click="loadTab('roles')">刷新</el-button>
          <el-button size="small" type="primary" @click="openRoleCreate">+ 新增角色</el-button>
        </div>
      </div>
      <el-table :data="rolesPager.paged.value" size="small" stripe>
        <el-table-column prop="id" label="ID" width="60" />
        <el-table-column prop="code" label="角色编码" width="160" />
        <el-table-column prop="name" label="角色名称" width="160" />
        <el-table-column prop="description" label="描述" min-width="200" show-overflow-tooltip />
        <el-table-column label="类型" width="90">
          <template #default="{ row }">
            <el-tag size="small" :type="row.is_system ? 'info' : 'primary'">{{ row.is_system ? '内置' : '自定义' }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="已授权项" width="95">
          <template #default="{ row }">{{ (row.permission_ids || []).length }} 项</template>
        </el-table-column>
        <el-table-column prop="user_count" label="绑定用户" width="85" />
        <el-table-column label="状态" width="75">
          <template #default="{ row }">
            <el-tag size="small" :type="row.status === 1 ? 'success' : 'danger'">{{ row.status === 1 ? '启用' : '禁用' }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="170" fixed="right">
          <template #default="{ row }">
            <el-button text size="small" type="primary" @click="openRoleEdit(row)">编辑 / 授权</el-button>
            <el-button v-if="!row.is_system" text size="small" type="danger" @click="removeRole(row)">删除</el-button>
          </template>
        </el-table-column>
      </el-table>
      <div class="flex justify-end pt-2">
        <el-pagination
          v-model:current-page="rolesPager.page.value"
          v-model:page-size="rolesPager.pageSize.value"
          :page-sizes="[10, 20, 50]"
          :total="rolesPager.total.value"
          layout="total, sizes, prev, pager, next"
          small
        />
      </div>
    </div>

    <!-- 4. 模型与密钥中心 -->
    <div v-else-if="tab === 'models'" class="space-y-5">
      <div class="tide-card p-5 space-y-3">
        <h3 class="text-base font-semibold">AI 服务商配置</h3>
        <el-table :data="modelsData.providers || []" size="small" border>
          <el-table-column prop="name" label="服务商名称" width="240" />
          <el-table-column prop="api_base_url" label="API 端点" min-width="230" show-overflow-tooltip />
          <el-table-column prop="api_key_masked" label="密钥状态(脱敏)" width="150" />
          <el-table-column prop="last_test_status" label="最近检测" width="100" />
          <el-table-column label="操作" width="120">
            <template #default="{ row }">
              <el-button size="small" type="primary" plain @click="openProviderEdit(row)">配置密钥</el-button>
            </template>
          </el-table-column>
        </el-table>
      </div>

      <div class="tide-card p-5 space-y-3">
        <h3 class="text-base font-semibold">平台模型路由、定价与实时连通测试</h3>
        <el-table :data="modelsData.models || []" size="small" stripe>
          <el-table-column prop="display_name" label="模型名称" width="220" />
          <el-table-column prop="model_code" label="模型编码" width="190" />
          <el-table-column label="类型" width="105">
            <template #default="{ row }">{{ modelTypeLabel(row.model_type) }}</template>
          </el-table-column>
          <el-table-column prop="max_concurrency" label="并发限额" width="85" />
          <el-table-column label="状态" width="75">
            <template #default="{ row }">
              <el-tag size="small" :type="row.status === 1 ? 'success' : 'info'">{{ row.status === 1 ? '启用' : '停用' }}</el-tag>
            </template>
          </el-table-column>
          <el-table-column label="积分单价">
            <template #default="{ row }">
              <span v-for="p in row.prices || []" :key="p.id" class="mr-2 text-xs">
                {{ p.resolution }}:<strong>{{ p.credits_per_unit }}</strong>
              </span>
            </template>
          </el-table-column>
          <el-table-column label="操作" width="170" fixed="right">
            <template #default="{ row }">
              <el-button size="small" text type="primary" @click="openModelEdit(row)">编辑</el-button>
              <el-button size="small" type="primary" plain :loading="testingModelId === row.id" @click="testModel(row.id)">
                测试连接
              </el-button>
            </template>
          </el-table-column>
        </el-table>
      </div>

      <div class="tide-card p-5 space-y-3">
        <h3 class="text-sm font-semibold">最近模型调用日志</h3>
        <el-table :data="callLogsPager.paged.value" size="small">
          <el-table-column prop="model_code" label="模型" width="180" />
          <el-table-column prop="call_type" label="类型" width="100" />
          <el-table-column prop="latency_ms" label="耗时(ms)" width="90" />
          <el-table-column label="结果" width="80">
            <template #default="{ row }">
              <el-tag size="small" :type="row.is_success ? 'success' : 'danger'">{{ row.is_success ? '成功' : '失败' }}</el-tag>
            </template>
          </el-table-column>
          <el-table-column prop="error_message" label="错误信息" show-overflow-tooltip />
          <el-table-column prop="created_at" label="时间" width="165" />
        </el-table>
        <div class="flex justify-end pt-1">
          <el-pagination
            v-model:current-page="callLogsPager.page.value"
            v-model:page-size="callLogsPager.pageSize.value"
            :page-sizes="[10, 20, 50]"
            :total="callLogsPager.total.value"
            layout="total, sizes, prev, pager, next"
            small
          />
        </div>
      </div>
    </div>

    <!-- 5. 任务与队列监控 -->
    <div v-else-if="tab === 'tasks'" class="space-y-5">
      <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
        <div class="tide-card p-4">
          <div class="text-xs text-[#9096A5]">待处理任务</div>
          <div class="text-2xl font-bold text-[#405CFF] mt-1">{{ queueMonitor.pending_in_redis }}</div>
        </div>
        <div class="tide-card p-4">
          <div class="text-xs text-[#9096A5]">异常积压任务</div>
          <div class="text-2xl font-bold text-red-500 mt-1">{{ queueMonitor.dead_letter_size }}</div>
        </div>
        <div class="tide-card p-4">
          <div class="text-xs text-[#9096A5]">在线 AI Worker 节点</div>
          <div class="text-2xl font-bold text-emerald-600 mt-1">{{ (queueMonitor.workers || []).length }}</div>
        </div>
      </div>

      <div class="tide-card p-5 space-y-3">
        <h3 class="text-sm font-semibold">Worker 节点心跳监控</h3>
        <el-table :data="queueMonitor.workers || []" size="small" border>
          <el-table-column prop="worker_id" label="Worker ID" width="140" />
          <el-table-column prop="hostname" label="主机名" width="140" />
          <el-table-column prop="concurrency" label="并发数" width="80" />
          <el-table-column prop="active_jobs" label="运行中" width="80" />
          <el-table-column prop="processed_total" label="累计处理" width="95" />
          <el-table-column prop="failed_total" label="失败数" width="85" />
          <el-table-column label="状态" width="90">
            <template #default="{ row }">
              <el-tag size="small" :type="row.status === 'online' ? 'success' : 'info'">{{ row.status === 'online' ? '在线' : '离线' }}</el-tag>
            </template>
          </el-table-column>
          <el-table-column prop="last_heartbeat_at" label="最后心跳时间" />
        </el-table>
      </div>

      <div class="tide-card p-5 space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <h3 class="text-sm font-semibold">全平台生成任务列表</h3>
          <div class="flex flex-wrap items-center gap-2">
            <el-input
              v-model="taskKeyword"
              size="small"
              clearable
              placeholder="搜索任务号 / 商家"
              style="width: 180px"
              @keyup.enter="() => { taskPage = 1; loadTab('tasks') }"
              @clear="() => { taskPage = 1; loadTab('tasks') }"
            />
            <el-select v-model="taskStatusFilter" size="small" clearable placeholder="全部状态" style="width: 115px" @change="() => { taskPage = 1; loadTab('tasks') }">
              <el-option label="排队中" value="queued" />
              <el-option label="处理中" value="processing" />
              <el-option label="已完成" value="succeeded" />
              <el-option label="部分成功" value="partial_success" />
              <el-option label="失败" value="failed" />
              <el-option label="已取消" value="cancelled" />
            </el-select>
            <el-button size="small" @click="loadTab('tasks')">刷新</el-button>
            <el-button size="small" type="warning" plain :loading="dispatchingOutbox" @click="handleDispatchOutbox">
              重试异常积压
            </el-button>
          </div>
        </div>
        <el-table :data="platformTasks" size="small" stripe>
          <el-table-column prop="task_no" label="任务号" width="220" />
          <el-table-column prop="tenant_name" label="商家" width="160" />
          <el-table-column label="类型" width="110">
            <template #default="{ row }">{{ taskTypeLabel(row.task_type) }}</template>
          </el-table-column>
          <el-table-column prop="model_code" label="模型" width="170" />
          <el-table-column label="状态" width="105">
            <template #default="{ row }">
              <el-tag size="small" :type="adminTaskStatusTag(row.status)">{{ adminTaskStatusLabel(row.status) }}</el-tag>
            </template>
          </el-table-column>
          <el-table-column prop="error_message" label="错误" show-overflow-tooltip />
          <el-table-column label="操作" width="140">
            <template #default="{ row }">
              <el-button v-if="['failed', 'partial_success'].includes(row.status)" text size="small" type="warning" @click="adminRetry(row.task_no)">
                重试
              </el-button>
              <el-button v-if="['queued', 'processing'].includes(row.status)" text size="small" type="danger" @click="adminCancel(row.task_no)">
                取消
              </el-button>
            </template>
          </el-table-column>
        </el-table>
        <div class="flex justify-end pt-2">
          <el-pagination
            v-model:current-page="taskPage"
            v-model:page-size="taskPageSize"
            :page-sizes="[10, 20, 50]"
            :total="taskTotal"
            layout="total, sizes, prev, pager, next"
            small
            @current-change="loadTab('tasks')"
            @size-change="() => { taskPage = 1; loadTab('tasks') }"
          />
        </div>
      </div>
    </div>

    <!-- 6. 积分与规则管理 -->
    <div v-else-if="tab === 'credits'" class="space-y-5">
      <!-- 积分快捷充值管理 -->
      <div class="tide-card p-5 space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <div>
            <h3 class="text-base font-semibold">积分快捷充值管理</h3>
            <p class="text-xs text-[#9096A5] mt-0.5">支持新增和编辑充值档位、售价、基础积分、赠送积分及上架状态，保存后实时同步到商家充值页</p>
          </div>
          <div class="flex items-center gap-2">
            <el-button size="small" @click="loadTab('credits')">刷新</el-button>
            <el-button size="small" type="primary" @click="openRechargePkgEdit(null)">新增充值包</el-button>
          </div>
        </div>
        <el-table :data="adminRechargePackages" size="small" stripe>
          <el-table-column prop="sort_order" label="排序" width="60" />
          <el-table-column label="充值包名称" min-width="150">
            <template #default="{ row }">
              <div class="font-semibold text-[#1A1D24]">{{ row.name }}</div>
              <div class="text-[11px] text-[#9096A5] font-mono">{{ row.code }}</div>
            </template>
          </el-table-column>
          <el-table-column label="售价(¥)" width="105">
            <template #default="{ row }">
              <span class="font-medium text-[#1A1D24]">¥{{ Number(row.amount).toFixed(2) }}</span>
            </template>
          </el-table-column>
          <el-table-column prop="credits" label="基础积分" width="100" />
          <el-table-column prop="bonus" label="赠送积分" width="100" />
          <el-table-column label="合计到账" width="110">
            <template #default="{ row }">
              <span class="font-semibold text-[#3E5BFF]">{{ Number(row.credits) + Number(row.bonus) }}</span>
            </template>
          </el-table-column>
          <el-table-column prop="description" label="说明" min-width="180" show-overflow-tooltip />
          <el-table-column label="状态" width="75">
            <template #default="{ row }">
              <el-tag size="small" :type="row.status === 1 ? 'success' : 'info'">{{ row.status === 1 ? '上架' : '下架' }}</el-tag>
            </template>
          </el-table-column>
          <el-table-column label="操作" width="85" fixed="right">
            <template #default="{ row }">
              <el-button text type="primary" size="small" @click="openRechargePkgEdit(row)">编辑</el-button>
            </template>
          </el-table-column>
        </el-table>
      </div>

      <div class="tide-card p-5 space-y-3">
        <h3 class="text-base font-semibold">商家积分账户</h3>
        <el-table :data="creditAccountsPager.paged.value" size="small" stripe>
          <el-table-column prop="tenant_id" label="租户ID" width="80" />
          <el-table-column prop="tenant_name" label="商家名称" />
          <el-table-column prop="available_credits" label="可用积分" width="110" />
          <el-table-column prop="frozen_credits" label="冻结积分" width="100" />
          <el-table-column prop="total_consumed" label="累计消费" width="110" />
          <el-table-column label="操作" width="120">
            <template #default="{ row }">
              <el-button size="small" type="primary" plain @click="openAdjustCredit(row.tenant_id, row.tenant_name)">调账</el-button>
            </template>
          </el-table-column>
        </el-table>
        <div class="flex justify-end pt-1">
          <el-pagination
            v-model:current-page="creditAccountsPager.page.value"
            v-model:page-size="creditAccountsPager.pageSize.value"
            :page-sizes="[10, 20, 50]"
            :total="creditAccountsPager.total.value"
            layout="total, sizes, prev, pager, next"
            small
          />
        </div>
      </div>

      <div class="tide-card p-5 space-y-3">
        <h3 class="text-sm font-semibold">最近全平台积分流水</h3>
        <el-table :data="creditTxPager.paged.value" size="small">
          <el-table-column prop="tx_no" label="流水号" width="210" />
          <el-table-column prop="tenant_name" label="商家" width="150" />
          <el-table-column label="类型" width="110">
            <template #default="{ row }">
              <el-tag size="small" effect="plain">{{ adminTxTypeLabel(row.tx_type) }}</el-tag>
            </template>
          </el-table-column>
          <el-table-column prop="amount" label="变动" width="80" />
          <el-table-column prop="balance_after" label="余额" width="85" />
          <el-table-column prop="remark" label="备注" show-overflow-tooltip />
          <el-table-column prop="created_at" label="时间" width="160" />
        </el-table>
        <div class="flex justify-end pt-1">
          <el-pagination
            v-model:current-page="creditTxPager.page.value"
            v-model:page-size="creditTxPager.pageSize.value"
            :page-sizes="[10, 20, 50]"
            :total="creditTxPager.total.value"
            layout="total, sizes, prev, pager, next"
            small
          />
        </div>
      </div>
    </div>

    <!-- 7. 财务对账 + 支付订单 + 电子发票审核 -->
    <div v-else-if="tab === 'orders'" class="space-y-4">
      <div v-if="financeReport" class="tide-card p-5 space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <div>
            <h3 class="text-base font-semibold">财务对账与模型成本核算（近 30 天）</h3>
            <p class="text-xs text-[#9096A5] mt-0.5">{{ financeReport.revenue_summary?.cost_disclaimer }}</p>
          </div>
          <div class="flex flex-wrap items-center gap-2">
            <el-tag v-if="marginAudit" size="small" :type="marginAudit.healthy ? 'success' : 'danger'">
              {{ marginAudit.healthy ? `最低毛利 ${(Number(marginAudit.min_observed_margin || 0) * 100).toFixed(1)}%` : `毛利预警 (${marginAudit.violation_count})` }}
            </el-tag>
            <el-tag size="small" :type="financeReport.ledger_audit?.healthy ? 'success' : 'danger'">
              {{ financeReport.ledger_audit?.healthy ? '积分账本核对一致' : `账本异常 (${financeReport.ledger_audit?.mismatch_count})` }}
            </el-tag>
            <el-button size="small" :loading="reconcilingOrders" @click="runReconcilePending">巡检补单与待核对退款</el-button>
            <el-button size="small" type="primary" plain @click="exportFinanceCsv">导出对账 CSV</el-button>
          </div>
        </div>
        <div class="grid grid-cols-2 md:grid-cols-5 gap-3">
          <div class="p-3 rounded-xl bg-[#FAFBFD] border border-[#ECEEF4]">
            <div class="text-[11px] text-[#8C93A4]">总实收金额</div>
            <div class="text-base font-bold text-[#1A1D24] mt-0.5">¥{{ financeReport.revenue_summary?.gross_revenue_cny ?? 0 }}</div>
          </div>
          <div class="p-3 rounded-xl bg-[#FAFBFD] border border-[#ECEEF4]">
            <div class="text-[11px] text-[#8C93A4]">原路退款金额</div>
            <div class="text-base font-bold text-amber-600 mt-0.5">¥{{ financeReport.revenue_summary?.refunded_amount_cny ?? 0 }}</div>
          </div>
          <div class="p-3 rounded-xl bg-[#FAFBFD] border border-[#ECEEF4]">
            <div class="text-[11px] text-[#8C93A4]">净营收</div>
            <div class="text-base font-bold text-emerald-600 mt-0.5">¥{{ financeReport.revenue_summary?.net_revenue_cny ?? 0 }}</div>
          </div>
          <div class="p-3 rounded-xl bg-[#FAFBFD] border border-[#ECEEF4]">
            <div class="text-[11px] text-[#8C93A4]">估算模型成本</div>
            <div class="text-base font-bold text-[#3E5BFF] mt-0.5">¥{{ financeReport.revenue_summary?.estimated_model_cost ?? 0 }}</div>
          </div>
          <div class="p-3 rounded-xl bg-[#FAFBFD] border border-[#ECEEF4]">
            <div class="text-[11px] text-[#8C93A4]">核对租户账本数</div>
            <div class="text-base font-bold text-[#1A1D24] mt-0.5">{{ financeReport.ledger_audit?.checked_accounts ?? 0 }} 户</div>
          </div>
        </div>
      </div>

      <div class="tide-card p-5 space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <h3 class="text-base font-semibold">全平台支付交易与退款管理</h3>
          <div class="flex flex-wrap items-center gap-2">
            <el-input v-model="orderKeyword" size="small" clearable placeholder="搜索订单号 / 商家" style="width: 190px" />
            <el-select v-model="orderStatusFilter" size="small" clearable placeholder="全部状态" style="width: 110px">
              <el-option label="已支付" value="paid" />
              <el-option label="待支付" value="pending" />
              <el-option label="已退款" value="refunded" />
              <el-option label="支付失败" value="failed" />
            </el-select>
          </div>
        </div>
        <el-table :data="paymentsPager.paged.value" size="small" stripe>
          <el-table-column prop="order_no" label="订单号" width="220" />
          <el-table-column prop="tenant_name" label="商家" width="160" />
          <el-table-column label="类型" width="100">
            <template #default="{ row }">{{ row.order_type === 'membership' ? '订阅套餐' : '积分充值' }}</template>
          </el-table-column>
          <el-table-column prop="amount" label="金额(¥)" width="100" />
          <el-table-column label="渠道" width="100">
            <template #default="{ row }">{{ paymentChannelLabel(row.channel) }}</template>
          </el-table-column>
          <el-table-column label="状态" width="100">
            <template #default="{ row }">
              <el-tag size="small" :type="adminOrderStatusTag(row.status)">{{ adminOrderStatusLabel(row.status) }}</el-tag>
            </template>
          </el-table-column>
          <el-table-column prop="paid_at" label="支付时间" width="160" />
          <el-table-column label="操作" width="150" fixed="right">
            <template #default="{ row }">
              <el-button v-if="row.status === 'pending'" text type="primary" size="small" @click="syncOrder(row.order_no)">主动查单</el-button>
              <el-button v-if="row.status === 'succeeded' || row.status === 'paid'" text type="danger" size="small" @click="refundOrder(row.order_no)">原路退款</el-button>
            </template>
          </el-table-column>
        </el-table>
        <div class="flex justify-end pt-1">
          <el-pagination
            v-model:current-page="paymentsPager.page.value"
            v-model:page-size="paymentsPager.pageSize.value"
            :page-sizes="[10, 20, 50]"
            :total="paymentsPager.total.value"
            layout="total, sizes, prev, pager, next"
            small
          />
        </div>
      </div>

      <div class="tide-card p-5 space-y-3">
        <div class="flex items-center justify-between">
          <div>
            <h3 class="text-base font-semibold">商家电子发票审核</h3>
            <p class="text-xs text-[#9096A5]">审核通过后将自动发送站内通知并记录发票号码/链接</p>
          </div>
          <el-button size="small" @click="loadTab('orders')">刷新</el-button>
        </div>
        <el-table :data="invoicesPager.paged.value" size="small" stripe empty-text="暂无商家开票申请">
          <el-table-column prop="invoice_no" label="申请编号" width="190" />
          <el-table-column prop="tenant_name" label="商家" width="140" />
          <el-table-column prop="order_no" label="关联订单" width="200" />
          <el-table-column prop="amount" label="金额(¥)" width="90" />
          <el-table-column label="类型" width="90">
            <template #default="{ row }">{{ row.invoice_type === 'special' ? '专票' : '普票' }}</template>
          </el-table-column>
          <el-table-column prop="title" label="发票抬头" min-width="150" />
          <el-table-column prop="tax_id" label="税号" width="160" />
          <el-table-column prop="receiver_email" label="收票邮箱" width="160" />
          <el-table-column label="状态" width="90">
            <template #default="{ row }">
              <el-tag :type="row.status === 'issued' ? 'success' : row.status === 'rejected' ? 'danger' : 'warning'" size="small">
                {{ row.status === 'issued' ? '已开票' : row.status === 'rejected' ? '已驳回' : '待审核' }}
              </el-tag>
            </template>
          </el-table-column>
          <el-table-column label="操作" width="150" fixed="right">
            <template #default="{ row }">
              <template v-if="row.status === 'pending'">
                <el-button text type="primary" size="small" @click="handleReviewInvoice(row, 'issued')">开票</el-button>
                <el-button text type="danger" size="small" @click="handleReviewInvoice(row, 'rejected')">驳回</el-button>
              </template>
              <span v-else class="text-xs text-[#9096A5]">{{ row.invoice_code || row.reject_reason || '已处理' }}</span>
            </template>
          </el-table-column>
        </el-table>
        <div class="flex justify-end pt-1">
          <el-pagination
            v-model:current-page="invoicesPager.page.value"
            v-model:page-size="invoicesPager.pageSize.value"
            :page-sizes="[10, 20, 50]"
            :total="invoicesPager.total.value"
            layout="total, sizes, prev, pager, next"
            small
          />
        </div>
      </div>
    </div>

    <!-- 8. 支付渠道配置 + 订阅套餐管理 + 积分快捷充值管理 -->
    <div v-else-if="tab === 'payments'" class="space-y-4">
      <div class="tide-card p-5 space-y-4">
        <div class="flex items-center justify-between">
          <div>
            <h3 class="text-base font-semibold">支付渠道配置</h3>
            <p class="text-xs text-[#9096A5] mt-0.5">支持微信支付、支付宝、Stripe 与沙箱支付；启用生产渠道后商家收银台将自动切换</p>
          </div>
          <el-button size="small" @click="loadTab('payments')">刷新</el-button>
        </div>
        <el-table :data="paymentChannels" size="small" border>
          <el-table-column prop="code" label="渠道编码" width="110" />
          <el-table-column prop="name" label="渠道名称" width="190" />
          <el-table-column prop="driver" label="驱动" width="130" />
          <el-table-column prop="app_id" label="AppID / PubKey" min-width="150" show-overflow-tooltip />
          <el-table-column prop="secret_masked" label="商户密钥" width="140" />
          <el-table-column label="状态" width="150">
            <template #default="{ row }">
              <el-tag size="small" :type="row.is_enabled ? 'success' : 'info'">{{ row.is_enabled ? '已启用' : '未启用' }}</el-tag>
              <el-tag v-if="row.is_default" size="small" type="primary" class="ml-1">默认</el-tag>
            </template>
          </el-table-column>
          <el-table-column label="操作" width="110" fixed="right">
            <template #default="{ row }">
              <el-button size="small" type="primary" plain @click="openChannelEdit(row)">配置</el-button>
            </template>
          </el-table-column>
        </el-table>
      </div>
    </div>

    <!-- 8.5 套餐管理 -->
    <div v-else-if="tab === 'plans'" class="space-y-4">
      <div class="tide-card p-5 space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <div>
            <h3 class="text-base font-semibold">订阅套餐管理</h3>
            <p class="text-xs text-[#9096A5] mt-0.5">支持编辑各版本价格、周期、积分、图片/视频额度、并发、席位、存储、模型权限与权益文案，保存后同步生效至官网与订购页</p>
          </div>
          <div class="flex items-center gap-2">
            <el-button size="small" @click="loadTab('plans')">刷新</el-button>
            <el-button size="small" type="primary" @click="openPlanEdit(null)">新增套餐</el-button>
          </div>
        </div>
        <el-table :data="adminPlans" size="small" stripe>
          <el-table-column prop="sort_order" label="排序" width="60" />
          <el-table-column label="套餐名称" min-width="150">
            <template #default="{ row }">
              <div class="font-semibold text-[#1A1D24]">{{ row.name }}</div>
              <div class="text-[11px] text-[#9096A5] font-mono">{{ row.code }}</div>
            </template>
          </el-table-column>
          <el-table-column label="月付 / 年付(¥)" width="145">
            <template #default="{ row }">
              <span class="font-medium">¥{{ row.price_monthly }}</span> / <span class="text-[#3E5BFF] font-medium">¥{{ row.price_yearly }}</span>
            </template>
          </el-table-column>
          <el-table-column prop="duration_days" label="周期(天)" width="80" />
          <el-table-column prop="monthly_credits" label="每月积分" width="90" />
          <el-table-column label="图片 / 视频额度" width="120">
            <template #default="{ row }">{{ row.image_quota }} / {{ row.video_quota }}</template>
          </el-table-column>
          <el-table-column label="并发 / 席位 / 存储" width="145">
            <template #default="{ row }">
              {{ row.max_concurrency }}并发 · {{ row.max_team_members }}人 · {{ row.storage_quota_gb }}GB
            </template>
          </el-table-column>
          <el-table-column label="单文件上限" width="90">
            <template #default="{ row }">{{ row.max_upload_mb }} MB</template>
          </el-table-column>
          <el-table-column label="状态" width="75">
            <template #default="{ row }">
              <el-tag size="small" :type="row.status === 1 ? 'success' : 'info'">{{ row.status === 1 ? '上架' : '下架' }}</el-tag>
            </template>
          </el-table-column>
          <el-table-column label="操作" width="85" fixed="right">
            <template #default="{ row }">
              <el-button text type="primary" size="small" @click="openPlanEdit(row)">编辑</el-button>
            </template>
          </el-table-column>
        </el-table>
      </div>
    </div>

    <!-- 8.6 模版管理 -->
    <div v-else-if="tab === 'templates'" class="space-y-4">
      <div class="tide-card p-5 space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-3">
          <div>
            <h3 class="text-base font-semibold">官方模版库管理</h3>
            <p class="text-xs text-[#9096A5] mt-0.5">统一维护 AI 图片与 AI 视频的官方精选模版、样片封面与默认参数，保存后实时同步至商家创作工作台</p>
          </div>
          <div class="flex flex-wrap items-center gap-2">
            <el-select v-model="adminTemplateCategory" size="small" clearable placeholder="全部分类" style="width: 120px" @change="loadTab('templates')">
              <el-option label="AI 图片" value="image_gen" />
              <el-option label="AI 视频" value="video" />
              <el-option label="商品套图" value="product_set" />
              <el-option label="详情长图" value="detail_page" />
              <el-option label="爆款复刻" value="replicate" />
            </el-select>
            <el-input
              v-model="adminTemplateKeyword"
              size="small"
              clearable
              placeholder="搜索标题/风格/平台"
              style="width: 170px"
              @keyup.enter="loadTab('templates')"
              @clear="loadTab('templates')"
            />
            <el-button size="small" @click="loadTab('templates')">刷新</el-button>
            <el-button size="small" type="primary" @click="openAdminTemplateEdit(null)">新增官方模版</el-button>
          </div>
        </div>

        <el-table :data="adminTemplatesPager.paged.value" size="small" stripe>
          <el-table-column label="封面" width="76">
            <template #default="{ row }">
              <img
                v-if="row.cover_url"
                :src="row.cover_url"
                class="w-12 h-9 rounded-lg object-cover border border-[#E5E8F0]"
              />
              <div v-else class="w-12 h-9 rounded-lg bg-[#F2F4F8] text-[10px] text-[#9096A5] flex items-center justify-center">无图</div>
            </template>
          </el-table-column>
          <el-table-column label="模版名称" min-width="180">
            <template #default="{ row }">
              <div class="font-semibold text-[#1A1D24]">{{ row.title }}</div>
              <div v-if="row.description" class="text-[11px] text-[#9096A5] line-clamp-1">{{ row.description }}</div>
            </template>
          </el-table-column>
          <el-table-column label="分类" width="95">
            <template #default="{ row }">
              <el-tag size="small" :type="row.category === 'video' ? 'warning' : 'primary'" effect="plain">
                {{ templateCategoryLabel(row.category) }}
              </el-tag>
            </template>
          </el-table-column>
          <el-table-column prop="style_tag" label="风格标签" width="110" />
          <el-table-column prop="platform_tag" label="适用平台" width="105" />
          <el-table-column prop="usage_count" label="引用次数" width="85" />
          <el-table-column label="状态" width="110">
            <template #default="{ row }">
              <el-tag size="small" :type="row.status === 1 ? 'success' : 'info'">{{ row.status === 1 ? '上架' : '下架' }}</el-tag>
              <el-tag v-if="row.is_featured === 1" size="small" type="warning" class="ml-1">精选</el-tag>
            </template>
          </el-table-column>
          <el-table-column label="操作" width="120" fixed="right">
            <template #default="{ row }">
              <el-button text type="primary" size="small" @click="openAdminTemplateEdit(row)">编辑</el-button>
              <el-button text type="danger" size="small" @click="removeAdminTemplate(row)">删除</el-button>
            </template>
          </el-table-column>
        </el-table>

        <div class="flex justify-end pt-1">
          <el-pagination
            v-model:current-page="adminTemplatesPager.page.value"
            v-model:page-size="adminTemplatesPager.pageSize.value"
            :page-sizes="[10, 20, 50]"
            :total="adminTemplatesPager.total.value"
            layout="total, sizes, prev, pager, next"
            small
          />
        </div>
      </div>
    </div>

    <!-- 9. 系统设置（一体化选项卡卡片 + 底部保存栏） -->
    <div v-else-if="tab === 'settings'" class="max-w-[1360px] mx-auto">
      <div class="bg-white rounded-2xl border border-[#ECEEF4] shadow-[0_2px_10px_rgba(32,35,43,0.02)] overflow-hidden">
        <!-- 顶部横向选项卡 -->
        <div class="px-5 pt-2.5 flex items-center gap-1 overflow-x-auto border-b border-[#F0F2F7] bg-white">
          <button
            v-for="grp in settingGroups"
            :key="grp.key"
            class="px-4 py-2.5 text-[13.5px] whitespace-nowrap border-b-2 transition"
            :class="
              activeSettingGroup === grp.key
                ? 'border-[#3E5BFF] text-[#3E5BFF] font-semibold bg-white rounded-t-xl'
                : 'border-transparent text-[#6D7485] hover:text-[#1A1D24]'
            "
            @click="selectSettingTab(grp.key)"
          >
            {{ grp.label }}
          </button>
        </div>

        <!-- 表单内容区 -->
        <div v-if="activeSettingGroup === 'pricing'" class="divide-y divide-[#ECEEF4]">
          <!-- 体验与签到赠送积分规则 -->
          <section v-if="(settingsData.credit_rules || []).length > 0">
            <div class="px-6 pt-5 pb-3">
              <h4 class="text-sm font-semibold text-[#1A1D24]">体验与签到积分赠送</h4>
              <p class="text-xs text-[#8C93A4] mt-0.5">控制新注册商家是否赠送体验积分与具体额度，保存后对新注册立即生效</p>
            </div>
            <div class="divide-y divide-[#F0F2F7]">
              <div
                v-for="rule in settingsData.credit_rules"
                :key="rule.rule_code"
                class="px-6 py-3.5 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2.5 hover:bg-[#FAFBFD]/60 transition"
              >
                <div class="min-w-0">
                  <div class="text-[13.5px] font-medium text-[#1A1D24]">{{ rule.name }}</div>
                  <div class="text-xs text-[#8C93A4] mt-0.5">{{ rule.description }}</div>
                </div>
                <div class="flex items-center gap-3 shrink-0">
                  <el-switch
                    v-model="rule.status"
                    :active-value="1"
                    :inactive-value="0"
                    inline-prompt
                    active-text="开启"
                    inactive-text="关闭"
                  />
                  <el-input-number
                    v-model="rule.credits_amount"
                    :min="0"
                    :max="100000"
                    :step="10"
                    :disabled="Number(rule.status) !== 1"
                    controls-position="right"
                    style="width: 140px"
                  />
                  <span class="text-xs text-[#8C93A4] w-8">积分</span>
                </div>
              </div>
            </div>
          </section>

          <!-- AI 图片生成扣费标准 -->
          <section>
            <div class="px-6 pt-5 pb-3 flex items-center justify-between flex-wrap gap-2">
              <div>
                <h4 class="text-sm font-semibold text-[#1A1D24]">AI 图片生成扣费标准</h4>
                <p class="text-xs text-[#8C93A4] mt-0.5">按模型、创作类型与输出清晰度设置单张图片扣除的积分数量，保存后立即生效</p>
              </div>
              <el-checkbox v-model="showSandboxPrices" size="small">显示测试通道</el-checkbox>
            </div>
            <div v-if="visibleImagePrices.length === 0" class="py-8">
              <el-empty description="暂无图片计费项" :image-size="60" />
            </div>
            <div v-else class="divide-y divide-[#F0F2F7]">
              <div
                v-for="row in visibleImagePrices"
                :key="row.id"
                class="px-6 py-3.5 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2.5 hover:bg-[#FAFBFD]/60 transition"
              >
                <div class="min-w-0 flex items-center flex-wrap gap-2">
                  <span class="text-[13.5px] font-medium text-[#1A1D24]">{{ row.display_name }}</span>
                  <span class="px-2 py-0.5 rounded-md bg-[#F2F4F9] text-xs text-[#4B5262]">{{ taskTypeLabel(row.task_type) }}</span>
                  <span class="px-2 py-0.5 rounded-md bg-[#EEF1FF] text-xs font-medium text-[#3E5BFF]">{{ row.resolution }}</span>
                  <span v-if="Number(row.is_sandbox) === 1" class="px-2 py-0.5 rounded-md bg-amber-50 text-[11px] text-amber-700">测试通道</span>
                  <span
                    v-if="isPriceDirty(row)"
                    class="w-1.5 h-1.5 rounded-full bg-amber-500 inline-block"
                    title="已修改未保存"
                  />
                </div>
                <div class="flex items-center gap-2 shrink-0">
                  <el-input-number
                    v-model="row.credits_per_unit"
                    :min="1"
                    :max="10000"
                    :step="1"
                    controls-position="right"
                    style="width: 150px"
                  />
                  <span class="text-xs text-[#8C93A4] w-14">积分 / 张</span>
                </div>
              </div>
            </div>
          </section>

          <!-- AI 视频生成扣费标准 -->
          <section>
            <div class="px-6 pt-5 pb-3">
              <h4 class="text-sm font-semibold text-[#1A1D24]">AI 视频生成扣费标准</h4>
              <p class="text-xs text-[#8C93A4] mt-0.5">视频按每 5 秒为一个计费单位向上取整（例如 8 秒视频按 2 个计费单位扣除），保存后立即生效</p>
            </div>
            <div v-if="visibleVideoPrices.length === 0" class="py-8">
              <el-empty description="暂无视频计费项" :image-size="60" />
            </div>
            <div v-else class="divide-y divide-[#F0F2F7]">
              <div
                v-for="row in visibleVideoPrices"
                :key="row.id"
                class="px-6 py-3.5 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2.5 hover:bg-[#FAFBFD]/60 transition"
              >
                <div class="min-w-0 flex items-center flex-wrap gap-2">
                  <span class="text-[13.5px] font-medium text-[#1A1D24]">{{ row.display_name }}</span>
                  <span class="px-2 py-0.5 rounded-md bg-[#EEF1FF] text-xs font-medium text-[#3E5BFF]">{{ row.resolution }}</span>
                  <span v-if="Number(row.is_sandbox) === 1" class="px-2 py-0.5 rounded-md bg-amber-50 text-[11px] text-amber-700">测试通道</span>
                  <span
                    v-if="isPriceDirty(row)"
                    class="w-1.5 h-1.5 rounded-full bg-amber-500 inline-block"
                    title="已修改未保存"
                  />
                </div>
                <div class="flex items-center gap-2 shrink-0">
                  <el-input-number
                    v-model="row.credits_per_unit"
                    :min="1"
                    :max="10000"
                    :step="5"
                    controls-position="right"
                    style="width: 150px"
                  />
                  <span class="text-xs text-[#8C93A4] w-14">积分 / 5秒</span>
                </div>
              </div>
            </div>
          </section>
        </div>

        <div v-else-if="visibleSettingGroups.length === 0" class="py-12">
          <el-empty description="未找到匹配的设置项" />
        </div>

        <div v-else class="divide-y divide-[#ECEEF4]">
          <section v-for="grp in visibleSettingGroups" :key="grp.key">
            <div v-if="settingKeyword.trim() || grp.desc" class="px-6 pt-5 pb-2">
              <h4 v-if="settingKeyword.trim()" class="text-sm font-semibold text-[#1A1D24] mb-0.5">{{ grp.label }}</h4>
              <p v-if="grp.desc" class="text-xs text-[#8C93A4]">{{ grp.desc }}</p>
            </div>

            <div class="divide-y divide-[#F0F2F7]">
              <div
                v-for="row in grp.items"
                :key="row.config_key"
                class="px-6 py-4 flex flex-col gap-2.5 hover:bg-[#FAFBFD]/60 transition"
                :class="isLongTextConfig(row) ? '' : 'sm:flex-row sm:items-center sm:justify-between'"
              >
                <div class="min-w-0 space-y-0.5" :class="isLongTextConfig(row) ? '' : 'sm:max-w-[46%]'">
                  <div class="flex items-center gap-2">
                    <span class="text-[13.5px] font-medium text-[#1A1D24]">
                      {{ configLabel(row) }}
                    </span>
                    <span
                      v-if="isConfigDirty(row)"
                      class="w-1.5 h-1.5 rounded-full bg-amber-500 inline-block"
                      title="已修改未保存"
                    />
                  </div>
                  <p v-if="configHelperHint(row.config_key)" class="text-xs text-[#9096A5] leading-relaxed">
                    {{ configHelperHint(row.config_key) }}
                  </p>
                </div>

                <!-- 智能类型控件：Logo 上传 / 下拉 / 开关 / 数字 / 多行文本 / 密钥 / 单行输入 -->
                <div :class="isLongTextConfig(row) ? 'w-full' : 'w-full sm:w-[380px] flex items-center sm:justify-end'">
                  <div v-if="row.config_key === 'site_logo'" class="flex items-center gap-3 w-full sm:justify-end">
                    <div class="h-11 min-w-[108px] max-w-[180px] px-3 rounded-xl border border-[#E5E8F0] bg-[#FAFBFD] flex items-center justify-center overflow-hidden">
                      <img
                        v-if="row.config_value && !logoImgError"
                        :src="row.config_value"
                        alt="品牌 Logo"
                        class="max-h-8 max-w-full object-contain"
                        @error="logoImgError = true"
                      />
                      <span v-else class="text-sm font-extrabold tracking-tight text-[#3E5BFF]">TIDE</span>
                    </div>
                    <input
                      ref="logoFileInput"
                      type="file"
                      accept=".png,.jpg,.jpeg,.webp"
                      class="hidden"
                      @change="(e: Event) => onLogoFileChange(e, row)"
                    />
                    <el-button type="primary" plain :loading="uploadingLogo" @click="triggerLogoUpload">
                      上传 Logo
                    </el-button>
                    <el-button
                      v-if="row.config_value && row.config_value !== '/logo-tide.svg'"
                      text
                      @click="resetBrandLogo(row)"
                    >
                      恢复默认
                    </el-button>
                  </div>

                  <el-select
                    v-else-if="settingSelectOptions[row.config_key]"
                    v-model="row.config_value"
                    class="w-full"
                    placeholder="请选择"
                  >
                    <el-option
                      v-for="opt in settingSelectOptions[row.config_key]"
                      :key="opt.value"
                      :label="opt.label"
                      :value="opt.value"
                    />
                  </el-select>

                  <div v-else-if="row.value_type === 'boolean'" class="flex items-center gap-2.5">
                    <span class="text-xs" :class="isBoolTrue(row.config_value) ? 'text-[#3E5BFF] font-medium' : 'text-[#9096A5]'">
                      {{ isBoolTrue(row.config_value) ? '已开启' : '已关闭' }}
                    </span>
                    <el-switch
                      :model-value="isBoolTrue(row.config_value)"
                      @update:model-value="(val: string | number | boolean) => setBoolValue(row, Boolean(val))"
                    />
                  </div>

                  <div
                    v-else-if="row.value_type === 'number' || row.value_type === 'integer'"
                    class="flex items-center gap-2 w-full sm:w-auto"
                  >
                    <el-input-number
                      :model-value="Number(row.config_value || 0)"
                      :min="0"
                      controls-position="right"
                      style="width: 170px"
                      @update:model-value="(val: number | undefined) => (row.config_value = String(val ?? 0))"
                    />
                    <span v-if="configUnit(row.config_key)" class="text-xs text-[#8C93A4] shrink-0">
                      {{ configUnit(row.config_key) }}
                    </span>
                  </div>

                  <el-input
                    v-else-if="isLongTextConfig(row)"
                    v-model="row.config_value"
                    type="textarea"
                    :rows="2"
                    :placeholder="configPlaceholder(row.config_key)"
                  />

                  <el-input
                    v-else-if="row.value_type === 'secret'"
                    v-model="row.config_value"
                    type="password"
                    show-password
                    :placeholder="row.has_secret ? `已加密保存 (${row.secret_masked || '****'})，留空保持不变` : configPlaceholder(row.config_key)"
                  />

                  <el-input
                    v-else
                    v-model="row.config_value"
                    :placeholder="configPlaceholder(row.config_key)"
                  />
                </div>
              </div>
            </div>
          </section>
        </div>

        <!-- 对象存储过期文件清理面板 -->
        <div v-if="activeSettingGroup === 'storage'" class="mx-6 mb-5 p-4 rounded-xl bg-[#FAFBFD] border border-[#E8EAF0] flex flex-wrap items-center justify-between gap-3">
          <div class="text-xs">
            <div class="font-semibold text-[#20232B]">过期已删除文件清理</div>
            <div class="text-[#7D8496] mt-0.5">清理软删除超过 30 天的本地与云对象存储（OSS / COS / S3）文件并释放配额</div>
          </div>
          <div class="flex items-center gap-2">
            <el-button size="small" :loading="runningStorageGc" @click="runStorageGc(true)">演练预览</el-button>
            <el-button size="small" type="danger" plain :loading="runningStorageGc" @click="runStorageGc(false)">立即清理 30 天前文件</el-button>
          </div>
        </div>

        <!-- 表单最底部居中保存按钮 -->
        <div class="px-6 py-5 border-t border-[#F0F2F7] bg-[#FAFBFD] flex items-center justify-center">
          <el-button type="primary" class="min-w-[140px]" :loading="savingConfigs" @click="saveConfigs">
            保存设置
          </el-button>
        </div>
      </div>
    </div>

    <!-- 10. 日志管理（内容安全审核与生产告警巡检 + 操作审计日志） -->
    <div v-else-if="tab === 'logs'" class="space-y-5">
      <div class="tide-card p-5 space-y-4">
        <div class="flex items-center justify-between flex-wrap gap-2">
          <div>
            <h3 class="text-base font-semibold">内容安全审核与生产告警巡检</h3>
            <p class="text-xs text-[#9096A5] mt-0.5">实时监控队列积压、1 小时失败率、异常未投递任务与违规词拦截；支持配置飞书/钉钉/企业微信群通知机器人</p>
          </div>
          <div class="flex items-center gap-2">
            <el-button size="small" @click="loadTab('logs')">刷新巡检</el-button>
            <el-button size="small" type="primary" plain :loading="testingAlert" @click="handleTestAlert">发送测试告警</el-button>
          </div>
        </div>

        <div v-if="alertsData" class="grid grid-cols-2 md:grid-cols-5 gap-3">
          <div class="p-3 rounded-xl bg-[#F8F9FC] border border-[#E8EAF0]">
            <div class="text-[11px] text-[#9096A5]">任务队列状态</div>
            <div class="text-base font-bold mt-1" :class="alertsData.metrics?.redis_ok ? 'text-emerald-600' : 'text-red-500'">
              {{ alertsData.metrics?.redis_ok ? '正常' : '异常' }}
            </div>
          </div>
          <div class="p-3 rounded-xl bg-[#F8F9FC] border border-[#E8EAF0]">
            <div class="text-[11px] text-[#9096A5]">当前队列积压</div>
            <div class="text-base font-bold mt-1 text-[#20232B]">
              {{ alertsData.metrics?.queue_backlog ?? 0 }}
              <span class="text-[11px] font-normal text-[#9096A5]">/ 阈值 {{ alertsData.thresholds?.queue_backlog }}</span>
            </div>
          </div>
          <div class="p-3 rounded-xl bg-[#F8F9FC] border border-[#E8EAF0]">
            <div class="text-[11px] text-[#9096A5]">近 1 小时失败率</div>
            <div class="text-base font-bold mt-1 text-[#20232B]">
              {{ alertsData.metrics?.failure_rate_pct ?? 0 }}%
              <span class="text-[11px] font-normal text-[#9096A5]">/ 阈值 {{ alertsData.thresholds?.failure_rate }}%</span>
            </div>
          </div>
          <div class="p-3 rounded-xl bg-[#F8F9FC] border border-[#E8EAF0]">
            <div class="text-[11px] text-[#9096A5]">异常未投递任务</div>
            <div class="text-base font-bold mt-1" :class="(alertsData.metrics?.dead_outbox_count ?? 0) > 0 ? 'text-red-500' : 'text-emerald-600'">
              {{ alertsData.metrics?.dead_outbox_count ?? 0 }}
            </div>
          </div>
          <div class="p-3 rounded-xl bg-[#F8F9FC] border border-[#E8EAF0]">
            <div class="text-[11px] text-[#9096A5]">24h 内容安全拦截</div>
            <div class="text-base font-bold mt-1 text-[#405CFF]">{{ alertsData.metrics?.safety_blocked_24h ?? 0 }} 次</div>
          </div>
        </div>

        <el-alert
          v-for="(a, idx) in alertsData?.active_alerts || []"
          :key="idx"
          :type="a.level === 'critical' ? 'error' : 'warning'"
          show-icon
          :closable="false"
          :title="`[${a.code}] ${a.message}`"
        />

        <div class="space-y-2">
          <div class="text-xs font-semibold text-[#20232B]">内容安全拦截审计日志</div>
          <el-table :data="safetyLogsPager.paged.value" size="small" border empty-text="暂无违规拦截记录">
            <el-table-column prop="created_at" label="拦截时间" width="165" />
            <el-table-column prop="tenant_name" label="商家" width="130" />
            <el-table-column prop="username" label="操作用户" width="110" />
            <el-table-column prop="scene" label="场景" width="100" />
            <el-table-column prop="matched_rule" label="命中规则" width="170" />
            <el-table-column prop="content_excerpt" label="拦截内容摘要" show-overflow-tooltip />
          </el-table>
          <div class="flex justify-end pt-1">
            <el-pagination
              v-model:current-page="safetyLogsPager.page.value"
              v-model:page-size="safetyLogsPager.pageSize.value"
              :page-sizes="[10, 20, 50]"
              :total="safetyLogsPager.total.value"
              layout="total, sizes, prev, pager, next"
              small
            />
          </div>
        </div>
      </div>

      <div class="tide-card p-5 space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <div>
            <h3 class="text-base font-semibold">操作审计日志</h3>
            <p class="text-xs text-[#9096A5] mt-0.5">记录全平台关键业务请求、管理后台操作与响应耗时</p>
          </div>
          <div class="flex items-center gap-2">
            <el-input v-model="logKeyword" size="small" clearable placeholder="按操作人 / 模块 / 动作 / IP 筛选" style="width: 230px" />
            <el-button size="small" @click="loadTab('logs')">刷新</el-button>
          </div>
        </div>
        <el-table :data="opLogsPager.paged.value" size="small" stripe>
          <el-table-column label="操作人" width="120">
            <template #default="{ row }">
              {{ row.operator_nickname || row.operator_username || (row.user_id ? `用户#${row.user_id}` : '系统') }}
            </template>
          </el-table-column>
          <el-table-column prop="module" label="模块" width="120" />
          <el-table-column prop="action" label="动作" min-width="240" show-overflow-tooltip />
          <el-table-column prop="ip" label="IP" width="125" />
          <el-table-column prop="response_code" label="HTTP" width="75" />
          <el-table-column prop="duration_ms" label="耗时(ms)" width="90" />
          <el-table-column prop="created_at" label="时间" width="165" />
        </el-table>
        <div class="flex justify-end pt-1">
          <el-pagination
            v-model:current-page="opLogsPager.page.value"
            v-model:page-size="opLogsPager.pageSize.value"
            :page-sizes="[10, 20, 50]"
            :total="opLogsPager.total.value"
            layout="total, sizes, prev, pager, next"
            small
          />
        </div>
      </div>
    </div>

    <!-- 服务商 API Key 编辑弹窗 -->
    <el-dialog v-model="providerDialog" title="配置 AI 服务商密钥（加密存库）" width="520px">
      <el-form :model="providerForm" label-position="top">
        <el-form-item label="服务商名称">
          <el-input v-model="providerForm.name" />
        </el-form-item>
        <el-form-item label="API Base URL">
          <el-input v-model="providerForm.api_base_url" placeholder="例如：https://ark.cn-beijing.volces.com/api/v3" />
        </el-form-item>
        <el-form-item label="新 API Key（留空则保留现有加密密钥）">
          <el-input v-model="providerForm.api_key" type="password" show-password placeholder="输入新的 API Key，保存后服务端自动加密存储" />
        </el-form-item>
        <div class="grid grid-cols-2 gap-3">
          <el-form-item label="并发限制"><el-input-number v-model="providerForm.max_concurrency" :min="1" :max="100" /></el-form-item>
          <el-form-item label="超时(秒)"><el-input-number v-model="providerForm.timeout_seconds" :min="10" :max="600" /></el-form-item>
        </div>
      </el-form>
      <template #footer>
        <el-button @click="providerDialog = false">取消</el-button>
        <el-button type="primary" @click="saveProvider">安全保存</el-button>
      </template>
    </el-dialog>

    <!-- 编辑 / 新增订阅套餐全项弹窗 -->
    <el-dialog v-model="planDialog" :title="planForm.id ? `编辑订阅套餐 - ${planForm.name}` : '新增订阅套餐'" width="680px">
      <el-form :model="planForm" label-position="top" size="default">
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
          <el-form-item label="套餐编码 *">
            <el-input v-model="planForm.code" :disabled="Boolean(planForm.id)" placeholder="如 starter / pro" />
          </el-form-item>
          <el-form-item label="套餐名称 *">
            <el-input v-model="planForm.name" placeholder="如 专业版" />
          </el-form-item>
          <el-form-item label="排序权重（越小越靠前）">
            <el-input-number v-model="planForm.sort_order" :min="0" class="!w-full" />
          </el-form-item>
        </div>

        <el-form-item label="套餐简介">
          <el-input v-model="planForm.description" placeholder="一句话说明适用商家规模与核心卖点" />
        </el-form-item>

        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
          <el-form-item label="月付价格 (¥)">
            <el-input-number v-model="planForm.price_monthly" :min="0" :precision="2" class="!w-full" />
          </el-form-item>
          <el-form-item label="年付价格 (¥)">
            <el-input-number v-model="planForm.price_yearly" :min="0" :precision="2" class="!w-full" />
          </el-form-item>
          <el-form-item label="单周期有效天数">
            <el-input-number v-model="planForm.duration_days" :min="1" :max="3650" class="!w-full" />
          </el-form-item>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
          <el-form-item label="每月赠送积分">
            <el-input-number v-model="planForm.monthly_credits" :min="0" :step="100" class="!w-full" />
          </el-form-item>
          <el-form-item label="图片生成额度">
            <el-input-number v-model="planForm.image_quota" :min="0" :step="100" class="!w-full" />
          </el-form-item>
          <el-form-item label="视频生成额度">
            <el-input-number v-model="planForm.video_quota" :min="0" :step="10" class="!w-full" />
          </el-form-item>
        </div>

        <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
          <el-form-item label="最大并发数">
            <el-input-number v-model="planForm.max_concurrency" :min="1" :max="200" class="!w-full" />
          </el-form-item>
          <el-form-item label="最大团队席位">
            <el-input-number v-model="planForm.max_team_members" :min="1" :max="500" class="!w-full" />
          </el-form-item>
          <el-form-item label="存储空间 (GB)">
            <el-input-number v-model="planForm.storage_quota_gb" :min="1" :max="10000" class="!w-full" />
          </el-form-item>
          <el-form-item label="单文件上限 (MB)">
            <el-input-number v-model="planForm.max_upload_mb" :min="1" :max="500" class="!w-full" />
          </el-form-item>
        </div>

        <el-form-item label="允许使用的模型编码（英文逗号分隔，留空表示不限制）">
          <el-input
            v-model="planForm.allowed_models_text"
            placeholder="例如：seedream-5.0-pro, video-sora-2, video-seedance-pro"
          />
        </el-form-item>

        <el-form-item label="套餐核心权益亮点（每行一条，同步展示在官网与套餐订购页）">
          <el-input
            v-model="planForm.features_text"
            type="textarea"
            :rows="4"
            placeholder="每行输入一条权益描述，例如：&#10;每月 3000 创作积分&#10;支持 4K 超清商品套图与详情长图&#10;支持最多 10 名团队成员协作"
          />
        </el-form-item>

        <el-form-item label="上架状态">
          <el-switch v-model="planForm.status" :active-value="1" :inactive-value="0" active-text="上架销售" inactive-text="下架隐藏" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="planDialog = false">取消</el-button>
        <el-button type="primary" :loading="savingPlan" @click="submitPlanEdit">保存套餐</el-button>
      </template>
    </el-dialog>

    <!-- 编辑 / 新增积分快捷充值包弹窗 -->
    <el-dialog v-model="rechargePkgDialog" :title="rechargePkgForm.id ? `编辑积分充值包 - ${rechargePkgForm.name}` : '新增积分充值包'" width="540px">
      <el-form :model="rechargePkgForm" label-position="top" size="default">
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
          <el-form-item label="充值包编码 *">
            <el-input v-model="rechargePkgForm.code" :disabled="Boolean(rechargePkgForm.id)" placeholder="如 pack_1000" />
          </el-form-item>
          <el-form-item label="充值包名称 *">
            <el-input v-model="rechargePkgForm.name" placeholder="如 店铺常用包" />
          </el-form-item>
          <el-form-item label="排序权重">
            <el-input-number v-model="rechargePkgForm.sort_order" :min="0" class="!w-full" />
          </el-form-item>
        </div>

        <el-form-item label="适用说明">
          <el-input v-model="rechargePkgForm.description" placeholder="一句话说明适用场景" />
        </el-form-item>

        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
          <el-form-item label="售价 (¥) *">
            <el-input-number v-model="rechargePkgForm.amount" :min="0.01" :precision="2" class="!w-full" />
          </el-form-item>
          <el-form-item label="基础积分 *">
            <el-input-number v-model="rechargePkgForm.credits" :min="1" :step="100" class="!w-full" />
          </el-form-item>
          <el-form-item label="赠送积分">
            <el-input-number v-model="rechargePkgForm.bonus" :min="0" :step="50" class="!w-full" />
          </el-form-item>
        </div>

        <el-form-item label="上架状态">
          <el-switch v-model="rechargePkgForm.status" :active-value="1" :inactive-value="0" active-text="上架销售" inactive-text="下架隐藏" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="rechargePkgDialog = false">取消</el-button>
        <el-button type="primary" :loading="savingRechargePkg" @click="submitRechargePkgEdit">保存充值包</el-button>
      </template>
    </el-dialog>

    <!-- 积分调账弹窗 -->
    <el-dialog v-model="adjustDialog" :title="`积分人工调账 - ${adjustForm.tenant_name}`" width="440px">
      <el-form :model="adjustForm" label-position="top">
        <el-form-item label="变动积分（正数为赠送/补发，负数为扣减）">
          <el-input-number v-model="adjustForm.delta" :min="-100000" :max="1000000" class="!w-full" />
        </el-form-item>
        <el-form-item label="调账原因说明（写入不可篡改流水）">
          <el-input v-model="adjustForm.remark" placeholder="例如：企业客户活动赠送积分" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="adjustDialog = false">取消</el-button>
        <el-button type="primary" @click="submitAdjustCredit">确认调账</el-button>
      </template>
    </el-dialog>

    <!-- 支付渠道配置弹窗 -->
    <el-dialog v-model="channelDialog" :title="`配置支付渠道 - ${channelForm.name}`" width="540px">
      <el-form :model="channelForm" label-position="top">
        <div class="grid grid-cols-2 gap-3">
          <el-form-item label="渠道显示名称">
            <el-input v-model="channelForm.name" />
          </el-form-item>
          <el-form-item label="异步回调地址 (Notify URL)">
            <el-input v-model="channelForm.notify_url" placeholder="/api/v1/payment/callback" />
          </el-form-item>
        </div>
        <div class="grid grid-cols-2 gap-3">
          <el-form-item label="AppID / Publishable Key">
            <el-input v-model="channelForm.app_id" placeholder="微信AppID / 支付宝AppID / Stripe pk_" />
          </el-form-item>
          <el-form-item label="商户号 (Mch ID / Account ID)">
            <el-input v-model="channelForm.mch_id" placeholder="微信商户号 / 支付宝PID 等" />
          </el-form-item>
        </div>
        <el-form-item label="商户密钥（留空不修改）">
          <el-input v-model="channelForm.secret" type="password" show-password placeholder="保存后服务端自动加密存储" />
        </el-form-item>
        <el-form-item label="平台公钥（选填）">
          <el-input v-model="channelForm.public_key" type="textarea" :rows="2" placeholder="可选填写支付宝公钥等" />
        </el-form-item>
        <div class="flex items-center gap-6">
          <el-form-item label="启用该渠道" class="!mb-0">
            <el-switch v-model="channelForm.is_enabled" :active-value="1" :inactive-value="0" />
          </el-form-item>
          <el-form-item label="设为默认支付渠道" class="!mb-0">
            <el-switch v-model="channelForm.is_default" :active-value="1" :inactive-value="0" />
          </el-form-item>
        </div>
      </el-form>
      <template #footer>
        <el-button @click="channelDialog = false">取消</el-button>
        <el-button type="primary" @click="saveChannel">加密保存渠道配置</el-button>
      </template>
    </el-dialog>

    <!-- 商家详情抽屉 -->
    <el-drawer v-model="tenantDetailDrawer" title="商家租户详情" size="520px">
      <div v-if="tenantDetailData" class="space-y-4 text-sm">
        <el-descriptions :column="2" border size="small">
          <el-descriptions-item label="租户编码">{{ tenantDetailData.tenant_code }}</el-descriptions-item>
          <el-descriptions-item label="商家名称">{{ tenantDetailData.name }}</el-descriptions-item>
          <el-descriptions-item label="联系人">{{ tenantDetailData.contact_name || '-' }}</el-descriptions-item>
          <el-descriptions-item label="联系电话">{{ tenantDetailData.contact_phone || '-' }}</el-descriptions-item>
          <el-descriptions-item label="联系邮箱">{{ tenantDetailData.contact_email || '-' }}</el-descriptions-item>
          <el-descriptions-item label="主营类目">{{ tenantDetailData.industry || '-' }}</el-descriptions-item>
          <el-descriptions-item label="当前套餐">{{ tenantDetailData.plan_name || '免费体验版' }}</el-descriptions-item>
          <el-descriptions-item label="审核状态">{{ tenantDetailData.audit_status }}</el-descriptions-item>
          <el-descriptions-item label="可用 / 冻结积分">{{ tenantDetailData.available_credits || 0 }} / {{ tenantDetailData.frozen_credits || 0 }}</el-descriptions-item>
          <el-descriptions-item label="累计消费积分">{{ tenantDetailData.total_consumed || 0 }}</el-descriptions-item>
          <el-descriptions-item label="成员数 / 上限">{{ tenantDetailData.member_count || 0 }} / {{ tenantDetailData.max_members }}</el-descriptions-item>
          <el-descriptions-item label="任务数 / 素材数">{{ tenantDetailData.task_count || 0 }} / {{ tenantDetailData.asset_count || 0 }}</el-descriptions-item>
        </el-descriptions>
        <div class="space-y-2">
          <div class="font-semibold text-xs text-[#20232B]">租户成员列表</div>
          <el-table :data="tenantDetailData.members || []" size="small" border>
            <el-table-column prop="username" label="账号" />
            <el-table-column prop="nickname" label="昵称" />
            <el-table-column prop="member_role" label="角色" width="90" />
            <el-table-column label="状态" width="75">
              <template #default="{ row }">{{ row.status === 1 ? '正常' : '禁用' }}</template>
            </el-table-column>
          </el-table>
        </div>
      </div>
    </el-drawer>

    <!-- 新增商家弹窗 -->
    <el-dialog v-model="tenantCreateDialog" title="新增商家开户" width="600px">
      <el-form :model="tenantCreateForm" label-position="top">
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <el-form-item label="商家名称 *">
            <el-input v-model="tenantCreateForm.name" placeholder="请输入商家或店铺名称" />
          </el-form-item>
          <el-form-item label="主营类目">
            <el-input v-model="tenantCreateForm.industry" placeholder="如：女装、美妆、数码" />
          </el-form-item>
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <el-form-item label="主管理员账号 *">
            <el-input v-model="tenantCreateForm.username" placeholder="3~50 位字母、数字或下划线" />
          </el-form-item>
          <el-form-item label="主管理员邮箱 *">
            <el-input v-model="tenantCreateForm.email" placeholder="用于登录及接收开户通知" />
          </el-form-item>
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <el-form-item label="初始密码 *">
            <div class="flex gap-2 w-full">
              <el-input v-model="tenantCreateForm.password" type="password" show-password placeholder="至少 8 位" />
              <el-button @click="tenantCreateForm.password = generateStrongPassword()">随机生成</el-button>
            </div>
          </el-form-item>
          <el-form-item label="联系人姓名">
            <el-input v-model="tenantCreateForm.contact_name" placeholder="选填，默认同账号名" />
          </el-form-item>
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
          <el-form-item label="订阅套餐">
            <el-select v-model="tenantCreateForm.plan_id" class="w-full" placeholder="选择初始套餐">
              <el-option v-for="p in adminPlans" :key="p.id" :label="`${p.name} (¥${p.price_monthly}/月)`" :value="Number(p.id)" />
            </el-select>
          </el-form-item>
          <el-form-item label="套餐到期日期">
            <el-date-picker
              v-model="tenantCreateForm.plan_expire_at"
              type="date"
              value-format="YYYY-MM-DD"
              placeholder="选择到期日"
              class="!w-full"
            />
          </el-form-item>
          <el-form-item label="初始赠送积分">
            <el-input-number v-model="tenantCreateForm.initial_credits" :min="0" :step="100" class="!w-full" />
          </el-form-item>
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <el-form-item label="联系电话">
            <el-input v-model="tenantCreateForm.contact_phone" placeholder="选填" />
          </el-form-item>
          <el-form-item label="商家状态">
            <div class="flex items-center gap-4">
              <el-switch v-model="tenantCreateForm.status" :active-value="1" :inactive-value="0" active-text="正常" inactive-text="禁用" />
              <el-checkbox v-model="tenantCreateForm.send_welcome_email">发送开户邮件</el-checkbox>
            </div>
          </el-form-item>
        </div>
      </el-form>
      <template #footer>
        <el-button @click="tenantCreateDialog = false">取消</el-button>
        <el-button type="primary" :loading="creatingTenant" @click="submitTenantCreate">确认开户</el-button>
      </template>
    </el-dialog>

    <!-- 新增用户弹窗 -->
    <el-dialog v-model="userCreateDialog" title="新增用户" width="540px">
      <el-form :model="userCreateForm" label-position="top">
        <el-form-item label="账号类型">
          <el-radio-group v-model="userCreateForm.account_type">
            <el-radio-button value="platform_admin">平台内部管理员</el-radio-button>
            <el-radio-button value="merchant_member">商家子账号</el-radio-button>
          </el-radio-group>
        </el-form-item>
        <div v-if="userCreateForm.account_type === 'merchant_member'" class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <el-form-item label="归属商家 *">
            <el-select v-model="userCreateForm.tenant_id" filterable class="w-full" placeholder="选择归属商家">
              <el-option v-for="t in tenantOptions" :key="t.id" :label="`${t.name} (${t.tenant_code})`" :value="Number(t.id)" />
            </el-select>
          </el-form-item>
          <el-form-item label="商家内角色">
            <el-select v-model="userCreateForm.member_role" class="w-full">
              <el-option label="管理员" value="admin" />
              <el-option label="运营" value="operator" />
              <el-option label="普通成员" value="member" />
            </el-select>
          </el-form-item>
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <el-form-item label="登录账号 *">
            <el-input v-model="userCreateForm.username" placeholder="3~50 位字母、数字或下划线" />
          </el-form-item>
          <el-form-item label="昵称">
            <el-input v-model="userCreateForm.nickname" placeholder="选填，默认同账号名" />
          </el-form-item>
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <el-form-item label="邮箱 *">
            <el-input v-model="userCreateForm.email" placeholder="请输入有效邮箱" />
          </el-form-item>
          <el-form-item label="手机号">
            <el-input v-model="userCreateForm.phone" placeholder="选填" />
          </el-form-item>
        </div>
        <el-form-item label="初始密码 *">
          <div class="flex gap-2 w-full">
            <el-input v-model="userCreateForm.password" type="password" show-password placeholder="至少 8 位" />
            <el-button @click="userCreateForm.password = generateStrongPassword()">随机生成</el-button>
          </div>
        </el-form-item>
        <el-form-item label="分配角色">
          <el-select v-model="userCreateForm.role_ids" multiple class="w-full" placeholder="选择系统角色">
            <el-option
              v-for="r in availableRoles"
              :key="r.id"
              :label="r.name"
              :value="Number(r.id)"
              :disabled="!isSuperAdmin && r.code === 'super_admin'"
            />
          </el-select>
        </el-form-item>
        <el-form-item label="账号状态">
          <el-switch v-model="userCreateForm.status" :active-value="1" :inactive-value="0" active-text="正常" inactive-text="禁用" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="userCreateDialog = false">取消</el-button>
        <el-button type="primary" :loading="creatingUser" @click="submitUserCreate">确认创建</el-button>
      </template>
    </el-dialog>

    <!-- 官方模版新增 / 编辑弹窗 -->
    <el-dialog v-model="adminTemplateDialog" :title="adminTemplateForm.id ? '编辑官方模版' : '新增官方模版'" width="620px">
      <el-form :model="adminTemplateForm" label-position="top">
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
          <el-form-item label="模版分类 *">
            <el-select v-model="adminTemplateForm.category" class="w-full">
              <el-option label="AI 图片" value="image_gen" />
              <el-option label="AI 视频" value="video" />
              <el-option label="商品套图" value="product_set" />
              <el-option label="详情长图" value="detail_page" />
              <el-option label="爆款复刻" value="replicate" />
            </el-select>
          </el-form-item>
          <el-form-item label="风格标签">
            <el-input v-model="adminTemplateForm.style_tag" placeholder="如：奶油居家风 / 爆款带货" />
          </el-form-item>
          <el-form-item label="适用平台">
            <el-select v-model="adminTemplateForm.platform_tag" clearable class="w-full" placeholder="选填">
              <el-option v-for="p in ['天猫', '淘宝', '抖音', '京东', 'TikTok Shop', 'Shopee', 'Lazada']" :key="p" :label="p" :value="p" />
            </el-select>
          </el-form-item>
        </div>

        <el-form-item label="模版名称 *">
          <el-input v-model="adminTemplateForm.title" placeholder="请输入模版展示标题" />
        </el-form-item>

        <el-form-item label="样片封面图（支持 PNG / JPG / WEBP，大小不超过 5MB）">
          <div class="flex items-center gap-3 w-full">
            <div class="w-24 h-16 rounded-xl border border-[#E5E8F0] bg-[#FAFBFD] overflow-hidden flex items-center justify-center shrink-0">
              <img v-if="adminTemplateForm.cover_url" :src="adminTemplateForm.cover_url" class="w-full h-full object-cover" />
              <span v-else class="text-[11px] text-[#9096A5]">未上传</span>
            </div>
            <input
              ref="templateCoverInput"
              type="file"
              accept=".png,.jpg,.jpeg,.webp"
              class="hidden"
              @change="onTemplateCoverChange"
            />
            <el-button size="small" type="primary" plain :loading="uploadingTemplateCover" @click="templateCoverInput?.click()">
              上传封面图
            </el-button>
            <el-button v-if="adminTemplateForm.cover_url" size="small" text @click="adminTemplateForm.cover_url = ''">
              清除
            </el-button>
          </div>
        </el-form-item>

        <el-form-item label="提示词 / 视频脚本 *（支持 {{商品名称}}、{{核心卖点}} 等变量占位符）">
          <el-input v-model="adminTemplateForm.prompt_content" type="textarea" :rows="4" placeholder="输入完整商业摄影提示词或视频分镜脚本" />
        </el-form-item>

        <el-form-item label="一句话适用说明">
          <el-input v-model="adminTemplateForm.description" placeholder="简述适用商品类目与画面卖点" />
        </el-form-item>

        <div class="grid grid-cols-2 sm:grid-cols-3 gap-3">
          <el-form-item label="默认画面比例">
            <el-select v-model="adminTemplateForm.aspect_ratio" class="w-full">
              <el-option v-for="ar in ['1:1', '3:4', '4:3', '9:16', '16:9']" :key="ar" :label="ar" :value="ar" />
            </el-select>
          </el-form-item>
          <el-form-item label="默认清晰度">
            <el-select v-model="adminTemplateForm.resolution" class="w-full">
              <template v-if="adminTemplateForm.category === 'video'">
                <el-option label="720p" value="720p" />
                <el-option label="1080p" value="1080p" />
              </template>
              <template v-else>
                <el-option label="1K" value="1K" />
                <el-option label="2K" value="2K" />
                <el-option label="4K" value="4K" />
              </template>
            </el-select>
          </el-form-item>
          <el-form-item v-if="adminTemplateForm.category === 'video'" label="推荐时长 (秒)">
            <el-input-number v-model="adminTemplateForm.duration" :min="4" :max="12" class="!w-full" />
          </el-form-item>
        </div>

        <div v-if="adminTemplateForm.category === 'video'" class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <el-form-item label="推荐视频模型">
            <el-select v-model="adminTemplateForm.recommended_model" clearable class="w-full" placeholder="可选">
              <el-option label="OpenAI Sora 2" value="video-sora-2" />
              <el-option label="Seedance" value="video-seedance-pro" />
            </el-select>
          </el-form-item>
          <el-form-item label="分镜节奏标签（英文逗号分隔）">
            <el-input v-model="adminTemplateForm.shots_text" placeholder="如：0-2s 强钩子特写, 2-5s 卖点演示" />
          </el-form-item>
        </div>

        <div class="flex flex-wrap items-center gap-6">
          <el-form-item label="上架状态" class="!mb-0">
            <el-switch v-model="adminTemplateForm.status" :active-value="1" :inactive-value="0" active-text="上架" inactive-text="下架" />
          </el-form-item>
          <el-form-item label="设为精选" class="!mb-0">
            <el-switch v-model="adminTemplateForm.is_featured" :active-value="1" :inactive-value="0" />
          </el-form-item>
          <el-form-item v-if="adminTemplateForm.category === 'video'" label="推荐开启原生音效" class="!mb-0">
            <el-switch v-model="adminTemplateForm.with_audio" />
          </el-form-item>
        </div>
      </el-form>
      <template #footer>
        <el-button @click="adminTemplateDialog = false">取消</el-button>
        <el-button type="primary" :loading="savingAdminTemplate" @click="submitAdminTemplate">保存模版</el-button>
      </template>
    </el-dialog>

    <!-- 商家编辑弹窗 -->
    <el-dialog v-model="tenantEditDialog" title="编辑商家信息与套餐配额" width="580px">
      <el-form :model="tenantForm" label-position="top">
        <div class="grid grid-cols-2 gap-3">
          <el-form-item label="商家名称"><el-input v-model="tenantForm.name" /></el-form-item>
          <el-form-item label="主营类目"><el-input v-model="tenantForm.industry" /></el-form-item>
        </div>
        <div class="grid grid-cols-3 gap-3">
          <el-form-item label="联系人"><el-input v-model="tenantForm.contact_name" /></el-form-item>
          <el-form-item label="联系电话"><el-input v-model="tenantForm.contact_phone" /></el-form-item>
          <el-form-item label="联系邮箱"><el-input v-model="tenantForm.contact_email" /></el-form-item>
        </div>
        <div class="grid grid-cols-2 gap-3">
          <el-form-item label="当前订阅套餐">
            <el-select v-model="tenantForm.plan_id" class="w-full" placeholder="选择订阅套餐">
              <el-option v-for="p in adminPlans" :key="p.id" :label="`${p.name} (¥${p.price_monthly}/月)`" :value="Number(p.id)" />
            </el-select>
          </el-form-item>
          <el-form-item label="套餐到期日期">
            <el-date-picker
              v-model="tenantForm.plan_expire_at"
              type="date"
              value-format="YYYY-MM-DD"
              placeholder="选择到期日"
              class="!w-full"
            />
          </el-form-item>
        </div>
        <div class="grid grid-cols-3 gap-3">
          <el-form-item label="审核状态">
            <el-select v-model="tenantForm.audit_status" class="w-full">
              <el-option label="已通过" value="approved" />
              <el-option label="待审核" value="pending" />
              <el-option label="已拒绝" value="rejected" />
            </el-select>
          </el-form-item>
          <el-form-item label="最大并发数"><el-input-number v-model="tenantForm.max_concurrency" :min="1" :max="100" class="!w-full" /></el-form-item>
          <el-form-item label="最大成员数"><el-input-number v-model="tenantForm.max_members" :min="1" :max="500" class="!w-full" /></el-form-item>
        </div>
        <el-form-item label="商家状态">
          <el-switch v-model="tenantForm.status" :active-value="1" :inactive-value="0" active-text="正常" inactive-text="禁用" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="tenantEditDialog = false">取消</el-button>
        <el-button type="primary" @click="saveTenantEdit">保存商家修改</el-button>
      </template>
    </el-dialog>

    <!-- 模型配置编辑弹窗 -->
    <el-dialog v-model="modelEditDialog" :title="`编辑模型配置 - ${modelEditForm.display_name}`" width="480px">
      <el-form :model="modelEditForm" label-position="top">
        <el-form-item label="模型显示名称">
          <el-input v-model="modelEditForm.display_name" />
        </el-form-item>
        <div class="grid grid-cols-2 gap-3">
          <el-form-item label="最大并发限额">
            <el-input-number v-model="modelEditForm.max_concurrency" :min="1" :max="200" class="!w-full" />
          </el-form-item>
          <el-form-item label="请求超时 (秒)">
            <el-input-number v-model="modelEditForm.timeout_seconds" :min="10" :max="600" class="!w-full" />
          </el-form-item>
        </div>
        <el-form-item label="启用状态">
          <el-switch v-model="modelEditForm.status" :active-value="1" :inactive-value="0" active-text="启用" inactive-text="停用" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="modelEditDialog = false">取消</el-button>
        <el-button type="primary" :loading="savingModel" @click="submitModelEdit">保存配置</el-button>
      </template>
    </el-dialog>

    <!-- 用户详情抽屉 -->
    <el-drawer v-model="userDetailDrawer" title="用户账号详情" size="500px">
      <div v-if="userDetailData" class="space-y-4 text-sm">
        <el-descriptions :column="2" border size="small">
          <el-descriptions-item label="用户名">{{ userDetailData.username }}</el-descriptions-item>
          <el-descriptions-item label="昵称">{{ userDetailData.nickname }}</el-descriptions-item>
          <el-descriptions-item label="邮箱">{{ userDetailData.email }}</el-descriptions-item>
          <el-descriptions-item label="手机号">{{ userDetailData.phone || '-' }}</el-descriptions-item>
          <el-descriptions-item label="所属商家">{{ userDetailData.tenant_name || '-' }}</el-descriptions-item>
          <el-descriptions-item label="在线会话数">{{ userDetailData.active_sessions || 0 }}</el-descriptions-item>
          <el-descriptions-item label="最近登录">{{ userDetailData.last_login_at || '暂无' }}</el-descriptions-item>
          <el-descriptions-item label="登录 IP">{{ userDetailData.last_login_ip || '-' }}</el-descriptions-item>
          <el-descriptions-item label="分配角色" :span="2">
            <el-tag v-for="r in userDetailData.roles || []" :key="r.id" size="small" class="mr-1">{{ r.name }} ({{ r.code }})</el-tag>
          </el-descriptions-item>
        </el-descriptions>
        <div class="space-y-2">
          <div class="font-semibold text-xs text-[#20232B]">最近登录日志</div>
          <el-table :data="userDetailData.login_logs || []" size="small" border>
            <el-table-column prop="ip" label="IP" width="115" />
            <el-table-column prop="status" label="结果" width="75" />
            <el-table-column prop="fail_reason" label="说明" show-overflow-tooltip />
            <el-table-column prop="created_at" label="时间" width="150" />
          </el-table>
        </div>
      </div>
    </el-drawer>

    <!-- 用户编辑弹窗 -->
    <el-dialog v-model="userEditDialog" title="编辑用户信息与角色" width="480px">
      <el-form :model="userForm" label-position="top">
        <div class="grid grid-cols-2 gap-3">
          <el-form-item label="昵称"><el-input v-model="userForm.nickname" /></el-form-item>
          <el-form-item label="手机号"><el-input v-model="userForm.phone" /></el-form-item>
        </div>
        <el-form-item label="邮箱"><el-input v-model="userForm.email" /></el-form-item>
        <el-form-item label="所属角色">
          <el-select v-model="userForm.role_ids" multiple class="w-full" placeholder="选择角色">
            <el-option v-for="r in availableRoles" :key="r.id" :label="`${r.name} (${r.code})`" :value="r.id" />
          </el-select>
        </el-form-item>
        <el-form-item label="重置密码（留空则不修改，至少 8 位）">
          <el-input v-model="userForm.password" type="password" show-password placeholder="留空不修改密码" />
        </el-form-item>
        <el-form-item v-if="!userForm.is_super_admin" label="账号状态">
          <el-switch v-model="userForm.status" :active-value="1" :inactive-value="0" active-text="正常" inactive-text="禁用" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="userEditDialog = false">取消</el-button>
        <el-button type="primary" @click="saveUserEdit">保存修改</el-button>
      </template>
    </el-dialog>

    <!-- 角色新增/编辑授权弹窗 -->
    <el-dialog v-model="roleDialog" :title="roleForm.id ? `编辑角色权限 - ${roleForm.name}` : '新增自定义角色'" width="600px">
      <el-form :model="roleForm" label-position="top">
        <div class="grid grid-cols-2 gap-3">
          <el-form-item label="角色编码">
            <el-input v-model="roleForm.code" :disabled="roleForm.id > 0" placeholder="例如：finance_auditor" />
          </el-form-item>
          <el-form-item label="角色名称">
            <el-input v-model="roleForm.name" placeholder="例如：财务审计员" />
          </el-form-item>
        </div>
        <el-form-item label="角色描述">
          <el-input v-model="roleForm.description" placeholder="说明该角色职责范围" />
        </el-form-item>
        <el-form-item label="权限授权（按模块勾选）">
          <div class="max-h-60 overflow-y-auto border border-[#E8EAF0] rounded-xl p-3 w-full space-y-3">
            <div v-for="(perms, mod) in groupedPermissions" :key="mod" class="space-y-1">
              <div class="text-xs font-semibold text-[#405CFF] uppercase">{{ mod }}</div>
              <el-checkbox-group v-model="roleForm.permission_ids" class="grid grid-cols-2 gap-1">
                <el-checkbox v-for="p in perms" :key="p.id" :value="p.id">
                  <span class="text-xs">{{ p.name }} ({{ p.code }})</span>
                </el-checkbox>
              </el-checkbox-group>
            </div>
          </div>
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="roleDialog = false">取消</el-button>
        <el-button type="primary" @click="saveRole">保存角色权限</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<script setup lang="ts">
import { computed, nextTick, onMounted, reactive, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import * as echarts from 'echarts'
import { ElMessage, ElMessageBox } from 'element-plus'
import { adminApi, modelApi } from '@/api'
import { useClientPager } from '@/composables/usePager'
import { useAuthStore } from '@/stores/auth'
import { useSiteStore } from '@/stores/site'

const route = useRoute()
const authStore = useAuthStore()
const siteStore = useSiteStore()
const isSuperAdmin = computed(() => Number(authStore.user?.is_super_admin) === 1)
const tab = computed(() => String(route.meta.adminTab || 'dashboard'))
const sectionTitleMap: Record<string, string> = {
  dashboard: '控制台',
  tenants: '商家管理',
  users: '用户管理',
  roles: '角色管理',
  models: '模型管理',
  templates: '模版管理',
  tasks: '任务监控',
  credits: '积分管理',
  orders: '订单管理',
  plans: '套餐管理',
  payments: '支付管理',
  settings: '系统设置',
  logs: '日志管理',
}
const sectionTitle = computed(() => sectionTitleMap[tab.value] || '平台管理')
const trendChartRef = ref<HTMLElement>()
const stats = ref<any>({ summary: {}, daily_trend: [], model_costs: [] })
const tenants = ref<any[]>([])
const enterpriseLeads = ref<any[]>([])
const leadSummary = ref<any>(null)
const checkingMembership = ref(false)
const financeReport = ref<any>(null)
const leadsPager = useClientPager(enterpriseLeads, 10)
const tenantPage = ref(1)
const tenantPageSize = ref(10)
const tenantTotal = ref(0)
const users = ref<any[]>([])
const userPage = ref(1)
const userPageSize = ref(10)
const userTotal = ref(0)
const taskPage = ref(1)
const taskPageSize = ref(10)
const taskTotal = ref(0)
const availableRoles = ref<any[]>([])
const rolesData = ref<any>({ roles: [], permissions: [] })
const groupedPermissions = computed(() => {
  const map: Record<string, any[]> = {}
  for (const p of rolesData.value.permissions || []) {
    const m = p.module || 'general'
    if (!map[m]) map[m] = []
    map[m].push(p)
  }
  return map
})

const tenantDetailDrawer = ref(false)
const tenantDetailData = ref<any>(null)
const tenantEditDialog = ref(false)
const tenantKeyword = ref('')
const userKeyword = ref('')
const taskKeyword = ref('')
const taskStatusFilter = ref('')
const dispatchingOutbox = ref(false)
const orderKeyword = ref('')
const orderStatusFilter = ref('')
const modelEditDialog = ref(false)
const savingModel = ref(false)
const modelEditForm = reactive<any>({
  id: 0,
  provider_id: 1,
  model_code: '',
  provider_model_name: '',
  display_name: '',
  model_type: 'image_gen',
  description: '',
  is_default: 0,
  max_concurrency: 10,
  timeout_seconds: 120,
  weight: 100,
  status: 1,
})
const tenantForm = reactive<any>({
  id: 0,
  name: '',
  contact_name: '',
  contact_phone: '',
  contact_email: '',
  industry: '',
  plan_id: 1,
  plan_expire_at: '',
  audit_status: 'approved',
  max_concurrency: 5,
  max_members: 5,
  status: 1,
})

function auditStatusLabel(s: string): string {
  const map: Record<string, string> = { approved: '已通过', pending: '待审核', rejected: '已拒绝' }
  return map[s] || s || '-'
}

function modelTypeLabel(t: string): string {
  const map: Record<string, string> = {
    image_gen: 'AI 图片',
    video_gen: 'AI 视频',
    image_vision: '视觉理解',
    prompt_opt: '文本优化',
    text: '文本模型',
  }
  return map[t] || t
}

function adminTaskStatusLabel(s: string): string {
  const map: Record<string, string> = {
    queued: '排队中',
    processing: '处理中',
    succeeded: '已完成',
    partial_success: '部分成功',
    failed: '失败',
    cancelled: '已取消',
  }
  return map[s] || s
}

function adminTaskStatusTag(s: string): 'primary' | 'success' | 'warning' | 'danger' | 'info' {
  if (s === 'succeeded') return 'success'
  if (s === 'failed') return 'danger'
  if (s === 'partial_success') return 'warning'
  if (s === 'processing' || s === 'queued') return 'primary'
  return 'info'
}

function adminTxTypeLabel(t: string): string {
  const map: Record<string, string> = {
    recharge: '积分充值',
    plan_grant: '套餐赠送',
    register_gift: '注册赠送',
    gift: '系统赠送',
    bonus: '活动赠送',
    checkin: '每日签到',
    freeze: '任务冻结',
    task_freeze: '任务冻结',
    consume: '任务消费',
    task_settle: '任务消费',
    task_consume: '任务消费',
    refund: '失败退款',
    release: '退还解冻',
    task_refund: '失败退款',
    admin_adjust: '平台调整',
  }
  return map[t] || t
}

function paymentChannelLabel(c: string): string {
  const map: Record<string, string> = {
    sandbox: '沙箱测试',
    wechat: '微信支付',
    alipay: '支付宝',
    stripe: 'Stripe',
  }
  return map[c] || c
}

function adminOrderStatusLabel(s: string): string {
  const map: Record<string, string> = {
    succeeded: '已支付',
    paid: '已支付',
    pending: '待支付',
    refunded: '已退款',
    failed: '支付失败',
    cancelled: '已取消',
  }
  return map[s] || s
}

function adminOrderStatusTag(s: string): 'primary' | 'success' | 'warning' | 'danger' | 'info' {
  if (s === 'succeeded' || s === 'paid') return 'success'
  if (s === 'pending') return 'warning'
  if (s === 'failed') return 'danger'
  return 'info'
}

function openModelEdit(row: any) {
  Object.assign(modelEditForm, {
    id: Number(row.id),
    provider_id: Number(row.provider_id || 1),
    model_code: String(row.model_code || ''),
    provider_model_name: String(row.provider_model_name || ''),
    display_name: String(row.display_name || ''),
    model_type: String(row.model_type || 'image_gen'),
    description: String(row.description || ''),
    is_default: Number(row.is_default || 0),
    max_concurrency: Number(row.max_concurrency || 10),
    timeout_seconds: Number(row.timeout_seconds || 120),
    weight: Number(row.weight || 100),
    status: Number(row.status ?? 1),
  })
  modelEditDialog.value = true
}

async function submitModelEdit() {
  if (!modelEditForm.display_name.trim()) {
    ElMessage.warning('请填写模型显示名称')
    return
  }
  savingModel.value = true
  try {
    await adminApi.saveModel({ ...modelEditForm, display_name: modelEditForm.display_name.trim() })
    ElMessage.success('模型配置已更新')
    modelEditDialog.value = false
    loadTab('models')
  } finally {
    savingModel.value = false
  }
}

async function handleDispatchOutbox() {
  dispatchingOutbox.value = true
  try {
    await adminApi.dispatchOutbox()
    ElMessage.success('已触发异常积压任务重试')
    loadTab('tasks')
  } finally {
    dispatchingOutbox.value = false
  }
}

const userDetailDrawer = ref(false)
const userDetailData = ref<any>(null)
const userEditDialog = ref(false)
const userForm = reactive<any>({ id: 0, nickname: '', email: '', phone: '', role_ids: [], password: '', status: 1, is_super_admin: 0 })

const roleDialog = ref(false)
const roleForm = reactive<any>({ id: 0, code: '', name: '', description: '', status: 1, permission_ids: [] as number[] })
const modelsData = ref<any>({ providers: [], models: [], call_logs: [] })
const platformTasks = ref<any[]>([])
const queueMonitor = ref<any>({ pending_in_redis: 0, dead_letter_size: 0, workers: [] })
const creditsData = ref<any>({ accounts: [], transactions: [] })
const ordersData = ref<any>({ payments: [] })
const tenantSegment = ref<'all' | 'expiring' | 'low_credits' | 'expired'>('all')

function tenantExpireDays(row: any): number | null {
  const raw = String(row?.plan_expire_at || '').trim()
  if (!raw) return null
  const ts = new Date(raw.replace(' ', 'T')).getTime()
  if (Number.isNaN(ts)) return null
  return Math.ceil((ts - Date.now()) / 86400000)
}

function isTenantExpiringSoon(row: any): boolean {
  const d = tenantExpireDays(row)
  return d !== null && d >= 0 && d <= 7
}

const tenantSegments = computed(() => {
  const list = tenants.value || []
  const expiring = list.filter((r: any) => isTenantExpiringSoon(r)).length
  const lowCredits = list.filter((r: any) => Number(r?.available_credits ?? 0) < 100).length
  const expired = list.filter((r: any) => {
    const d = tenantExpireDays(r)
    return d !== null && d < 0
  }).length
  return [
    { label: '全部', value: 'all' as const, count: list.length },
    { label: '7天内到期', value: 'expiring' as const, count: expiring },
    { label: '积分不足', value: 'low_credits' as const, count: lowCredits },
    { label: '已过期', value: 'expired' as const, count: expired },
  ]
})

const segmentedTenants = computed(() => {
  const list = tenants.value || []
  if (tenantSegment.value === 'expiring') return list.filter((r: any) => isTenantExpiringSoon(r))
  if (tenantSegment.value === 'low_credits') return list.filter((r: any) => Number(r?.available_credits ?? 0) < 100)
  if (tenantSegment.value === 'expired') {
    return list.filter((r: any) => {
      const d = tenantExpireDays(r)
      return d !== null && d < 0
    })
  }
  return list
})
const marginAudit = ref<any>(null)
const loadingMarginAudit = ref(false)
const reconcilingOrders = ref(false)
const lastReconcileResult = ref<any>(null)
const runningStorageGc = ref(false)

async function runStorageGc(dryRun: boolean) {
  if (!dryRun) {
    await ElMessageBox.confirm('确认永久清理软删除超过 30 天的本地与云对象存储文件？该操作不可撤销。', '确认清理', {
      type: 'warning',
      confirmButtonText: '确认清理',
      cancelButtonText: '取消',
    })
  }
  runningStorageGc.value = true
  try {
    const res = await adminApi.storageGc(dryRun, 30)
    const kb = (Number(res?.reclaimed_bytes || 0) / 1024).toFixed(1)
    if (dryRun) {
      ElMessage.success(`演练完成：发现 ${res?.scanned_assets || 0} 个待清理文件，预计释放 ${kb} KB`)
    } else {
      ElMessage.success(`清理完成：已清理 ${res?.purged_assets || 0} 个文件，释放 ${kb} KB，失败 ${res?.failed_count || 0} 个`)
    }
  } finally {
    runningStorageGc.value = false
  }
}
const adminPlans = ref<any[]>([])
const adminTemplates = ref<any[]>([])
const adminTemplateCategory = ref('')
const adminTemplateKeyword = ref('')
const adminTemplatesPager = useClientPager(() => adminTemplates.value, 10)
const adminTemplateDialog = ref(false)
const savingAdminTemplate = ref(false)
const uploadingTemplateCover = ref(false)
const templateCoverInput = ref<HTMLInputElement>()
const adminTemplateForm = reactive({
  id: 0,
  category: 'image_gen',
  title: '',
  description: '',
  prompt_content: '',
  style_tag: '',
  platform_tag: '',
  cover_url: '',
  aspect_ratio: '3:4',
  resolution: '2K',
  duration: 8,
  with_audio: true,
  recommended_model: 'video-sora-2',
  shots_text: '',
  is_featured: 1,
  status: 1,
})

function templateCategoryLabel(c: string): string {
  const map: Record<string, string> = {
    image_gen: 'AI 图片',
    video: 'AI 视频',
    product_set: '商品套图',
    detail_page: '详情长图',
    sku_batch: 'SKU 批量图',
    replicate: '爆款复刻',
  }
  return map[c] || c
}

function openAdminTemplateEdit(row: any | null) {
  if (row) {
    const dp = row.default_params || {}
    adminTemplateForm.id = Number(row.id)
    adminTemplateForm.category = String(row.category || 'image_gen')
    adminTemplateForm.title = String(row.title || '')
    adminTemplateForm.description = String(row.description || '')
    adminTemplateForm.prompt_content = String(row.prompt_content || '')
    adminTemplateForm.style_tag = String(row.style_tag || '')
    adminTemplateForm.platform_tag = String(row.platform_tag || '')
    adminTemplateForm.cover_url = String(row.cover_url || '')
    adminTemplateForm.aspect_ratio = String(dp.aspect_ratio || (adminTemplateForm.category === 'video' ? '9:16' : '3:4'))
    adminTemplateForm.resolution = String(dp.resolution || (adminTemplateForm.category === 'video' ? '1080p' : '2K'))
    adminTemplateForm.duration = Number(dp.duration || 8)
    adminTemplateForm.with_audio = Boolean(dp.with_audio)
    adminTemplateForm.recommended_model = String(dp.recommended_model || 'video-sora-2')
    adminTemplateForm.shots_text = Array.isArray(dp.shots) ? dp.shots.join(', ') : ''
    adminTemplateForm.is_featured = Number(row.is_featured ?? 1)
    adminTemplateForm.status = Number(row.status ?? 1)
  } else {
    adminTemplateForm.id = 0
    adminTemplateForm.category = adminTemplateCategory.value || 'image_gen'
    adminTemplateForm.title = ''
    adminTemplateForm.description = ''
    adminTemplateForm.prompt_content = ''
    adminTemplateForm.style_tag = ''
    adminTemplateForm.platform_tag = ''
    adminTemplateForm.cover_url = ''
    adminTemplateForm.aspect_ratio = adminTemplateForm.category === 'video' ? '9:16' : '3:4'
    adminTemplateForm.resolution = adminTemplateForm.category === 'video' ? '1080p' : '2K'
    adminTemplateForm.duration = 8
    adminTemplateForm.with_audio = true
    adminTemplateForm.recommended_model = 'video-sora-2'
    adminTemplateForm.shots_text = ''
    adminTemplateForm.is_featured = 1
    adminTemplateForm.status = 1
  }
  adminTemplateDialog.value = true
}

async function onTemplateCoverChange(e: Event) {
  const input = e.target as HTMLInputElement
  const file = input.files?.[0]
  input.value = ''
  if (!file) return
  if (file.size > 5 * 1024 * 1024) {
    ElMessage.warning('封面图不能超过 5MB')
    return
  }
  uploadingTemplateCover.value = true
  try {
    const res = await adminApi.uploadTemplateCover(file)
    if (res?.cover_url) {
      adminTemplateForm.cover_url = res.cover_url
      ElMessage.success('封面图已上传')
    }
  } finally {
    uploadingTemplateCover.value = false
  }
}

async function submitAdminTemplate() {
  if (!adminTemplateForm.title.trim() || !adminTemplateForm.prompt_content.trim()) {
    ElMessage.warning('请填写模版名称和提示词内容')
    return
  }
  savingAdminTemplate.value = true
  try {
    const defaultParams: Record<string, any> = {
      aspect_ratio: adminTemplateForm.aspect_ratio,
      resolution: adminTemplateForm.resolution,
    }
    if (adminTemplateForm.category === 'video') {
      defaultParams.duration = adminTemplateForm.duration
      defaultParams.with_audio = adminTemplateForm.with_audio
      if (adminTemplateForm.recommended_model) defaultParams.recommended_model = adminTemplateForm.recommended_model
      const shots = adminTemplateForm.shots_text.split(',').map((s) => s.trim()).filter(Boolean)
      if (shots.length) defaultParams.shots = shots
    }
    await adminApi.saveTemplate({
      id: adminTemplateForm.id,
      category: adminTemplateForm.category,
      title: adminTemplateForm.title.trim(),
      description: adminTemplateForm.description.trim(),
      prompt_content: adminTemplateForm.prompt_content.trim(),
      style_tag: adminTemplateForm.style_tag.trim(),
      platform_tag: adminTemplateForm.platform_tag,
      cover_url: adminTemplateForm.cover_url,
      default_params: defaultParams,
      is_featured: adminTemplateForm.is_featured,
      status: adminTemplateForm.status,
    })
    ElMessage.success('官方模版已保存')
    adminTemplateDialog.value = false
    loadTab('templates')
  } finally {
    savingAdminTemplate.value = false
  }
}

async function removeAdminTemplate(row: any) {
  await ElMessageBox.confirm(`确认删除官方模版「${row.title}」？`, '删除确认', { type: 'warning' })
  await adminApi.deleteTemplate(Number(row.id))
  ElMessage.success('官方模版已删除')
  loadTab('templates')
}
const adminRechargePackages = ref<any[]>([])
const rechargePkgDialog = ref(false)
const savingRechargePkg = ref(false)
const rechargePkgForm = reactive<any>({
  id: 0,
  code: '',
  name: '',
  description: '',
  amount: 49,
  credits: 500,
  bonus: 50,
  sort_order: 1,
  status: 1,
})
const planDialog = ref(false)
const savingPlan = ref(false)
const planForm = reactive<any>({
  id: 0,
  code: '',
  name: '',
  description: '',
  price_monthly: 0,
  price_yearly: 0,
  duration_days: 30,
  monthly_credits: 0,
  image_quota: 100,
  video_quota: 0,
  max_concurrency: 3,
  max_upload_mb: 30,
  storage_quota_gb: 10,
  max_team_members: 5,
  allowed_models_text: '',
  features_text: '',
  sort_order: 0,
  status: 1,
})
const adminInvoices = ref<any[]>([])
const settingsData = ref<any>({ configs: [], model_prices: [], credit_rules: [], operation_logs: [] })
const settingsSnapshot = ref<Record<string, string>>({})
const priceSnapshot = ref<Record<number, number>>({})
const showSandboxPrices = ref(false)
const activeSettingGroup = ref('site')
const settingKeyword = ref('')
const savingConfigs = ref(false)
const uploadingLogo = ref(false)
const logoImgError = ref(false)
const logoFileInput = ref<HTMLInputElement | HTMLInputElement[]>()
const alertsData = ref<any>(null)
const testingAlert = ref(false)
const logKeyword = ref('')

const settingGroupMeta: Record<string, { label: string; desc: string; order: number }> = {
  site: { label: '基础设置', desc: '设置平台名称、首页标语与品牌标识', order: 1 },
  storage: { label: '对象存储', desc: '支持本地存储、MinIO / S3、阿里云 OSS 与腾讯云 COS，并支持 CDN 短时签名直链加速', order: 2 },
  mail: { label: '邮件服务', desc: '用于注册验证码、找回密码与账单通知，支持认证 SMTP 与 Resend API', order: 3 },
  auth: { label: '账号与安全', desc: '管理商家注册开放状态、验证码校验与登录频率限制', order: 4 },
  queue: { label: '任务与并发', desc: '控制平台并发上限、单用户并发额度与子任务超时时间', order: 5 },
  ai: { label: '网络白名单', desc: '仅允许访问以下白名单域名，保障服务器网络安全', order: 6 },
  payment: { label: '支付开关', desc: '控制沙箱测试通道开关', order: 7 },
  safety: { label: '内容安全', desc: '拦截高风险违规词，拦截后不扣除商家积分', order: 8 },
  alert: { label: '告警通知', desc: '配置异常阈值及飞书、钉钉、企微群机器人通知', order: 9 },
}

function selectSettingTab(key: string) {
  settingKeyword.value = ''
  activeSettingGroup.value = key
}

const settingSelectOptions: Record<string, Array<{ label: string; value: string }>> = {
  image_moderation_provider: [
    { label: '本地规则与元数据预检', value: 'local' },
    { label: '阿里云内容安全 2.0', value: 'aliyun_green' },
    { label: '腾讯云图片内容安全 IMS', value: 'tencent_ims' },
    { label: '自定义 HTTPS 审核接口', value: 'custom_webhook' },
  ],
  storage_driver: [
    { label: '本地存储', value: 'local' },
    { label: 'MinIO / S3 兼容存储', value: 's3' },
    { label: '阿里云 OSS', value: 'aliyun_oss' },
    { label: '腾讯云 COS', value: 'tencent_cos' },
  ],
  mail_driver: [
    { label: '自动识别（优先 Resend，其次 SMTP）', value: 'auto' },
    { label: 'SMTP 认证发信', value: 'smtp' },
    { label: 'Resend 邮件 API', value: 'resend' },
  ],
  smtp_encryption: [
    { label: 'SSL 加密（推荐 465 端口）', value: 'ssl' },
    { label: 'STARTTLS 加密（587 端口）', value: 'tls' },
    { label: '不加密（仅内网调试）', value: 'none' },
  ],
}

function configLabel(row: any): string {
  if (row.config_key === 'site_logo') return '品牌 Logo'
  if (row.config_key === 'sandbox_enabled') return '沙箱测试通道开关'
  return row.description || row.config_key
}

function configHelperHint(key: string): string {
  const map: Record<string, string> = {
    site_logo: '支持 PNG、JPG、WEBP 格式，建议透明背景横版图标，大小不超过 5MB',
    sandbox_enabled: '开启后允许使用测试支付通道完成模拟下单与充值，正式上线运营时请关闭',
    storage_presigned_download: '开启后，大图片、视频下载与工作台预览直接走对象存储/CDN 短时签名直链，不占用服务器带宽',
    s3_endpoint: 'MinIO 或兼容 S3 服务接入地址，例如 http://minio:9000 或 https://s3.amazonaws.com',
    s3_public_endpoint: '可选，绑定公网或 CDN 加速域名后填写，留空则使用接入端点',
    aliyun_oss_endpoint: '例如 https://oss-cn-hangzhou.aliyuncs.com（不含 Bucket 名称）',
    aliyun_oss_public_endpoint: '可选，绑定阿里云 CDN 自定义域名后填写，留空则使用 Bucket 默认域名',
    tencent_cos_endpoint: '可选，留空自动使用 https://{Bucket}.cos.{Region}.myqcloud.com',
    tencent_cos_public_endpoint: '可选，绑定腾讯云 CDN 加速域名后填写',
    tencent_cos_bucket: '腾讯云存储桶名称需包含 APPID，例如 tide-assets-1250000000',
    smtp_host: '例如腾讯企业邮 smtp.exmail.qq.com、阿里云邮件推送 smtpdm.aliyun.com',
    resend_api_key: '使用 Resend 发信时填写，未填写时自动使用上方 SMTP 配置',
  }
  return map[key] || ''
}

function configPlaceholder(key: string): string {
  const map: Record<string, string> = {
    s3_endpoint: 'http://minio:9000',
    s3_public_endpoint: 'https://cdn.example.com',
    s3_region: 'us-east-1',
    s3_bucket: 'tide-assets',
    s3_access_key: '请输入 S3 AccessKey ID',
    s3_secret_key: '请输入 S3 AccessKey Secret',
    aliyun_oss_endpoint: 'https://oss-cn-hangzhou.aliyuncs.com',
    aliyun_oss_public_endpoint: 'https://cdn.example.com',
    aliyun_oss_region: 'cn-hangzhou',
    aliyun_oss_bucket: 'tide-prod-bucket',
    aliyun_oss_access_key: '请输入阿里云 AccessKey ID (LTAI...)',
    aliyun_oss_secret_key: '请输入阿里云 AccessKey Secret',
    tencent_cos_endpoint: '留空自动按地域生成',
    tencent_cos_public_endpoint: 'https://cos-cdn.example.com',
    tencent_cos_region: 'ap-guangzhou',
    tencent_cos_bucket: 'tide-assets-1250000000',
    tencent_cos_access_key: '请输入腾讯云 SecretId (AKID...)',
    tencent_cos_secret_key: '请输入腾讯云 SecretKey',
    smtp_host: 'smtp.exmail.qq.com',
    smtp_username: 'noreply@example.com',
    smtp_password: '请输入邮箱密码或授权码',
    smtp_from_address: 'noreply@example.com',
    resend_api_key: 're_xxxxxxxxxxxxxxxx',
    alert_webhook_url: 'https://open.feishu.cn/open-apis/bot/v2/hook/...',
  }
  return map[key] || '请输入'
}

const currentStorageDriver = computed(() => {
  const hit = (settingsData.value.configs || []).find((c: any) => c.config_key === 'storage_driver')
  return String(hit?.config_value || 'local').trim().toLowerCase()
})

function isStorageItemVisible(row: any): boolean {
  const key = String(row.config_key || '')
  if (key === 'max_upload_mb' || key === 'storage_driver') return true
  const drv = currentStorageDriver.value
  if (drv === 'local') return false
  if (key === 'storage_presigned_download') return true
  if (drv === 's3') return key.startsWith('s3_')
  if (drv === 'aliyun_oss') return key.startsWith('aliyun_oss_')
  if (drv === 'tencent_cos') return key.startsWith('tencent_cos_')
  return false
}

const settingGroups = computed(() => {
  const configs: any[] = settingsData.value.configs || []
  const map = new Map<string, any[]>()
  for (const item of configs) {
    const g = item.config_key === 'sandbox_enabled' ? 'site' : String(item.config_group || 'other')
    if (!map.has(g)) map.set(g, [])
    map.get(g)!.push(item)
  }
  const siteItems = map.get('site')
  if (siteItems && siteItems.length > 1) {
    const sandboxIdx = siteItems.findIndex((i) => i.config_key === 'sandbox_enabled')
    const logoIdx = siteItems.findIndex((i) => i.config_key === 'site_logo')
    if (sandboxIdx !== -1 && logoIdx !== -1 && sandboxIdx !== logoIdx + 1) {
      const [sandboxItem] = siteItems.splice(sandboxIdx, 1)
      const newLogoIdx = siteItems.findIndex((i) => i.config_key === 'site_logo')
      siteItems.splice(newLogoIdx + 1, 0, sandboxItem)
    }
  }
  const groups = Array.from(map.entries())
    .map(([key, items]) => {
      const meta = settingGroupMeta[key] || { label: `其他配置 (${key})`, desc: '扩展系统运行参数', order: 99 }
      return { key, label: meta.label, desc: meta.desc, order: meta.order, items }
    })
  groups.push({
    key: 'pricing',
    label: '积分计费',
    desc: '设置制作 AI 图片与 AI 视频时每次扣除的积分数量',
    order: 1.5,
    items: [],
  })
  return groups.sort((a, b) => a.order - b.order)
})

const visibleImagePrices = computed(() => {
  const rows: any[] = settingsData.value.model_prices || []
  return rows.filter((r) => r.model_type !== 'video_gen' && (showSandboxPrices.value || Number(r.is_sandbox) !== 1))
})

const visibleVideoPrices = computed(() => {
  const rows: any[] = settingsData.value.model_prices || []
  return rows.filter((r) => r.model_type === 'video_gen' && (showSandboxPrices.value || Number(r.is_sandbox) !== 1))
})

function taskTypeLabel(t: string): string {
  const map: Record<string, string> = {
    image_gen: '创意生图',
    main_image: '商品主图',
    product_set: '商品套图',
    detail_page: '详情长图',
    sku_batch: 'SKU 批量图',
    replicate: '爆款复刻',
    inpaint: '局部重绘',
    video_gen: 'AI 视频',
    default: '通用生图',
  }
  return map[t] || t
}

function isPriceDirty(row: any): boolean {
  const orig = priceSnapshot.value[Number(row.id)]
  return orig !== undefined && orig !== Number(row.credits_per_unit)
}

const visibleSettingGroups = computed(() => {
  const kw = settingKeyword.value.trim().toLowerCase()
  return settingGroups.value
    .filter((g) => Boolean(kw) || g.key === activeSettingGroup.value)
    .map((g) => {
      let items = g.key === 'storage' ? g.items.filter((r: any) => isStorageItemVisible(r)) : g.items
      if (kw) {
        items = items.filter(
          (r: any) =>
            String(r.config_key || '').toLowerCase().includes(kw) ||
            String(r.description || '').toLowerCase().includes(kw) ||
            String(r.config_value || '').toLowerCase().includes(kw)
        )
      }
      return { ...g, items }
    })
    .filter((g) => g.items.length > 0)
})

function isBoolTrue(val: any): boolean {
  const s = String(val ?? '').trim().toLowerCase()
  return s === 'true' || s === '1' || s === 'yes'
}

function setBoolValue(row: any, nextVal: boolean) {
  const orig = settingsSnapshot.value[row.config_key] ?? String(row.config_value ?? '')
  const usesNumeric = orig === '0' || orig === '1'
  row.config_value = usesNumeric ? (nextVal ? '1' : '0') : nextVal ? 'true' : 'false'
}

function isLongTextConfig(row: any): boolean {
  const key = String(row.config_key || '')
  if (key.includes('keywords') || key.includes('domains') || key.includes('webhook')) return true
  return String(row.config_value || '').length > 56
}

function valueTypeLabel(t: string): string {
  const map: Record<string, string> = {
    boolean: '布尔开关',
    number: '数值参数',
    integer: '整数参数',
    secret: '敏感密钥',
    json: 'JSON 配置',
    string: '文本参数',
  }
  return map[t] || '文本参数'
}

function configUnit(key: string): string {
  if (key.includes('_mb')) return 'MB'
  if (key.includes('_seconds')) return '秒'
  if (key.includes('_per_min')) return '次/分'
  if (key.includes('rate_threshold')) return '%'
  return ''
}

function isConfigDirty(row: any): boolean {
  const snap = settingsSnapshot.value[row.config_key]
  return snap !== undefined && snap !== String(row.config_value ?? '')
}

const settingsDirtyCount = computed(() => {
  return (settingsData.value.configs || []).filter((r: any) => isConfigDirty(r)).length
})

function captureSettingsSnapshot(configs: any[], modelPrices?: any[]) {
  const next: Record<string, string> = {}
  for (const c of configs || []) {
    next[String(c.config_key)] = String(c.config_value ?? '')
  }
  settingsSnapshot.value = next
  if (modelPrices) {
    const pSnap: Record<number, number> = {}
    for (const p of modelPrices) {
      p.credits_per_unit = Number(p.credits_per_unit || 1)
      pSnap[Number(p.id)] = p.credits_per_unit
    }
    priceSnapshot.value = pSnap
  }
}

function resetConfigs() {
  for (const c of settingsData.value.configs || []) {
    if (settingsSnapshot.value[c.config_key] !== undefined) {
      c.config_value = settingsSnapshot.value[c.config_key]
    }
  }
  logoImgError.value = false
  ElMessage.info('已还原未保存的配置修改')
}

function triggerLogoUpload() {
  const el = Array.isArray(logoFileInput.value) ? logoFileInput.value[0] : logoFileInput.value
  el?.click()
}

async function onLogoFileChange(e: Event, row: any) {
  const input = e.target as HTMLInputElement
  const file = input.files?.[0]
  input.value = ''
  if (!file) return
  if (file.size > 5 * 1024 * 1024) {
    ElMessage.warning('Logo 图片不能超过 5MB')
    return
  }
  uploadingLogo.value = true
  try {
    const res = await adminApi.uploadLogo(file)
    if (res?.logo_url) {
      logoImgError.value = false
      row.config_value = res.logo_url
      settingsSnapshot.value[row.config_key] = res.logo_url
      await siteStore.refresh()
      ElMessage.success('品牌 Logo 已上传并更新')
    }
  } finally {
    uploadingLogo.value = false
  }
}

function resetBrandLogo(row: any) {
  logoImgError.value = false
  row.config_value = '/logo-tide.svg'
}

const filteredOpLogs = computed(() => {
  const rows = settingsData.value.operation_logs || []
  const kw = logKeyword.value.trim().toLowerCase()
  if (!kw) return rows
  return rows.filter(
    (r: any) =>
      String(r.operator_username || '').toLowerCase().includes(kw) ||
      String(r.operator_nickname || '').toLowerCase().includes(kw) ||
      String(r.module || '').toLowerCase().includes(kw) ||
      String(r.action || '').toLowerCase().includes(kw) ||
      String(r.ip || '').toLowerCase().includes(kw)
  )
})

const filteredPayments = computed(() => {
  const rows = ordersData.value.payments || []
  const kw = orderKeyword.value.trim().toLowerCase()
  const st = orderStatusFilter.value
  return rows.filter((r: any) => {
    if (st) {
      if (st === 'paid' && !['paid', 'succeeded'].includes(String(r.status))) return false
      if (st !== 'paid' && String(r.status) !== st) return false
    }
    if (kw) {
      const hay = `${r.order_no || ''} ${r.tenant_name || ''}`.toLowerCase()
      if (!hay.includes(kw)) return false
    }
    return true
  })
})

const rolesPager = useClientPager(() => rolesData.value.roles || [], 10)
const callLogsPager = useClientPager(() => modelsData.value.call_logs || [], 10)
const creditAccountsPager = useClientPager(() => creditsData.value.accounts || [], 10)
const creditTxPager = useClientPager(() => creditsData.value.transactions || [], 10)
const paymentsPager = useClientPager(() => filteredPayments.value, 10)
const invoicesPager = useClientPager(() => adminInvoices.value || [], 10)
const safetyLogsPager = useClientPager(() => alertsData.value?.safety_audit_logs || [], 10)
const opLogsPager = useClientPager(() => filteredOpLogs.value, 10)
const paymentChannels = ref<any[]>([])
const testingModelId = ref<number | null>(null)
const channelDialog = ref(false)
const channelForm = reactive<any>({
  id: 0,
  name: '',
  app_id: '',
  mch_id: '',
  secret: '',
  public_key: '',
  notify_url: '/api/v1/payment/callback',
  is_enabled: 0,
  is_default: 0,
})

const providerDialog = ref(false)
const providerForm = reactive({ id: 0, name: '', api_base_url: '', api_key: '', max_concurrency: 10, timeout_seconds: 120 })

const tenantCreateDialog = ref(false)
const creatingTenant = ref(false)
const tenantCreateForm = reactive({
  name: '',
  industry: '',
  username: '',
  email: '',
  password: '',
  contact_name: '',
  contact_phone: '',
  plan_id: 1,
  plan_expire_at: '',
  initial_credits: 0,
  status: 1,
  send_welcome_email: false,
})

const userCreateDialog = ref(false)
const creatingUser = ref(false)
const tenantOptions = ref<any[]>([])
const userCreateForm = reactive({
  account_type: 'platform_admin' as 'platform_admin' | 'merchant_member',
  tenant_id: undefined as number | undefined,
  member_role: 'member',
  username: '',
  nickname: '',
  email: '',
  phone: '',
  password: '',
  role_ids: [] as number[],
  status: 1,
})

function generateStrongPassword(len = 12): string {
  const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789!@#$%'
  let pwd = ''
  for (let i = 0; i < len; i++) {
    pwd += chars.charAt(Math.floor(Math.random() * chars.length))
  }
  return pwd
}

function defaultExpireDate(days = 30): string {
  const d = new Date(Date.now() + days * 86400 * 1000)
  const y = d.getFullYear()
  const m = String(d.getMonth() + 1).padStart(2, '0')
  const day = String(d.getDate()).padStart(2, '0')
  return `${y}-${m}-${day}`
}

async function openTenantCreate() {
  if (!adminPlans.value.length) {
    adminPlans.value = await adminApi.plans().catch(() => [])
  }
  const freePlan = adminPlans.value.find((p: any) => p.code === 'free') || adminPlans.value[0]
  tenantCreateForm.name = ''
  tenantCreateForm.industry = ''
  tenantCreateForm.username = ''
  tenantCreateForm.email = ''
  tenantCreateForm.password = generateStrongPassword()
  tenantCreateForm.contact_name = ''
  tenantCreateForm.contact_phone = ''
  tenantCreateForm.plan_id = freePlan ? Number(freePlan.id) : 1
  tenantCreateForm.plan_expire_at = defaultExpireDate(30)
  tenantCreateForm.initial_credits = 0
  tenantCreateForm.status = 1
  tenantCreateForm.send_welcome_email = false
  tenantCreateDialog.value = true
}

async function submitTenantCreate() {
  if (!tenantCreateForm.name.trim()) {
    ElMessage.warning('请填写商家名称')
    return
  }
  if (!tenantCreateForm.username.trim() || !tenantCreateForm.email.trim()) {
    ElMessage.warning('请填写主管理员账号和邮箱')
    return
  }
  if (tenantCreateForm.password.length < 8) {
    ElMessage.warning('初始密码至少 8 位')
    return
  }
  creatingTenant.value = true
  try {
    const res = await adminApi.createTenant({
      name: tenantCreateForm.name.trim(),
      industry: tenantCreateForm.industry.trim(),
      username: tenantCreateForm.username.trim(),
      email: tenantCreateForm.email.trim(),
      password: tenantCreateForm.password,
      contact_name: tenantCreateForm.contact_name.trim(),
      contact_phone: tenantCreateForm.contact_phone.trim(),
      plan_id: tenantCreateForm.plan_id,
      plan_expire_at: tenantCreateForm.plan_expire_at,
      initial_credits: tenantCreateForm.initial_credits,
      status: tenantCreateForm.status,
      send_welcome_email: tenantCreateForm.send_welcome_email,
    })
    tenantCreateDialog.value = false
    const code = res?.tenant?.tenant_code || ''
    const mailNote = tenantCreateForm.send_welcome_email
      ? (res?.email_sent ? '，开户邮件已发送' : '，开户邮件发送未成功（请检查邮件服务配置）')
      : ''
    await ElMessageBox.alert(
      `商家「${tenantCreateForm.name}」已开通（编号：${code}）${mailNote}。\n登录账号：${tenantCreateForm.username}\n初始密码：${tenantCreateForm.password}\n请及时妥善交付客户并提醒登录后修改密码。`,
      '开户成功',
      { confirmButtonText: '我知道了', type: 'success' }
    )
    loadTab('tenants')
  } finally {
    creatingTenant.value = false
  }
}

async function openUserCreate() {
  if (!tenantOptions.value.length) {
    const res = await adminApi.tenants({ page: 1, page_size: 100 }).catch(() => ({ items: [] }))
    tenantOptions.value = res?.items || []
  }
  userCreateForm.account_type = 'platform_admin'
  userCreateForm.tenant_id = undefined
  userCreateForm.member_role = 'member'
  userCreateForm.username = ''
  userCreateForm.nickname = ''
  userCreateForm.email = ''
  userCreateForm.phone = ''
  userCreateForm.password = generateStrongPassword()
  userCreateForm.role_ids = []
  userCreateForm.status = 1
  userCreateDialog.value = true
}

async function submitUserCreate() {
  if (!userCreateForm.username.trim() || !userCreateForm.email.trim()) {
    ElMessage.warning('请填写登录账号和邮箱')
    return
  }
  if (userCreateForm.password.length < 8) {
    ElMessage.warning('初始密码至少 8 位')
    return
  }
  if (userCreateForm.account_type === 'merchant_member' && !userCreateForm.tenant_id) {
    ElMessage.warning('请选择归属商家')
    return
  }
  creatingUser.value = true
  try {
    await adminApi.createUser({
      account_type: userCreateForm.account_type,
      tenant_id: userCreateForm.account_type === 'merchant_member' ? userCreateForm.tenant_id : undefined,
      member_role: userCreateForm.member_role,
      username: userCreateForm.username.trim(),
      nickname: userCreateForm.nickname.trim(),
      email: userCreateForm.email.trim(),
      phone: userCreateForm.phone.trim(),
      password: userCreateForm.password,
      role_ids: userCreateForm.role_ids,
      status: userCreateForm.status,
    })
    userCreateDialog.value = false
    await ElMessageBox.alert(
      `用户「${userCreateForm.username}」已创建。\n登录邮箱：${userCreateForm.email}\n初始密码：${userCreateForm.password}\n请妥善通知并提醒首次登录后修改密码。`,
      '创建成功',
      { confirmButtonText: '我知道了', type: 'success' }
    )
    loadTab('users')
  } finally {
    creatingUser.value = false
  }
}

const adjustDialog = ref(false)
const adjustForm = reactive({ tenant_id: 0, tenant_name: '', delta: 500, remark: '平台运营赠送积分' })

const kpis = computed(() => {
  const s = stats.value.summary || {}
  return [
    { label: '注册商家数 / 7日活跃用户', value: `${s.total_tenants || 0} / ${s.active_users_7d || 0}`, sub: `总用户 ${s.total_users || 0}` },
    { label: '今日生成图片 / 视频', value: `${s.today_images || 0} / ${s.today_videos || 0}`, sub: `今日任务 ${s.today_tasks || 0} · 成功率 ${s.success_rate || 100}%`, accent: 'text-[#405CFF]' },
    { label: '已收款 / 预估差额', value: `¥${s.recharge_revenue || 0}`, sub: `预估AI成本 ¥${s.ai_total_cost || 0} · 差额 ¥${s.gross_profit || 0}`, accent: 'text-emerald-600' },
    { label: '累计消费积分 / 模型调用', value: `${s.credits_consumed || 0}`, sub: `模型调用 ${s.ai_call_count || 0} 次` },
  ]
})

async function renderChart() {
  await nextTick()
  if (!trendChartRef.value) return
  const chart = echarts.init(trendChartRef.value)
  const list = stats.value.daily_trend || []
  chart.setOption({
    tooltip: { trigger: 'axis' },
    legend: { data: ['生成任务数', '生成图片数', '消耗积分'] },
    grid: { left: 40, right: 20, top: 36, bottom: 26 },
    xAxis: { type: 'category', data: list.map((x: any) => x.stat_date) },
    yAxis: { type: 'value' },
    series: [
      { name: '生成任务数', type: 'bar', data: list.map((x: any) => x.tasks_total), itemStyle: { color: '#405CFF' } },
      { name: '生成图片数', type: 'line', smooth: true, data: list.map((x: any) => x.images_generated), itemStyle: { color: '#10B981' } },
      { name: '消耗积分', type: 'line', smooth: true, data: list.map((x: any) => x.credits_consumed), itemStyle: { color: '#F59E0B' } },
    ],
  })
}

async function loadTab(name: string | number) {
  const t = String(name)
  if (t === 'dashboard') {
    const [st, mAudit] = await Promise.all([
      adminApi.statistics(),
      adminApi.marginAudit(0.35).catch(() => null),
    ])
    stats.value = st
    marginAudit.value = mAudit
    renderChart()
  } else if (t === 'tenants') {
    const [res, leads, summary] = await Promise.all([
      adminApi.tenants({
        page: tenantPage.value,
        page_size: tenantPageSize.value,
        keyword: tenantKeyword.value.trim() || undefined,
      }),
      adminApi.leads(),
      adminApi.leadsSummary().catch(() => null),
    ])
    tenants.value = res.items || []
    tenantTotal.value = Number(res.total ?? tenants.value.length)
    enterpriseLeads.value = leads || []
    leadSummary.value = summary
  } else if (t === 'users') {
    const res = await adminApi.users({
      page: userPage.value,
      page_size: userPageSize.value,
      keyword: userKeyword.value.trim() || undefined,
    })
    users.value = res.items || []
    userTotal.value = Number(res.total ?? users.value.length)
    availableRoles.value = res.roles || []
  } else if (t === 'roles') {
    rolesData.value = await adminApi.roles()
  } else if (t === 'models') {
    modelsData.value = await adminApi.models()
  } else if (t === 'templates') {
    adminTemplates.value = await adminApi.templates({
      category: adminTemplateCategory.value || undefined,
      keyword: adminTemplateKeyword.value.trim() || undefined,
    })
  } else if (t === 'tasks') {
    const res = await adminApi.tasks({
      page: taskPage.value,
      page_size: taskPageSize.value,
      status: taskStatusFilter.value || undefined,
      keyword: taskKeyword.value.trim() || undefined,
    })
    platformTasks.value = res.items || []
    taskTotal.value = Number(res.total ?? platformTasks.value.length)
    queueMonitor.value = res.queue_monitor || queueMonitor.value
  } else if (t === 'credits') {
    const [cr, rpkgs] = await Promise.all([
      adminApi.credits(),
      adminApi.rechargePackages().catch(() => []),
    ])
    creditsData.value = cr
    adminRechargePackages.value = rpkgs || []
  } else if (t === 'orders') {
    const [ord, invs, fin, mAudit] = await Promise.all([
      adminApi.orders(),
      adminApi.invoices(),
      adminApi.financeReconcile().catch(() => null),
      adminApi.marginAudit(0.35).catch(() => null),
    ])
    ordersData.value = ord
    adminInvoices.value = invs || []
    financeReport.value = fin
    marginAudit.value = mAudit
  } else if (t === 'plans') {
    adminPlans.value = await adminApi.plans().catch(() => [])
  } else if (t === 'payments') {
    paymentChannels.value = (await adminApi.paymentChannels()) || []
  } else if (t === 'settings' || t === 'logs') {
    const [cfg, al] = await Promise.all([adminApi.settings(), adminApi.alerts()])
    settingsData.value = cfg
    captureSettingsSnapshot(cfg?.configs || [], cfg?.model_prices || [])
    alertsData.value = al
  }
}

async function toggleTenantStatus(row: any) {
  const next = row.status === 1 ? 0 : 1
  await ElMessageBox.confirm(`确认${next === 1 ? '解禁' : '禁用'}商家 ${row.name}？`, '二次确认', { type: 'warning' })
  await adminApi.updateTenant(row.id, { status: next })
  ElMessage.success('状态已更新')
  loadTab('tenants')
}

async function updateLeadStatus(row: any, status: string) {
  const { value } = await ElMessageBox.prompt('可填写跟进备注（选填）', `更新线索状态 - ${row.company_name}`, {
    inputPlaceholder: '例如：已加微信发送企业版方案',
  })
  await adminApi.updateLead(row.id, { status, follow_up_note: value || '' })
  ElMessage.success('线索状态已更新')
  loadTab('tenants')
}

async function toggleUserStatus(row: any) {
  await adminApi.updateUser(row.id, { status: row.status === 1 ? 0 : 1 })
  ElMessage.success('用户状态已更新')
  loadTab('users')
}

async function openTenantDetail(id: number) {
  tenantDetailData.value = await adminApi.tenantDetail(id)
  tenantDetailDrawer.value = true
}

async function openTenantEdit(row: any) {
  if (!adminPlans.value.length) {
    adminPlans.value = await adminApi.plans().catch(() => [])
  }
  const rawExp = String(row.plan_expire_at || '')
  Object.assign(tenantForm, {
    id: row.id,
    name: row.name || '',
    contact_name: row.contact_name || '',
    contact_phone: row.contact_phone || '',
    contact_email: row.contact_email || '',
    industry: row.industry || '',
    plan_id: Number(row.plan_id || 1),
    plan_expire_at: rawExp ? rawExp.slice(0, 10) : '',
    audit_status: row.audit_status || 'approved',
    max_concurrency: row.max_concurrency || 3,
    max_members: row.max_members || 5,
    status: row.status === 1 ? 1 : 0,
  })
  tenantEditDialog.value = true
}

async function saveTenantEdit() {
  await adminApi.updateTenant(tenantForm.id, { ...tenantForm })
  ElMessage.success('商家信息已更新')
  tenantEditDialog.value = false
  loadTab('tenants')
}

async function openUserDetail(id: number) {
  userDetailData.value = await adminApi.userDetail(id)
  userDetailDrawer.value = true
}

function openUserEdit(row: any) {
  Object.assign(userForm, {
    id: row.id,
    nickname: row.nickname || '',
    email: row.email || '',
    phone: row.phone || '',
    role_ids: [...(row.role_ids || [])],
    password: '',
    status: row.status === 1 ? 1 : 0,
    is_super_admin: row.is_super_admin ? 1 : 0,
  })
  userEditDialog.value = true
}

async function saveUserEdit() {
  const payload: any = {
    nickname: userForm.nickname,
    email: userForm.email,
    phone: userForm.phone,
    role_ids: userForm.role_ids,
    status: userForm.status,
  }
  if (userForm.password) payload.password = userForm.password
  await adminApi.updateUser(userForm.id, payload)
  ElMessage.success('用户信息已更新')
  userEditDialog.value = false
  loadTab('users')
}

async function removeUser(row: any) {
  await ElMessageBox.confirm(`确认删除用户 ${row.username}？删除后将立即吊销该用户所有登录会话。`, '删除确认', { type: 'warning' })
  await adminApi.deleteUser(row.id)
  ElMessage.success('用户已删除')
  loadTab('users')
}

function openRoleCreate() {
  Object.assign(roleForm, { id: 0, code: '', name: '', description: '', status: 1, permission_ids: [] })
  roleDialog.value = true
}

function openRoleEdit(row: any) {
  Object.assign(roleForm, {
    id: row.id,
    code: row.code,
    name: row.name,
    description: row.description || '',
    status: row.status === 1 ? 1 : 0,
    permission_ids: [...(row.permission_ids || [])],
  })
  roleDialog.value = true
}

async function saveRole() {
  if (roleForm.id > 0) {
    await adminApi.updateRole(roleForm.id, {
      name: roleForm.name,
      description: roleForm.description,
      status: roleForm.status,
      permission_ids: roleForm.permission_ids,
    })
    ElMessage.success('角色权限已更新')
  } else {
    await adminApi.createRole({
      code: roleForm.code,
      name: roleForm.name,
      description: roleForm.description,
      permission_ids: roleForm.permission_ids,
    })
    ElMessage.success('自定义角色已创建')
  }
  roleDialog.value = false
  loadTab('roles')
}

async function removeRole(row: any) {
  await ElMessageBox.confirm(`确认删除自定义角色 ${row.name} (${row.code})？`, '删除确认', { type: 'warning' })
  await adminApi.deleteRole(row.id)
  ElMessage.success('角色已删除')
  loadTab('roles')
}

function openProviderEdit(row: any) {
  providerForm.id = row.id
  providerForm.name = row.name
  providerForm.api_base_url = row.api_base_url || ''
  providerForm.api_key = ''
  providerForm.max_concurrency = row.max_concurrency || 10
  providerForm.timeout_seconds = row.timeout_seconds || 120
  providerDialog.value = true
}

async function saveProvider() {
  await adminApi.updateProvider(providerForm.id, { ...providerForm })
  ElMessage.success('服务商配置已保存')
  providerDialog.value = false
  loadTab('models')
}

async function testModel(modelId: number) {
  testingModelId.value = modelId
  try {
    const res = await modelApi.test(modelId)
    if (res.ok) ElMessage.success(`${res.message} (${res.latency_ms}ms)`)
    else ElMessage.warning(`${res.error_code || 'FAIL'}: ${res.message}`)
    loadTab('models')
  } finally {
    testingModelId.value = null
  }
}

async function adminRetry(taskNo: string) {
  await adminApi.retryTask(taskNo)
  ElMessage.success('已重新入队')
  loadTab('tasks')
}

async function adminCancel(taskNo: string) {
  await adminApi.cancelTask(taskNo)
  ElMessage.success('已取消')
  loadTab('tasks')
}

function openAdjustCredit(tenantId: number, tenantName: string) {
  adjustForm.tenant_id = tenantId
  adjustForm.tenant_name = tenantName
  adjustForm.delta = 500
  adjustForm.remark = '平台运营积分调整'
  adjustDialog.value = true
}

async function submitAdjustCredit() {
  await adminApi.adjustCredits({ tenant_id: adjustForm.tenant_id, delta: adjustForm.delta, remark: adjustForm.remark })
  ElMessage.success('积分调整已生效')
  adjustDialog.value = false
  loadTab(tab.value)
}

async function refundOrder(orderNo: string) {
  const { value } = await ElMessageBox.prompt('请输入退款原因', '订单退款审核')
  await adminApi.refundOrder(orderNo, value || '管理员审核退款')
  ElMessage.success('退款已完成')
  loadTab('orders')
}

async function syncOrder(orderNo: string) {
  const res = await adminApi.syncOrder(orderNo)
  ElMessage.success(res?.message || '查单完成')
  loadTab('orders')
}

function parseJsonArray(raw: any): string[] {
  if (Array.isArray(raw)) return raw.map((x) => String(x))
  if (typeof raw === 'string' && raw.trim()) {
    try {
      const parsed = JSON.parse(raw)
      if (Array.isArray(parsed)) return parsed.map((x) => String(x))
    } catch {
      return raw.split(',').map((s) => s.trim()).filter(Boolean)
    }
  }
  return []
}

function openPlanEdit(row: any | null) {
  if (row) {
    planForm.id = Number(row.id)
    planForm.code = String(row.code || '')
    planForm.name = String(row.name || '')
    planForm.description = String(row.description || '')
    planForm.price_monthly = Number(row.price_monthly ?? 0)
    planForm.price_yearly = Number(row.price_yearly ?? 0)
    planForm.duration_days = Number(row.duration_days ?? 30)
    planForm.monthly_credits = Number(row.monthly_credits ?? 0)
    planForm.image_quota = Number(row.image_quota ?? 100)
    planForm.video_quota = Number(row.video_quota ?? 0)
    planForm.max_concurrency = Number(row.max_concurrency ?? 3)
    planForm.max_upload_mb = Number(row.max_upload_mb ?? 30)
    planForm.storage_quota_gb = Number(row.storage_quota_gb ?? 10)
    planForm.max_team_members = Number(row.max_team_members ?? 5)
    planForm.allowed_models_text = parseJsonArray(row.allowed_models_json).join(', ')
    planForm.features_text = parseJsonArray(row.features_json).join('\n')
    planForm.sort_order = Number(row.sort_order ?? 0)
    planForm.status = Number(row.status ?? 1)
  } else {
    planForm.id = 0
    planForm.code = ''
    planForm.name = ''
    planForm.description = ''
    planForm.price_monthly = 99
    planForm.price_yearly = 999
    planForm.duration_days = 30
    planForm.monthly_credits = 1000
    planForm.image_quota = 500
    planForm.video_quota = 20
    planForm.max_concurrency = 5
    planForm.max_upload_mb = 30
    planForm.storage_quota_gb = 20
    planForm.max_team_members = 5
    planForm.allowed_models_text = ''
    planForm.features_text = ''
    planForm.sort_order = (adminPlans.value.length + 1) * 10
    planForm.status = 1
  }
  planDialog.value = true
}

function openRechargePkgEdit(row: any | null) {
  if (row) {
    rechargePkgForm.id = Number(row.id)
    rechargePkgForm.code = String(row.code || '')
    rechargePkgForm.name = String(row.name || '')
    rechargePkgForm.description = String(row.description || '')
    rechargePkgForm.amount = Number(row.amount ?? 0)
    rechargePkgForm.credits = Number(row.credits ?? 0)
    rechargePkgForm.bonus = Number(row.bonus ?? 0)
    rechargePkgForm.sort_order = Number(row.sort_order ?? 0)
    rechargePkgForm.status = Number(row.status ?? 1)
  } else {
    rechargePkgForm.id = 0
    rechargePkgForm.code = ''
    rechargePkgForm.name = ''
    rechargePkgForm.description = ''
    rechargePkgForm.amount = 99
    rechargePkgForm.credits = 1000
    rechargePkgForm.bonus = 100
    rechargePkgForm.sort_order = adminRechargePackages.value.length + 1
    rechargePkgForm.status = 1
  }
  rechargePkgDialog.value = true
}

async function submitRechargePkgEdit() {
  if (!rechargePkgForm.name.trim()) {
    ElMessage.warning('请填写充值包名称')
    return
  }
  savingRechargePkg.value = true
  try {
    await adminApi.saveRechargePackage({
      id: rechargePkgForm.id,
      code: rechargePkgForm.code,
      name: rechargePkgForm.name.trim(),
      description: rechargePkgForm.description.trim(),
      amount: rechargePkgForm.amount,
      credits: rechargePkgForm.credits,
      bonus: rechargePkgForm.bonus,
      sort_order: rechargePkgForm.sort_order,
      status: rechargePkgForm.status,
    })
    ElMessage.success('积分充值包已保存并同步生效')
    rechargePkgDialog.value = false
    loadTab('credits')
  } finally {
    savingRechargePkg.value = false
  }
}

async function submitPlanEdit() {
  if (!planForm.name.trim()) {
    ElMessage.warning('请填写套餐名称')
    return
  }
  savingPlan.value = true
  try {
    await adminApi.savePlan({
      id: planForm.id,
      code: planForm.code,
      name: planForm.name.trim(),
      description: planForm.description.trim(),
      price_monthly: planForm.price_monthly,
      price_yearly: planForm.price_yearly,
      duration_days: planForm.duration_days,
      monthly_credits: planForm.monthly_credits,
      image_quota: planForm.image_quota,
      video_quota: planForm.video_quota,
      max_concurrency: planForm.max_concurrency,
      max_upload_mb: planForm.max_upload_mb,
      storage_quota_gb: planForm.storage_quota_gb,
      max_team_members: planForm.max_team_members,
      allowed_models_json: planForm.allowed_models_text
        .split(',')
        .map((s: string) => s.trim())
        .filter(Boolean),
      features_json: planForm.features_text
        .split(/\r?\n/)
        .map((s: string) => s.trim())
        .filter(Boolean),
      sort_order: planForm.sort_order,
      status: planForm.status,
    })
    ElMessage.success('订阅套餐已保存并同步生效')
    planDialog.value = false
    loadTab('plans')
  } finally {
    savingPlan.value = false
  }
}

async function runMarginAudit() {
  loadingMarginAudit.value = true
  try {
    marginAudit.value = await adminApi.marginAudit(0.35)
    if (marginAudit.value?.healthy) {
      ElMessage.success(`毛利测算完成：最低毛利率 ${(Number(marginAudit.value.min_observed_margin || 0) * 100).toFixed(2)}%`)
    } else {
      ElMessage.warning(`发现 ${marginAudit.value?.violation_count || 0} 组定价低于 35% 毛利红线，请及时调整`)
    }
  } finally {
    loadingMarginAudit.value = false
  }
}

async function runReconcilePending() {
  reconcilingOrders.value = true
  try {
    const res = await adminApi.reconcilePendingOrders()
    lastReconcileResult.value = res
    const settled = Number(res?.pending_orders?.settled || 0)
    const staleRefunds = Number(res?.stale_refunds?.stale_count || 0)
    const healthy = Boolean(res?.ledger_audit?.healthy)
    ElMessage.success(`巡检完成：补单 ${settled} 笔，待核对退款 ${staleRefunds} 笔，账本${healthy ? '一致' : '存在异常'}`)
    if (tab.value === 'orders') {
      await loadTab('orders')
    }
  } finally {
    reconcilingOrders.value = false
  }
}

async function exportFinanceCsv() {
  const token = localStorage.getItem('tide_access_token') || ''
  const r = await fetch('/api/v1/admin/finance/reconcile/export', {
    headers: { Authorization: `Bearer ${token}` },
  })
  if (!r.ok) {
    ElMessage.error('导出财务对账 CSV 失败')
    return
  }
  const blob = await r.blob()
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = `tide_finance_reconcile_${Date.now()}.csv`
  a.click()
  URL.revokeObjectURL(url)
}

async function runMembershipCheck() {
  checkingMembership.value = true
  try {
    const res = await adminApi.processMembershipExpirations()
    ElMessage.success(`巡检完成：提醒 ${res?.reminded_count ?? 0} 户，到期降级 ${res?.downgraded_count ?? 0} 户`)
    loadTab('tenants')
  } finally {
    checkingMembership.value = false
  }
}

async function handleReviewInvoice(row: any, status: 'issued' | 'rejected') {
  if (status === 'issued') {
    const { value } = await ElMessageBox.prompt('请输入已开具的电子发票号码或下载链接', `开具发票 - ${row.invoice_no}`)
    await adminApi.reviewInvoice(row.id, { status: 'issued', invoice_code: value })
    ElMessage.success('已标记为已开票并通知商家')
  } else {
    const { value } = await ElMessageBox.prompt('请输入驳回原因（商家修正后可重新申请）', `驳回开票 - ${row.invoice_no}`)
    await adminApi.reviewInvoice(row.id, { status: 'rejected', reject_reason: value })
    ElMessage.success('已驳回该开票申请')
  }
  loadTab('orders')
}

async function saveConfigs() {
  savingConfigs.value = true
  try {
    const dirtyPrices = (settingsData.value.model_prices || [])
      .filter((p: any) => isPriceDirty(p))
      .map((p: any) => ({ id: Number(p.id), credits_per_unit: Number(p.credits_per_unit) }))
    const creditRules = (settingsData.value.credit_rules || []).map((r: any) => ({
      rule_code: String(r.rule_code),
      credits_amount: Number(r.credits_amount ?? 0),
      status: Number(r.status ?? 0) === 1 ? 1 : 0,
    }))
    await adminApi.saveSettings(
      settingsData.value.configs || [],
      dirtyPrices.length ? dirtyPrices : undefined,
      creditRules.length ? creditRules : undefined
    )
    captureSettingsSnapshot(settingsData.value.configs || [], settingsData.value.model_prices || [])
    await siteStore.refresh()
    ElMessage.success('系统配置已保存')
    alertsData.value = await adminApi.alerts()
  } finally {
    savingConfigs.value = false
  }
}

async function handleTestAlert() {
  testingAlert.value = true
  try {
    await adminApi.testAlert()
    ElMessage.success('测试告警已发送至配置的群通知机器人')
  } finally {
    testingAlert.value = false
  }
}

function openChannelEdit(row: any) {
  channelForm.id = row.id
  channelForm.name = row.name
  channelForm.app_id = row.app_id || ''
  channelForm.mch_id = row.mch_id || ''
  channelForm.secret = ''
  channelForm.public_key = row.public_key || ''
  channelForm.notify_url = row.notify_url || '/api/v1/payment/callback'
  channelForm.is_enabled = row.is_enabled ? 1 : 0
  channelForm.is_default = row.is_default ? 1 : 0
  channelDialog.value = true
}

async function saveChannel() {
  await adminApi.updatePaymentChannel(channelForm.id, { ...channelForm })
  ElMessage.success('支付渠道配置已安全保存')
  channelDialog.value = false
  loadTab('payments')
}

watch(tab, (nextTab) => {
  loadTab(nextTab)
})

onMounted(() => loadTab(tab.value))
</script>

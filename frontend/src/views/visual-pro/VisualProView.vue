<template>
  <main class="visual-pro mx-auto max-w-[1440px] space-y-5">
    <header class="flex flex-wrap justify-between items-end gap-3">
      <div>
        <h1 class="text-2xl font-semibold tracking-tight text-slate-900">商品视觉生产专业版</h1>
        <p class="mt-1 text-sm text-slate-500">从实物参考到统一分镜，再到逐图审核与正式交付。</p>
      </div>
      <router-link to="/tasks" class="text-sm text-blue-600 hover:underline">全部生产任务</router-link>
    </header>

    <div v-if="catalog" class="grid grid-cols-1 xl:grid-cols-[minmax(340px,0.9fr)_minmax(450px,1.3fr)] items-start gap-5">
      <section class="panel space-y-5">
        <div class="flex justify-between items-center gap-2">
          <h2 class="section-heading">商品档案</h2>
          <span class="text-xs text-slate-500">参考图 {{ assets.length }}/4</span>
        </div>
        <div class="grid grid-cols-4 gap-3">
          <div v-for="a in assets" :key="a.id" class="relative aspect-square rounded-lg border overflow-hidden bg-slate-50">
            <PrivateAssetImage :asset-id="a.id" :alt="a.original_name || '商品参考图'"/>
            <button type="button" class="absolute top-1 right-1 bg-white/90 rounded-full w-6 h-6 shadow text-slate-700" aria-label="移除参考图" :disabled="busy" @click="assets = assets.filter(x => x.id !== a.id)">×</button>
          </div>
          <button v-if="assets.length < 4" type="button" :disabled="busy" @click="picker = true" class="aspect-square rounded-lg border border-dashed border-slate-300 text-sm text-blue-600 hover:bg-blue-50">+ 商品图</button>
        </div>
        <el-form label-position="top" :disabled="busy">
          <el-form-item label="商品名称（必填）"><el-input v-model="brief.product_name" maxlength="100" placeholder="例如：便携式咖啡杯"/></el-form-item>
          <el-form-item label="已核实商品事实（必填）"><el-input v-model="brief.product_facts" type="textarea" :rows="4" maxlength="1500" show-word-limit placeholder="材质、颜色、实际尺寸、功能、包装、配件与真实卖点"/></el-form-item>
          <div class="grid grid-cols-2 gap-x-3">
            <el-form-item label="品类">
              <el-select v-model="brief.category"><el-option v-for="x in catalog.categories" :key="x.code" :label="x.label" :value="x.code"/></el-select>
            </el-form-item>
            <el-form-item label="视觉渠道">
              <el-select v-model="brief.platform" @change="setPlatform"><el-option v-for="x in catalog.platforms" :key="x.code" :label="x.label" :value="x.code"/></el-select>
            </el-form-item>
            <el-form-item label="目标市场"><el-input v-model="brief.market" maxlength="80"/></el-form-item>
            <el-form-item label="文案语言"><el-input v-model="brief.language" maxlength="40"/></el-form-item>
            <el-form-item label="品牌（选填）"><el-input v-model="brief.brand" maxlength="80" placeholder="自有或授权品牌"/></el-form-item>
            <el-form-item label="品牌辅助色（选填）"><el-input v-model="brief.palette" maxlength="60" placeholder="#315CFF,#FFFFFF"/></el-form-item>
          </div>
          <el-form-item label="统一视觉风格">
            <el-select v-model="brief.style" filterable allow-create default-first-option class="w-full">
              <el-option v-for="x in ['清爽商业棚拍','高级极简','生活方式摄影','科技质感','自然柔光','高端轻奢']" :key="x" :label="x" :value="x"/>
            </el-select>
          </el-form-item>
          <el-form-item label="已审核文案（选填）"><el-input v-model="brief.approved_copy" type="textarea" :rows="2" maxlength="500" placeholder="仅填写允许出现在图中的真实文案。留空则要求模型留白。"/></el-form-item>
          <div class="grid grid-cols-2 gap-x-3">
            <el-form-item label="画面比例"><el-select v-model="brief.aspect_ratio"><el-option v-for="x in ratios" :key="x" :label="x" :value="x"/></el-select></el-form-item>
            <el-form-item label="清晰度"><el-select v-model="brief.resolution"><el-option v-for="x in resolutions" :key="x" :label="x" :value="x"/></el-select></el-form-item>
          </div>
          <el-form-item label="参考图生图模型">
            <el-select v-model="brief.model_id" class="w-full" placeholder="请选择可用模型"><el-option v-for="m in models" :key="m.id" :label="m.display_name + (m.is_sandbox ? '（沙箱）' : '')" :value="Number(m.id)" :disabled="!m.is_configured"/></el-select>
            <p class="text-xs text-slate-500 leading-5 mt-1">仅展示已具备参考图调用能力的适配器；沙箱输出不可正式交付。</p>
          </el-form-item>
        </el-form>
        <el-alert type="info" :closable="false" title="商品外观和文案为生产约束，不代表模型能够百分百还原；正式出图需人工验收。"/>
      </section>

      <div class="space-y-5">
        <section class="panel space-y-4">
          <div class="flex justify-between items-center gap-3">
            <h2 class="section-heading">生产分镜</h2>
            <el-button text :disabled="busy" @click="brief.slots = [...catalog.default_slots]">恢复标准套图</el-button>
          </div>
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
            <button v-for="shot in catalog.slots" :key="shot.code" type="button" :disabled="busy" @click="toggleShot(shot.code)" :aria-pressed="brief.slots.includes(shot.code)" class="shot p-3 rounded-lg border text-left transition" :class="brief.slots.includes(shot.code) ? 'selected' : 'border-slate-200'">
              <div class="flex justify-between gap-2 items-center"><span class="font-medium text-sm">{{ shot.label }}</span><span v-if="brief.slots.includes(shot.code)" class="text-xs text-blue-600">{{ brief.slots.indexOf(shot.code)+1 }}</span></div>
              <p class="text-xs text-slate-500 mt-1 leading-5">{{ shot.direction }}</p>
            </button>
          </div>
          <div class="flex flex-wrap justify-between items-center gap-2 pt-2 border-t">
            <span class="text-sm text-slate-600">{{ brief.slots.length }} 张 · {{ brief.aspect_ratio }} · {{ brief.resolution }}</span>
            <el-button type="primary" plain :disabled="!canPlan || busy" :loading="planning" @click="preview">规划并估算积分</el-button>
          </div>
          <div v-if="plan && isCurrent" class="border-t pt-4 space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
              <div><span class="text-sm text-slate-600">预计冻结</span><div class="text-3xl font-semibold text-slate-900">{{ plan.quote.total_credits }} <span class="text-sm font-normal">积分</span></div><span class="text-xs text-slate-500">单张 {{ plan.quote.unit_credits }} · 可用 {{ plan.quote.available_credits }}</span></div>
              <el-button type="primary" size="large" :disabled="busy || !plan.quote.sufficient || submitted" :loading="submitting" @click="submit">{{ submitted ? '已提交' : '确认并开始生产' }}</el-button>
            </div>
            <el-alert v-if="plan.quote.is_sandbox" title="沙箱联调模式：生成结果带测试标识，不可正式交付。" type="warning" :closable="false"/>
            <el-alert v-if="!plan.quote.sufficient" title="可用积分不足，请充值后重新估算。" type="warning" :closable="false"/>
            <el-collapse>
              <el-collapse-item v-for="(shot, i) in plan.slots" :key="shot.code" :title="`${i+1}. ${shot.slot_label} · ${shot.aspect_ratio}`">
                <pre class="whitespace-pre-wrap break-words text-xs leading-relaxed text-slate-600">{{ shot.prompt }}</pre>
              </el-collapse-item>
            </el-collapse>
          </div>
          <p v-else class="text-xs text-slate-500">服务端生成分镜提示词与精确价格；修改规格后需重新确认。</p>
        </section>

        <section class="panel space-y-4" v-if="task">
          <div class="flex flex-wrap justify-between items-start gap-3">
            <div><h2 class="section-heading">生产结果与验收</h2><p class="text-xs text-slate-500 mt-1">{{ task.task_no }} · {{ label(task.status) }}</p></div>
            <el-button :disabled="!terminal || approvedCount === 0 || busy" :loading="delivering" type="primary" @click="delivery">已审核交付包（{{ approvedCount }}）</el-button>
          </div>
          <el-progress :percentage="Number(task.progress || 0)" />
          <p class="text-xs text-slate-500">{{ task.completed_count }}/{{ task.total_count }} 成功 · {{ task.failed_count }} 失败 · 已扣 {{ task.actual_credits || 0 }} · 已退 {{ task.refunded_credits || 0 }} 积分</p>
          <div v-if="task.error_message" class="text-xs text-red-600">{{ task.error_message }}</div>
          <div class="flex flex-wrap gap-2">
            <el-button v-if="['failed','partial_success'].includes(task.status)" size="small" :disabled="busy" @click="retry">重试失败图</el-button>
            <el-button v-if="['queued','processing'].includes(task.status)" size="small" :disabled="busy" @click="cancel">取消未完成任务</el-button>
            <el-button v-if="task.results?.length" size="small" @click="rawZip">下载原始结果（含未审核图）</el-button>
            <el-button v-if="terminal" size="small" :disabled="busy" @click="restore()">载入原方案</el-button>
          </div>
          <el-alert v-if="Number(task.is_sandbox_output)" type="warning" :closable="false" title="测试沙箱结果 · 不可通过正式交付审核"/>
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <article v-for="r in results" :key="r.id" class="border border-slate-200 rounded-xl overflow-hidden">
              <button class="w-full h-52 bg-slate-50 cursor-zoom-in" type="button" @click="previewAsset = r.asset_file_id; previewOpen = true" aria-label="查看大图"><PrivateAssetImage :asset-id="r.asset_file_id" variant="preview" :alt="r.slot_label"/></button>
              <div class="p-3 space-y-2">
                <div class="flex justify-between items-center gap-2"><span class="font-semibold text-sm truncate">{{ r.slot_label }}</span><el-tag size="small" :type="decision(r) === 'approved' ? 'success' : decision(r) === 'rejected' ? 'danger' : 'info'">{{ reviewLabel(r) }}</el-tag></div>
                <div class="text-xs text-slate-500">{{ r.width }} × {{ r.height }} · {{ meta(r).visual_quality?.technical_status === 'pass' ? '技术规格合格' : '技术规格待检查' }}</div>
                <p v-if="meta(r).visual_review?.note" class="text-xs text-slate-600 break-words">{{ meta(r).visual_review.note }}</p>
                <div class="flex flex-wrap items-center gap-1">
                  <el-button size="small" type="success" plain :disabled="!terminal || busy || !canApprove(r)" @click="review(r,'approved')">通过</el-button>
                  <el-button size="small" type="danger" plain :disabled="!terminal || busy" @click="review(r,'rejected')">驳回</el-button>
                  <el-button size="small" text :disabled="!terminal || busy" @click="restore(r)">单张重做</el-button>
                </div>
              </div>
            </article>
          </div>
          <p v-if="!results.length" class="text-sm text-slate-500 py-5 text-center">任务尚无可验收图片</p>
        </section>
        <section class="panel">
          <h2 class="section-heading mb-3">生产记录</h2>
          <div v-if="!history.length" class="py-3 text-sm text-slate-500">暂无专业生产任务</div>
          <button v-for="item in history" :key="item.task_no" class="w-full flex items-center justify-between text-left py-3 border-b last:border-0 hover:bg-slate-50 gap-2" :disabled="busy" @click="selectTask(item.task_no)">
            <div class="min-w-0"><div class="text-sm font-medium truncate">{{ item.title }}</div><div class="text-xs text-slate-500">{{ item.created_at }}</div></div><span class="text-xs shrink-0 text-slate-600">{{ label(item.status) }} · {{ item.completed_count }}/{{ item.total_count }}</span>
          </button>
          <el-pagination v-if="historyTotal > 15" small layout="prev, pager, next" v-model:current-page="historyPage" :page-size="15" :total="historyTotal" @current-change="loadHistory"/>
        </section>
      </div>
    </div>
    <el-empty v-else description="正在读取专业生产配置，可刷新重试"/>
    <el-dialog v-model="previewOpen" title="商品图预览" width="min(900px, 92vw)" destroy-on-close><div class="h-[65vh]"><PrivateAssetImage v-if="previewOpen" :asset-id="previewAsset" variant="preview"/></div></el-dialog>
    <el-dialog v-model="approvalOpen" title="人工交付审核" width="min(520px, 92vw)" :close-on-click-modal="false" :close-on-press-escape="!operating" :show-close="!operating">
      <div class="space-y-3">
        <div class="h-48 rounded-lg bg-slate-50 overflow-hidden"><PrivateAssetImage v-if="approvalOpen && approvalTarget" :asset-id="approvalTarget.asset_file_id" variant="preview"/></div>
        <p class="text-sm text-slate-600">与真实商品及核准文案逐项核对后勾选，未完成的图片请驳回修正。</p>
        <div class="flex flex-col gap-2">
          <el-checkbox v-model="checklist.identity" :disabled="operating">商品主体、形态和材质准确</el-checkbox>
          <el-checkbox v-model="checklist.color_packaging" :disabled="operating">颜色、包装和标识准确</el-checkbox>
          <el-checkbox v-model="checklist.claim_accuracy" :disabled="operating">文案及规格真实、无虚构宣称</el-checkbox>
          <el-checkbox v-model="checklist.rights" :disabled="operating">图片与品牌素材使用权已确认</el-checkbox>
        </div>
      </div>
      <template #footer>
        <el-button :disabled="operating" @click="approvalOpen=false">取消</el-button>
        <el-button type="primary" :disabled="!isReviewComplete(checklist)" :loading="operating" @click="confirmApproval">确认通过</el-button>
      </template>
    </el-dialog>
    <AssetPickerDialog v-model="picker" :max-select="Math.max(1,4-assets.length)" default-category="product" @confirm="pickAssets"/>
  </main>
</template>

<script setup lang="ts">
import { computed, onMounted, onBeforeUnmount, reactive, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { ElMessage, ElMessageBox } from 'element-plus'
import { modelApi, taskApi } from '@/api'
import { http, makeIdempotencyKey, openSignedTaskZip } from '@/api/http'
import { visualProApi, emptyReviewChecklist, isReviewComplete, type Catalog, type Plan, type VisualBrief } from '@/api/visualPro'
import { useAuthStore } from '@/stores/auth'
import AssetPickerDialog from '@/components/AssetPickerDialog.vue'
import PrivateAssetImage from '@/components/PrivateAssetImage.vue'

const auth = useAuthStore()
const route = useRoute()
const brief = reactive<VisualBrief>({ product_name:'', product_facts:'', category:'general', platform:'china_market',
  market:'中国', language:'中文', brand:'', palette:'', style:'清爽商业棚拍', approved_copy:'',
  asset_ids:[], model_id:0, resolution:'2K', aspect_ratio:'1:1', slots:[] })
const catalog = ref<Catalog|null>(null)
const models = ref<any[]>([])
const assets = ref<any[]>([])
const picker = ref(false)
const previewOpen = ref(false)
const previewAsset = ref<number>(0)
const approvalOpen = ref(false)
const approvalTarget = ref<any>(null)
const approvalTaskNo = ref('')
const checklist = reactive(emptyReviewChecklist())
const plan = ref<Plan|null>(null)
const planKey = ref('')
const idem = ref('')
const planning = ref(false)
const submitting = ref(false)
const submitted = ref(false)
const operating = ref(false)
const delivering = ref(false)
const busy = computed(() => planning.value || submitting.value || operating.value || delivering.value)
const task = ref<any>(null)
const history = ref<any[]>([])
const historyTotal = ref(0)
const historyPage = ref(1)
const payload = computed<VisualBrief>(() => ({ ...brief, asset_ids: assets.value.map(a => Number(a.id)), slots:[...brief.slots] }))
const currentKey = computed(() => JSON.stringify(payload.value))
const isCurrent = computed(() => !!plan.value && planKey.value === currentKey.value)
const chosenModel = computed(() => models.value.find(m => Number(m.id) === brief.model_id))
const resolutions = computed<string[]>(() => (catalog.value?.resolutions || []).filter(r =>
  chosenModel.value?.capabilities?.resolutions?.includes(r) &&
  chosenModel.value?.prices?.some((p:any) => p.task_type === 'product_set' && p.resolution === r)
))
const ratios = computed<string[]>(() => (catalog.value?.ratios || []).filter(r => chosenModel.value?.capabilities?.aspect_ratios?.includes(r)))
const canPlan = computed(() => !!brief.product_name.trim() && !!brief.product_facts.trim() && !!brief.style.trim() && !!brief.market.trim() && !!brief.language.trim() && assets.value.length > 0 && brief.slots.length > 0 && !!chosenModel.value?.is_configured && assets.value.length <= Number(chosenModel.value?.capabilities?.max_ref_images || 0) && resolutions.value.includes(brief.resolution) && ratios.value.includes(brief.aspect_ratio))
const terminal = computed(() => ['succeeded','partial_success','failed','cancelled','refunded'].includes(task.value?.status))
const results = computed<any[]>(() => {
  const order = new Map((task.value?.subtasks || []).map((s:any) => [Number(s.id), Number(s.seq_index)]))
  return [...(task.value?.results || [])].sort((a:any,b:any) => Number(order.get(Number(a.subtask_id)) ?? 0) - Number(order.get(Number(b.subtask_id)) ?? 0))
})
function meta(r:any) { try { return typeof r.metadata_json === 'string' ? JSON.parse(r.metadata_json) || {} : r.metadata_json || {} } catch { return {} } }
function decision(r:any) { return meta(r).visual_review?.decision || 'pending' }
function canApprove(r:any) { return !Number(r.is_sandbox_output) && meta(r).visual_quality?.technical_status === 'pass' }
const approvedCount = computed(() => results.value.filter(r => decision(r)==='approved' && canApprove(r)).length)
function label(status:string) { return ({queued:'排队中',processing:'生产中',succeeded:'已完成',partial_success:'部分完成',failed:'失败',cancelled:'已取消',cancel_requested:'取消中',refunded:'已退款'} as Record<string,string>)[status] || status }
function reviewLabel(r:any) { return ({approved:'审核通过',rejected:'已驳回',pending:'待人工审核'} as Record<string,string>)[decision(r)] }
function setPlatform() { const preferred = catalog.value?.platforms.find(p => p.code === brief.platform)?.suggested_ratio || '1:1'; brief.aspect_ratio = ratios.value.includes(preferred) ? preferred : (ratios.value[0] || preferred) }
function toggleShot(code:string) { brief.slots = brief.slots.includes(code) ? brief.slots.filter(s => s!==code) : [...brief.slots,code] }
function pickAssets(list:any[]) { for(const a of list) if(assets.value.length < 4 && !assets.value.some(x => Number(x.id) === Number(a.id))) assets.value.push(a) }
watch(chosenModel, () => {
  if (!resolutions.value.includes(brief.resolution) && resolutions.value.length) brief.resolution = resolutions.value[0]
  if (!ratios.value.includes(brief.aspect_ratio) && ratios.value.length) brief.aspect_ratio = ratios.value[0]
})
async function preview() {
  if (!canPlan.value || busy.value) return
  const key = currentKey.value
  planning.value = true
  try {
    const next = await visualProApi.preview(payload.value)
    if (key===currentKey.value) {
      if (!(plan.value?.fingerprint === next.fingerprint && plan.value.quote.price_version === next.quote.price_version && !submitted.value)) idem.value=makeIdempotencyKey('vpro')
      plan.value=next; planKey.value=key; submitted.value=false
    }
  } catch { /* shared API interceptor provides feedback */ }
  finally { planning.value=false }
}
async function submit() {
  if (!plan.value || !isCurrent.value || busy.value || submitted.value) return
  submitting.value=true
  try {
    const response=await visualProApi.submit(plan.value,idem.value)
    submitted.value=true
    ElMessage.success('生产任务已提交')
    await selectTask(response.task.task_no)
    void loadHistory(); void auth.fetchProfile()
  } catch { /* keep quote and same idempotency key for a safe retry */ }
  finally { submitting.value=false }
}
let generation=0
let timeout:ReturnType<typeof setTimeout>|undefined
let disposed=false
function stopPoll() { ++generation; if(timeout) clearTimeout(timeout) }
async function selectTask(no:string) {
  stopPoll()
  const token=generation
  const poll = async () => {
    try {
      const data=await taskApi.detail(no)
      if (disposed || token!==generation) return
      if(data?.params?.visual_pro?.version !== '1.3'){ElMessage.warning('该任务不是商品视觉专业版任务');return}
      task.value=data
      if (terminal.value) { void loadHistory(); void auth.fetchProfile(); return }
    } catch { if(disposed || token!==generation) return }
    timeout=setTimeout(poll,2500)
  }
  await poll()
}
async function loadHistory() {
  try { const data=await visualProApi.history(historyPage.value); if(!disposed){history.value=data.items||[]; historyTotal.value=Number(data.total||0)} } catch {/* API feedback */}
}
async function review(r:any, state:string) {
  if(!task.value||busy.value) return
  if(state==='approved') {
    if (!canApprove(r) || !terminal.value) return
    Object.assign(checklist, emptyReviewChecklist())
    approvalTarget.value=r
    approvalTaskNo.value=task.value.task_no
    approvalOpen.value=true
    return
  }
  operating.value=true
  try {
    const response=await ElMessageBox.prompt('请填写需修正的问题','驳回图片',{inputValidator: v=>!!v?.trim() && v.length<=500 || '请输入1-500字'})
    const no=task.value.task_no
    await visualProApi.review(no,r.id,state,response.value)
    await selectTask(no)
    ElMessage.success('审核已保存')
  } catch {/* dismissal or API feedback */}
  finally {operating.value=false}
}
async function confirmApproval() {
  if (!approvalTarget.value || !isReviewComplete(checklist) || operating.value) return
  operating.value=true
  try {
    await visualProApi.review(approvalTaskNo.value,approvalTarget.value.id,'approved','',{...checklist})
    approvalOpen.value=false
    await selectTask(approvalTaskNo.value)
    ElMessage.success('审核已保存')
  } catch {/* API feedback */}
  finally { operating.value=false }
}
async function restore(r?:any) {
  if(!task.value?.params?.visual_pro?.brief || busy.value) return
  operating.value=true
  try {
    const old=task.value.params.visual_pro.brief as VisualBrief
    const loaded=await Promise.all(old.asset_ids.map(id=>http.get('/assets/'+id) as Promise<any>))
    Object.assign(brief,old,{slots:[...old.slots],asset_ids:[...old.asset_ids]})
    assets.value=loaded
    if(r) {
      const sub=task.value.subtasks?.find((s:any)=>Number(s.id)===Number(r.subtask_id))
      const params=JSON.parse(sub?.params_json || '{}')
      if(params.shot_code) brief.slots=[params.shot_code]
    }
    plan.value=null; submitted.value=false
    ElMessage.success('已载入方案，请重新规划与确认积分')
    window.scrollTo({top:0,behavior:'smooth'})
  } catch { ElMessage.warning('原参考图或生产参数已不可用，请重新选择') }
  finally {operating.value=false}
}
async function retry() {
  if(!task.value || busy.value) return
  operating.value=true
  try {
    await ElMessageBox.confirm('失败分镜会重新冻结所需积分；不重复生成已成功图片。','确认重试',{type:'warning'})
    const no=task.value.task_no; await taskApi.retry(no); await selectTask(no); void auth.fetchProfile()
  } catch {/* API feedback */} finally {operating.value=false}
}
async function cancel() {
  if(!task.value || busy.value) return
  operating.value=true
  try {await ElMessageBox.confirm('已成功生成的图片仍会结算积分。','确认取消',{type:'warning'}); const no=task.value.task_no; await taskApi.cancel(no); await selectTask(no)} catch {/* API feedback */} finally {operating.value=false}
}
async function delivery() {
  if(!task.value || busy.value) return
  delivering.value=true
  try { const response=await visualProApi.delivery(task.value.task_no); window.location.assign(response.download_url) } catch {/* API feedback */} finally {delivering.value=false}
}
async function rawZip(){if(task.value) try{await openSignedTaskZip(task.value.task_no)}catch{/* API feedback */}}
onMounted(async()=>{
  try {
    const [cat, available]=await Promise.all([visualProApi.catalog(),modelApi.available('image_gen')])
    if(disposed) return
    catalog.value=cat; brief.slots=[...cat.default_slots]
    models.value=available.filter(m=>['seedream','verification_sandbox'].includes(m.provider_code) && Number(m.capabilities?.max_ref_images)>0 && m.prices?.some((p:any)=>p.task_type==='product_set'))
    const selected=models.value.find(m=>m.is_configured)
    if(selected) brief.model_id=Number(selected.id)
    await loadHistory()
    const requested = typeof route.query.task === 'string' ? route.query.task : ''
    if (/^TSK_[A-Za-z0-9_]+$/.test(requested)) void selectTask(requested)
    else if(history.value[0]) void selectTask(history.value[0].task_no)
  }catch{/* API feedback */}
})
onBeforeUnmount(()=>{disposed=true;stopPoll()})
</script>

<style scoped>
.panel { background:white; border:1px solid #e2e8f0; border-radius:14px; padding:20px; }
.section-heading { font-size:16px; font-weight:650; color:#15253d; }
.shot:hover { border-color:#8eabef; }
.shot.selected { border-color:#79a2f7; background:#f2f6ff; }
.shot:disabled { opacity:.7; cursor:default; }
:deep(.el-form-item) { margin-bottom:14px; }
:deep(.el-form-item__label) { font-size:13px; color:#34445c; font-weight:550; }
:deep(.el-select) { width:100%; }
</style>

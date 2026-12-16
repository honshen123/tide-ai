<template>
  <main class="mx-auto max-w-[1480px] space-y-5">
    <header class="flex flex-wrap justify-between gap-3 items-end">
      <div><h1 class="text-2xl font-semibold text-slate-900">批次视觉生产</h1><p class="text-sm text-slate-500 mt-1">选择独立商品，复用品牌规范，整批报价、按商品追踪和验收。</p></div>
      <el-button @click="router.push('/visual-catalog')">管理商品目录</el-button>
    </header>
    <div class="grid grid-cols-1 xl:grid-cols-[1.2fr_1fr] gap-5 items-start">
      <section class="panel space-y-4" v-loading="loadingProducts">
        <div class="flex items-center justify-between gap-3"><h2 class="heading">选择生产商品</h2><span class="text-xs text-slate-500">已选 {{selected.length}} / 8</span></div>
        <div class="flex gap-2"><el-input v-model="searchText" placeholder="搜索 SKU / 名称" clearable :disabled="busy" @keyup.enter="search" @clear="search"/><el-button :disabled="busy" @click="search">搜索</el-button></div>
        <el-table :data="products" row-key="id" empty-text="目录暂无启用商品">
          <el-table-column width="50"><template #default="{row}"><el-checkbox :aria-label="'选择 '+row.sku_code" :model-value="selected.some(p=>p.id===row.id)" :disabled="busy||(!selected.some(p=>p.id===row.id)&&selected.length>=8)" @change="toggle(row)"/></template></el-table-column>
          <el-table-column label="商品档案" min-width="220"><template #default="{row}"><div class="flex items-center gap-3 py-1"><div class="w-12 h-12 rounded-lg border overflow-hidden bg-slate-50 flex-shrink-0"><PrivateAssetImage :asset-id="row.asset_ids[0]"/></div><div class="min-w-0"><div class="truncate font-medium">{{row.product_name}}</div><div class="text-xs text-slate-500">{{row.sku_code}} · {{row.asset_ids.length}} 张参考图</div></div></div></template></el-table-column>
        </el-table>
        <el-pagination v-model:current-page="productPage" :total="productTotal" :page-size="20" layout="prev, pager, next" :disabled="busy" @current-change="loadProducts"/>
        <div class="border-t pt-3 flex flex-wrap gap-2"><el-tag v-for="p in selected" :key="p.id" :closable="!busy" @close="toggle(p)">{{p.sku_code}} · {{p.product_name}}</el-tag><span v-if="!selected.length" class="text-sm text-slate-500">选中的商品将在此显示，支持跨页选择。</span></div>
      </section>
      <section class="panel space-y-4">
        <h2 class="heading">批次生产配置</h2>
        <el-form label-position="top" :disabled="busy">
          <el-form-item label="批次名称"><el-input v-model="title" maxlength="100" placeholder="例如：冬季新品上架"/></el-form-item>
          <el-form-item label="参考图生图模型"><el-select v-model="settings.model_id" placeholder="请选择可用模型"><el-option v-for="m in models" :key="m.id" :label="m.display_name+(m.is_sandbox?'（沙箱）':'')" :value="Number(m.id)" :disabled="!m.is_configured"/></el-select></el-form-item>
          <div class="grid grid-cols-2 gap-x-4">
            <el-form-item label="比例"><el-select v-model="settings.aspect_ratio"><el-option v-for="r in ratios" :key="r" :label="r" :value="r"/></el-select></el-form-item>
            <el-form-item label="清晰度"><el-select v-model="settings.resolution"><el-option v-for="r in resolutions" :key="r" :label="r" :value="r"/></el-select></el-form-item>
          </div>
          <el-form-item label="共用分镜（选择顺序即生产顺序）"><div class="grid grid-cols-2 gap-2 w-full"><button v-for="s in catalog?.slots||[]" :key="s.code" type="button" :disabled="busy" :aria-pressed="settings.slots.includes(s.code)" @click="toggleSlot(s.code)" class="text-left rounded-lg border px-3 py-2 text-sm" :class="settings.slots.includes(s.code)?'border-blue-400 bg-blue-50 text-blue-700':'border-slate-200'">{{s.label}} <span v-if="settings.slots.includes(s.code)" class="float-right">{{settings.slots.indexOf(s.code)+1}}</span></button></div></el-form-item>
          <el-collapse><el-collapse-item title="覆盖品牌默认市场与渠道（可选）"><el-form-item label="渠道"><el-select v-model="settings.platform" clearable><el-option v-for="p in catalog?.platforms||[]" :key="p.code" :label="p.label" :value="p.code"/></el-select></el-form-item><div class="grid grid-cols-2 gap-3"><el-form-item label="市场"><el-input v-model="settings.market" maxlength="80"/></el-form-item><el-form-item label="文案语言"><el-input v-model="settings.language" maxlength="40"/></el-form-item></div></el-collapse-item></el-collapse>
        </el-form>
        <el-alert v-if="catalog && !models.some(m=>m.is_configured)" type="warning" :closable="false" title="暂无具备参考图及有效商品套图价格的模型，请联系管理员配置。"/>
        <el-alert v-else-if="chosenModel && selected.some(p=>p.asset_ids.length>Number(chosenModel.capabilities?.max_ref_images||0))" type="warning" :closable="false" title="已选商品的参考图数量超过当前模型上限，请更换模型或调整商品档案。"/>
        <el-alert type="info" :closable="false" title="以目录中的真实商品事实、参考图与品牌风格生成。整批提交受当前套餐队列配额限制，不成功则不扣积分。"/>
        <div class="flex justify-between flex-wrap items-center gap-2"><span class="text-sm text-slate-500">{{selected.length}} 商品 · {{selected.length*settings.slots.length}} 张图片</span><el-button type="primary" plain :disabled="!canPlan||busy" :loading="planning" @click="preview">规划并报价</el-button></div>
      </section>
    </div>
    <section v-if="plan&&current" class="panel space-y-4">
      <div class="flex flex-wrap justify-between gap-3 items-center">
        <div><h2 class="heading">批次报价确认</h2><div class="text-sm text-slate-500 mt-1">{{plan.items.length}} 商品 · {{plan.planned_count}} 张 · 可用 {{plan.available_credits}} 积分</div></div>
        <div class="flex gap-4 items-center"><div class="text-2xl font-semibold">{{plan.total_credits}} <span class="text-sm text-slate-500 font-normal">积分</span></div><el-button type="primary" :loading="submitting" :disabled="busy||!plan.sufficient||submitted" @click="submit">{{submitted?'已提交':'确认整批生产'}}</el-button></div>
      </div>
      <el-alert v-if="!plan.sufficient" type="warning" :closable="false" title="整批积分不足，请充值后重新报价。"/>
      <el-alert v-if="plan.items.some(i=>i.plan.quote.is_sandbox)" type="warning" :closable="false" title="当前为测试沙箱，不可正式商用交付。"/>
      <el-collapse><el-collapse-item v-for="i in plan.items" :key="i.source.product_id" :title="`${i.source.sku_code} · ${i.source.product_name} · ${i.plan.quote.total_credits} 积分`"><div class="text-sm text-slate-500 mb-2">商品 v{{i.source.product_revision}} · {{i.plan.brief.brand||'无品牌'}} · {{i.plan.brief.style}} · {{i.plan.brief.market}}</div><div v-for="shot in i.plan.slots" :key="shot.code" class="border-t py-2"><div class="font-medium">{{shot.slot_label}}</div><div class="text-xs text-slate-600 whitespace-pre-wrap">{{shot.prompt}}</div></div></el-collapse-item></el-collapse>
    </section>
    <section v-if="detail" class="panel space-y-4">
      <div class="flex justify-between gap-3 flex-wrap items-start"><div><h2 class="heading">{{detail.title}}</h2><p class="text-xs text-slate-500 mt-1">{{detail.batch_no}} · {{detail.all_terminal?'全部任务已结束':'生产中'}}</p></div><el-button :loading="refreshing" @click="selectBatch(detail.batch_no)">刷新进度</el-button></div>
      <el-progress :percentage="Math.min(100,Math.round((detail.completed_count+detail.failed_count)/Math.max(1,detail.planned_count)*100))"/>
      <p class="text-sm text-slate-500">成功 {{detail.completed_count}} / {{detail.planned_count}} · 失败 {{detail.failed_count}} · 已扣 {{detail.actual_credits}} · 已退 {{detail.refunded_credits}} 积分</p>
      <el-table :data="detail.items" row-key="task_no">
        <el-table-column prop="sku_code" label="SKU" min-width="120"/>
        <el-table-column prop="product_name" label="商品" min-width="150"/>
        <el-table-column label="生产状态" width="112"><template #default="{row}"><el-tag :type="row.status==='succeeded'?'success':row.status==='failed'?'danger':'info'" size="small">{{label(row.status)}}</el-tag></template></el-table-column>
        <el-table-column label="成功/计划" width="108"><template #default="{row}">{{row.completed_count}} / {{row.planned_count}}</template></el-table-column>
        <el-table-column label="结算积分" width="130"><template #default="{row}">{{row.actual_credits}} 扣 / {{row.refunded_credits}} 退</template></el-table-column>
        <el-table-column label="验收与交付" width="150"><template #default="{row}"><el-button link type="primary" :disabled="row.status==='deleted'" @click="router.push({path:'/visual-pro',query:{task:row.task_no}})">打开独立任务</el-button></template></el-table-column>
      </el-table>
    </section>
    <section class="panel space-y-3">
      <h2 class="heading">批次历史</h2>
      <el-table :data="history" empty-text="暂无生产批次" row-key="batch_no">
        <el-table-column prop="title" label="批次名称" min-width="180"/>
        <el-table-column prop="product_count" label="商品数" width="90"/>
        <el-table-column prop="planned_count" label="计划图数" width="100"/>
        <el-table-column prop="estimated_credits" label="初始报价" width="100"/>
        <el-table-column prop="created_at" label="创建时间" width="180"/>
        <el-table-column label="操作" width="100"><template #default="{row}"><el-button link type="primary" @click="selectBatch(row.batch_no)">查看</el-button></template></el-table-column>
      </el-table>
      <el-pagination v-model:current-page="historyPage" :total="historyTotal" :page-size="15" layout="prev, pager, next" @current-change="loadHistory"/>
    </section>
  </main>
</template>
<script setup lang="ts">
import {computed,onMounted,onBeforeUnmount,reactive,ref,watch} from 'vue'
import {useRoute,useRouter} from 'vue-router'
import {ElMessage,ElMessageBox} from 'element-plus'
import {modelApi} from '@/api'
import {makeIdempotencyKey} from '@/api/http'
import {visualProApi,type Catalog} from '@/api/visualPro'
import {visualCatalogApi,visualBatchApi,type ProductProfile,type BatchSettings,type BatchPlan,type BatchDetail,type BatchHistory,type BatchRequest} from '@/api/visualCatalog'
import {useAuthStore} from '@/stores/auth'
import PrivateAssetImage from '@/components/PrivateAssetImage.vue'

const router=useRouter(),route=useRoute(),auth=useAuthStore()
const catalog=ref<Catalog|null>(null),models=ref<any[]>([])
const title=ref(''),settings=reactive<BatchSettings>({model_id:0,resolution:'2K',aspect_ratio:'1:1',slots:[],platform:'',market:'',language:''})
const products=ref<ProductProfile[]>([]),selected=ref<ProductProfile[]>([]),searchText=ref(''),productPage=ref(1),productTotal=ref(0),loadingProducts=ref(false)
const history=ref<BatchHistory[]>([]),historyPage=ref(1),historyTotal=ref(0),detail=ref<BatchDetail|null>(null),refreshing=ref(false)
const plan=ref<BatchPlan|null>(null),planKey=ref(''),idem=ref(''),planning=ref(false),submitting=ref(false),submitted=ref(false)
const busy=computed(()=>planning.value||submitting.value)
const chosenModel=computed(()=>models.value.find(m=>Number(m.id)===settings.model_id))
const resolutions=computed(()=>catalog.value?.resolutions.filter(r=>chosenModel.value?.capabilities?.resolutions?.includes(r)&&chosenModel.value?.prices?.some((p:any)=>p.task_type==='product_set'&&p.resolution===r))||[])
const ratios=computed(()=>catalog.value?.ratios.filter(r=>chosenModel.value?.capabilities?.aspect_ratios?.includes(r))||[])
const request=computed<BatchRequest>(()=>({title:title.value,product_ids:selected.value.map(p=>p.id),settings:{...settings,slots:[...settings.slots]}}))
const key=computed(()=>JSON.stringify(request.value))
const current=computed(()=>!!plan.value&&planKey.value===key.value)
const canPlan=computed(()=>!!title.value.trim()&&selected.value.length>0&&selected.value.every(p=>p.asset_ids.length<=Number(chosenModel.value?.capabilities?.max_ref_images||0))&&!!chosenModel.value?.is_configured&&resolutions.value.includes(settings.resolution)&&ratios.value.includes(settings.aspect_ratio)&&settings.slots.length>0)
watch(chosenModel,()=>{if(!resolutions.value.includes(settings.resolution)&&resolutions.value.length)settings.resolution=resolutions.value[0];if(!ratios.value.includes(settings.aspect_ratio)&&ratios.value.length)settings.aspect_ratio=ratios.value[0]})
function toggle(p:ProductProfile){if(busy.value)return;const found=selected.value.some(x=>x.id===p.id);if(found)selected.value=selected.value.filter(x=>x.id!==p.id);else if(selected.value.length<8)selected.value=[...selected.value,p]}
function toggleSlot(code:string){if(!busy.value)settings.slots=settings.slots.includes(code)?settings.slots.filter(x=>x!==code):[...settings.slots,code]}
function label(status:string){return ({queued:'排队中',processing:'生产中',succeeded:'成功',partial_success:'部分成功',failed:'失败',cancelled:'已取消',cancel_requested:'取消中',refunded:'已退款',deleted:'已删除'} as Record<string,string>)[status]||status}
let listGen=0
async function loadProducts(){const g=++listGen;loadingProducts.value=true;try{const res=await visualCatalogApi.list<ProductProfile>('products',productPage.value,searchText.value);if(g===listGen){products.value=res.items;productTotal.value=res.total}}catch{/* API feedback */}finally{if(g===listGen)loadingProducts.value=false}}
function search(){productPage.value=1;void loadProducts()}
async function preview(){if(!canPlan.value||busy.value)return;planning.value=true;const snapshot=key.value;try{
  const next=await visualBatchApi.preview(request.value)
  if(snapshot===key.value){if(plan.value?.fingerprint!==next.fingerprint||submitted.value)idem.value=makeIdempotencyKey('vbatch');plan.value=next;planKey.value=snapshot;submitted.value=false}
}catch{/* API feedback */}finally{planning.value=false}}
async function submit(){if(!plan.value||!current.value||busy.value||submitted.value||!plan.value.sufficient)return;submitting.value=true
  try{await ElMessageBox.confirm(`确认提交 ${plan.value.items.length} 个商品，共冻结 ${plan.value.total_credits} 积分？`,'整批生产确认',{type:'warning'})
    const response=await visualBatchApi.submit(plan.value,idem.value);submitted.value=true;ElMessage.success('批次已提交');detail.value=response.batch;void selectBatch(response.batch.batch_no);void loadHistory();void auth.fetchProfile()
  }catch{/* API feedback; unchanged idempotency key permits safe retry */}finally{submitting.value=false}}
let gen=0,timer:ReturnType<typeof setTimeout>|undefined,disposed=false
function stop(){++gen;if(timer)clearTimeout(timer)}
async function selectBatch(no:string){stop();const g=gen;refreshing.value=true;const poll=async()=>{try{const res=await visualBatchApi.detail(no);if(disposed||g!==gen)return;detail.value=res;refreshing.value=false;if(res.all_terminal){void auth.fetchProfile();return}}catch{refreshing.value=false;return}timer=setTimeout(poll,3500)};await poll()}
async function loadHistory(){try{const res=await visualBatchApi.history(historyPage.value);if(!disposed){history.value=res.items;historyTotal.value=res.total}}catch{/* API feedback */}}
onMounted(async()=>{try{const [cat,available]=await Promise.all([visualProApi.catalog(),modelApi.available('image_gen')]);if(disposed)return;catalog.value=cat;settings.slots=[...cat.default_slots];models.value=available.filter(m=>['seedream','verification_sandbox'].includes(m.provider_code)&&Number(m.capabilities?.max_ref_images)>0&&m.prices?.some((p:any)=>p.task_type==='product_set'));const m=models.value.find(x=>x.is_configured);if(m)settings.model_id=Number(m.id)
await Promise.all([loadProducts(),loadHistory()])
const id=Number(route.query.product);if(Number.isInteger(id)&&id>0){const p=await visualCatalogApi.get<ProductProfile>('products',id);if(p.status===1&&!selected.value.some(x=>x.id===id)){selected.value=[p];title.value=p.product_name+' 视觉生产'}}
}catch{/* API feedback */}})
onBeforeUnmount(()=>{disposed=true;stop()})
</script>
<style scoped>
.panel{background:white;border:1px solid #e2e8f0;border-radius:14px;padding:20px}.heading{font-size:16px;font-weight:650;color:#15253d}
:deep(.el-select){width:100%}:deep(.el-form-item){margin-bottom:13px}
</style>

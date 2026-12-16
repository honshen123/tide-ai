<template>
  <main class="mx-auto max-w-[1480px] space-y-5">
    <header class="flex flex-wrap justify-between items-end gap-3">
      <div><h1 class="text-2xl font-semibold text-slate-900">商品与品牌目录</h1><p class="text-sm text-slate-500 mt-1">统一管理真实商品资料和品牌视觉规范，复用至专业生产任务。</p></div>
      <el-button type="primary" @click="router.push('/visual-batches')">进入批次生产</el-button>
    </header>
    <section class="panel space-y-4" v-loading="loading">
      <el-tabs v-model="tab" @tab-change="changeTab">
        <el-tab-pane label="商品档案" name="products"/>
        <el-tab-pane label="品牌规范" name="brands"/>
      </el-tabs>
      <div class="flex flex-wrap gap-2 items-center">
        <el-input v-model="query" class="!w-64" clearable :placeholder="tab==='products'?'搜索 SKU / 商品名称':'搜索品牌名称'" @keyup.enter="search" @clear="search"/>
        <el-select v-model="statusFilter" class="!w-36" @change="search"><el-option label="启用中" value="active"/><el-option label="已归档" value="archived"/><el-option label="全部资料" value="all"/></el-select>
        <el-button @click="search">查询</el-button>
        <div class="flex-1"/>
        <el-button type="primary" @click="openEditor()">{{tab==='products'?'新增商品':'新增品牌'}}</el-button>
      </div>
      <el-table v-if="tab==='products'" :data="products" row-key="id" empty-text="暂无商品档案，添加真实商品图与已核实资料">
        <el-table-column label="商品" min-width="290">
          <template #default="{row}">
            <div class="flex items-center gap-3 py-1">
              <div class="w-14 h-14 border rounded-lg bg-slate-50 overflow-hidden flex-shrink-0"><PrivateAssetImage :asset-id="row.asset_ids[0]" :alt="row.product_name"/></div>
              <div class="min-w-0"><div class="font-medium text-slate-900 truncate">{{row.product_name}}</div><div class="text-xs text-slate-500">{{row.sku_code}} · {{row.asset_ids.length}} 张参考图</div></div>
            </div>
          </template>
        </el-table-column>
        <el-table-column label="品类" width="125"><template #default="{row}">{{ categoryLabel(row.category) }}</template></el-table-column>
        <el-table-column label="品牌" min-width="140"><template #default="{row}">{{row.brand_id===null?'未关联':brandNames[row.brand_id]||'品牌 #'+row.brand_id}}</template></el-table-column>
        <el-table-column label="状态" width="90"><template #default="{row}"><el-tag :type="row.status===1?'success':'info'" size="small">{{row.status===1?'启用':'归档'}}</el-tag></template></el-table-column>
        <el-table-column prop="updated_at" label="更新时间" width="176"/>
        <el-table-column label="操作" width="228" fixed="right">
          <template #default="{row}">
            <el-button v-if="row.status===1" link type="primary" @click="openEditor(row)">编辑</el-button>
            <el-button v-if="row.status===1" link type="primary" @click="router.push({path:'/visual-batches',query:{product:String(row.id)}})">生产</el-button>
            <el-button link :type="row.status===1?'danger':'success'" @click="setStatus(row)">{{row.status===1?'归档':'恢复'}}</el-button>
          </template>
        </el-table-column>
      </el-table>
      <el-table v-else :data="brands" row-key="id" empty-text="暂无品牌规范">
        <el-table-column prop="name" label="品牌名称" min-width="180"/>
        <el-table-column label="品牌色" min-width="150">
          <template #default="{row}"><div class="flex flex-wrap gap-1 items-center"><span v-for="c in colors(row.palette)" :key="c" class="w-6 h-6 rounded border border-slate-200" :style="{background:c}" :title="c"/><span v-if="!row.palette" class="text-slate-400 text-xs">默认配色</span></div></template>
        </el-table-column>
        <el-table-column prop="style" label="视觉风格" min-width="150"/>
        <el-table-column prop="market" label="市场" width="125"/>
        <el-table-column prop="language" label="语言" width="110"/>
        <el-table-column label="状态" width="90"><template #default="{row}"><el-tag :type="row.status===1?'success':'info'" size="small">{{row.status===1?'启用':'归档'}}</el-tag></template></el-table-column>
        <el-table-column prop="updated_at" label="更新时间" width="176"/>
        <el-table-column label="操作" width="140" fixed="right"><template #default="{row}"><el-button v-if="row.status===1" link type="primary" @click="openEditor(row)">编辑</el-button><el-button link :type="row.status===1?'danger':'success'" @click="setStatus(row)">{{row.status===1?'归档':'恢复'}}</el-button></template></el-table-column>
      </el-table>
      <div class="flex flex-wrap items-center justify-between"><span class="text-xs text-slate-500">共 {{total}} 条资料；历史生产记录不会因目录编辑而变化。</span><el-pagination v-model:current-page="page" :page-size="20" :total="total" layout="prev, pager, next" @current-change="load"/></div>
    </section>
    <el-dialog v-model="editor" :title="editing ? '编辑'+(editorType==='products'?'商品档案':'品牌规范') : '新增'+(editorType==='products'?'商品档案':'品牌规范')" width="min(720px, 92vw)" :close-on-click-modal="false" :show-close="!saving">
      <el-form v-if="editorType==='products'" label-position="top" :disabled="saving">
        <div class="grid grid-cols-2 gap-x-4">
          <el-form-item label="SKU（租户内唯一）"><el-input v-model="product.sku_code" maxlength="64" placeholder="CUP-001"/></el-form-item>
          <el-form-item label="商品名称"><el-input v-model="product.product_name" maxlength="100"/></el-form-item>
          <el-form-item label="品类"><el-select v-model="product.category"><el-option v-for="c in catalog?.categories||[]" :key="c.code" :label="c.label" :value="c.code"/></el-select></el-form-item>
          <el-form-item label="关联品牌（选填）"><el-select v-model="product.brand_id" clearable :empty-values="[null,undefined,'']" :value-on-clear="null" filterable><el-option v-for="b in availableBrands" :key="b.id" :value="b.id" :label="b.name"/></el-select></el-form-item>
        </div>
        <el-form-item label="商品真实参考图（1–4 张）">
          <div class="grid grid-cols-4 gap-3 w-full">
            <div v-for="id in product.asset_ids" :key="id" class="relative aspect-square rounded-lg overflow-hidden border bg-slate-50"><PrivateAssetImage :asset-id="id"/><button class="absolute top-1 right-1 w-6 h-6 rounded-full border bg-white" type="button" aria-label="移除参考图" :disabled="saving" @click="product.asset_ids=product.asset_ids.filter(x=>x!==id)">×</button></div>
            <button v-if="product.asset_ids.length<4" type="button" class="aspect-square border border-dashed rounded-lg text-blue-600 hover:bg-blue-50" :disabled="saving" @click="picker=true">+ 参考图</button>
          </div>
        </el-form-item>
        <el-form-item label="已核实的商品事实"><el-input v-model="product.product_facts" type="textarea" :rows="4" maxlength="1500" show-word-limit placeholder="真实材质、结构、颜色、容量、功能和配件"/></el-form-item>
        <el-form-item label="已核准文案（可选）"><el-input v-model="product.approved_copy" type="textarea" :rows="3" maxlength="500" show-word-limit placeholder="仅包含可证明、已确认的宣传文案"/></el-form-item>
      </el-form>
      <el-form v-else label-position="top" :disabled="saving">
        <el-form-item label="品牌名称"><el-input v-model="brand.name" maxlength="80"/></el-form-item>
        <el-form-item label="品牌辅助色"><el-input v-model="brand.palette" maxlength="60" placeholder="#315CFF,#FFFFFF"/><div class="flex gap-1 mt-2"><span v-for="c in colors(brand.palette)" :key="c" class="w-7 h-7 rounded border" :style="{background:c}"/></div></el-form-item>
        <el-form-item label="统一摄影风格"><el-input v-model="brand.style" maxlength="100" placeholder="高级极简 / 清爽商业棚拍"/></el-form-item>
        <el-form-item label="默认渠道"><el-select v-model="brand.platform"><el-option v-for="c in catalog?.platforms||[]" :key="c.code" :label="c.label" :value="c.code"/></el-select></el-form-item>
        <div class="grid grid-cols-2 gap-4"><el-form-item label="目标市场"><el-input v-model="brand.market" maxlength="80"/></el-form-item><el-form-item label="默认文案语言"><el-input v-model="brand.language" maxlength="40"/></el-form-item></div>
      </el-form>
      <template #footer><el-button :disabled="saving" @click="editor=false">取消</el-button><el-button type="primary" :loading="saving" :disabled="!valid" @click="save">保存资料</el-button></template>
    </el-dialog>
    <AssetPickerDialog v-model="picker" :max-select="Math.max(1,4-product.asset_ids.length)" default-category="product" @confirm="chooseAssets"/>
  </main>
</template>
<script setup lang="ts">
import {computed,onMounted,reactive,ref} from 'vue'
import {useRouter} from 'vue-router'
import {ElMessage,ElMessageBox} from 'element-plus'
import {visualCatalogApi,type BrandProfile,type ProductProfile,type CatalogType,type CatalogRow,type BrandInput,type ProductInput} from '@/api/visualCatalog'
import {visualProApi,type Catalog} from '@/api/visualPro'
import PrivateAssetImage from '@/components/PrivateAssetImage.vue'
import AssetPickerDialog from '@/components/AssetPickerDialog.vue'

const router=useRouter(), tab=ref<CatalogType>('products'), editorType=ref<CatalogType>('products')
const catalog=ref<Catalog|null>(null), products=ref<ProductProfile[]>([]), brands=ref<BrandProfile[]>([]), allBrands=ref<BrandProfile[]>([])
const availableBrands=computed(()=>allBrands.value.filter(b=>b.status===1))
const brandNames=computed(()=>Object.fromEntries(allBrands.value.map(b=>[b.id,b.name])))
const page=ref(1),total=ref(0),query=ref(''),statusFilter=ref('active'),loading=ref(false),saving=ref(false)
const editor=ref(false),editing=ref<CatalogRow|null>(null),picker=ref(false)
const defaultProduct=():ProductInput=>({sku_code:'',product_name:'',product_facts:'',approved_copy:'',category:'general',brand_id:null,asset_ids:[]})
const defaultBrand=():BrandInput=>({name:'',palette:'',style:'清爽商业棚拍',platform:'china_market',market:'中国',language:'中文'})
const product=reactive(defaultProduct()),brand=reactive(defaultBrand())
const valid=computed(()=>editorType.value==='products'?!!(product.sku_code.trim()&&product.product_name.trim()&&product.product_facts.trim()&&product.asset_ids.length):!!(brand.name.trim()&&brand.style.trim()&&brand.market.trim()&&brand.language.trim()))
const categoryLabel=(code:string)=>catalog.value?.categories.find(c=>c.code===code)?.label||code
const colors=(palette:string)=>palette.split(',').map(c=>c.trim()).filter(c=>/^#[A-Fa-f0-9]{6}$/.test(c))
let generation=0
async function load(){
  const token=++generation,type=tab.value
  loading.value=true
  try{
    if(type==='products'){
      const result=await visualCatalogApi.list<ProductProfile>(type,page.value,query.value,statusFilter.value)
      if(token===generation){products.value=result.items;total.value=result.total}
    }else{
      const result=await visualCatalogApi.list<BrandProfile>(type,page.value,query.value,statusFilter.value)
      if(token===generation){brands.value=result.items;total.value=result.total}
    }
  }catch{/* shared API errors */}finally{if(token===generation)loading.value=false}
}
async function loadBrands(){
  const collected:BrandProfile[]=[]
  let i=1
  try{for(;i<=5;i++){const data=await visualCatalogApi.list<BrandProfile>('brands',i,'','all');collected.push(...data.items);if(collected.length>=data.total)break}allBrands.value=collected}catch{/* shared API errors */}
}
function search(){page.value=1;void load()}
function changeTab(){query.value='';statusFilter.value='active';search()}
function openEditor(row?:ProductProfile|BrandProfile){
  editorType.value=tab.value;editing.value=row||null
  Object.assign(product,defaultProduct());Object.assign(brand,defaultBrand())
  if(row&&editorType.value==='products'){const r=row as ProductProfile;Object.assign(product,{sku_code:r.sku_code,product_name:r.product_name,product_facts:r.product_facts,approved_copy:r.approved_copy,category:r.category,brand_id:r.brand_id,asset_ids:[...r.asset_ids]})}
  if(row&&editorType.value==='brands'){const r=row as BrandProfile;Object.assign(brand,{name:r.name,palette:r.palette,style:r.style,platform:r.platform,market:r.market,language:r.language})}
  editor.value=true
}
function chooseAssets(list:any[]){for(const a of list){const id=Number(a.id);if(id&&!product.asset_ids.includes(id)&&product.asset_ids.length<4)product.asset_ids.push(id)}}
async function save(){
  if(saving.value||!valid.value)return
  saving.value=true
  try{
    await visualCatalogApi.save(editorType.value,editorType.value==='products'?{...product,asset_ids:[...product.asset_ids]}:{...brand},editing.value)
    editor.value=false;ElMessage.success('资料已保存');await loadBrands();await load()
  }catch{/* shared API errors */}finally{saving.value=false}
}
async function setStatus(row:CatalogRow){
  try{const next=row.status===1?0:1;await ElMessageBox.confirm(next===0?'归档后不能用于新生产，历史任务不受影响。':'恢复后可继续用于新生产。','确认操作',{type:'warning'})
    await visualCatalogApi.status(tab.value,row,next);ElMessage.success('状态已更新');await loadBrands();await load()
  }catch{/* shared API errors or cancel */}
}
onMounted(async()=>{try{catalog.value=await visualProApi.catalog()}catch{/* shared API errors */}await Promise.all([loadBrands(),load()])})
</script>
<style scoped>
.panel{background:white;border:1px solid #e2e8f0;border-radius:14px;padding:20px}
:deep(.el-select){width:100%}
</style>

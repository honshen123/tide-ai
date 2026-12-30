<template>
  <div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
    <!-- 左侧分类、文件夹与标签面板 -->
    <div class="lg:col-span-3 tide-card p-4 space-y-5 h-fit">
      <!-- 存储空间统计 -->
      <div class="p-3 rounded-xl bg-[#F8F9FC] border border-[#E8EAF0] space-y-1.5">
        <div class="flex justify-between text-xs">
          <span class="font-semibold text-[#20232B]">存储空间用量</span>
          <span class="text-[#405CFF] font-medium">{{ usedPercent }}%</span>
        </div>
        <el-progress :percentage="usedPercent" :show-text="false" :stroke-width="6" />
        <div class="text-[11px] text-[#9096A5]">{{ formatBytes(storage.used_bytes) }} / {{ formatBytes(storage.quota_bytes) }}</div>
      </div>

      <!-- 素材分类 -->
      <div>
        <div class="text-xs font-semibold text-[#9096A5] mb-2">素材分类</div>
        <div class="space-y-1">
          <button
            v-for="cat in categories"
            :key="cat.value"
            class="w-full text-left px-3 py-2 rounded-lg text-xs font-medium transition flex justify-between"
            :class="filter.category === cat.value && !filter.favorite && !filter.trashed ? 'bg-[#ECEFFF] text-[#405CFF]' : 'text-[#4B5263] hover:bg-[#F5F6F9]'"
            @click="selectCategory(cat.value)"
          >
            <span>{{ cat.label }}</span>
          </button>
          <button
            class="w-full text-left px-3 py-2 rounded-lg text-xs font-medium transition flex items-center gap-1.5"
            :class="filter.favorite && !filter.trashed ? 'bg-[#ECEFFF] text-[#405CFF]' : 'text-[#4B5263] hover:bg-[#F5F6F9]'"
            @click="toggleFavoriteFilter"
          >
            <TideIcon name="star" :size="13" :filled="filter.favorite" />
            <span>我的收藏</span>
          </button>
          <button
            class="w-full text-left px-3 py-2 rounded-lg text-xs font-medium transition flex items-center gap-1.5"
            :class="filter.trashed ? 'bg-[#ECEFFF] text-[#405CFF]' : 'text-[#4B5263] hover:bg-[#F5F6F9]'"
            @click="toggleTrashedFilter"
          >
            <el-icon :size="13"><Delete /></el-icon>
            <span>回收站</span>
          </button>
        </div>
      </div>

      <!-- 文件夹 -->
      <div>
        <div class="flex items-center justify-between mb-2">
          <span class="text-xs font-semibold text-[#9096A5]">文件夹</span>
          <el-button text type="primary" size="small" @click="promptCreateFolder">+ 新建</el-button>
        </div>
        <div class="space-y-1">
          <div
            v-for="f in folders"
            :key="f.id"
            class="flex items-center justify-between px-3 py-1.5 rounded-lg text-xs cursor-pointer"
            :class="filter.folder_id === f.id ? 'bg-[#ECEFFF] text-[#405CFF] font-medium' : 'hover:bg-[#F5F6F9]'"
            @click="selectFolder(f.id)"
          >
            <span class="truncate inline-flex items-center gap-1.5">
              <TideIcon name="folder" :size="13" />
              <span class="truncate">{{ f.name }}</span>
            </span>
            <button class="text-[#9096A5] hover:text-red-500 inline-flex items-center" @click.stop="removeFolder(f.id)">
              <TideIcon name="x" :size="12" />
            </button>
          </div>
          <div v-if="folders.length === 0" class="text-[11px] text-[#9096A5] px-2">暂无自定义文件夹</div>
        </div>
      </div>

      <!-- 标签管理 -->
      <div>
        <div class="flex items-center justify-between mb-2">
          <span class="text-xs font-semibold text-[#9096A5]">标签筛选</span>
          <el-button text type="primary" size="small" @click="promptCreateTag">+ 新增</el-button>
        </div>
        <div class="flex flex-wrap gap-1.5">
          <el-tag
            v-for="t in tags"
            :key="t.id"
            size="small"
            class="cursor-pointer"
            :effect="filter.tag_id === t.id ? 'dark' : 'plain'"
            @click="selectTag(t.id)"
          >
            {{ t.name }}
          </el-tag>
          <span v-if="tags.length === 0" class="text-[11px] text-[#9096A5]">暂无标签</span>
        </div>
      </div>
    </div>

    <!-- 右侧素材网格主区 -->
    <div class="lg:col-span-9 tide-card p-5 space-y-4">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex items-center gap-2">
          <el-input v-model="filter.keyword" placeholder="搜索素材文件名..." clearable style="width: 220px" @keyup.enter="handleSearch" @clear="handleSearch" />
          <el-button @click="handleSearch">搜索</el-button>
        </div>

        <div class="flex items-center gap-2">
          <div class="hidden sm:inline-flex items-center p-0.5 rounded-lg bg-[#F0F2F7] text-[11px]" title="切换素材预览底色">
            <button
              v-for="bg in previewBackdrops"
              :key="bg.value"
              class="px-2 py-1 rounded-md transition"
              :class="previewBg === bg.value ? 'bg-white text-[#20232B] font-medium shadow-2xs' : 'text-[#7D8496] hover:text-[#20232B]'"
              @click="previewBg = bg.value"
            >
              {{ bg.label }}
            </button>
          </div>
          <template v-if="selectedIds.length > 0">
            <span class="text-xs text-[#5B6275]">已选 {{ selectedIds.length }} 项</span>
            <el-button size="small" type="primary" plain @click="batchDownload">批量下载 ZIP</el-button>
            <el-button size="small" type="danger" plain @click="batchDelete">批量删除</el-button>
          </template>
          <el-upload :show-file-list="false" accept=".png,.jpg,.jpeg,.webp" multiple :before-upload="uploadFile">
            <el-button type="primary" :loading="uploading">上传素材图片</el-button>
          </el-upload>
        </div>
      </div>

      <div v-if="!loadError" v-loading="loading" class="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 gap-4">
        <div
          v-for="item in items"
          :key="item.id"
          class="rounded-xl border overflow-hidden bg-white tide-card-hover group relative"
          :class="selectedIds.includes(item.id) ? 'border-[#405CFF] ring-2 ring-[#405CFF]/20' : 'border-[#E8EAF0]'"
        >
          <div class="relative h-40" :style="previewBgStyle">
            <video
              v-if="isVideoAsset(item)"
              :src="item.file_url"
              controls
              preload="metadata"
              class="w-full h-full object-cover bg-black"
            />
            <el-image
              v-else
              :src="item.thumbnail_url || item.file_url"
              :preview-src-list="imagePreviewList"
              :initial-index="imagePreviewIndexMap[item.id] ?? 0"
              preview-teleported
              fit="cover"
              class="w-full h-full"
            />
            <input
              type="checkbox"
              :checked="selectedIds.includes(item.id)"
              class="absolute top-2.5 left-2.5 w-4 h-4 accent-[#405CFF] cursor-pointer"
              @change="toggleSelect(item.id)"
            />
            <button
              class="absolute top-2 right-2 w-7 h-7 rounded-full bg-white/90 shadow flex items-center justify-center"
              :class="item.is_favorite ? 'text-amber-500' : 'text-[#9096A5]'"
              @click="toggleFav(item)"
            >
              <TideIcon name="star" :size="14" :filled="Boolean(item.is_favorite)" />
            </button>
          </div>
          <div class="p-3 space-y-1.5">
            <div class="text-xs font-medium text-[#20232B] truncate" :title="item.original_name">{{ item.original_name }}</div>
            <div class="flex items-center justify-between text-[11px] text-[#9096A5]">
              <span>{{ item.width || '-' }}×{{ item.height || '-' }} · {{ formatBytes(item.file_size) }}</span>
              <span class="uppercase">{{ item.extension }}</span>
            </div>
            <div class="flex items-center justify-between pt-1.5 border-t border-[#F0F2F7] text-xs">
              <template v-if="filter.trashed">
                <span class="text-[11px] text-[#9096A5]">已移入回收站</span>
                <button class="text-[#405CFF] hover:underline font-medium" @click="restoreOne(item.id)">恢复素材</button>
              </template>
              <template v-else>
                <div class="flex items-center gap-2.5">
                  <button class="text-[#405CFF] hover:underline" @click="downloadOne(item.id)">下载</button>
                  <button class="text-[#5B6275] hover:text-[#405CFF]" @click="openOrganizeDialog(item)">归档</button>
                </div>
                <button class="text-red-500 hover:underline" @click="deleteOne(item.id)">删除</button>
              </template>
            </div>
          </div>
        </div>
      </div>

      <div v-if="loadError && !loading" class="py-12 text-center space-y-3">
        <div class="text-sm font-medium text-[#20232B]">素材列表加载失败</div>
        <div class="text-xs text-[#9096A5]">{{ loadError }}</div>
        <el-button type="primary" size="small" @click="loadAssets">重新加载</el-button>
      </div>

      <el-empty
        v-else-if="!loading && !loadError && items.length === 0"
        :description="
          filter.trashed
            ? '回收站暂无已删除素材'
            : filter.keyword.trim()
              ? '未找到匹配的素材，请尝试更换搜索词'
              : '当前分类暂无素材，请点击右上角上传'
        "
      />

      <div class="flex justify-end pt-2">
        <el-pagination
          v-model:current-page="page"
          :page-size="24"
          :total="total"
          layout="total, prev, pager, next"
          @current-change="loadAssets"
        />
      </div>

      <!-- 多选悬浮批量操作条（Teleport 到 body 避免受祖先 transform 影响，保证固定于视口底部且高对比度） -->
      <teleport to="body">
        <transition name="el-fade-in">
          <div
            v-if="selectedIds.length > 0 && !filter.trashed"
            style="background: rgba(26, 29, 36, 0.95); backdrop-filter: blur(10px);"
            class="fixed bottom-6 left-1/2 -translate-x-1/2 z-[1200] flex items-center gap-3 px-5 py-3 rounded-2xl text-white shadow-2xl border border-white/10"
          >
            <span class="text-xs font-medium tide-num whitespace-nowrap">已选中 <strong class="text-[#8CA0FF]">{{ selectedIds.length }}</strong> 项素材</span>
            <div class="h-4 w-px bg-white/20" />
            <el-button size="small" type="primary" round @click="batchDownload">打包下载 ZIP</el-button>
            <el-button size="small" type="danger" plain round @click="batchDelete">批量删除</el-button>
            <button class="text-xs text-white/80 hover:text-white ml-1 whitespace-nowrap" @click="selectedIds = []">取消选择</button>
          </div>
        </transition>
      </teleport>
    </div>

    <!-- 归档到文件夹 / 打标签弹窗 -->
    <el-dialog v-model="organizeDialog" title="素材归档与标签管理" width="440px">
      <el-form :model="organizeForm" label-position="top">
        <el-form-item label="素材名称">
          <el-input v-model="organizeForm.original_name" />
        </el-form-item>
        <el-form-item label="归属文件夹">
          <el-select v-model="organizeForm.folder_id" clearable class="w-full" placeholder="选择文件夹（留空为未分类）">
            <el-option v-for="f in folders" :key="f.id" :label="f.name" :value="Number(f.id)" />
          </el-select>
        </el-form-item>
        <el-form-item label="关联标签">
          <el-select v-model="organizeForm.tag_ids" multiple clearable class="w-full" placeholder="选择一个或多个标签">
            <el-option v-for="t in tags" :key="t.id" :label="t.name" :value="Number(t.id)" />
          </el-select>
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="organizeDialog = false">取消</el-button>
        <el-button type="primary" :loading="savingOrganize" @click="submitOrganize">保存归档</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<script setup lang="ts">
import { computed, onMounted, onUnmounted, reactive, ref } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { Delete } from '@element-plus/icons-vue'
import TideIcon from '@/components/TideIcon.vue'
import { assetApi } from '@/api'
import { openSignedAssetDownload } from '@/api/http'

const categories = [
  { label: '全部素材', value: '' },
  { label: '商品素材', value: 'product' },
  { label: '场景素材', value: 'scene' },
  { label: '人物素材', value: 'character' },
  { label: '生成图片', value: 'generated' },
  { label: '详情长图', value: 'detail_page' },
  { label: 'SKU 图片', value: 'sku' },
  { label: '视频素材', value: 'video' },
  { label: '用户上传', value: 'upload' },
]

const loading = ref(false)
const uploading = ref(false)
const items = ref<any[]>([])
const folders = ref<any[]>([])
const tags = ref<any[]>([])
const total = ref(0)
const page = ref(1)
const selectedIds = ref<number[]>([])
const storage = reactive({ used_bytes: 0, quota_bytes: 5368709120 })
const filter = reactive<{ category: string; folder_id: number | null; tag_id: number | null; keyword: string; favorite: boolean; trashed: boolean }>({
  category: '',
  folder_id: null,
  tag_id: null,
  keyword: '',
  favorite: false,
  trashed: false,
})
const organizeDialog = ref(false)
const previewBg = ref<'gray' | 'white' | 'checker' | 'dark'>('gray')
const previewBackdrops = [
  { label: '浅灰', value: 'gray' },
  { label: '白底', value: 'white' },
  { label: '棋盘', value: 'checker' },
  { label: '深灰', value: 'dark' },
] as const
const previewBgStyle = computed(() => {
  if (previewBg.value === 'white') return { backgroundColor: '#FFFFFF' }
  if (previewBg.value === 'dark') return { backgroundColor: '#23262E' }
  if (previewBg.value === 'checker') {
    return {
      backgroundColor: '#FFFFFF',
      backgroundImage: 'linear-gradient(45deg, #E6E9F0 25%, transparent 25%), linear-gradient(-45deg, #E6E9F0 25%, transparent 25%), linear-gradient(45deg, transparent 75%, #E6E9F0 75%), linear-gradient(-45deg, transparent 75%, #E6E9F0 75%)',
      backgroundSize: '16px 16px',
      backgroundPosition: '0 0, 0 8px, 8px -8px, -8px 0px',
    }
  }
  return { backgroundColor: '#F5F6F9' }
})
const savingOrganize = ref(false)
const organizeForm = reactive<{ id: number; original_name: string; folder_id: number | null; tag_ids: number[] }>({
  id: 0,
  original_name: '',
  folder_id: null,
  tag_ids: [],
})

const usedPercent = computed(() => {
  if (storage.used_bytes <= 0) return 0
  return Math.min(100, Math.round((storage.used_bytes / Math.max(1, storage.quota_bytes)) * 100))
})

function isVideoAsset(item: any): boolean {
  const mime = String(item?.mime_type || '').toLowerCase()
  const ext = String(item?.extension || '').toLowerCase()
  return item?.category === 'video' || mime.startsWith('video/') || ['mp4', 'webm', 'mov'].includes(ext)
}

const imagePreviewList = computed<string[]>(() =>
  items.value.filter((x) => !isVideoAsset(x) && x?.file_url).map((x) => x.file_url)
)

const imagePreviewIndexMap = computed<Record<number, number>>(() => {
  const map: Record<number, number> = {}
  let idx = 0
  for (const x of items.value) {
    if (!isVideoAsset(x) && x?.file_url) {
      map[x.id] = idx++
    }
  }
  return map
})

function formatBytes(bytes: number) {
  if (!bytes) return '0 B'
  const units = ['B', 'KB', 'MB', 'GB']
  let idx = 0
  let v = bytes
  while (v >= 1024 && idx < units.length - 1) {
    v /= 1024
    idx++
  }
  return `${v.toFixed(1)} ${units[idx]}`
}

const loadError = ref('')
let latestRequestSeq = 0

function handleSearch() {
  page.value = 1
  selectedIds.value = []
  loadAssets()
}

async function loadAssets() {
  const reqSeq = ++latestRequestSeq
  loading.value = true
  loadError.value = ''
  try {
    const res = await assetApi.list({
      page: page.value,
      page_size: 24,
      category: filter.category || undefined,
      folder_id: filter.folder_id || undefined,
      tag_id: filter.tag_id || undefined,
      keyword: filter.keyword.trim() || undefined,
      favorite: filter.favorite ? '1' : undefined,
      trashed: filter.trashed ? '1' : undefined,
    })
    if (reqSeq !== latestRequestSeq) return
    items.value = res.items || []
    total.value = res.total || 0
    if (res.storage) {
      storage.used_bytes = res.storage.used_bytes
      storage.quota_bytes = res.storage.quota_bytes
    }
  } catch (err: any) {
    if (reqSeq !== latestRequestSeq) return
    items.value = []
    loadError.value = err?.message || '网络异常，请稍后重试'
  } finally {
    if (reqSeq === latestRequestSeq) {
      loading.value = false
    }
  }
}

async function loadMeta() {
  const [f, t] = await Promise.all([assetApi.folders(), assetApi.tags()])
  folders.value = f || []
  tags.value = t || []
}

function selectCategory(val: string) {
  filter.category = val
  filter.favorite = false
  filter.trashed = false
  filter.folder_id = null
  page.value = 1
  loadAssets()
}

function toggleFavoriteFilter() {
  filter.favorite = !filter.favorite
  filter.trashed = false
  filter.category = ''
  page.value = 1
  loadAssets()
}

function toggleTrashedFilter() {
  filter.trashed = !filter.trashed
  filter.favorite = false
  filter.category = ''
  filter.folder_id = null
  selectedIds.value = []
  page.value = 1
  loadAssets()
}

async function downloadOne(id: number) {
  await openSignedAssetDownload(id)
}

async function restoreOne(id: number) {
  await assetApi.restore(id)
  ElMessage.success('素材已从回收站恢复')
  loadAssets()
}

function openOrganizeDialog(item: any) {
  organizeForm.id = Number(item.id)
  organizeForm.original_name = String(item.original_name || '')
  organizeForm.folder_id = item.folder_id ? Number(item.folder_id) : null
  organizeForm.tag_ids = Array.isArray(item.tag_ids) ? item.tag_ids.map(Number) : []
  organizeDialog.value = true
}

async function submitOrganize() {
  savingOrganize.value = true
  try {
    await assetApi.update(organizeForm.id, {
      original_name: organizeForm.original_name.trim() || undefined,
      folder_id: organizeForm.folder_id ?? null,
      tag_ids: organizeForm.tag_ids,
    })
    ElMessage.success('素材归档已更新')
    organizeDialog.value = false
    loadAssets()
  } finally {
    savingOrganize.value = false
  }
}

function selectFolder(id: number) {
  filter.folder_id = filter.folder_id === id ? null : id
  page.value = 1
  loadAssets()
}

function selectTag(id: number) {
  filter.tag_id = filter.tag_id === id ? null : id
  page.value = 1
  loadAssets()
}

async function uploadFile(file: File) {
  if (file.size > 30 * 1024 * 1024) {
    ElMessage.error('单张文件不能超过 30MB')
    return false
  }
  uploading.value = true
  try {
    await assetApi.upload(file, filter.category || 'product', filter.folder_id)
    ElMessage.success(`已上传 ${file.name}`)
    loadAssets()
  } finally {
    uploading.value = false
  }
  return false
}

function toggleSelect(id: number) {
  const idx = selectedIds.value.indexOf(id)
  if (idx >= 0) selectedIds.value.splice(idx, 1)
  else selectedIds.value.push(id)
}

async function toggleFav(item: any) {
  const res = await assetApi.toggleFavorite(item.id)
  item.is_favorite = res.is_favorite
}

async function deleteOne(id: number) {
  await ElMessageBox.confirm('确认删除该素材？删除后将释放对应存储空间。', '删除确认', { type: 'warning' })
  await assetApi.delete(id)
  ElMessage.success('删除成功')
  loadAssets()
}

async function batchDelete() {
  await ElMessageBox.confirm(`确认批量删除选中的 ${selectedIds.value.length} 项素材？`, '批量删除确认', { type: 'warning' })
  await assetApi.batchDelete(selectedIds.value)
  selectedIds.value = []
  ElMessage.success('批量删除成功')
  loadAssets()
}

async function batchDownload() {
  if (!selectedIds.value.length) return
  const token = localStorage.getItem('tide_access_token') || ''
  try {
    const resp = await fetch('/api/v1/assets/batch-download', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        Authorization: `Bearer ${token}`,
      },
      body: JSON.stringify({ ids: selectedIds.value }),
    })
    if (!resp.ok) {
      let msg = '打包下载失败，请稍后重试'
      try {
        const err = await resp.json()
        if (err?.message) msg = err.message
      } catch {
        // ignore parse error
      }
      ElMessage.error(msg)
      return
    }
    const missingCount = Number(resp.headers.get('X-Tide-Missing-Count') || 0)
    const packedCount = Number(resp.headers.get('X-Tide-Packed-Count') || selectedIds.value.length)
    const blob = await resp.blob()
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = url
    a.download = `tide_assets_${Date.now()}.zip`
    a.click()
    URL.revokeObjectURL(url)
    if (missingCount > 0) {
      ElMessage.warning(`已打包 ${packedCount} 份素材，另有 ${missingCount} 份缺失（详见包内 manifest.json）`)
    } else {
      ElMessage.success(`已打包下载 ${packedCount} 份素材`)
    }
  } catch {
    ElMessage.error('打包下载请求异常，请稍后重试')
  }
}

async function promptCreateFolder() {
  const { value } = await ElMessageBox.prompt('请输入新文件夹名称', '新建文件夹')
  if (value?.trim()) {
    await assetApi.createFolder(value.trim())
    ElMessage.success('文件夹已创建')
    loadMeta()
  }
}

async function removeFolder(id: number) {
  await ElMessageBox.confirm('删除文件夹不会删除其中的素材文件，是否继续？', '删除文件夹')
  await assetApi.deleteFolder(id)
  if (filter.folder_id === id) filter.folder_id = null
  loadMeta()
}

async function promptCreateTag() {
  const { value } = await ElMessageBox.prompt('请输入新标签名称', '新建标签')
  if (value?.trim()) {
    await assetApi.createTag(value.trim())
    ElMessage.success('标签已创建')
    loadMeta()
  }
}

function handleVisibilityChange() {
  if (document.visibilityState === 'visible') {
    loadAssets()
  }
}

onMounted(() => {
  loadMeta()
  loadAssets()
  document.addEventListener('visibilitychange', handleVisibilityChange)
})

onUnmounted(() => {
  document.removeEventListener('visibilitychange', handleVisibilityChange)
})
</script>

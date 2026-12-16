<template>
  <el-dialog v-model="visible" title="从资产库选择参考素材" width="760px" destroy-on-close>
    <div class="flex items-center justify-between gap-3 mb-4">
      <div class="flex items-center gap-2">
        <el-input v-model="keyword" placeholder="搜索素材文件名..." clearable style="width: 220px" @keyup.enter="loadAssets" />
        <el-select v-model="category" placeholder="全部分类" clearable style="width: 140px" @change="loadAssets">
          <el-option label="商品素材" value="product" />
          <el-option label="场景素材" value="scene" />
          <el-option label="人物素材" value="character" />
          <el-option label="生成图片" value="generated" />
          <el-option label="用户上传" value="upload" />
        </el-select>
        <el-button @click="loadAssets">搜索</el-button>
      </div>
      <el-upload
        :show-file-list="false"
        accept=".png,.jpg,.jpeg,.webp"
        :before-upload="handleQuickUpload"
      >
        <el-button type="primary" plain :loading="uploading">本地上传新图</el-button>
      </el-upload>
    </div>

    <div v-loading="loading" class="grid grid-cols-4 gap-3 max-h-[380px] overflow-y-auto p-1">
      <div
        v-for="item in items"
        :key="item.id"
        class="relative rounded-xl border overflow-hidden cursor-pointer transition group"
        :class="isSelected(item.id) ? 'border-[#405CFF] ring-2 ring-[#405CFF]/20' : 'border-[#E8EAF0] hover:border-[#405CFF]/50'"
        @click="toggle(item)"
      >
        <div class="w-full h-32 bg-slate-50"><PrivateAssetImage :asset-id="item.id" :alt="item.original_name" fit="cover" /></div>
        <div class="p-2 text-xs truncate text-[#20232B] bg-white">{{ item.original_name }}</div>
        <div
          v-if="isSelected(item.id)"
          class="absolute top-2 right-2 w-6 h-6 rounded-full bg-[#405CFF] text-white flex items-center justify-center shadow"
        >
          <TideIcon name="check" :size="13" :stroke-width="2.2" />
        </div>
      </div>
    </div>

    <el-empty v-if="!loading && items.length === 0" description="资产库暂无素材，请点击右上角上传" />

    <template #footer>
      <div class="flex items-center justify-between w-full">
        <span class="text-xs text-[#9096A5]">已选择 {{ selected.length }} / 最多 {{ maxSelect }} 张</span>
        <div>
          <el-button @click="visible = false">取消</el-button>
          <el-button type="primary" :disabled="selected.length === 0" @click="confirm">确认引用</el-button>
        </div>
      </div>
    </template>
  </el-dialog>
</template>

<script setup lang="ts">
import { ref, watch } from 'vue'
import { ElMessage } from 'element-plus'
import { assetApi } from '@/api'
import TideIcon from '@/components/TideIcon.vue'
import PrivateAssetImage from '@/components/PrivateAssetImage.vue'

const props = withDefaults(defineProps<{ modelValue: boolean; maxSelect?: number; defaultCategory?: string }>(), {
  maxSelect: 4,
  defaultCategory: '',
})
const emit = defineEmits(['update:modelValue', 'confirm'])

const visible = ref(false)
const loading = ref(false)
const uploading = ref(false)
const keyword = ref('')
const category = ref(props.defaultCategory)
const items = ref<any[]>([])
const selected = ref<any[]>([])

watch(
  () => props.modelValue,
  (val) => {
    visible.value = val
    if (val) {
      selected.value = []
      loadAssets()
    }
  }
)
watch(visible, (val) => emit('update:modelValue', val))

async function loadAssets() {
  loading.value = true
  try {
    const res = await assetApi.list({ page: 1, page_size: 40, keyword: keyword.value || undefined, category: category.value || undefined })
    items.value = res.items || []
  } finally {
    loading.value = false
  }
}

function isSelected(id: number) {
  return selected.value.some((s) => s.id === id)
}

function toggle(item: any) {
  const idx = selected.value.findIndex((s) => s.id === item.id)
  if (idx >= 0) {
    selected.value.splice(idx, 1)
  } else {
    if (selected.value.length >= props.maxSelect) {
      ElMessage.warning(`最多选择 ${props.maxSelect} 张素材`)
      return
    }
    selected.value.push(item)
  }
}

async function handleQuickUpload(file: File) {
  if (file.size > 30 * 1024 * 1024) {
    ElMessage.error('单张图片不能超过 30MB')
    return false
  }
  uploading.value = true
  try {
    const uploaded = await assetApi.upload(file, category.value || 'product')
    ElMessage.success('上传成功')
    items.value.unshift(uploaded)
    if (selected.value.length < props.maxSelect) {
      selected.value.push(uploaded)
    }
  } finally {
    uploading.value = false
  }
  return false
}

function confirm() {
  emit('confirm', [...selected.value])
  visible.value = false
}
</script>

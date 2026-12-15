<template>
  <div class="space-y-5 max-w-[1360px] mx-auto">
    <!-- 顶部胶囊分段 Tab 栏（高保真还原参考截图1 & 2） -->
    <div class="inline-flex flex-wrap items-center gap-1 p-1.5 bg-[#EFF1F6] rounded-2xl">
      <button
        v-for="item in tabs"
        :key="item.name"
        class="px-5 py-2 rounded-xl text-[13.5px] font-medium flex items-center gap-2 transition"
        :class="
          activeTab === item.name
            ? 'bg-white text-[#1A1D24] font-semibold shadow-[0_2px_6px_rgba(32,35,43,0.06)]'
            : 'text-[#6D7485] hover:text-[#1A1D24]'
        "
        @click="onTabChange(item.name)"
      >
        <el-icon :size="15"><component :is="item.icon" /></el-icon>
        <span>{{ item.label }}</span>
      </button>
    </div>

    <ImageGenerateTab v-if="activeTab === 'image'" :models="imageModels" />
    <ProductSetTab v-else-if="activeTab === 'product-set'" :models="imageModels" />
    <DetailPageTab v-else-if="activeTab === 'detail-page'" :models="imageModels" />
    <SkuBatchTab v-else-if="activeTab === 'sku-batch'" :models="imageModels" />
    <ReplicationTab v-else-if="activeTab === 'replicate'" :models="imageModels" />
  </div>
</template>

<script setup lang="ts">
import { onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { Document, Grid, MagicStick, Picture, PriceTag } from '@element-plus/icons-vue'
import { modelApi } from '@/api'
import ImageGenerateTab from './ImageGenerateTab.vue'
import ProductSetTab from '../product-set/ProductSetTab.vue'
import DetailPageTab from '../detail-page/DetailPageTab.vue'
import SkuBatchTab from '../sku-batch/SkuBatchTab.vue'
import ReplicationTab from '../replication/ReplicationTab.vue'

const route = useRoute()
const router = useRouter()
const activeTab = ref<string>((route.query.tab as string) || 'image')
const imageModels = ref<any[]>([])

const tabs = [
  { name: 'image', label: '图片生成', icon: Picture },
  { name: 'product-set', label: '商品套图', icon: Grid },
  { name: 'detail-page', label: '详情长图', icon: Document },
  { name: 'sku-batch', label: 'SKU 批量图', icon: PriceTag },
  { name: 'replicate', label: '爆款复刻', icon: MagicStick },
]

watch(
  () => route.query.tab,
  (t) => {
    if (typeof t === 'string' && t) activeTab.value = t
  }
)

function onTabChange(name: string) {
  activeTab.value = name
  router.replace({ path: '/ai-image', query: { tab: name } })
}

onMounted(async () => {
  imageModels.value = await modelApi.available('image_gen')
})
</script>

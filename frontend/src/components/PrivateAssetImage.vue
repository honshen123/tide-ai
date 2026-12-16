<template>
  <img v-if="src" :src="src" :alt="alt" class="w-full h-full" :class="fit === 'cover' ? 'object-cover' : 'object-contain'"/>
  <div v-else class="w-full h-full flex items-center justify-center text-xs text-slate-400 bg-slate-50" role="status">{{ failed ? '预览不可用' : '读取图片…' }}</div>
</template>

<script setup lang="ts">
import { ref, watch, onBeforeUnmount } from 'vue'

const props = withDefaults(defineProps<{ assetId:number|string; alt?:string; variant?:'thumbnail'|'preview'; fit?:'cover'|'contain' }>(), { variant:'thumbnail', alt:'商品图片', fit:'contain' })
const src=ref('')
const failed=ref(false)
let controller:AbortController|undefined
function revoke() { if(src.value && src.value.startsWith('blob:')) URL.revokeObjectURL(src.value); src.value='' }
watch(()=>[props.assetId,props.variant], async()=>{
  controller?.abort(); revoke(); failed.value=false
  const request=new AbortController(); controller=request
  if(!Number(props.assetId)){failed.value=true;return}
  try {
    const resp=await fetch(`/api/v1/assets/${Number(props.assetId)}/preview?variant=${props.variant}`, {
      headers:{
        Authorization:`Bearer ${localStorage.getItem('tide_access_token') || ''}`,
        Accept:'application/json, image/*',
      },
      signal:request.signal,
      cache:'no-store',
    })
    if(!resp.ok) throw new Error('预览不可用')
    const ct=(resp.headers.get('content-type') || '').toLowerCase()
    if(ct.includes('application/json')) {
      const json=await resp.json()
      if(request.signal.aborted) return
      const directUrl=json?.data?.url
      if(typeof directUrl==='string' && /^https?:\/\//i.test(directUrl)) {
        src.value=directUrl
        return
      }
      throw new Error('无效的预览直链')
    }
    const blob=await resp.blob()
    if(request.signal.aborted) return
    if(!['image/png','image/jpeg','image/webp'].includes(blob.type)) throw new Error('非图片响应')
    src.value=URL.createObjectURL(blob)
  } catch { if(!request.signal.aborted) failed.value=true }
},{immediate:true})
onBeforeUnmount(()=>{controller?.abort();revoke()})
</script>

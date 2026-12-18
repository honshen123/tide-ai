import { computed, ref, watch, type Ref } from 'vue'

/**
 * 通用前端分页切片助手（用于列表/日志/账单等表格统一分页展示）
 */
export function useClientPager<T>(source: Ref<T[]> | (() => T[]), defaultPageSize = 10) {
  const page = ref(1)
  const pageSize = ref(defaultPageSize)

  const list = computed<T[]>(() => {
    const val = typeof source === 'function' ? source() : source.value
    return Array.isArray(val) ? val : []
  })

  const total = computed(() => list.value.length)

  const paged = computed<T[]>(() => {
    const start = (page.value - 1) * pageSize.value
    return list.value.slice(start, start + pageSize.value)
  })

  watch(total, (t) => {
    const maxPage = Math.max(1, Math.ceil(t / pageSize.value))
    if (page.value > maxPage) {
      page.value = maxPage
    }
  })

  watch(pageSize, () => {
    page.value = 1
  })

  return { page, pageSize, total, paged }
}

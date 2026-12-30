<template>
  <main class="flex min-h-screen items-center justify-center bg-slate-50 px-5">
    <section class="w-full max-w-md rounded-2xl border bg-white p-7 shadow-sm">
      <h1 class="text-2xl font-bold">修改账号密码</h1>
      <p class="mt-2 text-sm text-slate-500">请设置至少 12 位且不同于原密码的新密码。</p>
      <form class="mt-6 space-y-4" @submit.prevent="submit">
        <label class="block text-sm font-medium">原密码<el-input v-model="oldPassword" type="password" show-password autocomplete="current-password" required /></label>
        <label class="block text-sm font-medium">新密码<el-input v-model="newPassword" type="password" show-password autocomplete="new-password" required /></label>
        <label class="block text-sm font-medium">确认新密码<el-input v-model="confirmPassword" type="password" show-password autocomplete="new-password" required /></label>
        <el-button native-type="submit" type="primary" class="w-full" :loading="busy" :disabled="newPassword.length < 12 || newPassword !== confirmPassword || newPassword === oldPassword">确认修改</el-button>
        <el-button class="w-full !ml-0" @click="logout">退出登录</el-button>
      </form>
    </section>
  </main>
</template>
<script setup lang="ts">
import { ref } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import { authApi } from '@/api'
import { useAuthStore } from '@/stores/auth'
const oldPassword = ref(''), newPassword = ref(''), confirmPassword = ref(''), busy = ref(false)
const store = useAuthStore(), router = useRouter()
async function submit() {
  if (busy.value || newPassword.value.length < 12 || newPassword.value !== confirmPassword.value || newPassword.value === oldPassword.value) return
  busy.value = true
  try {
    await authApi.updateProfile({ old_password: oldPassword.value, new_password: newPassword.value })
    await store.logout()
    ElMessage.success('密码已修改，请重新登录')
    await router.replace('/login')
  } finally { busy.value = false }
}
async function logout() { await store.logout(); await router.replace('/login') }
</script>

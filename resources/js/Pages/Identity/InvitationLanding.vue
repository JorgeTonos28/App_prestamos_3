<script setup>
import GuestLayout from '@/Layouts/GuestLayout.vue'
import { Head, router } from '@inertiajs/vue3'
import { onMounted, ref } from 'vue'
const message = ref('Preparando invitación…')
onMounted(() => {
  const token = new URLSearchParams(window.location.hash.slice(1)).get('token')
  window.history.replaceState(window.history.state, '', window.location.pathname)
  if (!token || !/^[a-f0-9]{64}$/.test(token)) {
    message.value = 'El enlace de invitación no es válido.'
    return
  }
  router.post(route('invitations.stage'), { token }, {
    replace: true,
    onError: () => { message.value = 'No se pudo abrir la invitación.' },
  })
})
</script>

<template>
  <GuestLayout>
    <Head title="Invitación a Presto" />
    <h1 class="text-xl font-semibold">Invitación a una cartera</h1>
    <p class="mt-3 text-sm" role="status">{{ message }}</p>
  </GuestLayout>
</template>
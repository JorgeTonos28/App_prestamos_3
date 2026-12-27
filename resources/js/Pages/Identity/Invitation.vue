<script setup>
import GuestLayout from '@/Layouts/GuestLayout.vue'
import { Head, useForm, usePage } from '@inertiajs/vue3'
defineProps({ invitation: Object })
const form = useForm({ action: '' })
const page = usePage()
function respond(action) {
  form.action = action
  form.post(route('invitations.respond'))
}
</script>

<template>
  <GuestLayout>
    <Head title="Revisar invitación" />
    <h1 class="text-xl font-semibold">Revisar invitación</h1>
    <p v-if="page.props.flash?.error" role="alert" class="mt-3 text-red-700">{{ page.props.flash.error }}</p>
    <template v-if="invitation">
      <p class="mt-3">Cartera · {{ invitation.tenant }}</p>
      <p>Rol · {{ invitation.role }}</p>
      <p class="text-sm text-slate-600">Vence {{ new Date(invitation.expires_at).toLocaleString() }}</p>
      <div class="mt-5 flex gap-3">
        <button :disabled="form.processing" class="rounded bg-indigo-700 px-3 py-2 text-white" @click="respond('accept')">Aceptar</button>
        <button :disabled="form.processing" class="rounded border px-3 py-2" @click="respond('reject')">Rechazar</button>
      </div>
    </template>
    <template v-else>
      <p class="mt-3 text-sm">La invitación no está disponible para esta identidad.</p>
      <a class="mt-4 block underline" :href="route('tenants.index')">Ir a mis carteras</a>
    </template>
  </GuestLayout>
</template>
<script setup>
import { reactive, ref } from 'vue'
import { router, useForm } from '@inertiajs/vue3'
import axios from 'axios'

defineProps({ members: Array, canAddMembers: Boolean, federated: Boolean, invitations: Array })
const local = useForm({ user: '', role: 'operator', status: 'active' })
const invite = reactive({ email: '', role: 'operator' })
const busy = ref(false)
const error = ref('')
const invitationLink = ref('')
const linkInput = ref(null)
const roles = ['owner', 'admin', 'operator', 'reader']

function addLocal() {
  local.transform(({ role, status }) => ({ role, status }))
    .put(route('tenants.members.update', local.user), { onSuccess: () => local.reset() })
}
function update(member) {
  router.put(route('tenants.members.update', member.user_id), { role: member.role, status: member.status }, { preserveScroll: true })
}
async function createInvitation() {
  busy.value = true
  error.value = ''
  invitationLink.value = ''
  try {
    const { data } = await axios.post(route('invitations.store'), invite)
    invitationLink.value = window.location.origin + route('invitations.landing', {}, false) + '#token=' + data.token
    invite.email = ''
    router.reload({ only: ['invitations'], preserveScroll: true })
  } catch (e) {
    error.value = Object.values(e.response?.data?.errors || {}).flat().join(' ')
      || e.response?.data?.message || 'No se pudo crear la invitación.'
  } finally {
    busy.value = false
  }
}
async function copyLink() {
  try {
    await navigator.clipboard.writeText(invitationLink.value)
  } catch {
    linkInput.value?.select()
  }
}
function revoke(invitation) {
  if (window.confirm('¿Revocar esta invitación?')) {
    invitationLink.value = ''
    router.delete(route('invitations.revoke', invitation.id), { preserveScroll: true })
  }
}
</script>

<template>
  <main class="mx-auto max-w-3xl space-y-6 p-6">
    <h1 class="text-2xl font-semibold">Miembros de la cartera</h1>
    <form v-if="canAddMembers" class="flex flex-wrap items-end gap-3" @submit.prevent="addLocal">
      <label>ID del usuario <input v-model="local.user" type="number" min="1" required class="block rounded border p-2" /></label>
      <label>Rol <select v-model="local.role" class="block rounded border p-2"><option v-for="r in roles" :key="r">{{ r }}</option></select></label>
      <button :disabled="local.processing" class="rounded border p-2">Agregar miembro de prueba</button>
    </form>
    <section v-if="federated" class="space-y-3 rounded border p-4">
      <h2 class="text-lg font-semibold">Invitar colaborador</h2>
      <form class="flex flex-wrap items-end gap-3" @submit.prevent="createInvitation">
        <label>Correo verificado en Caona <input v-model="invite.email" type="email" required class="block rounded border p-2" /></label>
        <label>Rol <select v-model="invite.role" class="block rounded border p-2"><option v-for="r in ['admin', 'operator', 'reader']" :key="r">{{ r }}</option></select></label>
        <button :disabled="busy" class="rounded bg-indigo-700 px-4 py-2 text-white">Crear invitación</button>
      </form>
      <p v-if="error" role="alert" class="text-red-700">{{ error }}</p>
      <div v-if="invitationLink" class="space-y-2">
        <p class="text-sm">Copia este enlace y compártelo por un canal seguro. Solo se muestra ahora.</p>
        <input ref="linkInput" :value="invitationLink" readonly class="w-full rounded border p-2" />
        <button class="rounded border px-3 py-2" @click="copyLink">Copiar enlace</button>
        <button class="ml-2 underline" @click="invitationLink = ''">Ocultar</button>
      </div>
      <div v-for="i in invitations" :key="i.id" class="flex flex-wrap items-center gap-3 border-t pt-2">
        <span>{{ i.email }} · {{ i.role }} · {{ i.status }}</span>
        <button v-if="i.status === 'pending'" class="underline text-red-700" @click="revoke(i)">Revocar</button>
      </div>
    </section>
    <div v-for="m in members" :key="m.id" class="flex flex-wrap items-center gap-3 rounded border p-3">
      <span>{{ m.user.name }} · {{ m.user.email }}</span>
      <template v-if="federated && m.status === 'revoked'"><span>Revocado</span></template>
      <template v-else>
        <select v-model="m.role" class="rounded border p-2"><option v-for="r in roles" :key="r">{{ r }}</option></select>
        <select v-model="m.status" class="rounded border p-2"><option>active</option><option>revoked</option></select>
        <button class="rounded border p-2" @click="update(m)">Guardar</button>
      </template>
    </div>
  </main>
</template>
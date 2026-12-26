<script setup>
import { useForm, router } from '@inertiajs/vue3'
defineProps({ members: Array, canAddMembers: Boolean })
const form = useForm({ user: '', role: 'operator', status: 'active' })
function add() {
  form.transform(({ role, status }) => ({ role, status })).put(route('tenants.members.update', form.user), { onSuccess: () => form.reset() })
}
function update(member) {
  router.put(route('tenants.members.update', member.user_id), { role: member.role, status: member.status }, { preserveScroll: true })
}
</script>
<template>
  <main class="mx-auto max-w-3xl p-6 space-y-6">
    <h1 class="text-2xl font-semibold">Miembros de la cartera</h1>
    <form v-if="canAddMembers" class="flex flex-wrap gap-3 items-end" @submit.prevent="add">
      <label>ID del usuario <input v-model="form.user" type="number" min="1" required class="block border rounded p-2" /></label>
      <label>Rol <select v-model="form.role" class="block border rounded p-2"><option v-for="r in ['owner','admin','operator','reader']" :key="r">{{ r }}</option></select></label>
      <button :disabled="form.processing" class="rounded border p-2">Agregar miembro</button>
      <p v-if="form.hasErrors" class="text-red-700">{{ Object.values(form.errors).join(' ') }}</p>
    </form>
    <div v-for="m in members" :key="m.id" class="flex flex-wrap gap-3 items-center border rounded p-3">
      <span>{{ m.user.name }} · {{ m.user.email }}</span>
      <select v-model="m.role" class="border rounded p-2"><option v-for="r in ['owner','admin','operator','reader']" :key="r">{{ r }}</option></select>
      <select v-model="m.status" class="border rounded p-2"><option>active</option><option>revoked</option></select>
      <button class="border rounded p-2" @click="update(m)">Guardar</button>
    </div>
  </main>
</template>

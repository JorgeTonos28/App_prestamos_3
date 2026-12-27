<script setup>
import { Link, router } from '@inertiajs/vue3'
import { reactive } from 'vue'
defineProps({ accounts: Object, tenants: Object, owners: Object, events: Array, recoveryRequests: Array })
const references = reactive({})
const reconcile = tenant => router.post(route('platform.commercial.reconcile', tenant), { reference: references[tenant] })
</script>
<template>
  <main class="mx-auto max-w-6xl space-y-5 p-6">
    <h1 class="text-2xl font-semibold">Administración comercial</h1>
    <p v-if="$page.props.flash?.success">{{ $page.props.flash.success }}</p>
    <p v-if="$page.props.flash?.error" class="text-red-700">{{ $page.props.flash.error }}</p>
    <p>Información comercial de Sandbox. Esta vista no permite acceder a los datos financieros.</p>
    <div class="overflow-x-auto">
      <table class="w-full text-left">
        <thead><tr><th>Cartera</th><th>Propietario comercial</th><th>Cuenta Core</th><th>Estado</th><th>Cobertura</th><th>Sincronización</th></tr></thead>
        <tbody>
          <tr v-for="a in accounts.data" :key="a.id" class="border-t">
            <td>{{ tenants[a.tenant_id] }}</td><td>{{ owners[a.tenant_id]?.join(', ') || '—' }}</td><td>{{ a.core_account_id || 'Pendiente' }}</td>
            <td>{{ a.state }}</td><td>{{ a.covered_until || '—' }}</td>
            <td>{{ a.last_error || (a.verified_at ? 'Verificado '+a.verified_at : 'Pendiente') }}
              <form v-if="a.can_admin_reconcile" class="space-y-1" @submit.prevent="reconcile(a.public_id)">
                <label :for="'ref-'+a.public_id">Referencia de revisión</label>
                <input :id="'ref-'+a.public_id" v-model="references[a.public_id]" required pattern="[A-Za-z0-9._-]{3,120}" class="border">
                <button class="rounded border px-2">Conciliar transferencia sin participantes activos</button>
              </form>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <nav class="flex gap-2"><Link v-for="link in accounts.links" :key="link.label" :href="link.url || '#'" class="rounded border px-2 py-1" :aria-disabled="!link.url">{{ link.label.replace(/&laquo;|&raquo;/g, '') }}</Link></nav>
    <h2 class="text-xl font-semibold">Solicitudes de recuperación</h2>
    <p>Verifica la solicitud del propietario por el procedimiento administrativo antes de aprobar. La descarga corresponde únicamente al propietario.</p>
    <form v-for="item in recoveryRequests" :key="item.id" class="flex flex-wrap gap-2 border-b py-2"
      @submit.prevent="router.post(route('platform.recovery.approve', item.id), { reference: references[item.id] })">
      <span>Cartera {{ item.tenant_id }} · {{ item.reference }} · {{ item.purpose }}</span>
      <input v-model="references[item.id]" required pattern="[A-Za-z0-9._-]{3,120}" placeholder="Referencia de aprobación" class="rounded border px-2">
      <button class="rounded border px-3">Aprobar solicitud</button>
    </form>
    <h2 class="text-xl font-semibold">Auditoría reciente</h2>
    <ul><li v-for="event in events" :key="event.id" class="border-b py-1">{{ event.created_at }} · {{ event.event }} · cartera {{ event.tenant_id || '—' }} · actor {{ event.actor_user_id || 'servicio' }}</li></ul>
    <Link :href="route('tenants.index')">Volver a carteras</Link>
  </main>
</template>

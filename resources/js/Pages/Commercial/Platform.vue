<script setup>
import { Link } from '@inertiajs/vue3'
defineProps({ accounts: Object, tenants: Object, owners: Object, events: Array })
</script>
<template>
  <main class="mx-auto max-w-6xl space-y-5 p-6">
    <h1 class="text-2xl font-semibold">Administración comercial</h1>
    <p>Información comercial de Sandbox. Esta vista no permite acceder a los datos financieros.</p>
    <div class="overflow-x-auto">
      <table class="w-full text-left">
        <thead><tr><th>Cartera</th><th>Propietario comercial</th><th>Cuenta Core</th><th>Estado</th><th>Cobertura</th><th>Sincronización</th></tr></thead>
        <tbody>
          <tr v-for="a in accounts.data" :key="a.id" class="border-t">
            <td>{{ tenants[a.tenant_id] }}</td><td>{{ owners[a.tenant_id]?.join(', ') || '—' }}</td><td>{{ a.core_account_id || 'Pendiente' }}</td>
            <td>{{ a.state }}</td><td>{{ a.covered_until || '—' }}</td>
            <td>{{ a.last_error || (a.verified_at ? 'Verificado '+a.verified_at : 'Pendiente') }}</td>
          </tr>
        </tbody>
      </table>
    </div>
    <nav class="flex gap-2"><Link v-for="link in accounts.links" :key="link.label" :href="link.url || '#'" class="rounded border px-2 py-1" :aria-disabled="!link.url">{{ link.label.replace(/&laquo;|&raquo;/g, '') }}</Link></nav>
    <h2 class="text-xl font-semibold">Auditoría reciente</h2>
    <ul><li v-for="event in events" :key="event.id" class="border-b py-1">{{ event.created_at }} · {{ event.event }} · cartera {{ event.tenant_id || '—' }} · actor {{ event.actor_user_id || 'servicio' }}</li></ul>
    <Link :href="route('tenants.index')">Volver a carteras</Link>
  </main>
</template>

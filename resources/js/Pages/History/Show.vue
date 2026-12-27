<script setup>
import { Link } from '@inertiajs/vue3'
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
defineProps({ kind: String, record: Object, related: Object, cutoff: String })
</script>
<template>
  <AuthenticatedLayout>
    <section class="space-y-4 rounded-xl bg-white p-6">
      <h1 class="text-2xl font-semibold">Expediente histórico</h1>
      <p>Corte {{ new Date(cutoff).toLocaleString('es') }}</p>
      <Link :href="route('history.index', { kind })" class="underline">Volver al listado</Link>
      <dl class="grid gap-2 sm:grid-cols-2">
        <template v-for="(value, key) in record" :key="key">
          <template v-if="value !== null && typeof value !== 'object'">
            <dt class="font-medium">{{ key }}</dt><dd class="break-words">{{ value }}</dd>
          </template>
        </template>
      </dl>
      <div v-if="record.arrears" class="rounded border p-3">
        <h2 class="font-semibold">Mora al corte</h2>
        <p>Importe {{ record.arrears.display_total_due }} · Días {{ record.arrears.days }}</p>
      </div>
      <a v-if="kind === 'loans'" :href="route('history.contract', { id: record.id })" class="underline">Descargar contrato al corte</a>
      <section v-for="(rows, key) in related" :key="key">
        <h2 class="font-semibold">{{ key }}</h2>
        <ul class="divide-y">
          <li v-for="row in rows" :key="row.id" class="py-2">
            <Link v-if="key === 'loans'" :href="route('history.show', { kind: 'loans', id: row.id })" class="underline">{{ row.code }}</Link>
            <span v-else>{{ row.type || row.method }} · {{ row.amount }} · {{ row.occurred_at || row.paid_at }}</span>
          </li>
        </ul>
      </section>
    </section>
  </AuthenticatedLayout>
</template>

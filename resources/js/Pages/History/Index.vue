<script setup>
import { Link, router } from '@inertiajs/vue3'
import { ref } from 'vue'
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
const props = defineProps({ kind: String, records: Array, search: String, cutoff: String })
const query = ref(props.search)
const search = () => router.get(route('history.index', { kind: props.kind }), { search: query.value }, { preserveState: true })
</script>
<template>
  <AuthenticatedLayout>
    <section class="space-y-4 rounded-xl bg-white p-6">
      <h1 class="text-2xl font-semibold">{{ kind === 'clients' ? 'Clientes históricos' : 'Préstamos históricos' }}</h1>
      <p>Corte {{ new Date(cutoff).toLocaleString('es') }}</p>
      <form class="flex gap-2" @submit.prevent="search">
        <input v-model="query" aria-label="Buscar en el historial" class="rounded border px-3 py-2" placeholder="Buscar" />
        <button class="rounded border px-3">Buscar</button>
      </form>
      <div class="flex gap-4">
        <Link :href="route('portfolio.status')" class="underline">Estado</Link>
        <a :href="route('history.export', { kind })" class="underline">Exportar al corte</a>
      </div>
      <ul class="divide-y">
        <li v-for="record in records" :key="record.id" class="py-3">
          <Link :href="route('history.show', { kind, id: record.id })" class="underline">
            {{ kind === 'clients' ? [record.client_code, record.first_name, record.last_name].join(' ') : record.code }}
          </Link>
          <span class="ml-3 text-sm">{{ record.status }}</span>
        </li>
      </ul>
      <p v-if="!records.length">No hay registros para esta búsqueda.</p>
    </section>
  </AuthenticatedLayout>
</template>

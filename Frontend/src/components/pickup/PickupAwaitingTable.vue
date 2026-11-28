<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { fetchAwaitingPickups } from '@/services/pickup'
import { parseApiError } from '@/utils/error'
import PickupOverrideDialog from './PickupOverrideDialog.vue'
import type { AwaitingPickupRow } from '@/types'

const props = defineProps<{ canOverride: boolean }>()

const rows = ref<AwaitingPickupRow[]>([])
const loading = ref(true)
const error = ref('')
const message = ref('')
const overrideRow = ref<AwaitingPickupRow | null>(null)

function formatDate(value?: string | null) {
  if (!value) return '—'
  return new Date(value).toLocaleDateString('en-GB', { dateStyle: 'medium' })
}

async function load() {
  loading.value = true
  error.value = ''
  try {
    rows.value = await fetchAwaitingPickups()
  } catch (cause) {
    rows.value = []
    error.value = parseApiError(
      cause,
      'The awaiting pickup list could not be loaded.'
    )
  } finally {
    loading.value = false
  }
}

function askOverride(row: AwaitingPickupRow) {
  if (!props.canOverride) return
  overrideRow.value = row
}

async function onReleased(text: string) {
  message.value = text
  await load()
}

onMounted(load)
</script>

<template>
  <section class="card" aria-labelledby="pickup-awaiting-title">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <div>
        <h2 id="pickup-awaiting-title" class="text-lg font-semibold">
          Awaiting pickup
        </h2>
        <p class="mt-1 text-sm text-muted">
          Documents this office is holding. Release happens from a receipt
          lookup, never from this list.
        </p>
      </div>
      <button type="button" class="btn-secondary" :disabled="loading" @click="load">
        {{ loading ? 'Refreshing…' : 'Refresh list' }}
      </button>
    </div>

    <p v-if="message" class="feedback-success mt-4" role="status">{{ message }}</p>
    <p v-if="error" class="feedback-error mt-4" role="alert">
      {{ error }}
      <button type="button" class="btn-secondary mt-3" @click="load">
        Try again
      </button>
    </p>

    <p v-if="!loading && !error && !rows.length" class="mt-4 text-sm text-muted">
      Nothing is waiting to be collected right now.
    </p>

    <div v-if="rows.length" class="mt-4 overflow-x-auto">
      <table class="w-full text-left text-sm">
        <thead>
          <tr
            class="border-b border-subtle text-xs uppercase tracking-wide text-muted"
          >
            <th scope="col" class="py-2 pr-4">Document</th>
            <th scope="col" class="py-2 pr-4">Matricule</th>
            <th scope="col" class="py-2 pr-4">Ready</th>
            <th scope="col" class="py-2 pr-4">Waiting</th>
            <th v-if="canOverride" scope="col" class="py-2">
              <span class="sr-only">Actions</span>
            </th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="row in rows"
            :key="row.request_id"
            class="border-b border-subtle align-top"
            :class="{ 'text-status-warning-text': row.aged }"
          >
            <td class="py-3 pr-4">
              <p class="font-medium">{{ row.document_type }}</p>
              <p class="text-xs text-muted">{{ row.tier }}</p>
            </td>
            <td class="py-3 pr-4">
              <button
                type="button"
                class="name-trigger font-mono"
                :aria-label="`Show the student name for ${row.matricule}`"
              >
                {{ row.matricule }}
                <span class="name-popover" role="tooltip">{{ row.student_name }}</span>
              </button>
            </td>
            <td class="py-3 pr-4">{{ formatDate(row.ready_at) }}</td>
            <td class="py-3 pr-4">
              {{ row.age_days }} {{ row.age_days === 1 ? 'day' : 'days' }}
              <span v-if="row.aged" class="ml-1 font-semibold">(aged)</span>
            </td>
            <td v-if="canOverride" class="py-3">
              <button
                type="button"
                class="btn-secondary text-xs"
                @click="askOverride(row)"
              >
                Release without receipt
              </button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <PickupOverrideDialog
      :open="overrideRow !== null"
      :row="overrideRow"
      @close="overrideRow = null"
      @released="onReleased"
    />
  </section>
</template>

<style scoped>
.name-trigger {
  position: relative;
  border-bottom: 1px dotted var(--border-subtle);
}

/* Revealed on hover and on keyboard focus: a hover-only reveal is unreachable
   without a mouse. */
.name-popover {
  position: absolute;
  top: 100%;
  left: 0;
  z-index: 10;
  margin-top: 0.25rem;
  padding: 0.25rem 0.5rem;
  white-space: nowrap;
  font-family: var(--font-sans, inherit);
  color: var(--text-heading);
  background: var(--surface-raised);
  border: 1px solid var(--border-subtle);
  border-radius: 0.5rem;
  box-shadow: 0 8px 24px rgba(0, 0, 0, 0.25);
  visibility: hidden;
  opacity: 0;
}

.name-trigger:hover .name-popover,
.name-trigger:focus .name-popover,
.name-trigger:focus-visible .name-popover {
  visibility: visible;
  opacity: 1;
}
</style>

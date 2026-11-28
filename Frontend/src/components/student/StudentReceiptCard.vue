<script setup lang="ts">
import { computed, ref } from 'vue'
import { fetchReceiptPdf } from '@/services/requests'
import type { ReceiptFormat, Request as DocumentRequest } from '@/types'

const props = defineProps<{ request: DocumentRequest }>()

const format = ref<ReceiptFormat>('a5')
const downloading = ref(false)
const downloadError = ref('')

const office = computed(() => props.request.pickup_office ?? null)
const receipt = computed(() => props.request.receipt ?? null)
const handover = computed(() =>
  props.request.status === 'collected' ? props.request.pickup ?? null : null
)

function formatDate(value?: string | null) {
  if (!value) return ''
  return new Date(value).toLocaleString('en-GB', {
    dateStyle: 'medium',
    timeStyle: 'short'
  })
}

function saveBlob(blob: Blob, filename: string) {
  if (typeof URL.createObjectURL !== 'function') return
  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')
  link.href = url
  link.download = filename
  document.body.appendChild(link)
  link.click()
  link.remove()
  URL.revokeObjectURL(url)
}

async function download() {
  if (!receipt.value || downloading.value) return
  downloading.value = true
  downloadError.value = ''
  try {
    const blob = await fetchReceiptPdf(props.request.id, format.value)
    saveBlob(blob, `receipt-${receipt.value.code}.pdf`)
  } catch {
    downloadError.value = 'Could not download the receipt. Please try again.'
  } finally {
    downloading.value = false
  }
}
</script>

<template>
  <section class="card" aria-labelledby="request-collection-title">
    <h2 id="request-collection-title" class="mb-4 text-lg font-semibold">
      Collection
    </h2>

    <p v-if="handover" class="mb-4 text-sm" role="status">
      Collected on {{ formatDate(handover.collected_at) }} at
      {{ handover.office_name }}.
    </p>

    <div v-if="office" class="mb-4">
      <p class="text-xs font-semibold uppercase tracking-wide text-muted">
        Collect from
      </p>
      <p class="text-base font-semibold">{{ office.name }}</p>
      <p v-if="office.instructions" class="mt-1 text-sm text-muted">
        {{ office.instructions }}
      </p>
    </div>

    <div v-if="receipt" class="flex flex-wrap items-end gap-3">
      <div>
        <p class="text-xs font-semibold uppercase tracking-wide text-muted">
          Receipt no.
        </p>
        <p class="font-mono text-lg font-semibold tracking-wide">
          {{ receipt.code }}
        </p>
      </div>

      <label class="text-sm" for="receipt-format">Paper size</label>
      <select
        id="receipt-format"
        v-model="format"
        class="input w-auto"
        :disabled="downloading"
      >
        <option value="a5">A5 (default)</option>
        <option value="a4">A4</option>
        <option value="a6">A6</option>
      </select>

      <button
        type="button"
        class="btn-primary"
        :disabled="downloading"
        @click="download"
      >
        {{ downloading ? 'Preparing…' : 'Download receipt' }}
      </button>
    </div>

    <p v-else class="text-sm text-muted">
      This request has no receipt on file. Contact the collection office before
      visiting.
    </p>

    <p class="mt-4 text-sm text-muted">
      Bring this receipt and your student ID card to the office above. If someone
      is collecting on your behalf, they need this receipt and a photocopy of
      your student ID card.
    </p>

    <p v-if="downloadError" class="mt-3 text-sm text-danger" role="alert">
      {{ downloadError }}
    </p>
  </section>
</template>

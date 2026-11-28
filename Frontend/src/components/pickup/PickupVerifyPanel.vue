<script setup lang="ts">
import { ref } from 'vue'
import { usePickupLookup } from '@/composables/usePickup'
import BaseModal from '@/components/ui/BaseModal.vue'
import { formatXAF } from '@/components/TierBadge.vue'

const {
  query,
  result,
  loading,
  handoverPending,
  error,
  success,
  verify,
  handOver
} = usePickupLookup()

const confirming = ref(false)

function askHandover() {
  if (!result.value || result.value.state !== 'ready') return
  confirming.value = true
}

async function confirmHandover() {
  await handOver()
  confirming.value = false
}

function formatWhen(value?: string | null) {
  if (!value) return '—'
  return new Date(value).toLocaleString('en-GB', {
    dateStyle: 'medium',
    timeStyle: 'short'
  })
}
</script>

<template>
  <section class="card" aria-labelledby="pickup-verify-title">
    <h2 id="pickup-verify-title" class="text-lg font-semibold">
      Verify a receipt
    </h2>
    <p class="mt-1 text-sm text-muted">
      Type the receipt number the student presented. The prefix, dashes and
      letter case do not matter.
    </p>

    <form class="mt-4 flex flex-wrap items-end gap-3" @submit.prevent="verify">
      <label class="text-sm font-medium" for="receipt-code">Receipt number</label>
      <input
        id="receipt-code"
        v-model="query"
        class="input w-64 font-mono tracking-wide"
        placeholder="CD-2026-4F7QK2"
        autocomplete="off"
        :disabled="loading"
      />
      <button type="submit" class="btn-primary" :disabled="loading || !query">
        {{ loading ? 'Checking…' : 'Look up' }}
      </button>
    </form>

    <p v-if="error" class="feedback-error mt-4" role="alert">{{ error }}</p>
    <p v-if="success" class="feedback-success mt-4" role="status">{{ success }}</p>

    <div v-if="result" class="mt-6 space-y-4">
      <p class="text-sm text-muted">
        Receipt
        <span class="font-mono font-semibold text-heading">{{
          result.receipt.code
        }}</span>
        · issued {{ formatWhen(result.receipt.issued_at) }}
      </p>

      <div class="rounded-xl border border-subtle p-4">
        <p class="text-xs font-semibold uppercase tracking-wide text-muted">
          Student
        </p>
        <p class="text-base font-semibold">{{ result.student.name }}</p>
        <p class="text-sm text-muted">
          {{ result.student.matricule }} · {{ result.student.programme }} ·
          Level {{ result.student.level }}
        </p>
        <p class="text-sm text-muted">
          {{ result.student.faculty }} — {{ result.student.department }}
        </p>
      </div>

      <div class="grid gap-4 sm:grid-cols-2">
        <div class="rounded-xl border border-subtle p-4">
          <p class="text-xs font-semibold uppercase tracking-wide text-muted">
            Document
          </p>
          <p class="text-base font-semibold">{{ result.document.type }}</p>
          <p class="text-sm text-muted">
            {{ result.document.tier }} · ready
            {{ formatWhen(result.document.ready_at) }}
          </p>
        </div>
        <div class="rounded-xl border border-subtle p-4">
          <p class="text-xs font-semibold uppercase tracking-wide text-muted">
            Paid
          </p>
          <p class="text-base font-semibold">
            {{ formatXAF(result.total_paid) }} {{ result.currency }}
          </p>
          <p
            v-for="payment in result.payments"
            :key="payment.reference"
            class="text-sm text-muted"
          >
            {{ payment.reference }} · {{ formatWhen(payment.paid_at) }}
          </p>
        </div>
      </div>

      <p class="text-sm">
        <span class="font-semibold">Collect at:</span> {{ result.office.name }}
      </p>

      <div
        v-if="result.state === 'collected' && result.pickup"
        class="rounded-xl border border-subtle bg-surface-muted p-4"
        role="status"
      >
        Already handed over on
        {{ formatWhen(result.pickup.collected_at) }} by
        {{ result.pickup.handed_over_by }}. No further action is possible.
      </div>

      <div v-else class="flex flex-wrap items-center gap-3">
        <button type="button" class="btn-primary" @click="askHandover">
          Hand over document
        </button>
        <span class="text-sm text-muted">
          Confirm the matricule against the student's ID card first.
        </span>
      </div>
    </div>

    <BaseModal
      :open="confirming"
      title="Hand over this document?"
      size="sm"
      :busy="handoverPending"
      @close="confirming = false"
    >
      <p class="text-sm">
        You are about to record that
        <span class="font-semibold">{{ result?.document.type }}</span> was handed
        over to
        <span class="font-semibold">{{ result?.student.name }}</span>
        ({{ result?.student.matricule }}).
      </p>
      <p class="mt-2 text-sm text-muted">
        This closes the request. It cannot be undone.
      </p>
      <template #footer>
        <button
          type="button"
          class="btn-secondary"
          :disabled="handoverPending"
          @click="confirming = false"
        >
          Cancel
        </button>
        <button
          type="button"
          class="btn-primary"
          :disabled="handoverPending"
          @click="confirmHandover"
        >
          {{ handoverPending ? 'Recording…' : 'Hand over document' }}
        </button>
      </template>
    </BaseModal>
  </section>
</template>

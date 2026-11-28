<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import BaseModal from '@/components/ui/BaseModal.vue'
import { overrideHandover } from '@/services/pickup'
import { parseApiError } from '@/utils/error'
import type { AwaitingPickupRow } from '@/types'

const props = defineProps<{
  open: boolean
  row: AwaitingPickupRow | null
}>()

const emit = defineEmits<{
  close: []
  released: [message: string]
}>()

const confirmation = ref('')
const reason = ref('')
const receivedBy = ref('')
const pending = ref(false)
const error = ref('')

watch(
  () => props.open,
  (open) => {
    if (!open) return
    confirmation.value = ''
    reason.value = ''
    receivedBy.value = ''
    error.value = ''
  }
)

const matriculeMatches = computed(
  () =>
    props.row !== null &&
    confirmation.value.trim().toUpperCase() === props.row.matricule.toUpperCase()
)

const reasonLongEnough = computed(() => reason.value.trim().length >= 10)

const canRelease = computed(
  () => matriculeMatches.value && reasonLongEnough.value && !pending.value
)

async function release() {
  if (!props.row || !canRelease.value) return

  pending.value = true
  error.value = ''

  try {
    await overrideHandover({
      request_id: props.row.request_id,
      reason: reason.value.trim(),
      received_by_note: receivedBy.value.trim() || null
    })
    emit('released', 'Document released without a receipt. The override is on record.')
    emit('close')
  } catch (cause) {
    error.value = parseApiError(
      cause,
      'The document could not be released. Please try again.'
    )
  } finally {
    pending.value = false
  }
}
</script>

<template>
  <BaseModal
    :open="open"
    title="Release without a receipt"
    size="md"
    :busy="pending"
    @close="emit('close')"
  >
    <p class="text-sm">
      This records a handover that bypasses the receipt. It is logged against
      your account with the reason you give, and cannot be undone.
    </p>

    <dl class="mt-4 space-y-1 text-sm">
      <div class="flex gap-2">
        <dt class="font-semibold">Document:</dt>
        <dd>{{ row?.document_type }} ({{ row?.tier }})</dd>
      </div>
      <div class="flex gap-2">
        <dt class="font-semibold">Student:</dt>
        <dd>{{ row?.student_name }}</dd>
      </div>
    </dl>

    <form class="mt-5 space-y-4" @submit.prevent="release">
      <label class="block text-sm font-medium" for="override-matricule">
        Retype the student's matricule to confirm
        <input
          id="override-matricule"
          v-model="confirmation"
          class="input mt-1 font-mono"
          autocomplete="off"
          :placeholder="row?.matricule"
        />
      </label>

      <label class="block text-sm font-medium" for="override-reason">
        Reason for releasing without a receipt
        <textarea
          id="override-reason"
          v-model="reason"
          class="input mt-1"
          rows="3"
          placeholder="Why could the student not present their receipt?"
        />
        <span class="mt-1 block text-xs text-muted">
          At least 10 characters. This is kept in the audit trail.
        </span>
      </label>

      <label class="block text-sm font-medium" for="override-received-by">
        Received by (optional)
        <input
          id="override-received-by"
          v-model="receivedBy"
          class="input mt-1"
          placeholder="Name of the person who collected it"
        />
      </label>

      <p v-if="error" class="feedback-error" role="alert">{{ error }}</p>
    </form>

    <template #footer>
      <button
        type="button"
        class="btn-secondary"
        :disabled="pending"
        @click="emit('close')"
      >
        Cancel
      </button>
      <button
        type="button"
        class="btn-danger"
        :disabled="!canRelease"
        @click="release"
      >
        {{ pending ? 'Recording…' : 'Release document' }}
      </button>
    </template>
  </BaseModal>
</template>

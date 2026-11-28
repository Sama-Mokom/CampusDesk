<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import BaseModal from '@/components/ui/BaseModal.vue'
import { overrideHandover, repointPickupOffice } from '@/services/pickup'
import { fetchDepartments } from '@/services/reference'
import { parseApiError } from '@/utils/error'
import type { AdminRequest } from '@/services/admin'
import type { Department } from '@/types'

const props = defineProps<{ request: AdminRequest }>()
const emit = defineEmits<{ refresh: [] }>()

const departments = ref<Department[]>([])
const mode = ref<'repoint' | 'release' | null>(null)
const officeId = ref<number | null>(null)
const reason = ref('')
const pending = ref(false)
const error = ref('')
const message = ref('')

const isCollected = computed(() => props.request.status === 'collected')
const isReady = computed(() => props.request.status === 'ready')

async function loadDepartments() {
  if (departments.value.length) return
  try {
    departments.value = await fetchDepartments()
  } catch {
    // The select simply stays empty; submitting shows its own error.
  }
}

function open(next: 'repoint' | 'release') {
  mode.value = next
  officeId.value = props.request.pickup_office?.id ?? null
  reason.value = ''
  error.value = ''
  message.value = ''
  void loadDepartments()
}

function close() {
  if (pending.value) return
  mode.value = null
}

function formatWhen(value?: string | null) {
  if (!value) return '—'
  return new Date(value).toLocaleString('en-GB', {
    dateStyle: 'medium',
    timeStyle: 'short'
  })
}

async function submit() {
  if (pending.value) return

  const text = reason.value.trim()
  if (!text || text.length < 10) {
    error.value = 'Give a reason of at least 10 characters.'
    return
  }

  if (mode.value === 'repoint' && !officeId.value) {
    error.value = 'Choose the office the document now sits at.'
    return
  }

  pending.value = true
  error.value = ''

  try {
    if (mode.value === 'repoint') {
      await repointPickupOffice(props.request.id, {
        pickup_department_id: officeId.value as number,
        reason: text
      })
      message.value = 'Collection office updated.'
    } else {
      await overrideHandover({ request_id: props.request.id, reason: text })
      message.value = 'Document released without a receipt. The override is on record.'
    }
    mode.value = null
    emit('refresh')
  } catch (cause) {
    error.value = parseApiError(cause, 'The action failed. Please try again.')
  } finally {
    pending.value = false
  }
}

watch(
  () => props.request.id,
  () => {
    mode.value = null
    message.value = ''
    error.value = ''
  }
)

onMounted(loadDepartments)
</script>

<template>
  <section
    class="mt-6 rounded-xl border border-subtle p-4"
    aria-label="Document handover"
  >
    <h3 class="text-sm font-semibold uppercase tracking-wide text-muted">
      Collection
    </h3>

    <p class="mt-2 text-sm">
      <span class="font-semibold">Office:</span>
      {{ request.pickup_office?.name || 'not configured' }}
    </p>
    <p v-if="request.receipt" class="text-sm">
      <span class="font-semibold">Receipt:</span>
      <span class="font-mono">{{ request.receipt.code }}</span>
    </p>

    <p v-if="isCollected && request.pickup" class="mt-2 text-sm" role="status">
      Handed over {{ formatWhen(request.pickup.collected_at) }} by
      {{ request.pickup.handed_over_by }}<span v-if="request.pickup.is_override">
        (without a receipt)</span
      >.
    </p>

    <div v-if="isReady" class="mt-3 flex flex-wrap gap-2">
      <button type="button" class="btn-secondary text-xs" @click="open('repoint')">
        Move collection office
      </button>
      <button type="button" class="btn-danger text-xs" @click="open('release')">
        Release without receipt
      </button>
    </div>

    <p v-if="message" class="feedback-success mt-3" role="status">{{ message }}</p>

    <BaseModal
      :open="mode !== null"
      :title="mode === 'repoint' ? 'Move the collection office' : 'Release without a receipt'"
      size="md"
      :busy="pending"
      @close="close"
    >
      <div class="space-y-4">
        <p v-if="mode === 'release'" class="text-sm">
          This records a handover without the student's receipt. It is logged
          against your account with the reason you give.
        </p>

        <label
          v-if="mode === 'repoint'"
          class="block text-sm font-medium"
          for="repoint-office"
        >
          Collect from
          <select id="repoint-office" v-model="officeId" class="input mt-1">
            <option :value="null">Select an office…</option>
            <option
              v-for="department in departments"
              :key="department.id"
              :value="department.id"
            >
              {{ department.name }}
            </option>
          </select>
        </label>

        <label class="block text-sm font-medium" for="pickup-reason">
          Reason
          <textarea
            id="pickup-reason"
            v-model="reason"
            class="input mt-1"
            rows="3"
            placeholder="Why is this action needed?"
          />
          <span class="mt-1 block text-xs text-muted">At least 10 characters.</span>
        </label>

        <p v-if="error" class="feedback-error" role="alert">{{ error }}</p>
      </div>

      <template #footer>
        <button type="button" class="btn-secondary" :disabled="pending" @click="close">
          Cancel
        </button>
        <button type="button" class="btn-primary" :disabled="pending" @click="submit">
          {{
            pending
              ? 'Saving…'
              : mode === 'repoint'
                ? 'Move office'
                : 'Release document'
          }}
        </button>
      </template>
    </BaseModal>
  </section>
</template>

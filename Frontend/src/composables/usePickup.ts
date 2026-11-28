import { ref } from 'vue'
import { handOverReceipt, lookupReceipt } from '@/services/pickup'
import { parseApiError } from '@/utils/error'
import type { PickupLookup } from '@/types'

/**
 * The counter's verification panel state: type a code, see who it belongs to,
 * release the document.
 */
export function usePickupLookup() {
  const query = ref('')
  const result = ref<PickupLookup | null>(null)
  const loading = ref(false)
  const handoverPending = ref(false)
  const error = ref('')
  const success = ref('')

  async function verify() {
    const code = query.value.trim()
    if (!code || loading.value) return

    loading.value = true
    error.value = ''
    success.value = ''

    try {
      result.value = await lookupReceipt(code)
    } catch (cause) {
      result.value = null
      error.value = parseApiError(cause, 'No receipt found for your office.')
    } finally {
      loading.value = false
    }
  }

  async function handOver() {
    if (!result.value || handoverPending.value) return

    handoverPending.value = true
    error.value = ''
    success.value = ''

    try {
      await handOverReceipt({ receipt_code: result.value.receipt.code })
      success.value = 'Document handed over and recorded.'
      result.value = { ...result.value, state: 'collected' }
      query.value = ''
    } catch (cause) {
      error.value = parseApiError(
        cause,
        'The document could not be released. Please try again.'
      )
    } finally {
      handoverPending.value = false
    }
  }

  return {
    query,
    result,
    loading,
    handoverPending,
    error,
    success,
    verify,
    handOver
  }
}

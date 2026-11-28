import api from './api'
import type { AwaitingPickupRow, HandoverResult, PickupLookup } from '@/types'

/**
 * GET /pickup/receipts/{code}
 * Resolve a receipt code to the student and document it authorises.
 */
export async function lookupReceipt(code: string): Promise<PickupLookup> {
  const response = await api.get(
    `/pickup/receipts/${encodeURIComponent(code.trim())}`
  )
  return response.data.data
}

/**
 * POST /pickup/handovers
 * Record the handover. This is the only way a request reaches `collected`.
 */
export async function handOverReceipt(payload: {
  receipt_code: string
  received_by_note?: string | null
}): Promise<HandoverResult> {
  const response = await api.post('/pickup/handovers', payload)
  return response.data
}

/**
 * GET /pickup/awaiting
 * Read-only list of what this office is holding.
 */
export async function fetchAwaitingPickups(): Promise<AwaitingPickupRow[]> {
  const response = await api.get('/pickup/awaiting')
  return response.data.data
}

/**
 * POST /pickup/handovers/override
 * Administrator-only release without a presented receipt.
 */
export async function overrideHandover(payload: {
  request_id: number
  reason: string
  received_by_note?: string | null
}): Promise<HandoverResult> {
  const response = await api.post('/pickup/handovers/override', payload)
  return response.data
}

/**
 * PATCH /admin/requests/{id}/pickup-office
 * Super Admin only: move one request to a different collection office.
 */
export async function repointPickupOffice(
  requestId: number,
  payload: { pickup_department_id: number; reason: string }
): Promise<unknown> {
  const response = await api.patch(
    `/admin/requests/${requestId}/pickup-office`,
    payload
  )
  return response.data
}

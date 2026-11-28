import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import StudentReceiptCard from '../student/StudentReceiptCard.vue'
import type { Request as DocumentRequest } from '@/types'

vi.mock('@/services/requests', () => ({
  fetchReceiptPdf: vi.fn()
}))

import { fetchReceiptPdf } from '@/services/requests'

function makeRequest(overrides: Partial<DocumentRequest> = {}): DocumentRequest {
  return {
    id: 42,
    request_type: 'Transcript Request',
    description: 'Needed for an application',
    status: 'ready',
    is_reopened: false,
    created_at: '2026-11-01T09:00:00Z',
    attachments: [],
    stages: [],
    status_history: [],
    pickup_office: {
      id: 4,
      name: 'Faculty of Engineering — Records Office',
      instructions: 'Second floor, Block C. Mon–Fri, 8:00–15:00.'
    },
    receipt: {
      code: 'CD-2026-4F7QK2',
      issued_at: '2026-11-27T13:05:00Z',
      download_url: '/api/requests/42/receipt.pdf'
    },
    ...overrides
  }
}

describe('StudentReceiptCard', () => {
  beforeEach(() => {
    vi.mocked(fetchReceiptPdf).mockReset()
  })

  it('shows the pickup office, its instructions and the receipt number', () => {
    const wrapper = mount(StudentReceiptCard, {
      props: { request: makeRequest() }
    })

    expect(wrapper.text()).toContain('Faculty of Engineering — Records Office')
    expect(wrapper.text()).toContain('Second floor, Block C.')
    expect(wrapper.text()).toContain('CD-2026-4F7QK2')
    expect(wrapper.text()).toContain('student ID card')
  })

  it('downloads the receipt in the selected paper size', async () => {
    vi.mocked(fetchReceiptPdf).mockResolvedValue(new Blob(['%PDF']))

    const wrapper = mount(StudentReceiptCard, {
      props: { request: makeRequest() }
    })

    await wrapper.find('button').trigger('click')
    await flushPromises()

    expect(fetchReceiptPdf).toHaveBeenCalledWith(42, 'a5')

    await wrapper.find('select').setValue('a4')
    await wrapper.find('button').trigger('click')
    await flushPromises()

    expect(fetchReceiptPdf).toHaveBeenLastCalledWith(42, 'a4')
  })

  it('reports a failed download without losing the receipt details', async () => {
    vi.mocked(fetchReceiptPdf).mockRejectedValue(new Error('network'))

    const wrapper = mount(StudentReceiptCard, {
      props: { request: makeRequest() }
    })

    await wrapper.find('button').trigger('click')
    await flushPromises()

    expect(wrapper.find('[role="alert"]').text()).toContain(
      'Could not download the receipt'
    )
    expect(wrapper.text()).toContain('CD-2026-4F7QK2')
  })

  it('shows when and where a collected document was handed over', () => {
    const wrapper = mount(StudentReceiptCard, {
      props: {
        request: makeRequest({
          status: 'collected',
          pickup: {
            collected_at: '2026-11-27T14:32:00Z',
            office_name: 'Faculty of Engineering — Records Office',
            received_by_note: null
          }
        })
      }
    })

    expect(wrapper.text()).toContain('Collected on')
    expect(wrapper.text()).toContain('Receipt no.')
    // The receipt stays downloadable after collection.
    expect(wrapper.find('button').exists()).toBe(true)
  })

  it('never offers to mark the request as collected', () => {
    const wrapper = mount(StudentReceiptCard, {
      props: { request: makeRequest() }
    })

    expect(wrapper.text().toLowerCase()).not.toContain('mark as collected')
  })

  it('tells the student the receipt is not available yet when none exists', () => {
    const wrapper = mount(StudentReceiptCard, {
      props: { request: makeRequest({ receipt: null }) }
    })

    expect(wrapper.text()).toContain('Your receipt will appear here')
    expect(wrapper.find('button').exists()).toBe(false)
  })
})

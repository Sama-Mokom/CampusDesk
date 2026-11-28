import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import AdminPickupActions from '../admin/AdminPickupActions.vue'
import type { AdminRequest } from '@/services/admin'

vi.mock('@/services/pickup', () => ({
  repointPickupOffice: vi.fn(),
  overrideHandover: vi.fn()
}))
vi.mock('@/services/reference', () => ({
  fetchDepartments: vi.fn()
}))

import { overrideHandover, repointPickupOffice } from '@/services/pickup'
import { fetchDepartments } from '@/services/reference'

function makeRequest(overrides: Partial<AdminRequest> = {}): AdminRequest {
  return {
    id: 12,
    status: 'ready',
    description: 'Needed for an application',
    is_reopened: false,
    created_at: '2026-11-01T09:00:00Z',
    request_type: { id: 1, name: 'Transcript Request' },
    student: { id: 9, name: 'Nkeng Sama Mokom' },
    pickup_office: { id: 4, name: 'Transcripts & Records' },
    receipt: { code: 'CD-2026-4F7QK2', issued_at: '2026-11-27T13:05:00Z' },
    pickup: null,
    ...overrides
  }
}

function mountPanel(request: AdminRequest) {
  return mount(AdminPickupActions, {
    props: { request },
    global: { stubs: { teleport: true } }
  })
}

describe('AdminPickupActions', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.mocked(fetchDepartments).mockResolvedValue([
      { id: 4, faculty_id: 1, name: 'Transcripts & Records', code: 'TRD', created_at: '' },
      { id: 6, faculty_id: 1, name: 'Science Records', code: 'SR', created_at: '' }
    ])
  })

  it('shows the office and receipt number for a ready request', async () => {
    const wrapper = mountPanel(makeRequest())
    await flushPromises()

    expect(wrapper.text()).toContain('Transcripts & Records')
    expect(wrapper.text()).toContain('CD-2026-4F7QK2')
    expect(wrapper.text()).toContain('Move collection office')
    expect(wrapper.text()).toContain('Release without receipt')
  })

  it('hides both actions once the document is collected', async () => {
    const wrapper = mountPanel(
      makeRequest({
        status: 'collected',
        pickup: {
          collected_at: '2026-11-27T14:32:00Z',
          office_name: 'Transcripts & Records',
          handed_over_by: 'Staff Bob',
          received_by_note: null,
          is_override: false
        }
      })
    )
    await flushPromises()

    expect(wrapper.text()).toContain('Handed over')
    expect(wrapper.text()).not.toContain('Move collection office')
    expect(wrapper.text()).not.toContain('Release without receipt')
  })

  it('requires a reason before moving the office', async () => {
    const wrapper = mountPanel(makeRequest())
    await flushPromises()

    await wrapper
      .findAll('button')
      .find((button) => button.text() === 'Move collection office')!
      .trigger('click')
    await flushPromises()

    const move = () =>
      wrapper.findAll('dialog button').find((button) => button.text() === 'Move office')!

    await move().trigger('click')
    await flushPromises()

    expect(repointPickupOffice).not.toHaveBeenCalled()
    expect(wrapper.get('[role="alert"]').text()).toContain('at least 10 characters')

    await wrapper.get('#repoint-office').setValue('6')
    await wrapper.get('#pickup-reason').setValue('The document moved to the records office.')
    await move().trigger('click')
    await flushPromises()

    expect(repointPickupOffice).toHaveBeenCalledWith(12, {
      pickup_department_id: 6,
      reason: 'The document moved to the records office.'
    })
  })

  it('releases the document through the override endpoint', async () => {
    vi.mocked(overrideHandover).mockResolvedValue({
      message: 'Document handed over without a receipt.',
      pickup: {
        request_id: 12,
        collected_at: '2026-11-27T15:00:00Z',
        office_name: 'Transcripts & Records',
        handed_over_by: 'Staff Bob',
        received_by_note: null,
        is_override: true
      }
    })

    const wrapper = mountPanel(makeRequest())
    await flushPromises()

    await wrapper
      .findAll('button')
      .find((button) => button.text() === 'Release without receipt')!
      .trigger('click')
    await flushPromises()

    await wrapper
      .get('#pickup-reason')
      .setValue('Support case: the student lost the receipt.')
    await wrapper
      .findAll('dialog button')
      .find((button) => button.text() === 'Release document')!
      .trigger('click')
    await flushPromises()

    expect(overrideHandover).toHaveBeenCalledWith({
      request_id: 12,
      reason: 'Support case: the student lost the receipt.'
    })
    expect(wrapper.emitted('refresh')).toHaveLength(1)
  })
})

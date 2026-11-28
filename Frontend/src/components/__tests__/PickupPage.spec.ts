import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import PickupPage from '@/views/PickupPage.vue'
import { useAuth } from '@/composables/useAuth'
import type { PickupLookup, User } from '@/types'

vi.mock('@/services/pickup', () => ({
  lookupReceipt: vi.fn(),
  handOverReceipt: vi.fn(),
  fetchAwaitingPickups: vi.fn(),
  overrideHandover: vi.fn()
}))

import {
  fetchAwaitingPickups,
  handOverReceipt,
  lookupReceipt,
  overrideHandover
} from '@/services/pickup'

const lookup: PickupLookup = {
  state: 'ready',
  receipt: { code: 'CD-2026-4F7QK2', issued_at: '2026-11-27T13:05:00Z' },
  student: {
    name: 'Nkeng Sama Mokom',
    matricule: 'FE24A001',
    level: '400',
    programme: 'BEng Computer Engineering',
    department: 'Computer Engineering',
    faculty: 'Faculty of Engineering'
  },
  document: {
    request_id: 12,
    type: 'Transcript Request',
    tier: 'Standard',
    submitted_at: '2026-11-01T09:00:00Z',
    ready_at: '2026-11-27T12:00:00Z'
  },
  payments: [
    {
      type: 'initial',
      reference: 'FAP-99',
      amount: 2000,
      currency: 'XAF',
      paid_at: '2026-11-01T09:30:00Z'
    }
  ],
  total_paid: 2000,
  currency: 'XAF',
  office: {
    id: 4,
    name: 'Transcripts & Records',
    instructions: 'First floor, 8:00–15:00.'
  },
  pickup: null
}

function signIn(adminLevel: 'dept_admin' | null) {
  useAuth().setUser({
    id: 7,
    name: 'Staff Bob',
    email: 'bob@test.ac.cm',
    password: '',
    role: 'staff',
    created_at: '2026-01-01T00:00:00Z',
    staff_profile: {
      staff_id: 'STAFF-001',
      admin_level: adminLevel,
      departments: [{ id: 4, name: 'Transcripts & Records', code: 'TRD' }]
    }
  } as User)
  localStorage.setItem('token', 'test-token')
}

async function mountPage(adminLevel: 'dept_admin' | null = null) {
  signIn(adminLevel)
  const wrapper = mount(PickupPage, { global: { stubs: { teleport: true } } })
  await flushPromises()
  return wrapper
}

describe('PickupPage', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    useAuth().clearAuth()
    vi.mocked(fetchAwaitingPickups).mockResolvedValue([
      {
        request_id: 12,
        document_type: 'Transcript Request',
        tier: 'Standard',
        student_name: 'Nkeng Sama Mokom',
        matricule: 'FE24A001',
        ready_at: '2026-11-27T12:00:00Z',
        age_days: 40,
        aged: true
      }
    ])
  })

  it('looks up a typed receipt code and shows who it belongs to', async () => {
    vi.mocked(lookupReceipt).mockResolvedValue(lookup)
    const wrapper = await mountPage()

    await wrapper.get('#receipt-code').setValue('cd-2026-4f7qk2')
    await wrapper.get('form').trigger('submit')
    await flushPromises()

    expect(lookupReceipt).toHaveBeenCalledWith('cd-2026-4f7qk2')
    expect(wrapper.text()).toContain('Nkeng Sama Mokom')
    expect(wrapper.text()).toContain('FE24A001')
    expect(wrapper.text()).toContain('Transcript Request')
    expect(wrapper.text()).toContain('2,000 XAF')
  })

  it('records the handover only after confirmation', async () => {
    vi.mocked(lookupReceipt).mockResolvedValue(lookup)
    vi.mocked(handOverReceipt).mockResolvedValue({
      message: 'Document handed over.',
      pickup: {
        request_id: 12,
        collected_at: '2026-11-27T14:32:00Z',
        office_name: 'Transcripts & Records',
        handed_over_by: 'Staff Bob',
        received_by_note: null,
        is_override: false
      }
    })

    const wrapper = await mountPage()
    await wrapper.get('#receipt-code').setValue('4F7QK2')
    await wrapper.get('form').trigger('submit')
    await flushPromises()

    const handOverButton = wrapper
      .findAll('button')
      .find((button) => button.text() === 'Hand over document')!
    await handOverButton.trigger('click')
    await flushPromises()

    expect(handOverReceipt).not.toHaveBeenCalled()

    const confirmButton = wrapper
      .findAll('dialog button')
      .find((button) => button.text() === 'Hand over document' || button.text() === 'Recording…')!
    await confirmButton.trigger('click')
    await flushPromises()

    expect(handOverReceipt).toHaveBeenCalledWith({ receipt_code: 'CD-2026-4F7QK2' })
    expect(wrapper.text()).toContain('Document handed over and recorded.')
  })

  it('shows an already collected receipt as non-actionable', async () => {
    vi.mocked(lookupReceipt).mockResolvedValue({
      ...lookup,
      state: 'collected',
      pickup: {
        collected_at: '2026-11-27T14:32:00Z',
        office_name: 'Transcripts & Records',
        handed_over_by: 'Staff Bob',
        received_by_note: null,
        is_override: false
      }
    })

    const wrapper = await mountPage()
    await wrapper.get('#receipt-code').setValue('4F7QK2')
    await wrapper.get('form').trigger('submit')
    await flushPromises()

    expect(wrapper.text()).toContain('Already handed over')
    expect(
      wrapper.findAll('button').some((button) => button.text() === 'Hand over document')
    ).toBe(false)
  })

  it('reports a code that does not belong to this office', async () => {
    vi.mocked(lookupReceipt).mockRejectedValue({
      response: { status: 404, data: { message: 'No receipt found for your office.' } }
    })

    const wrapper = await mountPage()
    await wrapper.get('#receipt-code').setValue('ZZZZZZ')
    await wrapper.get('form').trigger('submit')
    await flushPromises()

    expect(wrapper.get('[role="alert"]').text()).toContain(
      'No receipt found for your office.'
    )
  })

  it('lists awaiting pickups with the age and reveals the name in the DOM', async () => {
    const wrapper = await mountPage()

    expect(wrapper.text()).toContain('Transcript Request')
    expect(wrapper.text()).toContain('FE24A001')
    expect(wrapper.text()).toContain('40 days')
    expect(wrapper.text()).toContain('(aged)')
    expect(wrapper.find('[role="tooltip"]').text()).toBe('Nkeng Sama Mokom')
  })

  it('keeps the receipt code out of the awaiting list even after a lookup', async () => {
    vi.mocked(lookupReceipt).mockResolvedValue(lookup)

    const wrapper = await mountPage()
    await wrapper.get('#receipt-code').setValue('4F7QK2')
    await wrapper.get('form').trigger('submit')
    await flushPromises()

    // The code belongs to the verification panel, never to the drawer list.
    expect(wrapper.text()).toContain('CD-2026-4F7QK2')

    const section = wrapper.get('#pickup-awaiting-title').element.closest('section')
    expect(section?.innerHTML ?? '').not.toContain('CD-2026-4F7QK2')
  })

  it('never offers an override to plain staff', async () => {
    const wrapper = await mountPage(null)

    expect(wrapper.text()).not.toContain('Release without receipt')
  })

  it('requires the matricule and a reason before an admin can override', async () => {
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

    const wrapper = await mountPage('dept_admin')

    await wrapper
      .findAll('button')
      .find((button) => button.text() === 'Release without receipt')!
      .trigger('click')
    await flushPromises()

    const release = () =>
      wrapper
        .findAll('dialog button')
        .find((button) => button.text() === 'Release document')!

    expect(release().attributes('disabled')).toBeDefined()

    await wrapper.get('#override-matricule').setValue('FE24A001')
    await wrapper
      .get('#override-reason')
      .setValue('Student phone was stolen and the receipt was lost.')
    await flushPromises()

    expect(release().attributes('disabled')).toBeUndefined()

    await release().trigger('click')
    await flushPromises()

    expect(overrideHandover).toHaveBeenCalledWith({
      request_id: 12,
      reason: 'Student phone was stolen and the receipt was lost.',
      received_by_note: null
    })
  })
})

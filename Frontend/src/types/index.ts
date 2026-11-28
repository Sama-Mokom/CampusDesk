export type DegreeType = 'BACHELOR' | 'CERTIFICATE' | 'MASTER' | 'PHD'

export type StudentLevel = '100' | '200' | '300' | '400' | '500' | '600'

export type StudentProfileStatus =
  | 'active'
  | 'on_leave'
  | 'graduated'
  | 'suspended'

export type UserRole = 'student' | 'staff'

export type StaffAdminLevel = 'dept_admin' | 'super_admin' | null

export type RequestStatus =
  | 'draft'
  | 'awaiting_payment'
  | 'pending'
  | 'in_review'
  | 'forwarded'
  | 'ready'
  | 'collected'
  | 'rejected'

export type StageStatus = 'pending' | 'in_review' | 'approved' | 'rejected'

export interface Faculty {
  id: number
  name: string
  code: string
  created_at: string
}

export interface Department {
  id: number
  faculty_id: number
  name: string
  code: string
  created_at: string
}

export interface Programme {
  id: number
  faculty_id: number
  department_id: number
  name: string
  code: string
  degree_type: DegreeType
}

export interface DepartmentAssignment {
  id: number
  name: string
  code: string
  is_primary?: boolean
  pivot?: {
    is_primary?: boolean | number
    [key: string]: unknown
  }
}

export interface StudentProfile {
  id: number
  user_id: number
  faculty_id: number
  department_id: number
  programme_id: number
  matricule: string
  level: StudentLevel
  status: StudentProfileStatus
  created_at: string
  updated_at: string
}

export interface StaffProfile {
  staff_id: string
  admin_level: StaffAdminLevel
  departments: DepartmentAssignment[]
}

export interface User {
  id: number
  name: string
  email: string
  password: string
  role: UserRole
  created_at: string
  student_profile?: StudentProfile
  staff_profile?: StaffProfile
}

export interface LoginCredentials {
  email: string
  password: string
}

export interface RegisterCredentials {
  name: string
  email: string
  password: string
  password_confirmation: string
  matricule: string
  faculty_id: number
  department_id: number
  programme_id: number
  level: '100' | '200' | '300' | '400' | '500' | '600'
}

export interface AuthResponse {
  token: string
  user: User
}
export interface UserSummary {
  id: number
  name: string
}

export interface RequestTypeTier {
  id: number
  request_type_id?: number
  code: string
  name: string
  description?: string | null
  fee_amount: number
  currency: string
  turnaround_days: number
  priority: number
  is_active?: boolean
  sort_order?: number
}

export interface RequestTypeEntity {
  id: number
  name: string
  description: string
  default_department_sequence: number[]
  tiers?: RequestTypeTier[]
}

export interface CreateRequestPayload {
  request_type_id: number
  request_type_tier_id?: number
  description: string
  attachments?: File[] // For handling file uploads if needed
}

export interface Attachment {
  id: number
  request_id?: number
  file_path: string
  original_name: string
  mime_type?: string
}

export interface RequestStage {
  id: number
  request_id: number
  department_name: string
  sequence_order: number
  status: StageStatus
  handled_by: string | null
  staff_note: string | null
  updated_at: string | null
  request?: {
    id: number
    description: string
    request_type?: string
    tier_name?: string
    tier_priority?: number
    turnaround_days?: number
    fee_amount?: number
    currency?: string
    paid_at?: string | null
    target_ready_at?: string | null
    created_at: string
    student_name?: string
    student_matricule?: string
    student_level?: StudentLevel
    attachments?: Attachment[]
  }
}

export interface ResolveStagePayload {
  /**
   * The action to perform on this stage.
   */
  status: 'approved' | 'rejected'

  /**
   * A staff comment/note documenting the decision.
   */
  staff_note: string

  /**
   * Optional: If the overall request needs to transition to a new status
   * (e.g. 'rejected' if rejecting, or 'ready' if this is the final stage).
   */
  request_status?: RequestStatus
}

export interface StatusHistoryEntry {
  id: number
  old_status: RequestStatus | null
  new_status: RequestStatus
  changed_by: UserSummary
  note: string | null
  changed_at: string
}

export interface Payment {
  id: number
  request_id: number
  request_type_tier_id?: number
  external_id: string
  provider: string
  provider_transaction_id?: string | null
  payment_type?: 'initial' | 'reopen_upgrade'
  checkout_mode: 'hosted' | 'direct_push'
  payment_method?: 'mtn_momo' | 'orange_money' | null
  payer_phone?: string | null
  amount: number
  currency: string
  status: 'pending' | 'processing' | 'successful' | 'failed' | 'expired' | 'cancelled'
  checkout_url?: string | null
  failure_reason?: string | null
  initiated_at?: string
  completed_at?: string | null
  expires_at?: string | null
  created_at?: string
}

export type ReceiptFormat = 'a5' | 'a4' | 'a6'

/** The office a document is handed over at, frozen on the request at submission. */
export interface PickupOffice {
  id: number
  name: string
  instructions?: string | null
}

/** A request's single pickup receipt, minted when the request becomes ready. */
export interface ReceiptSummary {
  code: string
  issued_at: string
  download_url: string
}

/** The recorded handover, present once a staff member has released the document. */
export interface PickupSummary {
  collected_at: string
  office_name: string
  received_by_note?: string | null
}

/** One row of the collection office's read-only awaiting-pickup list. */
export interface AwaitingPickupRow {
  request_id: number
  document_type: string
  tier: string
  student_name: string
  matricule: string
  ready_at: string
  age_days: number
  aged: boolean
}

/** The full verification payload returned for a receipt code. */
export interface PickupLookup {
  state: 'ready' | 'collected'
  receipt: { code: string; issued_at: string }
  student: {
    name: string
    matricule: string
    level: string
    programme: string
    department: string
    faculty: string
  }
  document: {
    request_id: number
    type: string
    tier: string
    submitted_at: string
    ready_at: string | null
  }
  payments: {
    type: string
    reference: string
    amount: number
    currency: string
    paid_at: string | null
  }[]
  total_paid: number
  currency: string
  office: { id: number; name: string; instructions: string | null }
  pickup: {
    collected_at: string
    office_name: string
    handed_over_by: string
    received_by_note: string | null
    is_override: boolean
  } | null
}

export interface HandoverResult {
  message: string
  pickup: {
    request_id: number
    collected_at: string
    office_name: string
    handed_over_by: string
    received_by_note: string | null
    is_override: boolean
  }
}

export interface Request {
  id: number
  request_type: string
  request_type_id?: number
  request_type_tier_id?: number | null
  pending_upgrade_tier_id?: number | null
  tier_name?: string
  fee_amount?: number
  amount_paid?: number
  amount_due?: number
  currency?: string
  turnaround_days?: number
  tier_priority?: number
  paid_at?: string | null
  target_ready_at?: string | null
  description: string
  status: RequestStatus
  is_reopened: boolean
  created_at: string
  attachments: Attachment[]
  stages: RequestStage[]
  status_history: StatusHistoryEntry[]
  payments?: Payment[]
  latest_payment?: Payment | null
  pending_upgrade_tier?: RequestTypeTier | null
  available_tiers?: RequestTypeTier[]
  pickup_office?: PickupOffice | null
  receipt?: ReceiptSummary | null
  pickup?: PickupSummary | null
}

export interface RequestDetails {
  id: number
  description: string
  request_type: string
  tier_name?: string
  fee_amount?: number
  currency?: string
  turnaround_days?: number
  tier_priority?: number
  created_at: string
  student_name: string
  student_matricule: string
  student_level: string
  attachments?: Attachment[]
}

export interface Notification {
  id: number
  user_id: number
  type: string
  message: string
  read: boolean
  read_at: string | null
  created_at: string
}

/** Row for staff queue: request + one stage context */
export interface StageQueueItem {
  request: Request
  stage: RequestStage
}

export function requestStatusLabel(status: RequestStatus): string {
  const map: Record<RequestStatus, string> = {
    draft: 'Draft',
    awaiting_payment: 'Awaiting payment',
    pending: 'Pending',
    in_review: 'In review',
    forwarded: 'Forwarded',
    ready: 'Ready',
    collected: 'Collected',
    rejected: 'Rejected'
  }
  return map[status] ?? status
}

export function stageStatusLabel(status: StageStatus): string {
  const map: Record<StageStatus, string> = {
    pending: 'Pending',
    in_review: 'In review',
    approved: 'Approved',
    rejected: 'Rejected'
  }
  return map[status] ?? status
}

export type EventStatus = 'pending' | 'processing' | 'delivered' | 'failed' | 'dead_lettered'

export interface DashboardEvent {
  id: string
  source: string
  event_type: string
  status: EventStatus
  attempts: number
  last_error: string | null
  received_at: string | null
  processed_at: string | null
  next_retry_at: string | null
  created_at: string | null
}

export interface DashboardMetrics {
  total: number
  delivered: number
  failed: number
  pending: number
  processing: number
  dead_lettered: number
  success_rate: number
  throughput: number
  recent: DashboardEvent[]
  sources: Array<{ source: string; total: number }>
  dlq_alerts: DashboardEvent[]
}

export interface EventPage {
  data: DashboardEvent[]
  meta: { current_page: number; per_page: number; total: number; last_page: number }
}

export interface DeliveryAttempt {
  id: string
  attempt_number: number
  status: EventStatus
  started_at: string | null
  completed_at: string | null
  duration_ms: number | null
  exception_class: string | null
  error_message: string | null
  response_metadata: Record<string, unknown> | null
}

export interface EventDetail extends Omit<DashboardEvent, 'attempts'> {
  payload: unknown
  original_payload: unknown
  headers: Record<string, unknown>
  attempts: DeliveryAttempt[]
}

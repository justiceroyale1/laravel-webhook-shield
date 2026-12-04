<script setup lang="ts">
import { ref } from 'vue'
import { router } from '@inertiajs/vue3'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { Checkbox } from '@/components/ui/checkbox'
import { AlertDialog, AlertDialogAction, AlertDialogCancel, AlertDialogContent, AlertDialogDescription, AlertDialogFooter, AlertDialogHeader, AlertDialogTitle, AlertDialogTrigger } from '@/components/ui/alert-dialog'
import type { EventPage } from '@/types/dashboard'

const props = defineProps<{ events: EventPage }>()
const source = ref('')
const status = ref('')
const search = ref('')
const selected = ref<string[]>([])
const feedback = ref('')

function toggleSelected(id: string, checked: boolean) {
  selected.value = checked ? [...selected.value, id] : selected.value.filter((item) => item !== id)
}

async function postJson(url: string, body: Record<string, unknown>) {
  const csrf = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content
  const response = await fetch(url, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf ?? '' },
    body: JSON.stringify(body),
  })
  if (!response.ok) throw new Error('Bulk operation failed')
  return response.json()
}

async function bulkReplay() {
  try {
    const result = await postJson('/webhook-shield/events/replay-bulk', { ids: selected.value })
    feedback.value = `${result.replayed} events replayed.`
  } catch (error) {
    feedback.value = error instanceof Error ? error.message : 'Bulk replay failed.'
  }
}

async function purgeDeadLettered() {
  try {
    const csrf = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content
    const response = await fetch('/webhook-shield/events', {
      method: 'DELETE',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf ?? '' },
      body: JSON.stringify({ confirm: 'yes', ids: selected.value }),
    })
    if (!response.ok) throw new Error('Purge failed')
    const result = await response.json()
    feedback.value = `${result.purged} dead-lettered events purged.`
  } catch (error) {
    feedback.value = error instanceof Error ? error.message : 'Purge failed.'
  }
}

function applyFilters() {
  router.get('/webhook-shield/events', { source: source.value || undefined, status: status.value || undefined, search: search.value || undefined }, { preserveState: true, replace: true })
}

const badgeVariant = (value: string) => value === 'delivered' ? 'default' : value === 'dead_lettered' || value === 'failed' ? 'destructive' : 'secondary'
</script>

<template>
  <main class="min-h-screen bg-slate-50 px-6 py-8">
    <div class="mx-auto max-w-6xl">
      <div class="mb-5 flex items-center justify-between">
        <h1 class="text-2xl font-semibold">Events</h1><a href="/webhook-shield"
          class="text-sm text-slate-600">Overview</a>
      </div>
      <Card>
        <CardHeader>
          <CardTitle>Event explorer</CardTitle>
        </CardHeader>
        <CardContent>
          <div class="mb-4 flex flex-wrap gap-3"><Input v-model="search" class="max-w-64" placeholder="Search"
              @keyup.enter="applyFilters" /><Input v-model="source" class="max-w-48" placeholder="Source" /><Select
              v-model="status">
              <SelectTrigger class="w-48">
                <SelectValue placeholder="All statuses" />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="pending">Pending</SelectItem>
                <SelectItem value="processing">Processing</SelectItem>
                <SelectItem value="delivered">Delivered</SelectItem>
                <SelectItem value="failed">Failed</SelectItem>
                <SelectItem value="dead_lettered">Dead lettered</SelectItem>
              </SelectContent>
            </Select><Button @click="applyFilters">Filter</Button><Button variant="outline"
              :disabled="selected.length === 0" @click="bulkReplay">Replay selected</Button>
            <AlertDialog>
              <AlertDialogTrigger as-child><Button variant="destructive" :disabled="selected.length === 0">Purge
                  selected</Button></AlertDialogTrigger>
              <AlertDialogContent>
                <AlertDialogHeader>
                  <AlertDialogTitle>Purge dead-lettered events?</AlertDialogTitle>
                  <AlertDialogDescription>This deletes eligible dead-lettered events. This action cannot be undone.
                  </AlertDialogDescription>
                </AlertDialogHeader>
                <AlertDialogFooter>
                  <AlertDialogCancel>Cancel</AlertDialogCancel>
                  <AlertDialogAction @click="purgeDeadLettered">Purge</AlertDialogAction>
                </AlertDialogFooter>
              </AlertDialogContent>
            </AlertDialog>
          </div>
          <div v-if="feedback" class="mb-3 rounded-md border p-3 text-sm">{{ feedback }}</div>
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead class="w-10"></TableHead>
                <TableHead>Event</TableHead>
                <TableHead>Source</TableHead>
                <TableHead>Status</TableHead>
                <TableHead>Attempts</TableHead>
                <TableHead>Received</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              <TableRow v-for="event in props.events.data" :key="event.id">
                <TableCell>
                  <Checkbox :checked="selected.includes(event.id)"
                    @update:checked="(checked: boolean | 'indeterminate') => toggleSelected(event.id, checked === true)" />
                </TableCell>
                <TableCell><a :href="`/webhook-shield/events/${event.id}`" class="font-medium">{{ event.event_type
                    }}</a></TableCell>
                <TableCell>{{ event.source }}</TableCell>
                <TableCell>
                  <Badge :variant="badgeVariant(event.status)">{{ event.status }}</Badge>
                </TableCell>
                <TableCell>{{ event.attempts }}</TableCell>
                <TableCell>{{ event.received_at ?? '—' }}</TableCell>
              </TableRow>
            </TableBody>
          </Table>
          <div class="mt-4 flex justify-between text-sm text-slate-500"><span>{{ props.events.meta.total }}
              events</span><span>Page {{ props.events.meta.current_page }} of {{ props.events.meta.last_page }}</span>
          </div>
        </CardContent>
      </Card>
    </div>
  </main>
</template>

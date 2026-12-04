<script setup lang="ts">
import { ref } from 'vue'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import type { EventDetail } from '@/types/dashboard'

const props = defineProps<{ event: EventDetail }>()
const replayOpen = ref(false)
const payload = ref(JSON.stringify(props.event.payload, null, 2))
const feedback = ref('')

async function replay() {
  try { JSON.parse(payload.value) } catch { feedback.value = 'Payload must be valid JSON.'; return }
  const csrf = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content
  const response = await fetch(`/webhook-shield/events/${props.event.id}/replay`, {
    method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf ?? '' }, body: JSON.stringify({ payload: payload.value }),
  })
  replayOpen.value = false
  feedback.value = response.ok ? 'Replay queued successfully.' : 'Replay could not be queued.'
}

const pretty = (value: unknown) => JSON.stringify(value, null, 2)
</script>

<template>
  <main class="min-h-screen bg-slate-50 px-6 py-8">
    <div class="mx-auto max-w-6xl">
      <div class="mb-5 flex items-center justify-between">
        <div><a href="/webhook-shield/events" class="text-sm text-slate-500">← Events</a>
          <h1 class="mt-1 text-2xl font-semibold">{{ event.event_type }}</h1>
        </div>
        <Dialog v-model:open="replayOpen">
          <DialogTrigger as-child><Button>Replay</Button></DialogTrigger>
          <DialogContent>
            <DialogHeader>
              <DialogTitle>Replay event</DialogTitle>
              <DialogDescription>Optionally edit the payload. The original payload remains preserved.
              </DialogDescription>
            </DialogHeader><textarea v-model="payload"
              class="min-h-56 w-full rounded-md border p-3 font-mono text-xs"></textarea>
            <DialogFooter><Button variant="outline" @click="replayOpen = false">Cancel</Button><Button
                @click="replay">Queue replay</Button></DialogFooter>
          </DialogContent>
        </Dialog>
      </div>
      <div v-if="feedback" class="mb-4 rounded-md border bg-white px-4 py-3 text-sm">{{ feedback }}</div>
      <div class="grid gap-4 md:grid-cols-[1fr_280px]">
        <div class="space-y-4">
          <Card>
            <CardHeader>
              <CardTitle>Payload</CardTitle>
            </CardHeader>
            <CardContent>
              <pre class="max-h-[420px] overflow-auto text-xs">{{ pretty(event.payload) }}</pre>
            </CardContent>
          </Card>
          <Card>
            <CardHeader>
              <CardTitle>Attempt history</CardTitle>
            </CardHeader>
            <CardContent>
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead>Attempt</TableHead>
                    <TableHead>Status</TableHead>
                    <TableHead>Duration</TableHead>
                    <TableHead>Error</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  <TableRow v-for="attempt in event.attempts" :key="attempt.id">
                    <TableCell>{{ attempt.attempt_number }}</TableCell>
                    <TableCell>
                      <Badge>{{ attempt.status }}</Badge>
                    </TableCell>
                    <TableCell>{{ attempt.duration_ms ?? '—' }} ms</TableCell>
                    <TableCell class="max-w-xs truncate text-red-700">{{ attempt.error_message ?? '—' }}</TableCell>
                  </TableRow>
                </TableBody>
              </Table>
            </CardContent>
          </Card>
        </div>
        <div class="space-y-4">
          <Card>
            <CardHeader>
              <CardTitle>Metadata</CardTitle>
            </CardHeader>
            <CardContent class="space-y-3 text-sm">
              <div>
                <p class="text-slate-500">Status</p>
                <Badge>{{ event.status }}</Badge>
              </div>
              <div>
                <p class="text-slate-500">Source</p>{{ event.source }}
              </div>
              <div>
                <p class="text-slate-500">Attempts</p>{{ event.attempts.length }}
              </div>
              <div>
                <p class="text-slate-500">Received</p>{{ event.received_at ?? '—' }}
              </div>
            </CardContent>
          </Card>
          <Card>
            <CardHeader>
              <CardTitle>Safe headers</CardTitle>
            </CardHeader>
            <CardContent>
              <pre class="max-h-64 overflow-auto text-xs">{{ pretty(event.headers) }}</pre>
            </CardContent>
          </Card>
        </div>
      </div>
    </div>
  </main>
</template>

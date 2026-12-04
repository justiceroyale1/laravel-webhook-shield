<script setup lang="ts">
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Badge } from '@/components/ui/badge'
import type { DashboardMetrics } from '@/types/dashboard'

defineProps<{ metrics: DashboardMetrics }>()

const metricVariant = (status: string) => status === 'delivered' ? 'default' : status === 'dead_lettered' || status === 'failed' ? 'destructive' : 'secondary'
</script>

<template>
  <main class="min-h-screen bg-slate-50 px-6 py-8">
    <div class="mx-auto max-w-6xl">
      <header class="mb-6 flex items-center justify-between">
        <div>
          <p class="text-sm text-slate-500">Laravel Webhook Shield</p>
          <h1 class="text-2xl font-semibold">Overview</h1>
        </div>
        <a href="/webhook-shield/events" class="text-sm font-medium">Event explorer</a>
      </header>

      <div class="grid grid-cols-2 gap-4 md:grid-cols-4">
        <Card
          v-for="item in [['Total', metrics.total], ['Delivered', metrics.delivered], ['Failed', metrics.failed], ['Pending', metrics.pending], ['Processing', metrics.processing], ['Dead lettered', metrics.dead_lettered], ['Success rate', `${metrics.success_rate}%`], ['Throughput/hour', metrics.throughput]]"
          :key="item[0]">
          <CardHeader>
            <CardTitle class="text-sm font-medium text-slate-500">{{ item[0] }}</CardTitle>
          </CardHeader>
          <CardContent>
            <p class="text-2xl font-semibold">{{ item[1] }}</p>
          </CardContent>
        </Card>
      </div>

      <div class="mt-6 grid gap-4 md:grid-cols-2">
        <Card>
          <CardHeader>
            <CardTitle>Recent activity</CardTitle>
          </CardHeader>
          <CardContent class="space-y-2"><a v-for="event in metrics.recent" :key="event.id"
              :href="`/webhook-shield/events/${event.id}`"
              class="flex items-center justify-between rounded-md border p-3">
              <div>
                <p class="font-medium">{{ event.event_type }}</p>
                <p class="text-xs text-slate-500">{{ event.source }}</p>
              </div>
              <Badge :variant="metricVariant(event.status)">{{ event.status }}</Badge>
            </a></CardContent>
        </Card>
        <Card>
          <CardHeader>
            <CardTitle>Source distribution</CardTitle>
          </CardHeader>
          <CardContent class="space-y-2">
            <div v-for="source in metrics.sources" :key="source.source"
              class="flex justify-between rounded-md border p-3"><span>{{ source.source }}</span>
              <Badge variant="secondary">{{ source.total }}</Badge>
            </div>
          </CardContent>
        </Card>
      </div>
    </div>
  </main>
</template>

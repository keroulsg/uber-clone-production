import { useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { get, post } from '@/api/ops'
import { PageHeader } from '@/components/common/PageHeader'
import { LoadingScreen } from '@/components/common/LoadingScreen'
import { ErrorState } from '@/components/common/ErrorState'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Badge } from '@/components/ui/badge'
import { Input } from '@/components/ui/input'

const pretty = (v?: string | null) => (v ?? '-').replace(/_/g, ' ').replace(/^\w/, (c) => c.toUpperCase())
const when = (v?: string | null) => (v ? new Date(v).toLocaleString() : '-')

function Switch({ label, hint, on, busy, onToggle }: { label: string; hint: string; on: boolean; busy: boolean; onToggle: () => void }) {
  return (
    <div className="flex items-start justify-between gap-3 rounded-lg border p-3">
      <div>
        <div className="font-medium">{label}</div>
        <div className="text-xs text-muted-foreground">{hint}</div>
      </div>
      <Button size="sm" variant={on ? 'default' : 'outline'} onClick={onToggle} disabled={busy}>
        {on ? 'On' : 'Off'}
      </Button>
    </div>
  )
}

export default function AdminSafetyPage() {
  const qc = useQueryClient()
  const [reason, setReason] = useState<Record<string, string>>({})

  const selfies = useQuery({ queryKey: ['admin', 'selfie-checks'], queryFn: () => get('/admin/selfie-checks') })
  const calls = useQuery({ queryKey: ['admin', 'call-sessions'], queryFn: () => get('/admin/call-sessions') })
  const switches = useQuery({ queryKey: ['admin', 'switches'], queryFn: () => get('/admin/switches') })
  const alerts = useQuery({ queryKey: ['admin', 'safety-alerts'], queryFn: () => get('/admin/safety-alerts') })

  const refresh = () => qc.invalidateQueries({ queryKey: ['admin'] })
  const fail = (e: any) => toast.error(e?.response?.data?.message ?? 'Something went wrong')

  const review = useMutation({
    mutationFn: (v: { id: string; approved: boolean }) =>
      post(`/admin/drivers/${v.id}/selfie/review`, { approved: v.approved, reason: reason[v.id] || null }),
    onSuccess: (_d: any, v: any) => {
      toast.success(v.approved ? 'Selfie approved' : 'Selfie rejected, the captain is asked for a new one')
      refresh()
    },
    onError: fail,
  })

  const flip = useMutation({
    mutationFn: (v: Record<string, boolean>) => post('/admin/switches', v),
    onSuccess: () => {
      toast.success('Saved')
      refresh()
    },
    onError: fail,
  })

  if (selfies.isLoading || calls.isLoading || switches.isLoading || alerts.isLoading) return <LoadingScreen />
  if (selfies.isError || calls.isError || switches.isError || alerts.isError) {
    return <ErrorState onRetry={() => { selfies.refetch(); calls.refetch(); switches.refetch(); alerts.refetch() }} />
  }

  const s = selfies.data?.data ?? {}
  const c = calls.data?.data ?? {}
  const pending = s.pending ?? []
  const recent = s.recent ?? []
  const sessions = c.sessions ?? []
  const sw = switches.data?.data ?? {}
  const al = alerts.data?.data ?? {}
  const alertRows = al.alerts ?? []
  const selfieOn = !!sw.selfie_check_required
  const callsOn = !!sw.in_app_calls_enabled
  const childOn = !!sw.child_rides_enabled

  return (
    <div className="space-y-4">
      <PageHeader
        title="Calls and captain checks"
        description="The switches, the selfie queue, and the call log. All three switches ship off: nothing changes for riders or captains until you turn one on."
      />

      <div className="grid gap-3 md:grid-cols-3">
        <Switch
          label="Selfie check before going online"
          hint="A captain sends a selfie and waits for your approval before taking trips. Off means any approved captain can go online as before."
          on={selfieOn}
          busy={flip.isPending}
          onToggle={() => flip.mutate({ selfie_check_required: !selfieOn })}
        />
        <Switch
          label="In-app voice call"
          hint="Rider and captain call each other inside the app over the internet. No phone numbers are shown and no telephony bill. Off means the call button is unavailable."
          on={callsOn}
          busy={flip.isPending}
          onToggle={() => flip.mutate({ in_app_calls_enabled: !callsOn })}
        />
        <Switch
          label="Rides for a child travelling alone"
          hint="Separate from women's mode. Off means the apps hide the option and the server refuses the booking. On means a guardian can book, and the ride is always given to a female captain: there is no fallback to a male captain."
          on={childOn}
          busy={flip.isPending}
          onToggle={() => flip.mutate({ child_rides_enabled: !childOn })}
        />
      </div>

      <Card>
        <CardHeader><CardTitle>Stopped on a ride and did not answer ({al.count ?? 0})</CardTitle></CardHeader>
        <CardContent className="overflow-x-auto">
          <p className="mb-3 text-sm text-muted-foreground">
            A captain who has not moved for 10 minutes on an active ride is asked if he is still with the rider. Any real movement resets that. No answer within 2 minutes and the ride lands here, and the rider (or the guardian on a child ride) is told.
          </p>
          <table className="w-full min-w-[640px] text-sm [&_td]:whitespace-nowrap [&_th]:whitespace-nowrap [&_td]:pr-4 [&_th]:pr-4">
            <thead>
              <tr className="text-left text-muted-foreground">
                <th className="py-1">Ride</th><th>Captain</th><th>Rider</th><th>Child ride</th><th>Standing</th><th>Alerted</th><th>Answered</th>
              </tr>
            </thead>
            <tbody>
              {alertRows.map((row: any) => (
                <tr key={row.ride_id} className="border-t">
                  <td className="py-1">#{row.ride_id}</td>
                  <td>{row.captain ?? '-'}<div className="text-xs text-muted-foreground">{row.captain_phone ?? ''}</div></td>
                  <td>{row.rider ?? '-'}<div className="text-xs text-muted-foreground">{row.rider_phone ?? ''}</div></td>
                  <td>{row.child_ride ? <Badge variant="secondary">Child</Badge> : '-'}</td>
                  <td>{row.minutes_stationary ?? '-'} min</td>
                  <td className="whitespace-nowrap">{when(row.alerted_at)}</td>
                  <td className="whitespace-nowrap">{row.answered_at ? when(row.answered_at) : <Badge variant="outline">No answer</Badge>}</td>
                </tr>
              ))}
              {!alertRows.length && (
                <tr><td colSpan={7} className="py-3 text-muted-foreground">Nothing here. A captain standing still is asked before anything reaches this list.</td></tr>
              )}
            </tbody>
          </table>
        </CardContent>
      </Card>

      <Card>
        <CardHeader><CardTitle>Selfies waiting for review ({pending.length})</CardTitle></CardHeader>
        <CardContent className="space-y-3">
          {!pending.length && <p className="text-sm text-muted-foreground">Nothing waiting. New selfies appear here the moment a captain sends one.</p>}
          {pending.map((row: any) => (
            <div key={row.driver_id} className="flex flex-col gap-3 rounded-lg border p-3 md:flex-row md:items-start">
              {row.photo_url ? (
                <a href={row.photo_url} target="_blank" rel="noreferrer" className="shrink-0">
                  <img src={row.photo_url} alt={`Selfie from ${row.name ?? 'captain'}`} className="h-24 w-24 rounded-md border object-cover" />
                </a>
              ) : (
                <div className="flex h-24 w-24 items-center justify-center rounded-md border text-xs text-muted-foreground">no photo</div>
              )}
              <div className="flex-1 space-y-1">
                <div className="font-medium">{row.name ?? row.driver_id}</div>
                <div className="text-sm text-muted-foreground">{row.phone ?? '-'}</div>
                <div className="text-xs text-muted-foreground">Sent {when(row.submitted_at)}</div>
              </div>
              <div className="flex flex-col gap-2 md:w-72">
                <Input
                  placeholder="Reason if you reject (the captain sees this)"
                  value={reason[row.driver_id] ?? ''}
                  onChange={(e) => setReason({ ...reason, [row.driver_id]: e.target.value })}
                />
                <div className="flex gap-2">
                  <Button size="sm" onClick={() => review.mutate({ id: row.driver_id, approved: true })} disabled={review.isPending}>
                    Approve
                  </Button>
                  <Button size="sm" variant="outline" onClick={() => review.mutate({ id: row.driver_id, approved: false })} disabled={review.isPending}>
                    Reject
                  </Button>
                </div>
              </div>
            </div>
          ))}
        </CardContent>
      </Card>

      <Card>
        <CardHeader><CardTitle>Recently reviewed ({recent.length})</CardTitle></CardHeader>
        <CardContent className="overflow-x-auto">
          <table className="w-full min-w-[640px] text-sm [&_td]:whitespace-nowrap [&_th]:whitespace-nowrap [&_td]:pr-4 [&_th]:pr-4">
            <thead>
              <tr className="text-left text-muted-foreground">
                <th className="py-1">Captain</th><th>Phone</th><th>Result</th><th>Reason</th><th>Reviewed</th><th>Valid until</th>
              </tr>
            </thead>
            <tbody>
              {recent.map((row: any) => (
                <tr key={row.driver_id} className="border-t">
                  <td className="py-1">{row.name ?? row.driver_id}</td>
                  <td>{row.phone ?? '-'}</td>
                  <td>
                    <Badge variant={row.status === 'approved' ? 'secondary' : 'outline'}>{pretty(row.status)}</Badge>
                  </td>
                  <td>{row.rejection_reason ?? '-'}</td>
                  <td className="whitespace-nowrap">{when(row.reviewed_at)}</td>
                  <td className="whitespace-nowrap">{when(row.expires_at)}</td>
                </tr>
              ))}
              {!recent.length && (
                <tr><td colSpan={6} className="py-3 text-muted-foreground">No selfie reviewed yet.</td></tr>
              )}
            </tbody>
          </table>
        </CardContent>
      </Card>

      <Card>
        <CardHeader><CardTitle>Calls ({c.today ?? 0} today, {c.total ?? 0} total)</CardTitle></CardHeader>
        <CardContent className="overflow-x-auto">
          <p className="mb-3 text-sm text-muted-foreground">
            Every call is logged here with the ride, who started it and how long it stayed open. Audio goes straight between the two phones, never through our server, and the log holds no phone numbers.
          </p>
          <table className="w-full min-w-[640px] text-sm [&_td]:whitespace-nowrap [&_th]:whitespace-nowrap [&_td]:pr-4 [&_th]:pr-4">
            <thead>
              <tr className="text-left text-muted-foreground">
                <th className="py-1">Ride</th><th>Started by</th><th>Status</th><th>Opened</th><th>Expires</th>
              </tr>
            </thead>
            <tbody>
              {sessions.map((row: any) => (
                <tr key={row.id} className="border-t">
                  <td className="py-1">#{row.ride_id}</td>
                  <td>{pretty(row.caller_role)}</td>
                  <td><Badge variant="outline">{pretty(row.status)}</Badge></td>
                  <td className="whitespace-nowrap">{when(row.started_at)}</td>
                  <td className="whitespace-nowrap">{when(row.expires_at)}</td>
                </tr>
              ))}
              {!sessions.length && (
                <tr><td colSpan={5} className="py-3 text-muted-foreground">No call yet.</td></tr>
              )}
            </tbody>
          </table>
        </CardContent>
      </Card>
    </div>
  )
}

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

function Tile({ label, value, hint }: { label: string; value: any; hint?: string }) {
  return (
    <div className="rounded-lg border p-3">
      <div className="text-xs text-muted-foreground">{label}</div>
      <div className="text-2xl font-semibold">{value ?? 0}</div>
      {hint && <div className="text-xs text-muted-foreground">{hint}</div>}
    </div>
  )
}

const rows = (res: any) => res?.data?.data ?? []
const pretty = (v?: string | null) => (v ?? '-').replace(/_/g, ' ').replace(/^\w/, (c) => c.toUpperCase())

export default function AdminWomenModePage() {
  const qc = useQueryClient()
  const [q, setQ] = useState('')
  const [seat, setSeat] = useState<Record<string, string>>({})

  const stats = useQuery({ queryKey: ['admin', 'women-mode-stats'], queryFn: () => get('/admin/women-mode/stats') })
  const childRides = useQuery({ queryKey: ['admin', 'child-rides'], queryFn: () => get('/admin/child-rides') })
  const approved = useQuery({
    queryKey: ['admin', 'women-captains'],
    queryFn: () => get('/admin/drivers', { women_mode: 'approved', per_page: 50 }),
  })
  const search = useQuery({
    queryKey: ['admin', 'women-search', q],
    queryFn: () => get('/admin/drivers', { q, per_page: 10 }),
    enabled: q.trim().length > 1,
  })

  const refresh = () => qc.invalidateQueries({ queryKey: ['admin'] })
  const fail = (e: any) => toast.error(e?.response?.data?.message ?? 'Something went wrong')
  const setMode = useMutation({
    mutationFn: (v: { id: string; approved: boolean; hasChildSeat?: boolean; seatType?: string | null }) =>
      post(`/admin/drivers/${v.id}/women-mode`, {
        approved: v.approved,
        has_child_seat: v.hasChildSeat ?? false,
        child_seat_type: v.seatType ?? null,
      }),
    onSuccess: (_d: any, v: any) => {
      toast.success(v.approved ? "Women's mode turned on" : "Women's mode removed")
      refresh()
    },
    onError: fail,
  })

  if (stats.isLoading || childRides.isLoading || approved.isLoading) return <LoadingScreen />
  if (stats.isError || childRides.isError || approved.isError) {
    return <ErrorState onRetry={() => { stats.refetch(); childRides.refetch(); approved.refetch() }} />
  }

  const s = stats.data?.data ?? {}
  const child = childRides.data?.data ?? { count: 0, rides: [] }
  const captains = rows(approved.data)

  return (
    <div className="space-y-4">
      <PageHeader
        title="Women and children"
        description="Women's mode and rides a mother books for her child. Captains are approved here after the interview and document check, never by the captain herself."
      />

      <Card>
        <CardHeader><CardTitle>Last {s.window_days ?? 30} days</CardTitle></CardHeader>
        <CardContent className="grid grid-cols-2 gap-3 md:grid-cols-4">
          <Tile label="Women's mode rides" value={s.asked} hint="asked for a female captain" />
          <Tile label="Matched with a female captain" value={s.matched_female} />
          <Tile label="Matched with a male captain" value={s.matched_male_with_consent} hint="only after her yes" />
          <Tile label="Waiting for her answer" value={s.awaiting_consent_now} hint="no female captain free" />
          <Tile label="Child rides" value={s.unaccompanied_rides} hint="child travelling alone" />
          <Tile label="Awaiting pickup code" value={s.unaccompanied_awaiting_pickup_code} hint="captain at the door" />
          <Tile label="Stops waiting for a parent" value={s.child_stops_pending} />
          <Tile label="Captains approved" value={s.female_captains_approved} hint={`${s.captains_with_child_seat ?? 0} with a child seat`} />
        </CardContent>
      </Card>

      <Card>
        <CardHeader><CardTitle>Captains approved for women's mode ({captains.length})</CardTitle></CardHeader>
        <CardContent className="overflow-x-auto">
          <table className="w-full min-w-[640px] text-sm [&_td]:whitespace-nowrap [&_th]:whitespace-nowrap [&_td]:pr-4 [&_th]:pr-4">
            <thead>
              <tr className="text-left text-muted-foreground">
                <th className="py-1">Captain</th><th>Phone</th><th>Child seat</th><th>Approved</th><th />
              </tr>
            </thead>
            <tbody>
              {captains.map((row: any) => {
                const d = row.driver ?? row
                return (
                  <tr key={d.id} className="border-t">
                    <td className="py-1">{d.user?.name ?? d.id}</td>
                    <td>{d.user?.phone ?? '-'}</td>
                    <td>{d.womenMode?.hasChildSeat ? (d.womenMode?.childSeatType ?? 'yes') : 'no'}</td>
                    <td>{d.womenMode?.approvedAt ? new Date(d.womenMode.approvedAt).toLocaleDateString() : '-'}</td>
                    <td className="text-right">
                      <Button
                        size="sm"
                        variant="outline"
                        onClick={() => setMode.mutate({ id: d.id, approved: false })}
                        disabled={setMode.isPending}
                      >
                        Remove
                      </Button>
                    </td>
                  </tr>
                )
              })}
              {!captains.length && (
                <tr><td colSpan={5} className="py-3 text-muted-foreground">No captain is approved for women's mode yet.</td></tr>
              )}
            </tbody>
          </table>
        </CardContent>
      </Card>

      <Card>
        <CardHeader><CardTitle>Approve a captain</CardTitle></CardHeader>
        <CardContent className="space-y-3">
          <p className="text-sm text-muted-foreground">
            Interview her first, then check her documents. Only approved captains are ever offered a women's mode or a child ride.
          </p>
          <Input placeholder="Search by name, phone or email" value={q} onChange={(e) => setQ(e.target.value)} />
          <div className="overflow-x-auto">
            <table className="w-full min-w-[640px] text-sm [&_td]:whitespace-nowrap [&_th]:whitespace-nowrap [&_td]:pr-4 [&_th]:pr-4">
              <thead>
                <tr className="text-left text-muted-foreground">
                  <th className="py-1">Captain</th><th>Phone</th><th>Gender</th><th>Child seat</th><th />
                </tr>
              </thead>
              <tbody>
                {rows(search.data).map((row: any) => {
                  const d = row.driver ?? row
                  const isApproved = !!d.womenMode?.approved
                  const seatType = seat[d.id] ?? 'booster'
                  return (
                    <tr key={d.id} className="border-t">
                      <td className="py-1">{d.user?.name ?? d.id}</td>
                      <td>{d.user?.phone ?? '-'}</td>
                      <td>{d.gender ?? '-'}</td>
                      <td>
                        <select
                          className="rounded border bg-background px-2 py-1 text-foreground"
                          value={seatType}
                          onChange={(e) => setSeat({ ...seat, [d.id]: e.target.value })}
                        >
                          <option value="booster">Booster</option>
                          <option value="seat">Child seat</option>
                        </select>
                      </td>
                      <td className="text-right">
                        {isApproved ? (
                          <Badge variant="secondary">Approved</Badge>
                        ) : (
                          <Button
                            size="sm"
                            onClick={() => setMode.mutate({ id: d.id, approved: true, hasChildSeat: true, seatType })}
                            disabled={setMode.isPending}
                          >
                            Approve
                          </Button>
                        )}
                      </td>
                    </tr>
                  )
                })}
                {q.trim().length > 1 && !rows(search.data).length && (
                  <tr><td colSpan={5} className="py-3 text-muted-foreground">No captain found.</td></tr>
                )}
                {q.trim().length < 2 && (
                  <tr><td colSpan={5} className="py-3 text-muted-foreground">Search for the captain you interviewed.</td></tr>
                )}
              </tbody>
            </table>
          </div>
        </CardContent>
      </Card>

      <Card>
        <CardHeader><CardTitle>Children travelling alone ({child.count})</CardTitle></CardHeader>
        <CardContent className="overflow-x-auto">
          <table className="w-full min-w-[640px] text-sm [&_td]:whitespace-nowrap [&_th]:whitespace-nowrap [&_td]:pr-4 [&_th]:pr-4">
            <thead>
              <tr className="text-left text-muted-foreground">
                <th className="py-1">Child</th><th>Parent</th><th>Captain</th><th>Status</th><th>Handover</th><th>Stop</th><th>When</th>
              </tr>
            </thead>
            <tbody>
              {(child.rides ?? []).map((r: any) => (
                <tr key={r.id} className="border-t">
                  <td className="py-1">{r.passenger ?? '-'} <span className="text-muted-foreground">{r.passenger_age ? `(${r.passenger_age})` : ''}</span></td>
                  <td>{r.guardian ?? '-'}<div className="text-xs text-muted-foreground">{r.guardian_phone}</div></td>
                  <td>{r.captain ?? 'searching'}<div className="text-xs text-muted-foreground">{r.captain_phone ?? ''}</div></td>
                  <td className="whitespace-nowrap">{pretty(r.status)}</td>
                  <td>
                    <div className="flex flex-wrap gap-1">
                      <Badge variant={r.pickup_confirmed ? 'secondary' : 'outline'}>{r.pickup_confirmed ? 'Picked up' : 'Pickup pending'}</Badge>
                      <Badge variant={r.dropoff_confirmed ? 'secondary' : 'outline'}>{r.dropoff_confirmed ? 'Handed over' : 'Drop-off pending'}</Badge>
                    </div>
                  </td>
                  <td>{r.stop_state ?? '-'}{r.stop_reason ? <div className="text-xs text-muted-foreground">{r.stop_reason}</div> : null}</td>
                  <td>{new Date(r.created_at).toLocaleString()}</td>
                </tr>
              ))}
              {!(child.rides ?? []).length && (
                <tr><td colSpan={7} className="py-3 text-muted-foreground">No child ride in this window.</td></tr>
              )}
            </tbody>
          </table>
        </CardContent>
      </Card>
    </div>
  )
}

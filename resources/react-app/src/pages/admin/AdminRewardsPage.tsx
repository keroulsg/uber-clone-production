import { useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { get, post, put, del } from '@/api/ops'
import { PageHeader } from '@/components/common/PageHeader'
import { LoadingScreen } from '@/components/common/LoadingScreen'
import { ErrorState } from '@/components/common/ErrorState'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'

const empty = { name: '', name_ar: '', period: 'daily', target_trips: 8, reward_amount: 40, peak_start: '', peak_end: '', min_rating: 4.5, min_acceptance_rate: 70 }

export default function AdminRewardsPage() {
  const qc = useQueryClient()
  const rules = useQuery({ queryKey: ['admin', 'bonus-rules'], queryFn: () => get('/admin/bonus-rules') })
  const cfg = useQuery({ queryKey: ['admin', 'loyalty-config'], queryFn: () => get('/admin/loyalty/config') })
  const awards = useQuery({ queryKey: ['admin', 'bonus-awards'], queryFn: () => get('/admin/bonus-awards') })
  const [form, setForm] = useState<any>(empty)
  const refresh = () => { qc.invalidateQueries({ queryKey: ['admin'] }) }
  const fail = (e: any) => toast.error(e?.response?.data?.message ?? 'Failed')
  const toggleRule = useMutation({ mutationFn: (r: any) => put(`/admin/bonus-rules/${r.id}`, { is_active: !r.is_active }), onSuccess: refresh, onError: fail })
  const removeRule = useMutation({ mutationFn: (id: number) => del(`/admin/bonus-rules/${id}`), onSuccess: refresh, onError: fail })
  const addRule = useMutation({
    mutationFn: () => post('/admin/bonus-rules', { ...form, peak_start: form.peak_start || null, peak_end: form.peak_end || null }),
    onSuccess: () => { toast.success('Rule added (inactive until you switch it on)'); setForm(empty); refresh() }, onError: fail,
  })
  const master = useMutation({ mutationFn: (on: boolean) => put('/admin/loyalty/config', { programs_enabled: on }), onSuccess: refresh, onError: fail })

  if (rules.isLoading || cfg.isLoading || awards.isLoading) return <LoadingScreen />
  if (rules.isError || cfg.isError || awards.isError) return <ErrorState onRetry={() => { rules.refetch(); cfg.refetch(); awards.refetch() }} />
  const on = !!cfg.data?.data?.programs_enabled
  const num = (k: string) => (e: any) => setForm({ ...form, [k]: e.target.value })

  return (
    <div className="space-y-4">
      <PageHeader title="Bonuses and loyalty" description="Trip bonuses for captains, and the loyalty programs for riders and captains." />
      <Card>
        <CardHeader><CardTitle>Programs are {on ? <span className="text-green-600">ON</span> : <span className="text-orange-500">OFF</span>}</CardTitle></CardHeader>
        <CardContent className="space-y-2 text-sm">
          <p>While OFF, points, tiers and progress are still shown, but no bonus is paid, no rider discount is given and no commission is reduced. These cost the platform money, so switch them on only when you decide to.</p>
          <Button onClick={() => master.mutate(!on)}>{on ? 'Switch programs off' : 'Switch programs on'}</Button>
        </CardContent>
      </Card>
      <Card>
        <CardHeader><CardTitle>Bonus rules</CardTitle></CardHeader>
        <CardContent className="overflow-x-auto">
          <table className="w-full text-sm"><thead><tr className="text-left text-muted-foreground"><th>Name</th><th>Period</th><th>Trips</th><th>Reward</th><th>Peak</th><th>Streak</th><th>Min rating</th><th>Min accept.</th><th /></tr></thead>
            <tbody>{(rules.data?.data ?? []).map((r: any) => (
              <tr key={r.id} className="border-t"><td className="py-1">{r.name}</td><td>{r.period}</td><td>{r.target_trips}</td><td>{r.reward_amount} EGP</td>
                <td>{r.peak_start ? `${r.peak_start}-${r.peak_end}` : '-'}</td><td>{r.streak_days ?? '-'}</td><td>{r.min_rating ?? '-'}</td><td>{r.min_acceptance_rate ?? '-'}</td>
                <td className="space-x-1 whitespace-nowrap"><Button size="sm" variant={r.is_active ? 'default' : 'outline'} onClick={() => toggleRule.mutate(r)}>{r.is_active ? 'Active' : 'Inactive'}</Button>
                  <Button size="sm" variant="outline" onClick={() => removeRule.mutate(r.id)}>Delete</Button></td></tr>))}</tbody></table>
        </CardContent>
      </Card>
      <Card>
        <CardHeader><CardTitle>Add a rule</CardTitle></CardHeader>
        <CardContent className="grid gap-2 md:grid-cols-4 text-sm">
          {[['name', 'Name'], ['name_ar', 'Arabic name'], ['target_trips', 'Trips needed'], ['reward_amount', 'Reward (EGP)'], ['peak_start', 'Peak from (HH:MM)'], ['peak_end', 'Peak to (HH:MM)'], ['min_rating', 'Min rating'], ['min_acceptance_rate', 'Min acceptance %']].map(([k, label]) => (
            <label key={k} className="flex flex-col gap-1">{label}<input className="rounded border bg-background text-foreground px-2 py-1" value={form[k]} onChange={num(k)} /></label>))}
          <label className="flex flex-col gap-1">Period<select className="rounded border bg-background text-foreground px-2 py-1" value={form.period} onChange={num('period')}><option value="daily">Daily</option><option value="weekly">Weekly (Sat to Fri)</option></select></label>
          <div className="flex items-end"><Button onClick={() => addRule.mutate()}>Add rule</Button></div>
        </CardContent>
      </Card>
      <Card>
        <CardHeader><CardTitle>Bonuses paid (total {awards.data?.meta?.total_paid ?? 0} EGP)</CardTitle></CardHeader>
        <CardContent className="overflow-x-auto">
          <table className="w-full text-sm"><thead><tr className="text-left text-muted-foreground"><th>Captain</th><th>Rule</th><th>Period</th><th>Amount</th><th>When</th></tr></thead>
            <tbody>{(awards.data?.data ?? []).map((a: any) => <tr key={a.id} className="border-t"><td className="py-1">{a.driver_id}</td><td>{a.rule?.name}</td><td>{a.period_key}</td><td>{a.amount} EGP</td><td>{a.created_at}</td></tr>)}
              {!(awards.data?.data ?? []).length && <tr><td colSpan={5} className="py-3 text-muted-foreground">No bonus paid yet.</td></tr>}</tbody></table>
        </CardContent>
      </Card>
    </div>
  )
}

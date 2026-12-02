import { useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import apiClient from '@/api/client'
import { get, post } from '@/api/ops'
import { PageHeader } from '@/components/common/PageHeader'
import { LoadingScreen } from '@/components/common/LoadingScreen'
import { ErrorState } from '@/components/common/ErrorState'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'

export default function AdminInstapayPage() {
  const qc = useQueryClient()
  const [status, setStatus] = useState('disputed')
  const [proof, setProof] = useState<string | null>(null)
  const [note, setNote] = useState('')
  const q = useQuery({ queryKey: ['admin', 'instapay', status], queryFn: () => get('/admin/instapay-disputes', { status }) })
  const resolve = useMutation({
    mutationFn: (v: { id: number; outcome: string }) => post(`/admin/instapay-disputes/${v.id}/resolve`, { outcome: v.outcome, note }),
    onSuccess: () => { toast.success('Resolved'); setNote(''); qc.invalidateQueries({ queryKey: ['admin', 'instapay'] }) },
    onError: (e: any) => toast.error(e?.response?.data?.message ?? 'Failed'),
  })
  // The proof is private: fetch it with the admin token and show it from memory
  const showProof = async (rideId: number) => {
    try {
      const r = await apiClient.get(`/rides/${rideId}/instapay/proof`, { responseType: 'blob' })
      setProof(URL.createObjectURL(r.data))
    } catch { toast.error('No proof uploaded') }
  }
  if (q.isLoading) return <LoadingScreen />
  if (q.isError) return <ErrorState onRetry={() => q.refetch()} />
  const rows: any[] = q.data?.data ?? []
  const flag = (s: any) => [s.rider_disputes_30d >= 3 && `rider ${s.rider_disputes_30d} disputes/30d`, s.captain_disputes_30d >= 3 && `captain ${s.captain_disputes_30d} disputes/30d`, s.proof_reused && 'proof image reused', s.number_shared_with_other_captains > 0 && `number on ${s.number_shared_with_other_captains + 1} captains`, s.number_changed_since_trip && 'number changed'].filter(Boolean).join(', ')

  return (
    <div className="space-y-4">
      <PageHeader title="InstaPay disputes" description="Rider and captain disagree about an InstaPay payment. The platform never holds the money: your decision records who owes the fare." />
      <div className="flex gap-2">{['disputed', 'rider_paid', 'confirmed', 'all'].map((s) => <Button key={s} size="sm" variant={s === status ? 'default' : 'outline'} onClick={() => setStatus(s)}>{s}</Button>)}</div>
      <Card>
        <CardContent className="overflow-x-auto pt-4">
          <table className="w-full text-sm"><thead><tr className="text-left text-muted-foreground"><th>Ride</th><th>Amount</th><th>Number</th><th>Status</th><th>Reason</th><th>Signals</th><th /></tr></thead>
            <tbody>{rows.map((r) => (
              <tr key={r.id} className="border-t align-top"><td className="py-1">#{r.ride_id}</td><td>{r.amount} EGP</td><td>{r.payee_number}</td><td>{r.status}{r.disputed_by ? ` (by ${r.disputed_by})` : ''}</td><td>{r.dispute_reason ?? '-'}</td>
                <td className="text-orange-600">{flag(r.signals) || '-'}</td>
                <td className="space-x-1 whitespace-nowrap">{r.has_proof && <Button size="sm" variant="outline" onClick={() => showProof(r.ride_id)}>Proof</Button>}
                  {r.status === 'disputed' && <><Button size="sm" onClick={() => resolve.mutate({ id: r.id, outcome: 'paid' })}>Paid</Button>
                    <Button size="sm" variant="outline" onClick={() => resolve.mutate({ id: r.id, outcome: 'unpaid' })}>Not paid</Button></>}</td></tr>))}
              {!rows.length && <tr><td colSpan={7} className="py-3 text-muted-foreground">Nothing here.</td></tr>}</tbody></table>
          <label className="mt-3 flex flex-col gap-1 text-sm">Note for the decision (optional)<input className="rounded border bg-background text-foreground px-2 py-1" value={note} onChange={(e) => setNote(e.target.value)} maxLength={500} /></label>
        </CardContent>
      </Card>
      {proof && <Card><CardHeader><CardTitle>Proof <Button size="sm" variant="outline" onClick={() => setProof(null)}>Close</Button></CardTitle></CardHeader><CardContent><img src={proof} alt="InstaPay proof" className="max-h-[480px]" /></CardContent></Card>}
    </div>
  )
}

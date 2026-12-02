import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { get, post } from '@/api/ops'
import { PageHeader } from '@/components/common/PageHeader'
import { LoadingScreen } from '@/components/common/LoadingScreen'
import { ErrorState } from '@/components/common/ErrorState'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'

const docs: [string, string, string][] = [
  ['license_expires_at', 'license_days_left', 'Licence'],
  ['vehicle_registration_expires_at', 'vehicle_registration_days_left', 'Registration'],
  ['insurance_expires_at', 'insurance_days_left', 'Insurance'],
]

export default function AdminFinanceOpsPage() {
  const qc = useQueryClient()
  const tb = useQuery({ queryKey: ['admin', 'tb'], queryFn: () => get('/admin/ledger/trial-balance') })
  const pen = useQuery({ queryKey: ['admin', 'penalties'], queryFn: () => get('/admin/rider-penalties', { status: 'pending' }) })
  const exp = useQuery({ queryKey: ['admin', 'expiring'], queryFn: () => get('/admin/driver-documents/expiring', { days: 30 }) })
  const settle = useMutation({
    mutationFn: (v: { id: number; status: string }) => post(`/admin/rider-penalties/${v.id}/settle`, { status: v.status }),
    onSuccess: () => { toast.success('Updated'); qc.invalidateQueries({ queryKey: ['admin', 'penalties'] }) },
    onError: (e: any) => toast.error(e?.response?.data?.message ?? 'Failed'),
  })
  if (tb.isLoading || pen.isLoading || exp.isLoading) return <LoadingScreen />
  if (tb.isError || pen.isError || exp.isError) return <ErrorState onRetry={() => { tb.refetch(); pen.refetch(); exp.refetch() }} />
  const t = tb.data?.data
  const penalties: any[] = pen.data?.data ?? []
  const expiring: any[] = exp.data?.data ?? []
  const tone = (d: number | null) => (d === null ? '' : d < 0 ? 'text-red-600 font-semibold' : d <= 30 ? 'text-orange-500' : 'text-green-600')

  return (
    <div className="space-y-4">
      <PageHeader title="Finance and compliance" description="Books, unpaid rider fees, and captain documents that are due." />
      <Card>
        <CardHeader><CardTitle>Trial balance {t?.balanced ? <span className="ml-2 text-sm text-green-600">balanced</span> : <span className="ml-2 text-sm text-red-600">NOT balanced</span>}</CardTitle></CardHeader>
        <CardContent className="overflow-x-auto">
          <table className="w-full text-sm"><thead><tr className="text-left text-muted-foreground"><th>Account</th><th>Type</th><th>Debit</th><th>Credit</th></tr></thead>
            <tbody>{(t?.accounts ?? []).map((a: any) => <tr key={a.code} className="border-t"><td className="py-1">{a.code}</td><td>{a.type}</td><td>{a.debit.toFixed(2)}</td><td>{a.credit.toFixed(2)}</td></tr>)}
              <tr className="border-t font-semibold"><td className="py-1" colSpan={2}>Total (EGP)</td><td>{(t?.total_debit ?? 0).toFixed(2)}</td><td>{(t?.total_credit ?? 0).toFixed(2)}</td></tr></tbody></table>
        </CardContent>
      </Card>
      <Card>
        <CardHeader><CardTitle>Unpaid rider cancellation fees</CardTitle></CardHeader>
        <CardContent className="overflow-x-auto">
          <table className="w-full text-sm"><thead><tr className="text-left text-muted-foreground"><th>Rider</th><th>Ride</th><th>Amount</th><th>Reason</th><th /></tr></thead>
            <tbody>{penalties.map((p) => (
              <tr key={p.id} className="border-t"><td className="py-1">{p.rider_id}</td><td>{p.ride_id ?? '-'}</td><td>{p.amount} EGP</td><td>{p.reason}</td>
                <td className="space-x-1 whitespace-nowrap"><Button size="sm" onClick={() => settle.mutate({ id: p.id, status: 'collected' })}>Collected</Button>
                  <Button size="sm" variant="outline" onClick={() => settle.mutate({ id: p.id, status: 'waived' })}>Waive</Button></td></tr>))}
              {!penalties.length && <tr><td colSpan={5} className="py-3 text-muted-foreground">Nothing owed.</td></tr>}</tbody></table>
        </CardContent>
      </Card>
      <Card>
        <CardHeader><CardTitle>Captain documents due within 30 days</CardTitle></CardHeader>
        <CardContent className="overflow-x-auto">
          <table className="w-full text-sm"><thead><tr className="text-left text-muted-foreground"><th>Captain</th><th>Phone</th>{docs.map((d) => <th key={d[0]}>{d[2]}</th>)}</tr></thead>
            <tbody>{expiring.map((d) => (
              <tr key={d.driver_id} className="border-t"><td className="py-1">{d.name}</td><td>{d.phone}</td>
                {docs.map(([date, left]) => <td key={date} className={tone(d[left])}>{d[date] ? `${d[date]} (${d[left] < 0 ? 'expired' : `${d[left]}d`})` : '-'}</td>)}</tr>))}
              {!expiring.length && <tr><td colSpan={5} className="py-3 text-muted-foreground">No document is due.</td></tr>}</tbody></table>
        </CardContent>
      </Card>
    </div>
  )
}

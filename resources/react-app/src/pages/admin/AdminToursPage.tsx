import { useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { get, post, put } from '@/api/ops'
import { PageHeader } from '@/components/common/PageHeader'
import { LoadingScreen } from '@/components/common/LoadingScreen'
import { ErrorState } from '@/components/common/ErrorState'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'

const blank = { name: '', name_ar: '', type: 'hourly', vehicle_type_id: '', vehicle_spec: '', fixed_price: '', price_per_hour: '', min_hours: '3', min_advance_hours: '12', max_passengers: '4' }

export default function AdminToursPage() {
  const qc = useQueryClient()
  const [f, setF] = useState<Record<string, string>>(blank)
  const [driverFor, setDriverFor] = useState<Record<number, string>>({})
  const pk = useQuery({ queryKey: ['admin', 'tour-packages'], queryFn: () => get('/admin/tour-packages') })
  const bk = useQuery({ queryKey: ['admin', 'tour-bookings'], queryFn: () => get('/admin/tour-bookings') })
  const vt = useQuery({ queryKey: ['admin', 'vt-for-tours'], queryFn: () => get('/vehicle-types') })
  const refresh = () => { qc.invalidateQueries({ queryKey: ['admin', 'tour-packages'] }); qc.invalidateQueries({ queryKey: ['admin', 'tour-bookings'] }) }
  const err = (e: any) => toast.error(e?.response?.data?.message ?? 'Something failed')

  const create = useMutation({
    mutationFn: () => {
      const body: Record<string, unknown> = { ...f, vehicle_type_id: Number(f.vehicle_type_id) }
      for (const k of ['fixed_price', 'price_per_hour', 'min_hours', 'min_advance_hours', 'max_passengers']) body[k] = f[k] === '' ? null : Number(f[k])
      return post('/admin/tour-packages', body)
    },
    onSuccess: () => { toast.success('Package created'); setF(blank); refresh() }, onError: err,
  })
  const toggle = useMutation({ mutationFn: (p: any) => put(`/admin/tour-packages/${p.id}`, { is_active: !p.is_active }), onSuccess: refresh, onError: err })
  const assign = useMutation({ mutationFn: (v: { id: number; driver: string }) => post(`/admin/tour-bookings/${v.id}/assign`, { driver_id: Number(v.driver) }), onSuccess: () => { toast.success('Captain assigned'); refresh() }, onError: err })
  const complete = useMutation({ mutationFn: (id: number) => post(`/admin/tour-bookings/${id}/complete`), onSuccess: refresh, onError: err })

  if (pk.isLoading || bk.isLoading) return <LoadingScreen />
  if (pk.isError || bk.isError) return <ErrorState onRetry={() => { pk.refetch(); bk.refetch() }} />
  const packages: any[] = pk.data?.data ?? []
  const bookings: any[] = bk.data?.data ?? []
  const types: any[] = vt.data?.data ?? []
  const set = (k: string) => (e: React.ChangeEvent<HTMLInputElement | HTMLSelectElement>) => setF({ ...f, [k]: e.target.value })

  return (
    <div className="space-y-4">
      <PageHeader title="Tourism and VIP" description="Packages riders can book in advance. You confirm each booking and assign a captain." />
      <Card>
        <CardHeader><CardTitle>New package</CardTitle></CardHeader>
        <CardContent className="grid gap-2 md:grid-cols-4">
          <Input placeholder="Name" value={f.name} onChange={set('name')} />
          <Input placeholder="Arabic name" dir="rtl" value={f.name_ar} onChange={set('name_ar')} />
          <select className="rounded-md border bg-background px-2 text-sm" value={f.type} onChange={set('type')}>
            <option value="hourly">Hourly</option><option value="fixed_route">Fixed route</option>
          </select>
          <select className="rounded-md border bg-background px-2 py-2 text-sm" value={f.vehicle_type_id} onChange={set('vehicle_type_id')}>
            <option value="">Vehicle class</option>{types.map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}
          </select>
          <Input placeholder="Vehicle spec (e.g. Premium sedan 2022+)" value={f.vehicle_spec} onChange={set('vehicle_spec')} className="md:col-span-2" />
          {f.type === 'hourly'
            ? <Input placeholder="Price per hour (EGP)" value={f.price_per_hour} onChange={set('price_per_hour')} />
            : <Input placeholder="Fixed price (EGP)" value={f.fixed_price} onChange={set('fixed_price')} />}
          <label className="text-xs text-muted-foreground">Minimum hours<Input value={f.min_hours} onChange={set('min_hours')} /></label>
          <label className="text-xs text-muted-foreground">Book at least (hours ahead)<Input value={f.min_advance_hours} onChange={set('min_advance_hours')} /></label>
          <label className="text-xs text-muted-foreground">Max passengers<Input value={f.max_passengers} onChange={set('max_passengers')} /></label>
          <Button onClick={() => create.mutate()} disabled={create.isPending || !f.name || !f.vehicle_type_id}>Create package</Button>
        </CardContent>
      </Card>

      <Card>
        <CardHeader><CardTitle>Packages</CardTitle></CardHeader>
        <CardContent className="overflow-x-auto">
          <table className="w-full text-sm"><thead><tr className="text-left text-muted-foreground"><th>Name</th><th>Type</th><th>Price</th><th>Advance</th><th>Active</th></tr></thead>
            <tbody>{packages.map((p) => (
              <tr key={p.id} className="border-t"><td className="py-1">{p.name}{p.name_ar ? ` / ${p.name_ar}` : ''}</td><td>{p.type}</td>
                <td>{p.type === 'hourly' ? `${p.price_per_hour} EGP/h (min ${p.min_hours}h)` : `${p.fixed_price} EGP`}</td><td>{p.min_advance_hours}h</td>
                <td><Button size="sm" variant="outline" onClick={() => toggle.mutate(p)}>{p.is_active ? 'On' : 'Off'}</Button></td></tr>))}
              {!packages.length && <tr><td colSpan={5} className="py-3 text-muted-foreground">No packages yet.</td></tr>}</tbody></table>
        </CardContent>
      </Card>

      <Card>
        <CardHeader><CardTitle>Bookings</CardTitle></CardHeader>
        <CardContent className="overflow-x-auto">
          <table className="w-full text-sm"><thead><tr className="text-left text-muted-foreground"><th>#</th><th>Package</th><th>Starts</th><th>Pax</th><th>Price</th><th>Pay</th><th>Status</th><th>Captain</th></tr></thead>
            <tbody>{bookings.map((b) => (
              <tr key={b.id} className="border-t"><td className="py-1">{b.id}</td><td>{b.package}</td><td>{new Date(b.starts_at).toLocaleString()}</td><td>{b.passengers}</td>
                <td>{b.price} EGP</td><td>{b.payment_method}</td><td>{b.status}</td>
                <td className="space-x-1 whitespace-nowrap">
                  {['requested', 'confirmed'].includes(b.status) && (<>
                    <Input className="inline-block h-8 w-20" placeholder="Driver id" value={driverFor[b.id] ?? ''} onChange={(e) => setDriverFor({ ...driverFor, [b.id]: e.target.value })} />
                    <Button size="sm" onClick={() => assign.mutate({ id: b.id, driver: driverFor[b.id] })} disabled={!driverFor[b.id]}>Assign</Button>
                    {b.status === 'confirmed' && <Button size="sm" variant="outline" onClick={() => complete.mutate(b.id)}>Done</Button>}
                  </>)}
                  {b.driver?.name && <span className="text-muted-foreground"> {b.driver.name}</span>}
                </td></tr>))}
              {!bookings.length && <tr><td colSpan={8} className="py-3 text-muted-foreground">No bookings yet.</td></tr>}</tbody></table>
        </CardContent>
      </Card>
    </div>
  )
}

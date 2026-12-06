import { useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { get, post, put, del } from '@/api/ops'
import { PageHeader } from '@/components/common/PageHeader'
import { LoadingScreen } from '@/components/common/LoadingScreen'
import { ErrorState } from '@/components/common/ErrorState'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'

const blank = { origin_area_id: '', destination_name: '', destination_governorate: '', destination_latitude: '', destination_longitude: '', vehicle_type_id: '', distance_km: '', price: '' }

export default function AdminIntercityPage() {
  const qc = useQueryClient()
  const [f, setF] = useState<Record<string, string>>(blank)
  const routes = useQuery({ queryKey: ['admin', 'ic-routes'], queryFn: () => get('/admin/intercity-routes') })
  const areas = useQuery({ queryKey: ['admin', 'areas'], queryFn: () => get('/admin/service-areas') })
  const types = useQuery({ queryKey: ['admin', 'ic-vt'], queryFn: () => get('/vehicle-types') })
  const refresh = () => qc.invalidateQueries({ queryKey: ['admin', 'ic-routes'] })
  const err = (e: any) => toast.error(e?.response?.data?.message ?? 'Something failed')
  const create = useMutation({
    mutationFn: () => post('/admin/intercity-routes', {
      ...f, origin_area_id: Number(f.origin_area_id), vehicle_type_id: Number(f.vehicle_type_id),
      destination_latitude: Number(f.destination_latitude), destination_longitude: Number(f.destination_longitude),
      price: Number(f.price), distance_km: f.distance_km ? Number(f.distance_km) : null,
    }),
    onSuccess: () => { toast.success('Route added'); setF(blank); refresh() }, onError: err,
  })
  const toggle = useMutation({ mutationFn: (r: any) => put(`/admin/intercity-routes/${r.id}`, { is_active: !r.is_active }), onSuccess: refresh, onError: err })
  const remove = useMutation({ mutationFn: (id: number) => del(`/admin/intercity-routes/${id}`), onSuccess: refresh, onError: err })

  if (routes.isLoading) return <LoadingScreen />
  if (routes.isError) return <ErrorState onRetry={() => routes.refetch()} />
  const list: any[] = routes.data?.data ?? []
  const areaList: any[] = areas.data?.data?.data ?? areas.data?.data ?? []
  const typeList: any[] = types.data?.data ?? []
  const set = (k: string) => (e: React.ChangeEvent<HTMLInputElement | HTMLSelectElement>) => setF({ ...f, [k]: e.target.value })

  return (
    <div className="space-y-4">
      <PageHeader title="Intercity routes" description="Riders pay the calculated fare (distance and time, plus demand), not the price stored on the route. The stored price is kept here for reference and for seat departures, and is charged only if the pricing mode is switched to it in Settings." />
      <Card>
        <CardHeader><CardTitle>New route</CardTitle></CardHeader>
        <CardContent className="grid gap-2 md:grid-cols-4">
          <select className="rounded-md border bg-background px-2 py-2 text-sm" value={f.origin_area_id} onChange={set('origin_area_id')}>
            <option value="">From (service area)</option>{areaList.map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}
          </select>
          <Input placeholder="Destination city" value={f.destination_name} onChange={set('destination_name')} />
          <Input placeholder="Governorate" value={f.destination_governorate} onChange={set('destination_governorate')} />
          <select className="rounded-md border bg-background px-2 py-2 text-sm" value={f.vehicle_type_id} onChange={set('vehicle_type_id')}>
            <option value="">Vehicle class</option>{typeList.map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}
          </select>
          <Input placeholder="Destination latitude" value={f.destination_latitude} onChange={set('destination_latitude')} />
          <Input placeholder="Destination longitude" value={f.destination_longitude} onChange={set('destination_longitude')} />
          <Input placeholder="Distance km" value={f.distance_km} onChange={set('distance_km')} />
          <Input placeholder="Whole-car price (EGP)" value={f.price} onChange={set('price')} />
          <Button onClick={() => create.mutate()} disabled={create.isPending || !f.origin_area_id || !f.destination_name || !f.vehicle_type_id || !f.price || !f.destination_latitude || !f.destination_longitude}>Add route</Button>
        </CardContent>
      </Card>
      <Card>
        <CardContent className="overflow-x-auto pt-4">
          <table className="w-full min-w-[620px] text-sm [&_td]:whitespace-nowrap [&_th]:whitespace-nowrap [&_td]:pr-4 [&_th]:pr-4"><thead><tr className="text-left text-muted-foreground"><th>From</th><th>To</th><th>Class</th><th>Km</th><th>Price</th><th>Active</th><th /></tr></thead>
            <tbody>{list.map((r) => (
              <tr key={r.id} className="border-t"><td className="py-1">{r.origin_area?.name ?? r.originArea?.name}</td><td>{r.destination_name}</td><td>{r.vehicle_type?.name ?? r.vehicleType?.name}</td>
                <td>{r.distance_km ?? '-'}</td><td>{r.price} EGP</td>
                <td><Button size="sm" variant="outline" onClick={() => toggle.mutate(r)}>{r.is_active ? 'On' : 'Off'}</Button></td>
                <td><Button size="sm" variant="ghost" onClick={() => { if (confirm('Delete this route?')) remove.mutate(r.id) }}>Delete</Button></td></tr>))}
              {!list.length && <tr><td colSpan={7} className="py-3 text-muted-foreground">No routes yet.</td></tr>}</tbody></table>
        </CardContent>
      </Card>
    </div>
  )
}

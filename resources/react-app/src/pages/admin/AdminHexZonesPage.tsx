import { useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { get, post, del } from '@/api/ops'
import { PageHeader } from '@/components/common/PageHeader'
import { LoadingScreen } from '@/components/common/LoadingScreen'
import { ErrorState } from '@/components/common/ErrorState'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'

interface Zone {
  cell: string
  center: { lat: number; lng: number }
  boundary: [number, number][]
  multiplier: number
  demand: number
  supply: number
  override: number | null
}

function colorFor(m: number) {
  if (m >= 2) return '#dc2626'
  if (m >= 1.5) return '#f97316'
  if (m > 1) return '#facc15'
  return '#94a3b8'
}

/** Draws every active hex from its real boundary points. Colour follows the multiplier. */
function HexMap({ zones, onPick, picked }: { zones: Zone[]; onPick: (z: Zone) => void; picked?: string }) {
  if (!zones.length) return <p className="text-sm text-muted-foreground">No active hexes yet. A hex appears when a captain is online or a rider is waiting in it.</p>
  const pts = zones.flatMap((z) => z.boundary)
  const lats = pts.map((p) => p[0])
  const lngs = pts.map((p) => p[1])
  const minLat = Math.min(...lats), maxLat = Math.max(...lats), minLng = Math.min(...lngs), maxLng = Math.max(...lngs)
  const W = 640
  const scale = W / Math.max(maxLng - minLng, 0.01)
  const H = Math.max((maxLat - minLat) * scale, 120)
  const xy = (p: [number, number]) => `${(p[1] - minLng) * scale},${(maxLat - p[0]) * scale}`
  return (
    <svg viewBox={`-8 -8 ${W + 16} ${H + 16}`} className="w-full max-h-[460px] rounded-lg border bg-muted/30" role="img" aria-label="Hex zones map">
      {zones.map((z) => (
        <g key={z.cell} onClick={() => onPick(z)} className="cursor-pointer">
          <polygon points={z.boundary.map(xy).join(' ')} fill={colorFor(z.multiplier)} fillOpacity={0.55}
            stroke={picked === z.cell ? '#000' : '#475569'} strokeWidth={picked === z.cell ? 3 : 1} />
          <text x={(z.center.lng - minLng) * scale} y={(maxLat - z.center.lat) * scale} textAnchor="middle" fontSize="12" fontWeight="700">
            {z.multiplier > 1 ? `x${z.multiplier}` : `${z.demand}/${z.supply}`}
          </text>
        </g>
      ))}
    </svg>
  )
}

export default function AdminHexZonesPage() {
  const qc = useQueryClient()
  const [picked, setPicked] = useState<Zone | null>(null)
  const [mult, setMult] = useState('1.5')
  const [minutes, setMinutes] = useState('60')
  const q = useQuery({ queryKey: ['admin', 'hex'], queryFn: () => get('/admin/hex-zones'), refetchInterval: 30000 })
  const setOverride = useMutation({
    mutationFn: () => post('/admin/hex-zones/override', { cell: picked!.cell, multiplier: Number(mult), minutes: Number(minutes) }),
    onSuccess: () => { toast.success('Override set'); qc.invalidateQueries({ queryKey: ['admin', 'hex'] }) },
    onError: (e: any) => toast.error(e?.response?.data?.message ?? 'Could not set the override'),
  })
  const clear = useMutation({
    mutationFn: () => del(`/admin/hex-zones/${picked!.cell}`),
    onSuccess: () => { toast.success('Override cleared'); qc.invalidateQueries({ queryKey: ['admin', 'hex'] }) },
  })

  if (q.isLoading) return <LoadingScreen />
  if (q.isError) return <ErrorState onRetry={() => q.refetch()} />
  const zones: Zone[] = q.data?.data ?? []
  const s = q.data?.settings ?? {}

  return (
    <div>
      <PageHeader title="Demand hexes" description="Live demand and supply per hex. Surge follows demand over supply. You can force a multiplier on one hex for a while." />
      <div className="grid gap-4 lg:grid-cols-3">
        <Card className="lg:col-span-2">
          <CardHeader><CardTitle>Map (click a hex)</CardTitle></CardHeader>
          <CardContent><HexMap zones={zones} onPick={setPicked} picked={picked?.cell} />
            <p className="mt-2 text-xs text-muted-foreground">Grey shows demand/supply. Yellow, orange and red are surge. Hex edge {s.edge_km} km. Surge cap x{s.max_surge}. Computed surge is {s.surge_enabled ? 'on' : 'off'} (needs {s.min_demand}+ open requests in a hex).</p>
          </CardContent>
        </Card>
        <Card>
          <CardHeader><CardTitle>{picked ? `Hex ${picked.cell}` : 'Pick a hex'}</CardTitle></CardHeader>
          <CardContent className="space-y-3">
            {picked ? (
              <>
                <p className="text-sm">Demand {picked.demand}, supply {picked.supply}, multiplier x{picked.multiplier}{picked.override ? ` (override x${picked.override})` : ''}</p>
                <div className="flex gap-2">
                  <Input aria-label="Multiplier" value={mult} onChange={(e) => setMult(e.target.value)} />
                  <Input aria-label="Minutes" value={minutes} onChange={(e) => setMinutes(e.target.value)} />
                </div>
                <div className="flex gap-2">
                  <Button onClick={() => setOverride.mutate()} disabled={setOverride.isPending}>Force multiplier</Button>
                  <Button variant="outline" onClick={() => clear.mutate()} disabled={!picked.override}>Clear</Button>
                </div>
                <p className="text-xs text-muted-foreground">Multiplier and minutes. Max x{s.max_surge}. Minutes 5 to 1440.</p>
              </>
            ) : <p className="text-sm text-muted-foreground">Click a hex on the map to see it and set an override.</p>}
          </CardContent>
        </Card>
      </div>
      <Card className="mt-4">
        <CardHeader><CardTitle>All active hexes</CardTitle></CardHeader>
        <CardContent className="overflow-x-auto">
          <table className="w-full text-sm">
            <thead><tr className="text-left text-muted-foreground"><th className="py-1">Hex</th><th>Demand</th><th>Supply</th><th>Multiplier</th><th>Override</th></tr></thead>
            <tbody>{zones.map((z) => (
              <tr key={z.cell} className="cursor-pointer border-t hover:bg-muted/40" onClick={() => setPicked(z)}>
                <td className="py-1">{z.cell}</td><td>{z.demand}</td><td>{z.supply}</td><td>x{z.multiplier}</td><td>{z.override ? `x${z.override}` : '-'}</td>
              </tr>))}</tbody>
          </table>
        </CardContent>
      </Card>
    </div>
  )
}

import { useState, useEffect, useMemo, useCallback, useRef } from 'react'
import { useNavigate, useSearchParams } from 'react-router-dom'
import {
  MapPin, Navigation, Crosshair, Car, Bike,
  DollarSign, Clock, Route as RouteIcon, Heart, Wallet, Search, Loader2,
  Building2, Info, ShieldCheck,
} from 'lucide-react'
import { useCreateRide } from '@/hooks/useRides'
import { useVehicleTypes } from '@/hooks/useVehicles'
import { useAuthStore } from '@/stores/authStore'
import { useCreateSavedPlace, useSavedPlaces } from '@/hooks/useSavedPlaces'
import { formatCurrency } from '@/lib/utils'
import { estimateAll, estimateIntercity, getIntercityDestinations } from '@/api/rides'
import { searchPlaces, reverseGeocode, type PlaceScope } from '@/api/places'
import { Button } from '@/components/ui/button'
import { toast } from 'sonner'
import {
  Dialog, DialogContent, DialogHeader, DialogTitle, DialogDescription,
  DialogFooter,
} from '@/components/ui/dialog'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Card, CardContent, CardHeader, CardTitle, CardDescription } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Badge } from '@/components/ui/badge'
import { Separator } from '@/components/ui/separator'
import { Skeleton } from '@/components/ui/skeleton'
import { Switch } from '@/components/ui/switch'
import { Map } from '@/components/common/Map'
import { PageHeader } from '@/components/common/PageHeader'
import { cn } from '@/lib/utils'
import { MapService } from '@/maps/MapService'
import type {
  VehicleType, PlaceResult, IntercityEstimate, IntercityDestination,
  RoutePoint, SavedPlace, VehicleQuote,
} from '@/types'

const vehicleIcons: Record<string, React.ComponentType<{ className?: string }>> = {
  car: Car,
  motorcycle: Bike,
}

const DEFAULT_CENTER = { lat: 30.0444, lng: 31.2357 }

const PAYMENT_METHODS = [
  { value: 'cash', label: 'Cash', icon: DollarSign, desc: 'Pay the captain in cash' },
  { value: 'instapay', label: 'InstaPay', icon: Wallet, desc: 'Transfer to the captain on the spot' },
] as const

type Mode = 'city' | 'intercity'

type Point = { address: string; lat: number | null; lng: number | null }

const EMPTY_POINT: Point = { address: '', lat: null, lng: null }

/** Debounced address search through the backend (saved places, recent trips, then the map provider). */
function usePlaceSearch(scope: PlaceScope) {
  const [results, setResults] = useState<PlaceResult[]>([])
  const [loading, setLoading] = useState(false)
  const timer = useRef<ReturnType<typeof setTimeout> | null>(null)
  const seq = useRef(0)

  const search = useCallback((q: string) => {
    if (timer.current) clearTimeout(timer.current)
    if (q.trim().length < 2) {
      setResults([])
      setLoading(false)
      return
    }
    setLoading(true)
    timer.current = setTimeout(async () => {
      const id = ++seq.current
      try {
        const res = await searchPlaces(q, { scope })
        if (id === seq.current) setResults(res.data ?? [])
      } catch {
        if (id === seq.current) setResults([])
      } finally {
        if (id === seq.current) setLoading(false)
      }
    }, 350)
  }, [scope])

  const clear = useCallback(() => setResults([]), [])

  return { results, loading, search, clear }
}

export default function RiderDashboardPage() {
  const navigate = useNavigate()
  const [searchParams] = useSearchParams()
  const createRide = useCreateRide()
  const { data: vehicleTypesData, isLoading: vehicleTypesLoading } = useVehicleTypes()
  const user = useAuthStore((s) => s.user)
  const vehicleTypes = useMemo(
    () => ((vehicleTypesData?.data ?? []) as VehicleType[]).filter((vt) => vt.is_active),
    [vehicleTypesData],
  )

  const { data: savedPlacesData, isLoading: savedPlacesLoading } = useSavedPlaces()
  const savedPlacesList = (savedPlacesData?.data ?? []) as SavedPlace[]

  const [mode, setMode] = useState<Mode>('city')
  const [pickup, setPickup] = useState<Point>(EMPTY_POINT)
  const [dest, setDest] = useState<Point>(EMPTY_POINT)
  const [selectedVehicleType, setSelectedVehicleType] = useState<string | null>(null)
  const [paymentMethod, setPaymentMethod] = useState<string>('cash')
  const [isLocating, setIsLocating] = useState(false)
  const [geoDenied, setGeoDenied] = useState(false)
  const [femaleDriverPreferred, setFemaleDriverPreferred] = useState(false)
  const geoInitRef = useRef(false)

  const [routePath, setRoutePath] = useState<RoutePoint[]>([])
  const [cityQuotes, setCityQuotes] = useState<VehicleQuote[]>([])
  const [intercityQuotes, setIntercityQuotes] = useState<Record<string, IntercityEstimate>>({})
  const [quoting, setQuoting] = useState(false)
  const [quoteError, setQuoteError] = useState<{ code?: string; message: string } | null>(null)
  const [catalog, setCatalog] = useState<IntercityDestination[]>([])

  const [pickupOpen, setPickupOpen] = useState(false)
  const [destOpen, setDestOpen] = useState(false)

  const pickupSearch = usePlaceSearch('city')
  const destSearch = usePlaceSearch(mode === 'city' ? 'city' : 'egypt')

  const createSavedPlace = useCreateSavedPlace()
  const [saveDialogOpen, setSaveDialogOpen] = useState(false)
  const [saveType, setSaveType] = useState<'pickup' | 'destination'>('pickup')
  const [saveLabel, setSaveLabel] = useState('custom')
  const [saveName, setSaveName] = useState('')
  const [saveError, setSaveError] = useState('')

  const isFemale = user?.gender === 'female'
  const hasPickup = pickup.lat != null && pickup.lng != null
  const hasDest = dest.lat != null && dest.lng != null

  // Pre-fill from a rebook link
  useEffect(() => {
    const pAddr = searchParams.get('pickupAddress')
    const pLat = searchParams.get('pickupLat')
    const pLng = searchParams.get('pickupLng')
    const dAddr = searchParams.get('destAddress')
    const dLat = searchParams.get('destLat')
    const dLng = searchParams.get('destLng')
    if (pAddr) setPickup({ address: pAddr, lat: pLat ? Number(pLat) : null, lng: pLng ? Number(pLng) : null })
    if (dAddr) setDest({ address: dAddr, lat: dLat ? Number(dLat) : null, lng: dLng ? Number(dLng) : null })
    if (pAddr || dAddr) window.history.replaceState({}, '', '/rider')
  }, []) // eslint-disable-line react-hooks/exhaustive-deps

  // Browser GPS on first load: the pickup is wherever the rider actually is
  useEffect(() => {
    if (geoInitRef.current) return
    geoInitRef.current = true
    if (!navigator.geolocation) {
      setGeoDenied(true)
      return
    }
    navigator.geolocation.getCurrentPosition(
      async (position) => {
        await applyPoint('pickup', position.coords.latitude, position.coords.longitude)
      },
      () => setGeoDenied(true),
      { enableHighAccuracy: true, timeout: 10000 },
    )
  }, []) // eslint-disable-line react-hooks/exhaustive-deps

  /** Set a point and turn the coordinates into a readable line (never raw numbers in the field). */
  const applyPoint = useCallback(async (which: 'pickup' | 'destination', lat: number, lng: number) => {
    const fallback = `${lat.toFixed(5)}, ${lng.toFixed(5)}`
    const setter = which === 'pickup' ? setPickup : setDest
    setter({ address: fallback, lat, lng })
    try {
      const res = await reverseGeocode(lat, lng)
      const line = res.data?.label || res.data?.name || fallback
      setter({ address: line, lat, lng })
    } catch {
      /* keep the coordinates as a last resort */
    }
  }, [])

  const handleGetCurrentLocation = useCallback(async () => {
    setIsLocating(true)
    navigator.geolocation.getCurrentPosition(
      async (position) => {
        await applyPoint('pickup', position.coords.latitude, position.coords.longitude)
        setGeoDenied(false)
        setIsLocating(false)
      },
      () => {
        setIsLocating(false)
        setGeoDenied(true)
      },
      { enableHighAccuracy: true },
    )
  }, [applyPoint])

  const handleMapClick = useCallback((lat: number, lng: number) => {
    applyPoint(hasPickup ? 'destination' : 'pickup', lat, lng)
  }, [hasPickup, applyPoint])

  // Visual route line only. Distance, duration and the fare always come from the server.
  useEffect(() => {
    if (!hasPickup || !hasDest) {
      setRoutePath([])
      return
    }
    let cancelled = false
    MapService.getRoute(
      { lat: pickup.lat as number, lng: pickup.lng as number },
      { lat: dest.lat as number, lng: dest.lng as number },
    ).then((result) => {
      if (!cancelled) setRoutePath(result.points)
    })
    return () => { cancelled = true }
  }, [pickup.lat, pickup.lng, dest.lat, dest.lng, hasPickup, hasDest])

  // Price the trip with the same server engine the apps use
  useEffect(() => {
    setQuoteError(null)
    if (!hasPickup || !hasDest || vehicleTypes.length === 0) {
      setCityQuotes([])
      setIntercityQuotes({})
      setQuoting(false)
      return
    }
    let cancelled = false
    setQuoting(true)
    ;(async () => {
      try {
        if (mode === 'city') {
          const res = await estimateAll({
            pickupLat: pickup.lat as number,
            pickupLng: pickup.lng as number,
            destLat: dest.lat as number,
            destLng: dest.lng as number,
            isFemale,
          })
          if (cancelled) return
          setCityQuotes(res.data?.vehicle_types ?? [])
          setIntercityQuotes({})
        } else {
          const entries = await Promise.all(
            vehicleTypes.map(async (vt) => {
              const res = await estimateIntercity({
                pickupLat: pickup.lat as number,
                pickupLng: pickup.lng as number,
                destLat: dest.lat as number,
                destLng: dest.lng as number,
                vehicleTypeId: vt.id,
              })
              return [String(vt.id), res.data] as const
            }),
          )
          if (cancelled) return
          setIntercityQuotes(Object.fromEntries(entries))
          setCityQuotes([])
        }
      } catch (err) {
        if (cancelled) return
        const data = (err as { response?: { data?: { error_code?: string; message?: string } } })?.response?.data
        setQuoteError({ code: data?.error_code, message: data?.message ?? 'Could not price this trip. Check the two points and try again.' })
        setCityQuotes([])
        setIntercityQuotes({})
      } finally {
        if (!cancelled) setQuoting(false)
      }
    })()
    return () => { cancelled = true }
  }, [mode, pickup.lat, pickup.lng, dest.lat, dest.lng, vehicleTypes, isFemale, hasPickup, hasDest])

  // Between-governorate catalog, nearest cities first
  useEffect(() => {
    if (mode !== 'intercity') {
      setCatalog([])
      return
    }
    let cancelled = false
    getIntercityDestinations({ lat: pickup.lat, lng: pickup.lng })
      .then((res) => { if (!cancelled) setCatalog((res.data ?? []).slice(0, 8)) })
      .catch(() => { if (!cancelled) setCatalog([]) })
    return () => { cancelled = true }
  }, [mode, pickup.lat, pickup.lng])

  // Keep a valid ride type selected as quotes arrive
  useEffect(() => {
    const available = mode === 'city'
      ? cityQuotes.map((q) => String(q.vehicle_type_id))
      : Object.keys(intercityQuotes)
    if (available.length === 0) return
    if (!selectedVehicleType || !available.includes(selectedVehicleType)) {
      setSelectedVehicleType(available[0])
    }
  }, [mode, cityQuotes, intercityQuotes]) // eslint-disable-line react-hooks/exhaustive-deps

  const cityQuote = cityQuotes.find((q) => String(q.vehicle_type_id) === selectedVehicleType)
  const intercityQuote = selectedVehicleType ? intercityQuotes[selectedVehicleType] : undefined
  const activeQuote = mode === 'city' ? cityQuote : intercityQuote
  const approximate = mode === 'city' ? Boolean(cityQuote?.approximate) : Boolean(intercityQuote?.approximate)
  const canRequest = hasPickup && hasDest && Boolean(selectedVehicleType) && Boolean(activeQuote) && !quoting && !quoteError

  const fareFor = (vt: VehicleType): number | null => {
    if (mode === 'city') {
      const q = cityQuotes.find((row) => String(row.vehicle_type_id) === String(vt.id))
      return q ? q.fare : null
    }
    const q = intercityQuotes[String(vt.id)]
    return q ? q.fare : null
  }

  const handleRequestRide = async () => {
    if (!canRequest || !hasPickup || !hasDest || !selectedVehicleType) return

    // Re-price right before booking: if the server's price moved (routing provider recovered, surge
    // changed) show the new number instead of charging a price the rider never saw.
    try {
      const fresh = mode === 'city'
        ? await estimateAll({
            pickupLat: pickup.lat as number,
            pickupLng: pickup.lng as number,
            destLat: dest.lat as number,
            destLng: dest.lng as number,
            isFemale,
          }).then((res) => res.data?.vehicle_types?.find((q) => String(q.vehicle_type_id) === selectedVehicleType))
        : await estimateIntercity({
            pickupLat: pickup.lat as number,
            pickupLng: pickup.lng as number,
            destLat: dest.lat as number,
            destLng: dest.lng as number,
            vehicleTypeId: selectedVehicleType,
          }).then((res) => res.data)

      if (fresh && activeQuote && Math.abs(fresh.fare - activeQuote.fare) >= 1) {
        if (mode === 'city') {
          setCityQuotes((rows) => rows.map((row) =>
            String(row.vehicle_type_id) === selectedVehicleType ? { ...row, fare: fresh.fare, distance_km: fresh.distance_km, duration_min: fresh.duration_min } : row,
          ))
        } else {
          setIntercityQuotes((rows) => ({ ...rows, [selectedVehicleType]: fresh as IntercityEstimate }))
        }
        toast.warning(`The price is now ${formatCurrency(fresh.fare)}. Check it and tap again to book.`)
        return
      }
    } catch {
      // If the re-check itself fails, fall through: the server prices the ride anyway.
    }

    createRide.mutate(
      {
        pickup: { address: pickup.address, lat: pickup.lat, lng: pickup.lng },
        destination: { address: dest.address, lat: dest.lat, lng: dest.lng },
        vehicleTypeId: selectedVehicleType,
        payment_method: paymentMethod,
        female_driver_preferred: femaleDriverPreferred || undefined,
        trip_type: mode === 'intercity' ? 'intercity' : 'local',
      },
      {
        onSuccess: () => navigate('/rider/current-ride'),
        onError: (err: unknown) => {
          const data = (err as { response?: { data?: { message?: string } } })?.response?.data
          toast.error(data?.message || 'Could not request the ride. Please try again.')
        },
      },
    )
  }

  const handleOpenSaveDialog = (type: 'pickup' | 'destination') => {
    setSaveType(type)
    setSaveLabel('custom')
    const addr = type === 'pickup' ? pickup.address : dest.address
    setSaveName(addr.split('،')[0]?.split(',')[0]?.slice(0, 50) || (type === 'pickup' ? 'Pickup' : 'Destination'))
    setSaveError('')
    setSaveDialogOpen(true)
  }

  const handleSavePlace = async () => {
    if (!saveName.trim()) {
      setSaveError('Name is required')
      return
    }
    const point = saveType === 'pickup' ? pickup : dest
    if (point.lat == null || point.lng == null) {
      setSaveError('Pick a location first')
      return
    }
    try {
      await createSavedPlace.mutateAsync({
        label: saveLabel,
        name: saveName.trim(),
        address: point.address,
        latitude: point.lat,
        longitude: point.lng,
      })
      toast.success('Saved')
      setSaveDialogOpen(false)
    } catch {
      setSaveError('Could not save this place')
    }
  }

  const mapCenter = useMemo(() => {
    if (hasPickup) return { lat: pickup.lat as number, lng: pickup.lng as number }
    return DEFAULT_CENTER
  }, [hasPickup, pickup.lat, pickup.lng])

  const renderResults = (
    results: PlaceResult[],
    onPick: (r: PlaceResult) => void,
    loading: boolean,
  ) => {
    if (!loading && results.length === 0) return null
    return (
      <div className="absolute z-50 top-full mt-1 w-full bg-popover border rounded-lg shadow-lg max-h-64 overflow-y-auto">
        {loading && (
          <div className="flex items-center gap-2 px-4 py-3 text-sm text-muted-foreground">
            <Loader2 className="h-4 w-4 animate-spin" /> Searching…
          </div>
        )}
        {results.map((r) => (
          <button
            key={`${r.id}-${r.lat}-${r.lng}`}
            type="button"
            className="w-full text-left px-4 py-3 hover:bg-accent text-sm border-b last:border-0"
            onMouseDown={() => onPick(r)}
          >
            <p className="font-medium truncate">{r.name}</p>
            <p className="text-xs text-muted-foreground truncate">
              {r.address || `${r.lat.toFixed(4)}, ${r.lng.toFixed(4)}`}
            </p>
          </button>
        ))}
      </div>
    )
  }

  return (
    <div className="space-y-6 pb-24">
      <PageHeader
        title="Request a ride"
        description="We come to you anywhere in Cairo and Giza, or take you between governorates."
      />

      {geoDenied && !hasPickup && (
        <div className="bg-amber-50 border border-amber-200 rounded-lg p-3 text-sm text-amber-800">
          <p className="font-medium">Location is off</p>
          <p className="text-amber-700 mt-1">
            Turn on location, search for your pickup address, or tap the map to drop the pin.
          </p>
        </div>
      )}

      {/* Trip kind: two clear choices instead of a fixed list of boarding points */}
      <div className="grid gap-3 sm:grid-cols-2">
        {([
          { key: 'city' as Mode, icon: Car, title: 'Inside the city', desc: 'Cairo and Giza, door to door' },
          { key: 'intercity' as Mode, icon: Building2, title: 'Between governorates', desc: 'Alexandria, Hurghada, the coast and more' },
        ]).map((option) => {
          const Icon = option.icon
          const selected = mode === option.key
          return (
            <button
              key={option.key}
              type="button"
              onClick={() => setMode(option.key)}
              className={cn(
                'rounded-lg border-2 p-4 text-left transition-all',
                selected ? 'border-primary ring-2 ring-primary/20 bg-primary/5' : 'border-border hover:border-primary/50',
              )}
            >
              <div className="flex items-center gap-3">
                <div className={cn('h-10 w-10 rounded-full flex items-center justify-center', selected ? 'bg-primary text-primary-foreground' : 'bg-muted')}>
                  <Icon className="h-5 w-5" />
                </div>
                <div>
                  <p className="font-semibold">{option.title}</p>
                  <p className="text-xs text-muted-foreground">{option.desc}</p>
                </div>
              </div>
            </button>
          )
        })}
      </div>

      <Card>
        <CardContent className="p-5 space-y-4">
          <div className="space-y-1.5">
            <Label className="text-xs text-muted-foreground uppercase tracking-wider">Saved places</Label>
            <div className="flex flex-wrap gap-2">
              {savedPlacesLoading ? (
                <Skeleton className="h-8 w-24" />
              ) : savedPlacesList.length === 0 ? (
                <span className="text-xs text-muted-foreground italic">Save your home or work from here for one-tap pickup</span>
              ) : (
                savedPlacesList.map((place: SavedPlace) => (
                  <Button
                    key={place.id}
                    variant="outline"
                    size="sm"
                    className="text-xs h-8 gap-1.5"
                    onClick={() => {
                      setPickup({ address: place.address, lat: Number(place.latitude), lng: Number(place.longitude) })
                      toast.success(`Pickup: ${place.name}`)
                    }}
                  >
                    <Heart className="h-3.5 w-3.5 text-primary fill-primary" />
                    <span>{place.name}</span>
                  </Button>
                ))
              )}
            </div>
          </div>
          <Separator className="my-2" />

          <div className="space-y-2">
            <Label className="flex items-center gap-2">
              <MapPin className="h-4 w-4 text-primary" />
              Pickup
            </Label>
            <div className="flex gap-2 relative">
              <div className="flex-1 relative">
                <Input
                  value={pickup.address}
                  onChange={(e) => {
                    setPickup({ address: e.target.value, lat: null, lng: null })
                    pickupSearch.search(e.target.value)
                    setPickupOpen(true)
                  }}
                  onFocus={() => pickupSearch.results.length > 0 && setPickupOpen(true)}
                  onBlur={() => setTimeout(() => setPickupOpen(false), 200)}
                  placeholder="Search any street, building or landmark"
                  className="w-full pr-8"
                />
                {pickupSearch.loading && (
                  <div className="absolute right-3 top-1/2 -translate-y-1/2">
                    <Search className="h-4 w-4 animate-pulse text-muted-foreground" />
                  </div>
                )}
                {pickupOpen && renderResults(pickupSearch.results, (r) => {
                  setPickup({ address: r.name + (r.address ? `، ${r.address}` : ''), lat: r.lat, lng: r.lng })
                  setPickupOpen(false)
                  pickupSearch.clear()
                }, pickupSearch.loading)}
              </div>
              <Button variant="outline" size="icon" onClick={handleGetCurrentLocation} disabled={isLocating} title="Use my location">
                <Crosshair className={`h-4 w-4 ${isLocating ? 'animate-spin' : ''}`} />
              </Button>
              {hasPickup && (
                <Button variant="ghost" size="sm" className="shrink-0 gap-1 text-xs" onClick={() => handleOpenSaveDialog('pickup')}>
                  <Heart className="h-3 w-3" />
                  Save
                </Button>
              )}
            </div>
            {!hasPickup && pickup.address.trim().length > 1 && (
              <p className="text-xs text-muted-foreground">Pick a result from the list, or tap the map.</p>
            )}
          </div>

          <div className="space-y-2">
            <Label className="flex items-center gap-2">
              <MapPin className="h-4 w-4 text-destructive" />
              Destination
            </Label>
            <div className="relative">
              <Input
                value={dest.address}
                onChange={(e) => {
                  setDest({ address: e.target.value, lat: null, lng: null })
                  destSearch.search(e.target.value)
                  setDestOpen(true)
                }}
                onFocus={() => destSearch.results.length > 0 && setDestOpen(true)}
                onBlur={() => setTimeout(() => setDestOpen(false), 200)}
                placeholder={mode === 'city' ? 'Anywhere in Cairo or Giza' : 'Any city in Egypt, or tap the map'}
                className="w-full pr-8"
              />
              {destSearch.loading && (
                <div className="absolute right-3 top-1/2 -translate-y-1/2">
                  <Search className="h-4 w-4 animate-pulse text-muted-foreground" />
                </div>
              )}
              {destOpen && renderResults(destSearch.results, (r) => {
                setDest({ address: r.name + (r.address ? `، ${r.address}` : ''), lat: r.lat, lng: r.lng })
                setDestOpen(false)
                destSearch.clear()
              }, destSearch.loading)}
            </div>
            {hasDest && (
              <div className="flex justify-end">
                <Button variant="ghost" size="sm" className="gap-1 text-xs" onClick={() => handleOpenSaveDialog('destination')}>
                  <Heart className="h-3 w-3" />
                  Save destination
                </Button>
              </div>
            )}
          </div>

          {mode === 'intercity' && catalog.length > 0 && (
            <div className="space-y-2">
              <Label className="text-xs text-muted-foreground uppercase tracking-wider">Popular from here</Label>
              <div className="flex flex-wrap gap-2">
                {catalog.map((city) => (
                  <Button
                    key={city.name}
                    variant="outline"
                    size="sm"
                    className="h-8 gap-2 text-xs"
                    onClick={() => setDest({
                      address: `${city.name_ar}، ${city.governorate}`,
                      lat: city.lat,
                      lng: city.lng,
                    })}
                  >
                    <span>{city.name_ar}</span>
                    <span className="text-muted-foreground">{city.name}</span>
                    {city.approx_road_km != null && <span className="text-muted-foreground">~{city.approx_road_km} km</span>}
                  </Button>
                ))}
              </div>
              <p className="text-xs text-muted-foreground">Distance shown is approximate. The fare uses the real road distance.</p>
            </div>
          )}
        </CardContent>
      </Card>

      <Map
        key={`${pickup.lat ?? 'no'}-${pickup.lng ?? 'no'}-${dest.lat ?? 'no'}-${dest.lng ?? 'no'}`}
        center={mapCenter}
        zoom={12}
        height={350}
        onMapClick={handleMapClick}
        markers={[
          ...(hasPickup ? [{ lat: pickup.lat as number, lng: pickup.lng as number, color: 'green' as const, label: 'A' }] : []),
          ...(hasDest ? [{ lat: dest.lat as number, lng: dest.lng as number, color: 'red' as const, label: 'B' }] : []),
        ]}
        polyline={routePath.length > 0 ? routePath : undefined}
      />

      {activeQuote && (
        <div className="flex flex-wrap gap-4 justify-center text-sm">
          <div className="flex items-center gap-1.5 text-muted-foreground">
            <RouteIcon className="h-4 w-4" />
            <span>{activeQuote.distance_km.toFixed(1)} km</span>
          </div>
          <div className="flex items-center gap-1.5 text-muted-foreground">
            <Clock className="h-4 w-4" />
            <span>~{activeQuote.duration_min} min</span>
          </div>
          {approximate && (
            <Badge variant="outline" className="gap-1 text-amber-600 border-amber-300">
              <Info className="h-3 w-3" /> Approximate distance
            </Badge>
          )}
        </div>
      )}

      {quoteError && (
        <div className="bg-destructive/10 border border-destructive/30 rounded-lg p-4 space-y-2">
          <p className="font-medium text-destructive">{quoteError.message}</p>
          {quoteError.code === 'OUTSIDE_SERVICE_AREA' && mode === 'city' && (
            <Button size="sm" variant="outline" onClick={() => setMode('intercity')}>
              Book between governorates instead
            </Button>
          )}
          {quoteError.code === 'TRIP_TOO_SHORT_FOR_INTERCITY' && mode === 'intercity' && (
            <Button size="sm" variant="outline" onClick={() => setMode('city')}>
              Book it inside the city
            </Button>
          )}
        </div>
      )}

      <Card>
        <CardHeader>
          <CardTitle>Choose your ride</CardTitle>
          <CardDescription>
            {!hasPickup || !hasDest
              ? 'Set pickup and destination to see prices.'
              : quoting
                ? 'Calculating the price…'
                : mode === 'intercity'
                  ? 'One price for the whole car, from the road distance and time. No surge.'
                  : 'Priced by road distance and time.'}
          </CardDescription>
        </CardHeader>
        <CardContent>
          {vehicleTypesLoading ? (
            <div className="grid gap-3 sm:grid-cols-2">
              {Array.from({ length: 2 }).map((_, i) => <Skeleton key={i} className="h-40 rounded-lg" />)}
            </div>
          ) : vehicleTypes.length === 0 ? (
            <p className="text-sm text-muted-foreground text-center py-4">No ride types available</p>
          ) : (
            <div className="grid gap-3 sm:grid-cols-2">
              {vehicleTypes.map((vt) => {
                const Icon = vehicleIcons[vt.slug] ?? Car
                const isSelected = selectedVehicleType === String(vt.id)
                const fare = fareFor(vt)
                const typeQuote = mode === 'city'
                  ? cityQuotes.find((q) => String(q.vehicle_type_id) === String(vt.id))
                  : intercityQuotes[String(vt.id)]
                return (
                  <button
                    key={vt.id}
                    type="button"
                    onClick={() => setSelectedVehicleType(String(vt.id))}
                    disabled={!hasPickup || !hasDest || quoting}
                    className={cn(
                      'relative rounded-lg border-2 p-4 text-left transition-all',
                      isSelected ? 'border-primary ring-2 ring-primary/20 bg-primary/5' : 'border-border hover:border-primary/50',
                      (!hasPickup || !hasDest || quoting) && 'opacity-50 cursor-not-allowed',
                    )}
                  >
                    <div className="flex items-center gap-3 mb-3">
                      <div className={cn('h-12 w-12 rounded-full flex items-center justify-center', isSelected ? 'bg-primary text-primary-foreground' : 'bg-muted')}>
                        <Icon className="h-6 w-6" />
                      </div>
                      <div>
                        <p className="font-semibold text-lg">{vt.name}</p>
                        <p className="text-xs text-muted-foreground">{vt.description || `${vt.seating_capacity} seats`}</p>
                      </div>
                    </div>
                    {fare != null && (
                      <>
                        <Separator className="my-3" />
                        <div className="flex items-center justify-between">
                          <span className="text-xs text-muted-foreground">
                            {typeQuote ? `${typeQuote.distance_km.toFixed(0)} km · ${typeQuote.duration_min} min` : ''}
                          </span>
                          <span className="font-bold text-xl">{formatCurrency(fare)}</span>
                        </div>
                      </>
                    )}
                    {isSelected && (
                      <div className="absolute top-3 right-3 h-5 w-5 rounded-full bg-primary flex items-center justify-center">
                        <svg className="h-3 w-3 text-primary-foreground" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={3}>
                          <path strokeLinecap="round" strokeLinejoin="round" d="M4.5 12.75l6 6 9-13.5" />
                        </svg>
                      </div>
                    )}
                  </button>
                )
              })}
            </div>
          )}
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle>Pay the captain</CardTitle>
        </CardHeader>
        <CardContent>
          <div className="grid gap-3 sm:grid-cols-2">
            {PAYMENT_METHODS.map((pm) => {
              const Icon = pm.icon
              const isSelected = paymentMethod === pm.value
              return (
                <button
                  key={pm.value}
                  type="button"
                  onClick={() => setPaymentMethod(pm.value)}
                  className={cn(
                    'relative rounded-lg border-2 p-4 text-left transition-all',
                    isSelected ? 'border-primary ring-2 ring-primary/20 bg-primary/5' : 'border-border hover:border-primary/50',
                  )}
                >
                  <div className="flex items-center gap-3">
                    <div className={cn('h-10 w-10 rounded-full flex items-center justify-center', isSelected ? 'bg-primary text-primary-foreground' : 'bg-muted')}>
                      <Icon className="h-5 w-5" />
                    </div>
                    <div>
                      <p className="font-semibold">{pm.label}</p>
                      <p className="text-xs text-muted-foreground">{pm.desc}</p>
                    </div>
                  </div>
                  {isSelected && (
                    <div className="absolute top-3 right-3 h-5 w-5 rounded-full bg-primary flex items-center justify-center">
                      <svg className="h-3 w-3 text-primary-foreground" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={3}>
                        <path strokeLinecap="round" strokeLinejoin="round" d="M4.5 12.75l6 6 9-13.5" />
                      </svg>
                    </div>
                  )}
                </button>
              )
            })}
          </div>
          <p className="flex items-center gap-1.5 text-xs text-muted-foreground mt-3">
            <ShieldCheck className="h-3.5 w-3.5" />
            No card needed. The price you see is the price you pay.
          </p>
        </CardContent>
      </Card>

      {isFemale && hasPickup && hasDest && (
        <Card>
          <CardContent className="p-5">
            <div className="flex items-center justify-between">
              <div className="flex items-center gap-3">
                <div className="h-10 w-10 rounded-full bg-primary/10 flex items-center justify-center">
                  <Heart className="h-5 w-5 text-primary" />
                </div>
                <div>
                  <p className="font-medium">Female captain preferred</p>
                  <p className="text-xs text-muted-foreground">We look for a female captain first</p>
                </div>
              </div>
              <Switch checked={femaleDriverPreferred} onCheckedChange={setFemaleDriverPreferred} />
            </div>
          </CardContent>
        </Card>
      )}

      <Button
        size="lg"
        className="w-full gap-2"
        disabled={!canRequest || createRide.isPending}
        onClick={handleRequestRide}
      >
        {createRide.isPending ? (
          'Requesting…'
        ) : quoting ? (
          <><Loader2 className="h-5 w-5 animate-spin" /> Pricing…</>
        ) : (
          <><Navigation className="h-5 w-5" /> {activeQuote ? `Request for ${formatCurrency(activeQuote.fare)}` : 'Request ride'}</>
        )}
      </Button>

      <Dialog open={saveDialogOpen} onOpenChange={setSaveDialogOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Save {saveType === 'pickup' ? 'pickup' : 'destination'}</DialogTitle>
            <DialogDescription>Keep this place for one-tap booking next time.</DialogDescription>
          </DialogHeader>
          <div className="space-y-4 py-4">
            <div className="space-y-2">
              <Label>Label</Label>
              <Select value={saveLabel} onValueChange={setSaveLabel}>
                <SelectTrigger><SelectValue /></SelectTrigger>
                <SelectContent>
                  <SelectItem value="home">Home</SelectItem>
                  <SelectItem value="work">Work</SelectItem>
                  <SelectItem value="custom">Custom</SelectItem>
                </SelectContent>
              </Select>
            </div>
            <div className="space-y-2">
              <Label>Name <span className="text-destructive">*</span></Label>
              <Input value={saveName} onChange={(e) => setSaveName(e.target.value)} placeholder="e.g. My office" />
            </div>
            {saveError && <p className="text-sm text-destructive">{saveError}</p>}
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setSaveDialogOpen(false)}>Cancel</Button>
            <Button onClick={handleSavePlace} disabled={createSavedPlace.isPending}>
              {createSavedPlace.isPending ? 'Saving…' : 'Save'}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  )
}

import apiClient from './client'
import type {
  ApiResponse,
  PaginatedResponse,
  RideBrief,
  Ride,
  FareBreakdown,
  IntercityEstimate,
  IntercityDestination,
  VehicleQuote,
} from '../types'

export const getRides = (
  params?: Record<string, unknown>
): Promise<ApiResponse<PaginatedResponse<RideBrief>>> =>
  apiClient.get('/rides', { params }).then((r) => r.data)

export const getRide = (id: string): Promise<ApiResponse<Ride>> =>
  apiClient.get(`/rides/${id}`).then((r) => r.data)

const normalizeCreateRidePayload = (data: Record<string, unknown>) => {
  const pickup = data.pickup as Record<string, unknown> | undefined
  const destination = data.destination as Record<string, unknown> | undefined
  const payload: Record<string, unknown> = {
    pickup_latitude: (pickup?.lat as number) ?? data.pickupLat,
    pickup_longitude: (pickup?.lng as number) ?? data.pickupLng,
    pickup_address: (pickup?.address as string) ?? '',
    destination_latitude: (destination?.lat as number) ?? data.destinationLat,
    destination_longitude: (destination?.lng as number) ?? data.destinationLng,
    destination_address: (destination?.address as string) ?? '',
    vehicle_type_id: (data.vehicleTypeId as number | string) ?? data.vehicle_type_id,
    promo_code: data.promo_code as string | undefined,
  }
  if (data.female_driver_preferred !== undefined) {
    payload.female_driver_preferred = data.female_driver_preferred
  }
  if (data.payment_method !== undefined) {
    payload.payment_method = data.payment_method
  }
  // Inter-governorate trips: priced by the server from the destination coordinates
  if (data.trip_type !== undefined) {
    payload.trip_type = data.trip_type
  }
  return payload
}

export const createRide = (
  data: Record<string, unknown>
): Promise<ApiResponse<Ride>> =>
  apiClient.post('/rides', normalizeCreateRidePayload(data)).then((r) => r.data)

export const cancelRide = (
  id: string,
  cancellationReason?: string,
  cancellationReasonId?: number,
  cancellationComment?: string
): Promise<ApiResponse<Ride>> =>
  apiClient
    .post(`/rides/${id}/cancel`, {
      cancellation_reason: cancellationReason,
      cancellation_reason_id: cancellationReasonId,
      cancellation_comment: cancellationComment,
    })
    .then((r) => r.data)

const normalizeEstimateFareParams = (params: Record<string, unknown>) => {
  return {
    pickup_latitude: (params.pickupLat ?? params.pickup_latitude) as number,
    pickup_longitude: (params.pickupLng ?? params.pickup_longitude) as number,
    destination_latitude: (params.destinationLat ?? params.destLat ?? params.destination_latitude) as number,
    destination_longitude: (params.destinationLng ?? params.destLng ?? params.destination_longitude) as number,
    vehicle_type_id: (params.vehicleTypeId ?? params.vehicle_type_id) as number | string,
    distance: params.distance as number | undefined,
    duration: params.duration as number | undefined,
    pickup_distance: params.pickup_distance as number | undefined,
    fuel_price: params.fuel_price as number | undefined,
    fuel_consumption: params.fuel_consumption as number | undefined,
    surge_multiplier: params.surge_multiplier as number | undefined,
    is_peak: params.is_peak as boolean | undefined,
    is_night: params.is_night as boolean | undefined,
    is_female: params.is_female as boolean | undefined,
  }
}

export const estimateFare = (
  params: Record<string, unknown>
): Promise<ApiResponse<{ fare: number; breakdown: FareBreakdown }>> =>
  apiClient.post('/rides/estimate-fare', normalizeEstimateFareParams(params)).then((r) => r.data)

export const getCurrentRide = (): Promise<ApiResponse<Ride | null>> =>
  apiClient.get('/rides/current').then((r) => r.data)

export const getRecentCompletedPendingRating = (): Promise<ApiResponse<Ride | null>> =>
  apiClient.get('/rides/recent-completed-pending-rating').then((r) => r.data)

export const dismissCompleted = (rideId: string): Promise<ApiResponse<Ride>> =>
  apiClient.post(`/rides/${rideId}/dismiss-completed`).then((r) => r.data)

export const trackDriver = (
  driverId: string
): Promise<ApiResponse<{ latitude: number; longitude: number; bearing: number }>> =>
  apiClient.get(`/rides/track-driver/${driverId}`).then((r) => r.data)

export const acceptAnyDriver = (
  rideId: string
): Promise<ApiResponse<Ride>> =>
  apiClient.post(`/rides/${rideId}/accept-any-driver`).then((r) => r.data)

/** Inter-governorate quote: real road distance and the in-city formula, no route row needed. */
export const estimateIntercity = (params: {
  pickupLat: number
  pickupLng: number
  destLat: number
  destLng: number
  vehicleTypeId: string | number
}): Promise<ApiResponse<IntercityEstimate>> =>
  apiClient
    .post('/intercity/estimate', {
      pickup_latitude: params.pickupLat,
      pickup_longitude: params.pickupLng,
      destination_latitude: params.destLat,
      destination_longitude: params.destLng,
      vehicle_type_id: params.vehicleTypeId,
    })
    .then((r) => r.data)

/** The Egyptian city catalog with an approximate road distance from the pickup. */
export const getIntercityDestinations = (params: {
  lat?: number | null
  lng?: number | null
  q?: string
} = {}): Promise<ApiResponse<IntercityDestination[]>> =>
  apiClient
    .get('/intercity/destinations', {
      params: { lat: params.lat ?? undefined, lng: params.lng ?? undefined, q: params.q || undefined },
    })
    .then((r) => r.data)

/** Every active ride type in one call: fare, distance, duration, pickup ETA and nearby cars. */
export const estimateAll = (params: {
  pickupLat: number
  pickupLng: number
  destLat: number
  destLng: number
  isFemale?: boolean
}): Promise<ApiResponse<{ vehicle_types: VehicleQuote[] }>> =>
  apiClient
    .post('/rides/estimate-all', {
      pickup_latitude: params.pickupLat,
      pickup_longitude: params.pickupLng,
      destination_latitude: params.destLat,
      destination_longitude: params.destLng,
      is_female: params.isFemale ?? false,
    })
    .then((r) => r.data)

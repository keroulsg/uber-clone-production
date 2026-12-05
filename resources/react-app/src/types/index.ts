export type RideStatus = 'pending' | 'searching_driver' | 'driver_assigned' | 'driver_arrived' | 'ride_started' | 'ride_completed' | 'completed' | 'cancelled'

export type DriverStatus = 'pending' | 'approved' | 'rejected' | 'suspended'

export type VehicleStatus = 'pending' | 'approved' | 'rejected' | 'active' | 'maintenance' | 'retired'

export type PaymentStatus = 'pending' | 'completed' | 'failed' | 'refunded'

export type TicketPriority = 'low' | 'medium' | 'high' | 'urgent'

export type TicketStatus = 'open' | 'in_progress' | 'resolved' | 'closed'

export interface UserBrief {
  id: string
  name: string
  phone?: string
  avatarUrl?: string
  rating?: number
}

export interface User {
  id: string
  name: string
  email: string
  phone: string
  address?: string
  city?: string
  gender?: string
  avatarUrl?: string
  isActive: boolean
  roles: string[]
  emailVerifiedAt?: string
  phoneVerifiedAt?: string
  createdAt: string
  blockedAt?: string | null
  blockedById?: string | null
  blockReason?: string | null
}

export interface UserBanHistoryEntry {
  id: number
  user_id: number
  action: 'blocked' | 'unblocked'
  reason: string | null
  acted_by: { id: number; name: string } | null
  auto_blocked: boolean
  created_at: string
}

export interface AuthResponse {
  user: User
  token: string
}

export interface DriverBrief {
  id: string
  user: UserBrief
  averageRating: number
  totalRides: number
  gender?: string
  profilePhotoUrl?: string
  vehicle?: VehicleBrief
}

export interface Driver {
  id: string
  userId: string
  user: User
  licenseNumber?: string
  isOnline: boolean
  isApproved: boolean
  isVerified: boolean
  status: DriverStatus
  averageRating: number
  totalRides: number
  totalEarnings: number
  currentBalance: number
  acceptanceRate: number
  completionRate: number
  vehicle?: Vehicle
  profilePhotoUrl?: string
  licenseFrontImage?: string
  licenseBackImage?: string
  identityFrontImage?: string
  identityBackImage?: string
  criminalRecord?: string
  verificationDocument?: Record<string, string>
  address?: string
  city?: string
  state?: string
  latitude?: number
  longitude?: number
  createdAt: string
}

export interface Rider {
  id: string
  userId: string
  user: User
  gender?: string
  totalRides: number
  totalSpent: number
  averageRating: number
  createdAt: string
}

export interface VehicleType {
  id: string
  name: string
  slug: string
  description?: string
  icon?: string
  base_fare: number
  per_km_rate: number
  per_minute_rate: number
  minimum_fare: number
  cancellation_fee: number
  seating_capacity: number
  image_url?: string
  is_active: boolean
}

export interface VehicleBrief {
  id: string
  make: string
  model: string
  year: number
  color: string
  licensePlate: string
  imageUrl?: string
  vehicleType?: VehicleType
}

export interface Vehicle {
  id: string
  driverId: string
  make: string
  model: string
  year: number
  color: string
  licensePlate: string
  registrationNumber?: string
  vehicleType: VehicleType
  features?: string[]
  status: VehicleStatus
  isActive: boolean
  imageUrl?: string
  createdAt: string
}

export interface FareBreakdown {
  base: number
  distance: number
  time: number
  fuel_cost?: number
  surge: number
  surge_multiplier?: number
  night: number
  peak: number
  discount: number
  promo: number
  waiting: number
  toll: number
  cancellation: number
  total: number
}

export interface Ride {
  id: string
  bookingId: string
  rider: UserBrief
  driver?: DriverBrief
  vehicle?: VehicleBrief
  vehicleType: VehicleType
  pickup: { address: string; lat: number; lng: number }
  destination: { address: string; lat: number; lng: number }
  status: RideStatus
  estimatedDistance?: number
  estimatedDuration?: number
  estimatedFare: number
  actualDistance?: number
  actualDuration?: number
  actualFare?: number
  surge_multiplier?: number
  fareBreakdown: FareBreakdown
  paymentMethod?: string
  paymentStatus: PaymentStatus
  routePolyline?: string
  createdAt: string
  pickedUpAt?: string
  droppedAt?: string
  completedAt?: string
  cancelledAt?: string
  cancelledBy?: string
  cancellationReason?: string
  cancellationReasonId?: string
  cancellationComment?: string
  femaleDriverPreferred?: boolean
  femaleDriverUnavailable?: boolean
  fallbackAvailable?: boolean
  fallbackToAnyDriverAccepted?: boolean
  driverRated: boolean
  riderRated: boolean
}

export interface RideBrief {
  id: string
  bookingId: string
  rider?: UserBrief
  driver?: DriverBrief
  vehicle?: VehicleBrief
  vehicleType?: VehicleType
  pickup: { address: string; lat: number; lng: number }
  destination: { address: string; lat: number; lng: number }
  status: RideStatus
  estimatedDistance?: number
  estimatedDuration?: number
  estimatedFare: number
  actualDistance?: number
  actualDuration?: number
  actualFare?: number
  paymentMethod?: string
  paymentStatus?: string
  driverRated: boolean
  riderRated: boolean
  createdAt: string
  completedAt?: string
  cancelledAt?: string
  cancelledBy?: string
  cancellationReason?: string
  cancellationReasonId?: string
  cancellationComment?: string
}

export interface Payment {
  id: string
  rideId: string
  amount: number
  platformFee: number
  driverAmount: number
  taxAmount: number
  currency: string
  paymentMethod?: string
  status: string
  transactionId?: string
  paidAt?: string
  refundedAt?: string
  rider?: UserBrief
  driver?: UserBrief
  appliedCommissionRate?: number
  companyCommission?: number
  driver_amount?: number
  platform_fee?: number
  payment_method?: string
  transaction_id?: string
}

export interface Transaction {
  id: string
  type: 'credit' | 'debit'
  amount: number
  balanceBefore: number
  balanceAfter: number
  description?: string
  referenceType?: string
  referenceId?: string
  status: string
  createdAt: string
}

export interface Wallet {
  id: string
  balance: number
  currency: string
  isActive: boolean
  lastTransactionAt?: string
}

export interface Rating {
  id: string
  rideId: string
  rater: UserBrief
  ride?: { bookingId?: string }
  rating: number
  comment?: string
  createdAt: string
}

export interface TicketMessage {
  id: string
  user: UserBrief
  message: string
  isStaff: boolean
  createdAt: string
  readAt?: string
}

export interface Ticket {
  id: string
  ticketId: string
  user: UserBrief
  subject: string
  message: string
  priority: TicketPriority
  status: TicketStatus
  category?: string
  assignedTo?: UserBrief
  createdAt: string
  resolvedAt?: string
  messages: TicketMessage[]
}

export interface Notification {
  id: string
  type: string
  title: string
  message: string
  data: any
  readAt?: string
  createdAt: string
}

export interface DashboardStats {
  totalUsers: number
  totalDrivers: number
  totalRides: number
  activeDrivers: number
  onlineRiders: number
  todayRevenue: number
  weeklyRevenue: number
  monthlyRevenue: number
  totalRevenue: number
  growthPercentages: {
    users: number
    drivers: number
    rides: number
    revenue: number
  }
}

export interface ChartData {
  labels: string[]
  datasets: {
    label: string
    data: number[]
    color: string
  }[]
}

export interface PaginatedResponse<T> {
  data: T[]
  meta: {
    currentPage: number
    lastPage: number
    perPage: number
    total: number
    from: number
    to: number
  }
}

export interface ApiResponse<T> {
  success: boolean
  message: string
  data: T
  trace_id?: string
  service?: string
}

export interface CancellationReason {
  id: string
  reason: string
}

export interface SavedPlace {
  id: string
  label: 'home' | 'work' | 'custom'
  name: string
  address: string
  latitude: number
  longitude: number
  isFavorite: boolean
  createdAt: string
}

export interface UserSettings {
  notifications: {
    pushRideUpdates: boolean
    smsRideUpdates: boolean
    emailRideUpdates: boolean
    pushPromotions: boolean
    emailPromotions: boolean
    soundEnabled: boolean
    notificationVolume?: number
  }
  preferredVehicle: string
  language: string
  appearance: string
}


/** One address search hit from /places/search (saved place, recent destination or provider result). */
export interface PlaceResult {
  id: string
  name: string
  address: string
  lat: number
  lng: number
  type?: string | null
  source?: string
}

/** /places/reverse: one readable line plus the exact pin. */
export interface ReverseGeocode {
  name: string
  address: string
  label: string
  lat: number
  lng: number
}

/** /intercity/estimate: fare from the real road distance, same formula as an in-city trip. */
export interface IntercityEstimate {
  fare: number
  distance_km: number
  duration_min: number
  route_provider: string
  price_source: string
  approximate: boolean
  vehicle_type_id: number
  destination: { lat: number; lng: number; name?: string | null }
  breakdown: FareBreakdown
}

/** One row of the Egyptian destination catalog. */
export interface IntercityDestination {
  name: string
  name_ar: string
  governorate: string
  lat: number
  lng: number
  approx_road_km: number | null
}


/** One ride-type card from /rides/estimate-all. */
export interface VehicleQuote {
  vehicle_type_id: number
  name: string
  slug: string
  seating_capacity: number
  fare: number
  distance_km: number
  duration_min: number
  route_provider: string
  approximate: boolean
  surge_multiplier: number
  eta_min: number | null
  nearby_drivers: number
  negotiation?: { min: number; max: number; suggested?: number }
}

export interface RoutePoint {
  lat: number
  lng: number
}

export interface ApiErrorResponse {
  success: false
  message?: string
  error: {
    code: string
    message: string
    details?: Record<string, string[]>
    status: number
  }
  trace_id?: string
  service?: string
}

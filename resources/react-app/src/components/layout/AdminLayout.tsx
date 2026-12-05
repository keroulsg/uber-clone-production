import { APP_NAME } from '@/lib/constants'
import { useState } from 'react'
import { Outlet, Link, useLocation, useNavigate } from 'react-router-dom'
import {
  LayoutDashboard, Car, Users, UserCircle, Truck, CreditCard,
  BarChart3, LifeBuoy, Hexagon, Map as MapIcon, Landmark, Route as RouteIcon, Bell, Settings, Menu, ChevronDown, Calculator, ToggleLeft, HeartHandshake, PhoneCall,
} from 'lucide-react'
import { cn } from '@/lib/utils'
import { Button } from '@/components/ui/button'
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar'
import { Badge } from '@/components/ui/badge'
import {
  DropdownMenu, DropdownMenuContent, DropdownMenuItem,
  DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu'
import { Sheet, SheetContent } from '@/components/ui/sheet'
import {
  Breadcrumb, BreadcrumbItem, BreadcrumbLink,
  BreadcrumbList, BreadcrumbSeparator,
} from '@/components/ui/breadcrumb'
import { getInitials } from '@/lib/utils'
import { useLogout } from '@/hooks/useAuth'
import { useAuthStore } from '@/stores/authStore'
import { NotificationBell } from '@/components/common/NotificationBell'
import { useUnreadCount, useMarkAllAsRead, useMarkAsRead, useNotifications } from '@/hooks/useNotifications'
import { queryClient } from '@/lib/queryClient'

const navItems = [
  { icon: LayoutDashboard, label: 'Dashboard', href: '/admin' },
  { icon: Car, label: 'Rides', href: '/admin/rides' },
  { icon: Users, label: 'Drivers', href: '/admin/drivers' },
  { icon: UserCircle, label: 'Riders', href: '/admin/riders' },
  { icon: Truck, label: 'Vehicles', href: '/admin/vehicles' },
  { icon: CreditCard, label: 'Payments', href: '/admin/payments' },
  { icon: Hexagon, label: 'Demand hexes', href: '/admin/hex-zones' },
  { icon: RouteIcon, label: 'Intercity', href: '/admin/intercity' },
  { icon: MapIcon, label: 'Tourism and VIP', href: '/admin/tours' },
  { icon: Landmark, label: 'Finance and compliance', href: '/admin/finance-ops' },
  { icon: Landmark, label: 'InstaPay disputes', href: '/admin/instapay' },
  { icon: Landmark, label: 'Bonuses and loyalty', href: '/admin/rewards' },
  { icon: HeartHandshake, label: 'Women and children', href: '/admin/women-mode' },
  { icon: PhoneCall, label: 'Calls and captain checks', href: '/admin/safety' },
  { icon: BarChart3, label: 'Reports', href: '/admin/reports' },
  { icon: LifeBuoy, label: 'Support', href: '/admin/support' },
  { icon: Bell, label: 'Notifications', href: '/admin/notifications' },
  { icon: Calculator, label: 'Pricing Calculator', href: '/admin/pricing-calculator' },
  { icon: ToggleLeft, label: 'Features', href: '/admin/features' },
  { icon: Settings, label: 'Settings', href: '/admin/settings' },
]

export function AdminLayout() {
  const [isSidebarOpen, setIsSidebarOpen] = useState(false)
  const location = useLocation()
  const navigate = useNavigate()
  const logout = useLogout()
  const { user, isAuthenticated } = useAuthStore()
  const { data: notifData, isLoading: notifLoading, isError: notifError } = useNotifications(undefined, { enabled: isAuthenticated })
  const { data: unreadCount } = useUnreadCount({ enabled: isAuthenticated })
  const markAllAsRead = useMarkAllAsRead()
  const markAsRead = useMarkAsRead()
  const notifications = notifData?.data?.data ?? []

  if (!user) return null

  const sidebar = (
    <div className="flex flex-col h-full bg-card border-r">
      <div className="flex items-center h-16 px-6 border-b">
        <Link to="/admin" className="flex items-center gap-2">
          <div className="h-8 w-8 rounded-lg bg-[#0B0B0F] border-2 border-[#8A1424] flex items-center justify-center">
            <span className="text-brand font-bold">G</span>
          </div>
          <span className="font-bold text-xl whitespace-nowrap text-brand">{APP_NAME}</span>
          <Badge variant="secondary" className="ml-1">Admin</Badge>
        </Link>
      </div>

      <nav className="flex-1 py-4 px-3 space-y-1 overflow-y-auto">
        {navItems.map((item) => {
          const isActive = location.pathname === item.href || location.pathname.startsWith(item.href + '/')
          const Icon = item.icon
          return (
            <Link
              key={item.href}
              to={item.href}
              onClick={() => setIsSidebarOpen(false)}
              className={cn(
                'flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm font-medium transition-colors',
                isActive
                  ? 'bg-primary/10 text-primary'
                  : 'text-muted-foreground hover:bg-accent hover:text-accent-foreground'
              )}
            >
              <Icon className="h-5 w-5 shrink-0" />
              <span>{item.label}</span>
            </Link>
          )
        })}
      </nav>

      <div className="border-t p-4">
        <div className="flex items-center gap-3">
          <Avatar className="h-9 w-9">
            <AvatarImage src={user.avatarUrl} />
            <AvatarFallback>{getInitials(user.name)}</AvatarFallback>
          </Avatar>
          <div className="flex-1 min-w-0">
            <p className="text-sm font-medium truncate">{user.name}</p>
            <p className="text-xs text-muted-foreground">{user.roles[0]}</p>
          </div>
        </div>
      </div>
    </div>
  )

  return (
    <div className="flex min-h-screen bg-background">
      <aside className="hidden lg:flex lg:flex-col w-64 fixed inset-y-0 z-30">
        {sidebar}
      </aside>

      <Sheet open={isSidebarOpen} onOpenChange={setIsSidebarOpen}>
        <SheetContent side="left" className="p-0 w-72">
          {sidebar}
        </SheetContent>
      </Sheet>

      <div className="flex-1 min-w-0 lg:pl-64">
        <header className="sticky top-0 z-20 flex items-center h-16 px-4 sm:px-6 border-b bg-background/95 backdrop-blur supports-[backdrop-filter]:bg-background/60">
          <Button variant="ghost" size="icon" className="lg:hidden mr-3" onClick={() => setIsSidebarOpen(true)}>
            <Menu className="h-5 w-5" />
          </Button>

          <Breadcrumb>
            <BreadcrumbList>
              <BreadcrumbItem>
                <BreadcrumbLink href="/admin">Dashboard</BreadcrumbLink>
              </BreadcrumbItem>
              <BreadcrumbSeparator />
              <BreadcrumbItem>
                <BreadcrumbLink href={location.pathname}>
                  {navItems.filter(i => location.pathname === i.href || location.pathname.startsWith(i.href + '/')).sort((a, b) => b.href.length - a.href.length)[0]?.label ?? 'Page'}
                </BreadcrumbLink>
              </BreadcrumbItem>
            </BreadcrumbList>
          </Breadcrumb>

          <div className="ml-auto flex items-center gap-3">
            <NotificationBell
              notifications={notifications}
              unreadCount={unreadCount ?? 0}
              onMarkAllRead={() => markAllAsRead.mutate()}
              onMarkAsRead={(id) => markAsRead.mutate(id)}
              viewAllHref="/admin/notifications"
              isLoading={notifLoading}
              isError={notifError}
            />
            <DropdownMenu>
              <DropdownMenuTrigger asChild>
                <Button variant="ghost" className="flex items-center gap-2 h-9 px-2">
                  <Avatar className="h-8 w-8">
                    <AvatarImage src={user.avatarUrl} />
                    <AvatarFallback>{getInitials(user.name)}</AvatarFallback>
                  </Avatar>
                  <span className="hidden md:inline text-sm font-medium">{user.name}</span>
                  <ChevronDown className="h-4 w-4 text-muted-foreground" />
                </Button>
              </DropdownMenuTrigger>
              <DropdownMenuContent align="end" className="w-56">
                <DropdownMenuLabel>
                  <div className="flex flex-col">
                    <span>{user.name}</span>
                    <span className="text-xs font-normal text-muted-foreground">{user.email}</span>
                  </div>
                </DropdownMenuLabel>
                <DropdownMenuSeparator />
                <DropdownMenuItem asChild><Link to="/admin/profile">Profile</Link></DropdownMenuItem>
                <DropdownMenuItem asChild><Link to="/admin/settings">Settings</Link></DropdownMenuItem>
                <DropdownMenuSeparator />
                <DropdownMenuItem className="text-destructive" onClick={() => { queryClient.cancelQueries(); queryClient.clear(); logout.mutate(undefined, { onSettled: () => navigate('/login', { replace: true }) }) }}>Logout</DropdownMenuItem>
              </DropdownMenuContent>
            </DropdownMenu>
          </div>
        </header>

        <main className="p-6">
          <Outlet />
        </main>
      </div>
    </div>
  )
}

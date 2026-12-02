import { APP_NAME, APP_NAME_AR } from '@/lib/constants'
import { Link, Outlet } from 'react-router-dom'
import { cn } from '@/lib/utils'

interface GuestLayoutProps {
  children?: React.ReactNode
  showBackground?: boolean
}

export function GuestLayout({ children, showBackground = true }: GuestLayoutProps) {
  return (
    <div className="relative flex min-h-screen">
      {showBackground && (
        <div className="hidden lg:flex lg:w-1/2 bg-gradient-to-br from-[#0B0B0F] via-[#2a0a10] to-primary flex-col justify-center items-center p-12 text-primary-foreground relative overflow-hidden">
          <div className="absolute inset-0 bg-grid-white/10 [mask-image:radial-gradient(ellipse_at_center,transparent_20%,black)]" />
          <div className="relative z-10 text-center max-w-md">
            <div className="h-16 w-16 rounded-2xl bg-[#0B0B0F] border-2 border-[#8A1424] flex items-center justify-center mx-auto mb-6">
              <span className="text-3xl font-bold text-brand">ت</span>
            </div>
            <h1 className="text-4xl font-bold mb-4">Welcome to {APP_NAME}</h1>
            <p className="text-lg text-primary-foreground/80">
              Your reliable ride-hailing platform. Fast, safe, and affordable transportation at your fingertips.
            </p>
          </div>
        </div>
      )}

      <div className={cn(
        'flex-1 flex flex-col justify-center items-center p-8',
        !showBackground && 'w-full'
      )}>
        <div className="w-full max-w-sm">
          <div className="flex justify-center mb-8 lg:hidden">
            <Link to="/" className="flex items-center gap-2">
              <div className="h-10 w-10 rounded-xl bg-[#0B0B0F] border-2 border-[#8A1424] flex items-center justify-center">
                <span className="text-brand font-bold text-lg">ت</span>
              </div>
              <span className="font-bold text-2xl whitespace-nowrap text-brand">{APP_NAME_AR} <span className="font-normal opacity-70">{APP_NAME}</span></span>
            </Link>
          </div>
          {children ?? <Outlet />}
        </div>
      </div>
    </div>
  )
}

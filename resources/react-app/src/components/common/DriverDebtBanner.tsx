import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { AlertTriangle, Lock } from 'lucide-react'
import { getDriverDebt } from '@/api/drivers'
import { formatCurrency } from '@/lib/utils'

/** Shows at the top of every driver page: a warning from 70% of the limit, a lock notice at the limit. */
export function DriverDebtBanner() {
  const { data } = useQuery({
    queryKey: ['driver', 'debt'],
    queryFn: () => getDriverDebt(),
    refetchInterval: 60_000,
  })
  const debt = data?.data
  if (!debt || (!debt.locked && !debt.warning)) return null

  const locked = debt.locked
  return (
    <div
      role="alert"
      className={
        'mb-4 rounded-lg border p-4 text-sm flex items-start gap-3 ' +
        (locked ? 'border-red-300 bg-red-50 text-red-800' : 'border-amber-300 bg-amber-50 text-amber-800')
      }
    >
      {locked ? <Lock className="h-5 w-5 mt-0.5 shrink-0" /> : <AlertTriangle className="h-5 w-5 mt-0.5 shrink-0" />}
      <div className="flex-1">
        {locked ? (
          <p className="font-semibold">Your account is locked from receiving rides until you pay the company dues.</p>
        ) : (
          <p className="font-semibold">You are close to the debt limit ({Math.round(debt.percent_used)}% used).</p>
        )}
        <p className="mt-1">
          You owe {formatCurrency(debt.outstanding)} of a {formatCurrency(debt.limit)} limit.
          {!locked && <> {formatCurrency(debt.remaining_before_lock)} left before your account locks.</>}
        </p>
        <Link to="/driver/wallet" className="mt-2 inline-block font-medium underline">Pay with InstaPay</Link>
      </div>
    </div>
  )
}

<?php

namespace App\Services\Payments;

use App\Models\Ride;

/**
 * The slot a card (or any online) payment provider plugs into.
 *
 * Nothing implements this yet on purpose: there is no gateway account, and the launch scope is
 * cash plus the captain's InstaPay number. When a provider is chosen (Paymob, Fawry, Stripe...),
 * write a class implementing this interface, bind it as a singleton in a service provider, and
 * the card option in PaymentMethods::enabled() starts working with no other change.
 */
interface PaymentGateway
{
    /** Short code the apps and the database see, e.g. "paymob". */
    public function code(): string;

    /**
     * Charge a ride. Implementations must be idempotent on the ride id: a retried request
     * must not charge twice.
     *
     * @return array{status: string, reference: string, redirect_url?: string|null}
     */
    public function charge(Ride $ride, float $amount, string $currency = 'EGP'): array;

    /** Reverse a charge, fully or in part. */
    public function refund(string $reference, float $amount): bool;
}

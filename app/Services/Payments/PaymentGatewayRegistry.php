<?php

namespace App\Services\Payments;

/**
 * Holds the online payment provider, if one is ever bound.
 *
 * No provider ships with the app. To add one: implement PaymentGateway, then in a service
 * provider call PaymentGatewayRegistry::register($gateway). Until then hasActiveGateway() is
 * false and the card method stays unavailable however the admin flips the switch.
 */
class PaymentGatewayRegistry
{
    private static ?PaymentGateway $gateway = null;

    public static function register(PaymentGateway $gateway): void
    {
        self::$gateway = $gateway;
    }

    public static function gateway(): ?PaymentGateway
    {
        return self::$gateway;
    }

    public static function hasActiveGateway(): bool
    {
        return self::$gateway !== null;
    }
}

<?php

namespace App\Services\Payments;

use App\Models\Setting;
use App\Services\Settings\PlatformSettings;

/**
 * Which payment methods the apps may offer right now.
 *
 * Launch scope: cash and the captain's InstaPay number. The wallet stays off until a funded
 * wallet exists, and the card slot is here for the day a gateway is connected: nothing else in
 * the code has to change, only a provider implementing PaymentGateway is registered.
 */
class PaymentMethods
{
    public const CASH = 'cash';

    public const INSTAPAY = 'instapay';

    public const WALLET = 'wallet';

    public const CARD = 'card';

    /** Methods a rider may choose at booking. */
    public static function available(): array
    {
        return array_values(array_filter(
            [self::CASH, self::INSTAPAY, self::WALLET, self::CARD],
            fn (string $method) => self::enabled($method)
        ));
    }

    public static function enabled(string $method): bool
    {
        return match ($method) {
            self::CASH => PlatformSettings::bool('payments_cash_enabled'),
            self::INSTAPAY => PlatformSettings::bool('payments_instapay_enabled'),
            self::WALLET => PlatformSettings::bool('payments_wallet_enabled')
                && (bool) (Setting::cached('wallet_payments_enabled', true) ?? true),
            self::CARD => PlatformSettings::bool('payments_card_enabled') && app(PaymentGatewayRegistry::class)->hasActiveGateway(),
            default => false,
        };
    }

    /**
     * What the apps show on the payment sheet. `available` is the only field they act on;
     * `needs` explains why a method is off, so support can answer without reading the code.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function forApps(): array
    {
        return [
            [
                'code' => self::CASH,
                'label' => 'Cash',
                'label_ar' => 'كاش',
                'available' => self::enabled(self::CASH),
                'needs' => null,
                'description' => 'Pay the captain in cash when the trip ends.',
                'description_ar' => 'تدفع للكابتن كاش في آخر الرحلة.',
            ],
            [
                'code' => self::INSTAPAY,
                'label' => 'InstaPay',
                'label_ar' => 'إنستاباي',
                'available' => self::enabled(self::INSTAPAY),
                'needs' => null,
                'description' => 'Send the fare to the captain\'s InstaPay number and confirm it in the app.',
                'description_ar' => 'تحوّل الأجرة على رقم إنستاباي الكابتن وتأكدها في التطبيق.',
            ],
            [
                'code' => self::WALLET,
                'label' => 'Wallet',
                'label_ar' => 'المحفظة',
                'available' => self::enabled(self::WALLET),
                'needs' => 'A funded wallet. Top-ups need a payment gateway, so the wallet is off.',
                'description' => 'Pay from a balance inside the app.',
                'description_ar' => 'تدفع من رصيد جوه التطبيق.',
            ],
            [
                'code' => self::CARD,
                'label' => 'Card',
                'label_ar' => 'كارت',
                'available' => self::enabled(self::CARD),
                'needs' => 'A card gateway account (none is connected).',
                'description' => 'Pay with a bank card.',
                'description_ar' => 'تدفع بكارت بنكي.',
            ],
        ];
    }
}

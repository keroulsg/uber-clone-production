<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\Vehicle;
use App\Models\VehicleType;

class FareCalculationService
{
    public function calculateEstimatedFare(
        VehicleType $vehicleType,
        float $distanceKm,
        int $durationMin,
        ?Vehicle $vehicle = null,
        ?float $pickupDistanceKm = null,
        float $surgeMultiplier = 1.0,
        bool $isPeak = false,
        bool $isNight = false,
        bool $isFemaleDriver = false,
        ?float $userFuelPrice = null,
        ?float $userFuelConsumption = null,
    ): array {
        $fuelPrice = $userFuelPrice ?? (float) (Setting::cached('default_fuel_price', 20));
        $fuelConsumption = $userFuelConsumption ?? (float) (Setting::cached('default_fuel_consumption', 8.5));
        $totalDriverDistance = ($pickupDistanceKm ?? 0) + $distanceKm;
        $fuelCost = $this->calculateFuelCost($totalDriverDistance, $fuelPrice, $fuelConsumption);
        $classMultiplier = $this->getVehicleClassMultiplier($vehicle?->vehicle_class);

        $vehicleTypeCommissionRate = $vehicleType->commission_rate
            ? (float) $vehicleType->commission_rate / 100
            : $this->getCommissionRate($pickupDistanceKm);

        $baseFare = (float) $vehicleType->base_fare;
        $distanceFare = $distanceKm * (float) $vehicleType->per_km_rate;
        $timeFare = $durationMin * (float) $vehicleType->per_minute_rate;

        $coreFare = $baseFare + $distanceFare + $timeFare;

        $pickupCompensation = 0;
        if ($pickupDistanceKm !== null && $pickupDistanceKm > 2) {
            $excessKm = $pickupDistanceKm - 2;
            if ($pickupDistanceKm <= 5) {
                $pickupComp = (float) (Setting::cached('pickup_comp_rate_2_5', 3));
                $pickupCompensation = round($excessKm * $pickupComp, 2);
            } else {
                $pickupComp = (float) (Setting::cached('pickup_comp_rate_5_plus', 5));
                $pickupCompensation = round($excessKm * $pickupComp, 2);
            }
        }

        $subtotal = $coreFare + $pickupCompensation;

        if ($userFuelPrice === null && $userFuelConsumption === null) {
            $subtotal = ($subtotal + $fuelCost) * $classMultiplier;
        } else {
            $subtotal = $subtotal * $classMultiplier;
        }
        $subtotal = round($subtotal, 2);

        $totalFare = round(max($subtotal, (float) $vehicleType->minimum_fare), 2);

        if ($surgeMultiplier > 1.0) {
            $totalFare = round($totalFare * $surgeMultiplier, 2);
        }

        if ($isPeak) {
            $peakRate = (float) (Setting::cached('peak_surcharge_rate', 10));
            $totalFare = round($totalFare * (1 + $peakRate / 100), 2);
        }

        if ($isNight) {
            $nightRate = (float) (Setting::cached('night_surcharge_rate', 15));
            $totalFare = round($totalFare * (1 + $nightRate / 100), 2);
        }

        $femaleSurcharge = 0;
        if ($isFemaleDriver) {
            $femaleRate = (float) (Setting::cached('female_driver_surcharge_rate', 10));
            $minSurcharge = (float) (Setting::cached('female_minimum_surcharge', 10));
            $femaleSurcharge = round(max($totalFare * $femaleRate / 100, $minSurcharge), 2);
            $totalFare = round($totalFare + $femaleSurcharge, 2);
            $femaleCommRate = (float) (Setting::cached('female_commission_rate', 12));
            $vehicleTypeCommissionRate = $femaleCommRate / 100;
        }

        $finalFare = round($totalFare, 2);
        $companyCommission = round($finalFare * $vehicleTypeCommissionRate, 2);
        $driverAmount = round($finalFare - $companyCommission, 2);

        $minDriverProfit = (float) (Setting::cached('minimum_driver_profit', 20));
        $netDriverEarning = round($driverAmount - $fuelCost, 2);
        if ($netDriverEarning < $minDriverProfit && $userFuelPrice !== null) {
            $shortfall = round($minDriverProfit - $netDriverEarning, 2);
            $finalFare = round($finalFare + $shortfall, 2);
            $companyCommission = round($finalFare * $vehicleTypeCommissionRate, 2);
            $driverAmount = round($finalFare - $companyCommission, 2);
            $netDriverEarning = round($driverAmount - $fuelCost, 2);
        }

        return [
            'base' => $baseFare,
            'distance' => round($distanceFare, 2),
            'time' => round($timeFare, 2),
            'base_fare' => $baseFare,
            'distance_fare' => round($distanceFare, 2),
            'time_fare' => round($timeFare, 2),
            'pickup_compensation' => $pickupCompensation,
            'fuel_cost' => round($fuelCost, 2),
            'class_multiplier' => $classMultiplier,
            'subtotal' => $subtotal,
            'female_surcharge' => $femaleSurcharge,
            'surge_multiplier' => $surgeMultiplier,
            'surge_amount' => 0,
            'waiting_fee' => 0,
            'total_fare' => $finalFare,
            'commission_rate' => round($vehicleTypeCommissionRate * 100, 2),
            'company_commission' => $companyCommission,
            'driver_amount' => $driverAmount,
            'fuel_price' => $fuelPrice,
            'fuel_consumption' => $fuelConsumption,
            'net_driver_earning' => $netDriverEarning,
            'net_driver_profit' => $netDriverEarning,
        ];
    }

    public function getCommissionRate(?float $driverPickupDistanceKm = null): float
    {
        $defaultRate = (float) (Setting::cached('default_commission_rate')
            ?? Setting::cached('company_commission_rate', 10));
        $rate = $defaultRate / 100;

        if ($driverPickupDistanceKm !== null && $driverPickupDistanceKm > 5) {
            $longRate = (float) (Setting::cached('long_pickup_commission_rate', 8));
            $rate = $longRate / 100;
        }

        return $rate;
    }

    public function calculateWaitingFee(int $waitingMinutes): float
    {
        $freeMinutes = (int) (Setting::cached('waiting_free_minutes', 5));
        $perMinuteRate = (float) (Setting::cached('waiting_fee_per_minute', 0.50));
        if ($waitingMinutes <= $freeMinutes) {
            return 0;
        }

        return round(($waitingMinutes - $freeMinutes) * $perMinuteRate, 2);
    }

    public function calculateFuelCost(float $distanceKm, float $fuelPrice, float $fuelConsumption): float
    {
        return round(($distanceKm * $fuelConsumption / 100) * $fuelPrice, 2);
    }

    private function getVehicleClassMultiplier(?string $vehicleClass): float
    {
        if (! $vehicleClass) {
            return 1.0;
        }
        $multiplier = Setting::cached("vehicle_class_{$vehicleClass}_multiplier");

        return $multiplier !== null ? (float) $multiplier : 1.0;
    }
}

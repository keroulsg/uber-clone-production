<?php

namespace App\Services\Hex;

/**
 * Hexagonal grid index with no external dependency (an H3-style cell id, not H3 itself).
 * Pointy-top axial hexes over a local equirectangular projection. Good for Cairo and Giza.
 * Cell id is "q:r". Edge length is set by config('hex.edge_km').
 */
class HexGrid
{
    private const KM_PER_DEG_LAT = 110.574;
    private const KM_PER_DEG_LNG_AT_EQ = 111.320;
    private const REF_LAT = 30.0; // projection reference, Egypt

    public function __construct(private ?float $edgeKm = null)
    {
        $this->edgeKm ??= (float) config('hex.edge_km', 1.0);
    }

    public function cell(float $lat, float $lng): string
    {
        [$x, $y] = $this->project($lat, $lng);
        $q = (sqrt(3) / 3 * $x - 1 / 3 * $y) / $this->edgeKm;
        $r = (2 / 3 * $y) / $this->edgeKm;
        [$q, $r] = $this->round($q, $r);

        return "{$q}:{$r}";
    }

    /** @return array{0:float,1:float} lat, lng of the cell centre */
    public function center(string $cell): array
    {
        [$q, $r] = $this->parse($cell);
        $x = $this->edgeKm * sqrt(3) * ($q + $r / 2);
        $y = $this->edgeKm * 1.5 * $r;

        return $this->unproject($x, $y);
    }

    /** @return array<int,array{0:float,1:float}> six corners as [lat, lng] */
    public function boundary(string $cell): array
    {
        [$q, $r] = $this->parse($cell);
        $cx = $this->edgeKm * sqrt(3) * ($q + $r / 2);
        $cy = $this->edgeKm * 1.5 * $r;
        $pts = [];
        for ($i = 0; $i < 6; $i++) {
            $a = deg2rad(60 * $i - 30);
            [$lat, $lng] = $this->unproject($cx + $this->edgeKm * cos($a), $cy + $this->edgeKm * sin($a));
            $pts[] = [round($lat, 6), round($lng, 6)];
        }

        return $pts;
    }

    /** Cells within k steps (including the centre cell), nearest rings first. */
    public function disk(string $cell, int $k): array
    {
        [$q0, $r0] = $this->parse($cell);
        $out = [];
        for ($ring = 0; $ring <= $k; $ring++) {
            for ($dq = -$ring; $dq <= $ring; $dq++) {
                for ($dr = max(-$ring, -$dq - $ring); $dr <= min($ring, -$dq + $ring); $dr++) {
                    if (max(abs($dq), abs($dr), abs($dq + $dr)) === $ring) {
                        $out[] = ($q0 + $dq) . ':' . ($r0 + $dr);
                    }
                }
            }
        }

        return $out;
    }

    /** Number of hex steps between two cells. */
    public function distance(string $a, string $b): int
    {
        [$q1, $r1] = $this->parse($a);
        [$q2, $r2] = $this->parse($b);
        $dq = $q1 - $q2;
        $dr = $r1 - $r2;

        return (int) max(abs($dq), abs($dr), abs($dq + $dr));
    }

    public function isValid(string $cell): bool
    {
        return (bool) preg_match('/^-?\d{1,6}:-?\d{1,6}$/', $cell);
    }

    private function parse(string $cell): array
    {
        if (!$this->isValid($cell)) {
            throw new \InvalidArgumentException('Bad hex cell id');
        }
        [$q, $r] = explode(':', $cell);

        return [(int) $q, (int) $r];
    }

    private function project(float $lat, float $lng): array
    {
        return [$lng * self::KM_PER_DEG_LNG_AT_EQ * cos(deg2rad(self::REF_LAT)), $lat * self::KM_PER_DEG_LAT];
    }

    private function unproject(float $x, float $y): array
    {
        return [$y / self::KM_PER_DEG_LAT, $x / (self::KM_PER_DEG_LNG_AT_EQ * cos(deg2rad(self::REF_LAT)))];
    }

    private function round(float $q, float $r): array
    {
        $s = -$q - $r;
        $rq = round($q);
        $rr = round($r);
        $rs = round($s);
        $dq = abs($rq - $q);
        $dr = abs($rr - $r);
        $ds = abs($rs - $s);
        if ($dq > $dr && $dq > $ds) {
            $rq = -$rr - $rs;
        } elseif ($dr > $ds) {
            $rr = -$rq - $rs;
        }

        return [(int) $rq, (int) $rr];
    }
}

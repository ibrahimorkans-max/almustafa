<?php

declare(strict_types=1);

namespace App\Domain\Production;

/**
 * The weight account of a milling batch. Pure: same figures in, same result out.
 *
 *   Paddy input = rice + by-products + waste + moisture loss + process loss
 *
 * Moisture loss is what drying took out (measured and entered on its own, never called waste). Process
 * loss is what is left unexplained: input less everything weighed and less moisture. It is shown, never
 * turned into stock, and a loss above the mill's limit needs an approver's reason before posting.
 *
 * Percentages are of paddy input: rice recovery = rice ÷ input × 100, and so on. Total recovery is what
 * can be sold: rice + by-products + recoverable waste.
 */
final class Recovery
{
    /**
     * @param  array<string, string>  $outputs  product id => kg
     * @param  array<string, string>  $categories  product id => product category
     * @return array{input_kg: string, rice_kg: string, by_product_kg: string, recoverable_waste_kg: string, waste_kg: string, output_kg: string,
     *     moisture_kg: string, accounted_kg: string, process_loss_kg: string,
     *     rice_pct: string, by_product_pct: string, waste_pct: string, moisture_pct: string, process_loss_pct: string, total_recovery_pct: string,
     *     process_loss_bp: int}
     */
    public static function of(string $inputKg, array $outputs, array $categories, string $moistureKg = '0'): array
    {
        $sum = ['rice' => '0', 'by_product' => '0', 'recoverable_waste' => '0', 'waste' => '0'];
        $all = '0';
        foreach ($outputs as $productId => $kg) {
            $category = $categories[$productId] ?? 'by_product';
            $bucket = array_key_exists($category, $sum) ? $category : 'by_product';
            $sum[$bucket] = bcadd($sum[$bucket], (string) $kg, 3);
            $all = bcadd($all, (string) $kg, 3);
        }
        $input = bcadd($inputKg, '0', 3);
        $moisture = bcadd($moistureKg, '0', 3);
        $accounted = bcadd($all, $moisture, 3);
        $loss = bcsub($input, $accounted, 3);
        $wasteAll = bcadd($sum['recoverable_waste'], $sum['waste'], 3);

        return [
            'input_kg' => $input,
            'rice_kg' => $sum['rice'],
            'by_product_kg' => $sum['by_product'],
            'recoverable_waste_kg' => $sum['recoverable_waste'],
            'waste_kg' => $wasteAll,
            'output_kg' => $all,
            'moisture_kg' => $moisture,
            'accounted_kg' => $accounted,
            'process_loss_kg' => $loss,
            'rice_pct' => self::pct($sum['rice'], $input),
            'by_product_pct' => self::pct($sum['by_product'], $input),
            'waste_pct' => self::pct($wasteAll, $input),
            'moisture_pct' => self::pct($moisture, $input),
            'process_loss_pct' => self::pct($loss, $input),
            'total_recovery_pct' => self::pct(bcadd(bcadd($sum['rice'], $sum['by_product'], 3), $sum['recoverable_waste'], 3), $input),
            'process_loss_bp' => self::bp($loss, $input),
        ];
    }

    /** Percentage to two decimals, rounded half away from zero ("0.00" when there is no input). */
    public static function pct(string $part, string $whole): string
    {
        if (bccomp($whole, '0', 3) === 0) {
            return '0.00';
        }
        $raw = bcdiv(bcmul($part, '100', 6), $whole, 6);

        return str_starts_with($raw, '-') ? bcsub($raw, '0.005', 2) : bcadd($raw, '0.005', 2);
    }

    private static function bp(string $part, string $whole): int
    {
        if (bccomp($whole, '0', 3) === 0) {
            return 0;
        }
        $raw = bcdiv(bcmul($part, '10000', 6), $whole, 6);

        return (int) (str_starts_with($raw, '-') ? bcsub($raw, '0.5', 0) : bcadd($raw, '0.5', 0));
    }
}

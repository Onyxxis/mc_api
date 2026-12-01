<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Combinaison sans double comptage des ventes détaillées et du récapitulatif (cahier des charges §5.4).
 *
 * - déclaré >= détaillé : la différence devient « vente non détaillée » ;
 * - déclaré <  détaillé : écart signalé, aucune quantité ni montant négatif n'est jamais créé.
 */
final class RecapReconciler
{
    /**
     * @return array{undetailed: string, final_total: string, discrepancy: bool, shortfall: string}
     */
    public static function reconcile(string $declaredTotal, string $detailedTotal): array
    {
        $declared = Decimal::round($declaredTotal, 2);
        $detailed = Decimal::round($detailedTotal, 2);

        if (Decimal::cmp($declared, $detailed) >= 0) {
            return [
                'undetailed' => Decimal::sub($declared, $detailed),
                'final_total' => $declared,
                'discrepancy' => false,
                'shortfall' => '0.00',
            ];
        }

        return [
            'undetailed' => '0.00',
            'final_total' => $detailed,
            'discrepancy' => true,
            'shortfall' => Decimal::sub($detailed, $declared),
        ];
    }
}

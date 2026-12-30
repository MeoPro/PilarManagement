<?php

namespace App\Services;

use App\Models\OrderItem;
use App\Models\PieceworkAssignment;
use App\Models\PieceworkItem;
use App\Models\SubcontractorAssignment;
use Illuminate\Validation\ValidationException;

class FactoryLaborBudget
{
    public function remainingBudget(
        OrderItem $orderItem,
        ?int $exceptPieceworkAssignmentId = null,
        ?int $exceptSubcontractorAssignmentId = null,
    ): float {
        $orderItem->loadMissing('catalogProduct:id,factory_sale_price');

        $factorySalePrice = $orderItem->factory_sale_price ?? $orderItem->catalogProduct?->factory_sale_price;
        if ($factorySalePrice === null) {
            return 0.0;
        }

        $totalBudget = (float) $factorySalePrice * (int) $orderItem->qty;

        return max(0.0, round($totalBudget - $this->committedCost(
            $orderItem,
            $exceptPieceworkAssignmentId,
            $exceptSubcontractorAssignmentId,
        ), 2));
    }

    public function ensureSalePriceCoversCommittedCost(
        OrderItem $orderItem,
        float $factorySalePrice,
        string $errorKey = 'factory_sale_price',
    ): void {
        $totalBudget = round($factorySalePrice * (int) $orderItem->qty, 2);
        $committedCost = $this->committedCost($orderItem);

        if ($totalBudget < $committedCost) {
            throw ValidationException::withMessages([
                $errorKey => 'Harga jual PF tidak dapat lebih rendah dari biaya kerja yang sudah ditugaskan. '
                    .'Biaya kerja tercatat: Rp '.number_format($committedCost, 0, ',', '.').'.',
            ]);
        }
    }

    public function ensureCanCommit(
        OrderItem $orderItem,
        float $additionalCost,
        string $errorKey = 'unit_price',
        ?int $exceptPieceworkAssignmentId = null,
        ?int $exceptSubcontractorAssignmentId = null,
    ): void {
        $orderItem->loadMissing('catalogProduct:id,factory_sale_price');

        if (($orderItem->factory_sale_price ?? $orderItem->catalogProduct?->factory_sale_price) === null) {
            throw ValidationException::withMessages([
                $errorKey => 'Harga jual PF per unit wajib tersedia sebelum biaya kerja dicatat.',
            ]);
        }

        $remainingBudget = $this->remainingBudget(
            $orderItem,
            $exceptPieceworkAssignmentId,
            $exceptSubcontractorAssignmentId,
        );

        if (round($additionalCost, 2) > $remainingBudget) {
            throw ValidationException::withMessages([
                $errorKey => 'Biaya kerja melebihi sisa anggaran harga jual PF. Sisa anggaran produk: Rp '
                    .number_format($remainingBudget, 0, ',', '.').'.',
            ]);
        }
    }

    private function committedCost(
        OrderItem $orderItem,
        ?int $exceptPieceworkAssignmentId = null,
        ?int $exceptSubcontractorAssignmentId = null,
    ): float {
        $pieceworkAssignmentCost = PieceworkAssignment::query()
            ->where('order_item_id', $orderItem->id)
            ->when(
                $exceptPieceworkAssignmentId !== null,
                fn ($query) => $query->whereKeyNot($exceptPieceworkAssignmentId),
            )
            ->get(['target_quantity', 'cancelled_quantity', 'unit_price'])
            ->sum(fn (PieceworkAssignment $assignment): float => max(
                (int) $assignment->target_quantity - (int) $assignment->cancelled_quantity,
                0,
            ) * (float) ($assignment->unit_price ?? 0));

        $unassignedPieceworkCost = (float) PieceworkItem::query()
            ->where('order_item_id', $orderItem->id)
            ->whereNull('piecework_assignment_id')
            ->sum('line_total');

        $subcontractorCost = SubcontractorAssignment::query()
            ->where('order_item_id', $orderItem->id)
            ->when(
                $exceptSubcontractorAssignmentId !== null,
                fn ($query) => $query->whereKeyNot($exceptSubcontractorAssignmentId),
            )
            ->get(['assigned_quantity', 'qty_completed', 'unit_price', 'cancelled_at'])
            ->sum(fn (SubcontractorAssignment $assignment): float => (
                $assignment->cancelled_at === null
                    ? (int) $assignment->assigned_quantity
                    : (int) $assignment->qty_completed
            ) * (float) ($assignment->unit_price ?? 0));

        return $pieceworkAssignmentCost + $unassignedPieceworkCost + $subcontractorCost;
    }
}

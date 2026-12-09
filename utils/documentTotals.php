<?php
// Multiply minor units by a percentage represented in hundredths of a percent.
// Splitting the quotient avoids a large intermediate integer or float.
function otDocumentPercentCents(int $cents, int $bps): int {
    return intdiv($cents,10000)*$bps + intdiv(($cents%10000)*$bps+5000,10000);
}
/** Shared document totals. line_total remains net of line discount only;
 * document discount is allocated across lines before computing their VAT.
 * Cumulative rounding allocates exactly the rounded header discount, even for
 * mixed tax rates and fractional cents. Do not discount stored tax amounts. */
function otDocumentTotals(array &$items, string $type, float $value): array {
    if (!in_array($type, ['none','percentage'], true) || !is_finite($value) || $value < 0 || $value > 100) {
        throw new InvalidArgumentException('Invalid overall discount.', 422);
    }
    $rate = $type === 'percentage' ? (int)round($value*100) : 0;
    $subtotalCents = 0; $allocated = 0; $vatCents = 0;
    foreach ($items as &$item) {
        $net = (float)$item['line_total'];
        $tax = (float)$item['tax_rate'];
        if (!is_finite($net) || $net < 0 || !is_finite($tax) || $tax < 0 || $tax > 100) throw new InvalidArgumentException('Invalid line amount or VAT rate.',422);
        $cents = (int)round($net * 100);
        if ($net > 9999999999999.99 || $subtotalCents > 999999999999999 - $cents) throw new InvalidArgumentException('Document amount exceeds the supported limit.',422);
        $subtotalCents += $cents;
        $through = otDocumentPercentCents($subtotalCents,$rate);
        $lineDiscount = $through - $allocated;
        $allocated = $through;
        $lineVat = otDocumentPercentCents($cents-$lineDiscount,(int)round($tax*100));
        $item['tax_amount'] = $lineVat / 100;
        $vatCents += $lineVat;
    }
    unset($item);
    if ($subtotalCents-$allocated+$vatCents > 999999999999999) throw new InvalidArgumentException('Document total exceeds the supported limit.',422);
    return [$subtotalCents/100, $allocated/100, ($subtotalCents-$allocated)/100, $vatCents/100, ($subtotalCents-$allocated+$vatCents)/100];
}
/** For partial/header-only draft updates, recompute from the stored line bases,
 * not the previous tax header (which may already include a discount). */
function otDocumentStoredItems(mysqli $db, string $type, int $id): array {
    $table = ['quotation'=>'quotation_items','proforma'=>'proforma_items','invoice'=>'invoice_items'][$type];
    $field = $type.'_id';
    $s = $db->prepare("SELECT id,line_total,tax_rate FROM $table WHERE $field=? ORDER BY sort_order,id FOR UPDATE");
    $s->bind_param('i',$id); $s->execute(); $items=$s->get_result()->fetch_all(MYSQLI_ASSOC); $s->close();
    return $items;
}
function otDocumentStoreItemTaxes(mysqli $db, string $type, array $items): void {
    $table = ['quotation'=>'quotation_items','proforma'=>'proforma_items','invoice'=>'invoice_items'][$type];
    $s=$db->prepare("UPDATE $table SET tax_amount=? WHERE id=?");
    foreach ($items as $item) { $tax=(float)$item['tax_amount']; $id=(int)$item['id']; $s->bind_param('di',$tax,$id); if (!$s->execute()) throw new RuntimeException('Could not save line VAT.'); }
    $s->close();
}

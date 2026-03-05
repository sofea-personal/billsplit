<?php

declare(strict_types=1);

require_once __DIR__ . '/vendor/autoload.php';

use App\Models\{Bill, Item, Participant, Share, SplitResult, SplitStrategy, TaxTipResult};

echo "=== Bill Splitting Demo ===\n\n";

// --- Create participants ---
$alice = new Participant(id: 'p1', name: 'Alice');
$bob   = new Participant(id: 'p2', name: 'Bob');
$carol = new Participant(id: 'p3', name: 'Carol');

// --- Create menu items ---
$pizza  = new Item(id: 'i1', name: 'Pizza',  price: 18.00, quantity: 1);
$pasta  = new Item(id: 'i2', name: 'Pasta',  price: 14.50, quantity: 1, assignedTo: ['p1']);
$salad  = new Item(id: 'i3', name: 'Salad',  price: 9.75,  quantity: 2);

// --- Create the bill ---
$bill = new Bill(
    id: 'bill-001',
    participants: [$alice, $bob, $carol],
    items: [$pizza, $pasta, $salad],
    taxRate: 0.08,
    tipPercent: 0.18,
    tipOnPreTax: true,
    createdAt: new DateTimeImmutable(),
);

echo "Bill ID:       {$bill->id}\n";
echo "Participants:  " . implode(', ', array_map(fn($p) => $p->name, $bill->participants)) . "\n";
echo "Tax Rate:      " . ($bill->taxRate * 100) . "%\n";
echo "Tip Percent:   " . ($bill->tipPercent * 100) . "%\n";
echo "Tip on Pre-Tax: " . ($bill->tipOnPreTax ? 'Yes' : 'No') . "\n\n";

echo "Items:\n";
$subtotal = 0.0;
foreach ($bill->items as $item) {
    $lineTotal = $item->price * $item->quantity;
    $subtotal += $lineTotal;
    $assigned = empty($item->assignedTo) ? 'shared' : implode(', ', $item->assignedTo);
    printf("  %-10s $%7.2f x%d = $%7.2f  (%s)\n", $item->name, $item->price, $item->quantity, $lineTotal, $assigned);
}

// --- Manual tax/tip calculation (since TaxTipCalculator isn't built yet) ---
$taxAmount = round($subtotal * $bill->taxRate, 2);
$tipAmount = round($subtotal * $bill->tipPercent, 2);
$grandTotal = $subtotal + $taxAmount + $tipAmount;

$taxTip = new TaxTipResult(
    subtotal: $subtotal,
    taxAmount: $taxAmount,
    tipAmount: $tipAmount,
    grandTotal: $grandTotal,
);

echo "\n";
printf("Subtotal:    $%7.2f\n", $taxTip->subtotal);
printf("Tax:         $%7.2f\n", $taxTip->taxAmount);
printf("Tip:         $%7.2f\n", $taxTip->tipAmount);
printf("Grand Total: $%7.2f\n", $taxTip->grandTotal);

// --- Simulate an equal split ---
$perPerson = round($grandTotal / 3, 2);
$remainder = round($grandTotal - ($perPerson * 3), 2);

$shares = [];
foreach ($bill->participants as $i => $p) {
    $total = $perPerson + ($i === 0 ? $remainder : 0.0);
    $shares[] = new Share(
        participantId: $p->id,
        participantName: $p->name,
        subtotal: round($subtotal / 3, 2),
        tax: round($taxAmount / 3, 2),
        tip: round($tipAmount / 3, 2),
        total: $total,
    );
}

$result = new SplitResult(
    billId: $bill->id,
    grandTotal: $grandTotal,
    shares: $shares,
    strategy: SplitStrategy::Equal,
    isReconciled: true,
);

echo "\n--- Equal Split (simulated) ---\n";
echo "Strategy: {$result->strategy->value}\n\n";
foreach ($result->shares as $share) {
    printf("  %-8s  subtotal=$%.2f  tax=$%.2f  tip=$%.2f  total=$%.2f\n",
        $share->participantName, $share->subtotal, $share->tax, $share->tip, $share->total);
}
printf("\nSum of shares: $%.2f\n", array_sum(array_map(fn($s) => $s->total, $result->shares)));
printf("Grand total:   $%.2f\n", $result->grandTotal);
echo "Reconciled:    " . ($result->isReconciled ? 'Yes' : 'No') . "\n";

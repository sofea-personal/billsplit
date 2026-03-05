# Design Document: Split Bill

## Overview

The Split Bill system automates the process of dividing a restaurant or outing bill among a group of friends. It supports equal splitting, item-based splitting (where each person pays for what they ordered), and custom percentage or amount-based splitting. The system handles tax, tips, and rounding so that the final amounts always reconcile to the original total.

Users create a bill session, add participants, enter items or a total amount, choose a split strategy, and the system calculates each person's share. The system ensures fairness by distributing rounding remainders transparently.

## Architecture

```mermaid
graph TD
    U[User Interface] --> BC[BillController]
    BC --> BS[BillService]
    BS --> SC[SplitCalculator]
    BS --> BR[BillRepository]
    SC --> ES[EqualSplitter]
    SC --> IS[ItemBasedSplitter]
    SC --> CS[CustomSplitter]
    BS --> TC[TaxTipCalculator]
```

## Sequence Diagrams

### Main Flow: Create and Split a Bill

```mermaid
sequenceDiagram
    participant U as User
    participant BC as BillController
    participant BS as BillService
    participant SC as SplitCalculator
    participant TC as TaxTipCalculator

    U->>BC: createBill(participants, items)
    BC->>BS: initializeBill(data)
    BS->>BS: validateBillData(data)
    BS-->>BC: billId

    U->>BC: splitBill(billId, strategy)
    BC->>BS: calculateSplit(billId, strategy)
    BS->>TC: compute(subtotal, taxRate, tipPercent)
    TC-->>BS: TaxTipResult
    BS->>SC: split(totalWithExtras, participants, strategy)
    SC-->>BS: shares[]
    BS->>BS: reconcileRounding(shares, total)
    BS-->>BC: SplitResult
    BC-->>U: display shares
```

### Flow: Item-Based Split

```mermaid
sequenceDiagram
    participant U as User
    participant BS as BillService
    participant IS as ItemBasedSplitter

    U->>BS: assignItemToParticipant(billId, itemId, participantId)
    BS->>BS: validateAssignment(billId, itemId, participantId)
    BS-->>U: confirmed

    U->>BS: calculateItemBasedSplit(billId)
    BS->>IS: splitByItems(items, assignments, sharedCosts)
    IS->>IS: sumPerPerson(assignments)
    IS->>IS: distributeSharedCosts(sharedCosts, participants)
    IS-->>BS: shares[]
    BS-->>U: SplitResult
```

## Components and Interfaces

### Component 1: BillService

**Purpose**: Core orchestrator that manages bill lifecycle — creation, validation, split calculation, and result retrieval.

```php
interface BillServiceInterface
{
    public function createBill(array $participants, array $items, float $taxRate, float $tipPercent): string;
    public function calculateSplit(string $billId, SplitStrategy $strategy, ?array $customData = null): SplitResult;
    public function assignItem(string $billId, string $itemId, array $participantIds): void;
    public function getBillSummary(string $billId): BillSummary;
}
```

**Responsibilities**:
- Validate bill data on creation
- Coordinate between TaxTipCalculator and SplitCalculator
- Ensure final shares reconcile to the bill total

### Component 2: SplitCalculator

**Purpose**: Applies the chosen split strategy to divide the total among participants.

```php
interface SplitCalculatorInterface
{
    /**
     * @param float $total
     * @param Participant[] $participants
     * @param SplitStrategy $strategy
     * @return Share[]
     */
    public function split(float $total, array $participants, SplitStrategy $strategy): array;
}
```

**Responsibilities**:
- Delegate to the correct splitter based on strategy
- Return a list of shares that sum to the total

### Component 3: TaxTipCalculator

**Purpose**: Computes tax and tip amounts from the bill subtotal.

```php
interface TaxTipCalculatorInterface
{
    public function compute(float $subtotal, float $taxRate, float $tipPercent, bool $tipOnPreTax = true): TaxTipResult;
}
```

**Responsibilities**:
- Calculate tax on subtotal
- Calculate tip on subtotal (pre-tax or post-tax configurable)
- Return breakdown of subtotal, tax, tip, and grand total

## Data Models

### Bill

```php
class Bill
{
    public function __construct(
        public readonly string $id,
        /** @var Participant[] */
        public readonly array $participants,
        /** @var Item[] */
        public readonly array $items,
        public readonly float $taxRate,       // e.g. 0.08 for 8%
        public readonly float $tipPercent,    // e.g. 0.18 for 18%
        public readonly bool $tipOnPreTax,    // true = tip on subtotal, false = tip on subtotal+tax
        public readonly \DateTimeImmutable $createdAt,
    ) {}
}
```

### Participant

```php
class Participant
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
    ) {}
}
```

### Item

```php
class Item
{
    /**
     * @param string[] $assignedTo Empty means shared by all
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly float $price,
        public readonly int $quantity,
        public readonly array $assignedTo = [],
    ) {}
}
```

### SplitStrategy

```php
enum SplitStrategy: string
{
    case Equal = 'equal';                   // divide total equally
    case ByItem = 'by_item';               // each pays for their items + proportional shared costs
    case CustomPercent = 'custom_percent';  // each pays a custom percentage
    case CustomAmount = 'custom_amount';    // each pays a custom fixed amount (remainder split equally)
}
```

### Share

```php
class Share
{
    public function __construct(
        public readonly string $participantId,
        public readonly string $participantName,
        public readonly float $subtotal,
        public readonly float $tax,
        public readonly float $tip,
        public float $total,
    ) {}
}
```

### SplitResult

```php
class SplitResult
{
    /**
     * @param Share[] $shares
     */
    public function __construct(
        public readonly string $billId,
        public readonly float $grandTotal,
        public readonly array $shares,
        public readonly SplitStrategy $strategy,
        public readonly bool $isReconciled,  // true if sum of shares == grandTotal
    ) {}
}
```

### TaxTipResult

```php
class TaxTipResult
{
    public function __construct(
        public readonly float $subtotal,
        public readonly float $taxAmount,
        public readonly float $tipAmount,
        public readonly float $grandTotal,
    ) {}
}
```


**Validation Rules**:
- `taxRate` must be >= 0 and < 1
- `tipPercent` must be >= 0 and <= 1
- `items` list must not be empty
- `participants` list must have at least 2 entries
- Each `Item.price` must be > 0
- Each `Item.quantity` must be >= 1
- For CUSTOM_PERCENT strategy, percentages must sum to 1.0

## Algorithmic Pseudocode

### Algorithm 1: Compute Tax and Tip

```php
function computeTaxAndTip(float $subtotal, float $taxRate, float $tipPercent, bool $tipOnPreTax): TaxTipResult
{
    $taxAmount = round($subtotal * $taxRate, 2);

    if ($tipOnPreTax) {
        $tipAmount = round($subtotal * $tipPercent, 2);
    } else {
        $tipAmount = round(($subtotal + $taxAmount) * $tipPercent, 2);
    }

    $grandTotal = $subtotal + $taxAmount + $tipAmount;

    return new TaxTipResult($subtotal, $taxAmount, $tipAmount, $grandTotal);
}
```

### Algorithm 2: Equal Split

```php
/**
 * @param Participant[] $participants
 * @return Share[]
 */
function equalSplit(float $grandTotal, array $participants): array
{
    $n = count($participants);
    $baseAmount = floor($grandTotal / $n * 100) / 100; // floor to 2 decimal places
    $remainder = $grandTotal - ($baseAmount * $n);
    $remainderCents = (int) round($remainder / 0.01);

    $shares = [];

    for ($i = 0; $i < $n; $i++) {
        $amount = $baseAmount;
        if ($i < $remainderCents) {
            $amount += 0.01;
        }
        $shares[] = new Share(
            $participants[$i]->id,
            $participants[$i]->name,
            subtotal: $amount,
            tax: 0.0,
            tip: 0.0,
            total: $amount,
        );
    }

    return $shares;
}
```

### Algorithm 3: Item-Based Split

```php
/**
 * @param Item[] $items
 * @param Participant[] $participants
 * @return Share[]
 */
function itemBasedSplit(
    array $items,
    array $participants,
    float $taxRate,
    float $tipPercent,
    bool $tipOnPreTax,
): array {
    $n = count($participants);
    $participantSubtotals = [];
    foreach ($participants as $p) {
        $participantSubtotals[$p->id] = 0.0;
    }

    // Step 1: Assign item costs to participants
    foreach ($items as $item) {
        $itemTotal = $item->price * $item->quantity;

        if (empty($item->assignedTo)) {
            // Shared item: split equally among all participants
            $perPerson = floor($itemTotal / $n * 100) / 100;
            $sharedRemainder = $itemTotal - ($perPerson * $n);
            $remainderCents = (int) round($sharedRemainder / 0.01);

            for ($i = 0; $i < $n; $i++) {
                $participantSubtotals[$participants[$i]->id] += $perPerson;
                if ($i < $remainderCents) {
                    $participantSubtotals[$participants[$i]->id] += 0.01;
                }
            }
        } else {
            // Assigned item: split among assigned participants
            $assigneeCount = count($item->assignedTo);
            $perPerson = floor($itemTotal / $assigneeCount * 100) / 100;
            $assignedRemainder = $itemTotal - ($perPerson * $assigneeCount);
            $remainderCents = (int) round($assignedRemainder / 0.01);

            for ($i = 0; $i < $assigneeCount; $i++) {
                $pid = $item->assignedTo[$i];
                $participantSubtotals[$pid] += $perPerson;
                if ($i < $remainderCents) {
                    $participantSubtotals[$pid] += 0.01;
                }
            }
        }
    }

    // Step 2: Calculate proportional tax and tip per person
    $billSubtotal = array_sum(array_map(fn(Item $item) => $item->price * $item->quantity, $items));
    $taxTip = computeTaxAndTip($billSubtotal, $taxRate, $tipPercent, $tipOnPreTax);

    $shares = [];
    foreach ($participants as $participant) {
        $pSubtotal = $participantSubtotals[$participant->id];
        $proportion = ($billSubtotal > 0) ? $pSubtotal / $billSubtotal : 0;

        $pTax = round($taxTip->taxAmount * $proportion, 2);
        $pTip = round($taxTip->tipAmount * $proportion, 2);
        $pTotal = $pSubtotal + $pTax + $pTip;

        $shares[] = new Share(
            $participant->id,
            $participant->name,
            subtotal: $pSubtotal,
            tax: $pTax,
            tip: $pTip,
            total: $pTotal,
        );
    }

    return $shares;
}
```

### Algorithm 4: Reconcile Rounding

```php
/**
 * @param Share[] $shares
 * @return Share[]
 */
function reconcileRounding(array $shares, float $grandTotal): array
{
    $currentSum = array_sum(array_map(fn(Share $s) => $s->total, $shares));
    $diff = round($grandTotal - $currentSum, 2);

    if ($diff == 0.0) {
        return $shares;
    }

    // Apply the rounding difference to the first participant
    // This keeps the adjustment minimal and transparent
    $shares[0]->total += $diff;

    return $shares;
}
```


## Key Functions with Formal Specifications

### Function 1: createBill()

```php
public function createBill(array $participants, array $items, float $taxRate, float $tipPercent): string;
```

**Preconditions:**
- `$participants` has at least 2 entries
- `$items` is non-empty
- All `$item->price > 0` and `$item->quantity >= 1`
- `0 <= $taxRate < 1`
- `0 <= $tipPercent <= 1`
- All participant IDs are unique
- All item IDs are unique

**Postconditions:**
- Returns a valid, unique BillId string
- Bill is persisted in the repository
- No split calculation is performed yet

**Loop Invariants:** N/A

---

### Function 2: equalSplit()

```php
/**
 * @param Participant[] $participants
 * @return Share[]
 */
function equalSplit(float $grandTotal, array $participants): array;
```

**Preconditions:**
- `$grandTotal > 0`
- `$participants` has at least 2 entries

**Postconditions:**
- Returns exactly `count($participants)` shares
- `array_sum(array_map(fn($s) => $s->total, $shares)) === $grandTotal`
- The maximum difference between any two shares is at most 0.01

**Loop Invariants:**
- After processing participant `$i`, the sum of assigned amounts plus the remaining remainder equals `$grandTotal`

---

### Function 3: itemBasedSplit()

```php
/**
 * @param Item[] $items
 * @param Participant[] $participants
 * @return Share[]
 */
function itemBasedSplit(array $items, array $participants, float $taxRate, float $tipPercent, bool $tipOnPreTax): array;
```

**Preconditions:**
- `$items` is non-empty with all prices > 0
- `$participants` has at least 2 entries
- Each item's `assignedTo` list contains only valid participant IDs
- `0 <= $taxRate < 1` and `0 <= $tipPercent <= 1`

**Postconditions:**
- Returns exactly `count($participants)` shares
- Each participant's subtotal reflects only items assigned to them (plus proportional shared items)
- Tax and tip are distributed proportionally to each participant's subtotal
- After reconciliation: `array_sum(array_map(fn($s) => $s->total, $shares)) === $grandTotal`

**Loop Invariants:**
- After processing item `$j`, the sum of all `$participantSubtotals` equals the sum of `price * quantity` for items `0..$j`

---

### Function 4: reconcileRounding()

```php
/**
 * @param Share[] $shares
 * @return Share[]
 */
function reconcileRounding(array $shares, float $grandTotal): array;
```

**Preconditions:**
- `$shares` is non-empty
- `$grandTotal > 0`
- The absolute difference between `array_sum(shares)` and `$grandTotal` is less than `0.01 * count($shares)`

**Postconditions:**
- `array_sum(array_map(fn($s) => $s->total, $shares)) === $grandTotal` (exact equality)
- At most one share is adjusted
- The adjustment amount is less than `0.01 * count($shares)`

**Loop Invariants:** N/A

---

### Function 5: computeTaxAndTip()

```php
function computeTaxAndTip(float $subtotal, float $taxRate, float $tipPercent, bool $tipOnPreTax): TaxTipResult;
```

**Preconditions:**
- `$subtotal > 0`
- `0 <= $taxRate < 1`
- `0 <= $tipPercent <= 1`

**Postconditions:**
- `$grandTotal === $subtotal + $taxAmount + $tipAmount`
- `$taxAmount === round($subtotal * $taxRate, 2)`
- If `$tipOnPreTax`: `$tipAmount === round($subtotal * $tipPercent, 2)`
- If not `$tipOnPreTax`: `$tipAmount === round(($subtotal + $taxAmount) * $tipPercent, 2)`
- All monetary values are rounded to 2 decimal places

**Loop Invariants:** N/A

## Example Usage

```php
// Example 1: Equal split for a dinner with 3 friends
$participants = [
    new Participant('p1', 'Alice'),
    new Participant('p2', 'Bob'),
    new Participant('p3', 'Charlie'),
];

$items = [
    new Item('i1', 'Pizza', 18.50, 1),
    new Item('i2', 'Pasta', 14.00, 1),
    new Item('i3', 'Salad', 12.00, 1),
];

$billService = new BillService();
$billId = $billService->createBill($participants, $items, 0.08, 0.18);
$result = $billService->calculateSplit($billId, SplitStrategy::Equal);

// subtotal = 44.50, tax = 3.56, tip = 8.01, grandTotal = 56.07
// Alice: 18.69, Bob: 18.69, Charlie: 18.69
foreach ($result->shares as $share) {
    echo "{$share->participantName}: \${$share->total}\n";
}

// Example 2: Item-based split where each person ordered differently
$participants = [
    new Participant('p1', 'Alice'),
    new Participant('p2', 'Bob'),
];

$items = [
    new Item('i1', 'Steak', 32.00, 1, ['p1']),
    new Item('i2', 'Soup', 8.00, 1, ['p2']),
    new Item('i3', 'Shared Appetizer', 15.00, 1, []),  // shared by all
];

$billId = $billService->createBill($participants, $items, 0.08, 0.20);
$result = $billService->calculateSplit($billId, SplitStrategy::ByItem);

// Alice's subtotal: 32.00 + 7.50 = 39.50
// Bob's subtotal: 8.00 + 7.50 = 15.50
// Tax and tip distributed proportionally
foreach ($result->shares as $share) {
    echo "{$share->participantName}: \${$share->total}\n";
}

// Example 3: Custom percentage split
$participants = [
    new Participant('p1', 'Alice'),
    new Participant('p2', 'Bob'),
];

$items = [new Item('i1', 'Dinner', 100.00, 1)];

$billId = $billService->createBill($participants, $items, 0.10, 0.15);
$customPercents = ['p1' => 0.60, 'p2' => 0.40];
$result = $billService->calculateSplit($billId, SplitStrategy::CustomPercent, $customPercents);

// grandTotal = 126.50
// Alice: 75.90 (60%), Bob: 50.60 (40%)
foreach ($result->shares as $share) {
    echo "{$share->participantName}: \${$share->total}\n";
}
```


## Correctness Properties

*A property is a characteristic or behavior that should hold true across all valid executions of a system — essentially, a formal statement about what the system should do. Properties serve as the bridge between human-readable specifications and machine-verifiable correctness guarantees.*

### Property 1: Total Reconciliation

*For any* valid bill and *for any* split strategy, the sum of all share totals shall equal the grand total exactly. No money is lost or created during splitting.

**Validates: Requirements 8.1, 8.2, 8.3**

### Property 2: Participant Coverage

*For any* valid bill and *for any* split strategy, the number of returned shares shall equal the number of participants, with exactly one share per participant.

**Validates: Requirement 12.1**

### Property 3: Non-Negative Shares

*For any* valid bill and *for any* split strategy, every share's total shall be greater than or equal to zero.

**Validates: Requirement 12.2**

### Property 4: Equal Split Fairness

*For any* valid bill using the Equal strategy, the maximum difference between any two share totals shall be at most 0.01.

**Validates: Requirements 4.1, 4.2, 4.3**

### Property 5: Item Assignment Integrity

*For any* valid bill using the ByItem strategy, each participant's subtotal shall include only the costs of items assigned to them plus their proportional share of unassigned (shared) items. A participant with no assigned items and no shared items shall have a subtotal of zero.

**Validates: Requirements 5.1, 5.2, 5.4**

### Property 6: Proportional Tax and Tip in Item-Based Split

*For any* valid bill using the ByItem strategy, each participant's tax and tip amounts shall be proportional to their subtotal relative to the bill subtotal.

**Validates: Requirement 5.3**

### Property 7: Tax and Tip Computation Accuracy

*For any* valid subtotal, tax rate, and tip percent, the TaxTipCalculator shall produce a TaxTipResult where: (a) taxAmount equals round(subtotal × taxRate, 2), (b) tipAmount equals round(subtotal × tipPercent, 2) when tipOnPreTax is true, or round((subtotal + taxAmount) × tipPercent, 2) when tipOnPreTax is false, and (c) grandTotal equals subtotal + taxAmount + tipAmount.

**Validates: Requirements 3.1, 3.2, 3.3, 3.4**

### Property 8: Custom Percent Proportionality

*For any* valid bill using the CustomPercent strategy with percentages summing to 1.0, each participant's share (before rounding reconciliation) shall equal the grand total multiplied by their assigned percentage.

**Validates: Requirement 6.1**

### Property 9: Invalid Input Rejection

*For any* bill creation attempt with invalid inputs (fewer than 2 participants, empty items, non-positive prices, invalid quantities, out-of-range tax rate or tip percent, unknown participant IDs in assignments, duplicate participant IDs, or duplicate item IDs), the BillService shall throw an InvalidArgumentException.

**Validates: Requirements 2.1, 2.2, 2.3, 2.4, 2.5, 2.6, 2.7, 2.8, 2.9, 6.2**

### Property 10: Split Calculation Determinism

*For any* valid bill and *for any* split strategy, calling calculateSplit multiple times with the same inputs shall produce identical SplitResult objects.

**Validates: Requirement 11.1**

### Property 11: Custom Amount Remainder Distribution

*For any* valid bill using the CustomAmount strategy, the participants with fixed amounts shall receive exactly those amounts, and the remainder of the grand total shall be split equally among the remaining participants.

**Validates: Requirement 7.1**

## Error Handling

### Error 1: Empty Participants List

**Condition**: User creates a bill with fewer than 2 participants
**Response**: Throw `\InvalidArgumentException("A bill requires at least 2 participants")`
**Recovery**: Prompt user to add more participants

### Error 2: No Items on Bill

**Condition**: User attempts to split a bill with no items
**Response**: Throw `\InvalidArgumentException("Bill must have at least one item")`
**Recovery**: Prompt user to add items

### Error 3: Invalid Custom Percentages

**Condition**: Custom percentages do not sum to 1.0
**Response**: Throw `\InvalidArgumentException("Custom percentages must sum to 100%")`
**Recovery**: Display current sum and ask user to adjust

### Error 4: Item Assigned to Non-Existent Participant

**Condition**: An item's `assignedTo` contains a participant ID not in the bill
**Response**: Throw `\InvalidArgumentException("Item assigned to unknown participant")`
**Recovery**: Show valid participant list for reassignment

### Error 5: Negative or Zero Prices

**Condition**: An item has a price <= 0
**Response**: Throw `\InvalidArgumentException("Item price must be positive")`
**Recovery**: Prompt user to correct the price

## Testing Strategy

### Unit Testing Approach

- Test each split strategy independently with known inputs and expected outputs using PHPUnit
- Test tax and tip calculation with various rates and pre-tax/post-tax configurations
- Test rounding reconciliation with amounts that produce remainders
- Test validation logic for all error conditions
- Coverage goal: all split strategies, edge cases (1 cent remainders, large groups, single item)

### Property-Based Testing Approach

**Property Test Library**: PhpQuickCheck or Eris (property-based testing for PHP)

Key properties to test with random inputs:
- **Reconciliation property**: For any valid bill, the sum of all shares always equals the grand total
- **Fairness property**: For equal splits, no two shares differ by more than 0.01
- **Coverage property**: The number of shares always equals the number of participants
- **Non-negativity property**: No share is ever negative for valid inputs
- **Proportionality property**: In item-based splits, a participant who ordered nothing (and no shared items exist) pays 0 for subtotal

### Integration Testing Approach

- Test full workflow: create bill → add items → assign items → calculate split → verify result
- Test switching between split strategies on the same bill
- Test concurrent bill sessions (if multi-user)

## Performance Considerations

- Split calculation is O(n * m) where n = participants and m = items, which is efficient for typical group sizes (2-20 people)
- All monetary calculations use `round()` with precision 2 to maintain consistent decimal handling
- Consider using `bcmath` or `brick/money` library for exact decimal arithmetic in production
- No external service calls needed for core split logic — computation is local and fast

## Security Considerations

- Validate all inputs server-side to prevent manipulation of bill amounts
- Bill sessions should be scoped to authenticated users
- Participant data should not include sensitive information beyond display names
- Rate-limit bill creation to prevent abuse

## Dependencies

- PHP 8.1+ (for enums, readonly properties, named arguments)
- `brick/money` or `bcmath` extension (for precise decimal arithmetic)
- `ramsey/uuid` (for UUID generation for BillId, ParticipantId, ItemId)
- Persistent storage via PDO, Doctrine, or Eloquent (for bill state)
- PHPUnit (for unit and integration testing)
- Eris or PhpQuickCheck (for property-based testing)
- Optional: notification service (to send each participant their share)

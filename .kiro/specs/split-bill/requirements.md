# Requirements Document

## Introduction

The Split Bill system automates dividing a restaurant or outing bill among a group of participants. It supports multiple split strategies (equal, item-based, custom percentage, custom amount), handles tax and tip calculations, and ensures that final shares always reconcile exactly to the bill total through transparent rounding distribution.

## Glossary

- **BillService**: The core orchestrator component that manages bill lifecycle including creation, validation, split calculation, and result retrieval.
- **SplitCalculator**: The component responsible for applying a chosen split strategy to divide a total among participants.
- **TaxTipCalculator**: The component that computes tax and tip amounts from a bill subtotal.
- **Bill**: A data object representing a bill session, containing participants, items, tax rate, tip percent, and creation metadata.
- **Participant**: A person included in a bill, identified by a unique ID and display name.
- **Item**: A line item on a bill with a name, price, quantity, and optional assignment to specific participants.
- **Share**: The computed amount a single participant owes, broken down into subtotal, tax, tip, and total.
- **SplitResult**: The output of a split calculation, containing all shares, the grand total, the strategy used, and a reconciliation flag.
- **TaxTipResult**: The output of a tax/tip computation, containing subtotal, tax amount, tip amount, and grand total.
- **SplitStrategy**: An enumeration of supported splitting methods: Equal, ByItem, CustomPercent, CustomAmount.
- **Reconciliation**: The process of adjusting shares so their sum equals the grand total exactly, compensating for rounding differences.

## Requirements

### Requirement 1: Create a Bill Session

**User Story:** As a user, I want to create a bill session with participants and items, so that I can begin splitting the bill.

#### Acceptance Criteria

1. WHEN a user provides a list of participants, a list of items, a tax rate, and a tip percent, THE BillService SHALL create a new Bill and return a unique bill identifier.
2. WHEN a bill is created, THE BillService SHALL persist the Bill in the BillRepository.
3. WHEN a bill is created, THE BillService SHALL not perform any split calculation.

### Requirement 2: Validate Bill Data

**User Story:** As a user, I want the system to validate my bill inputs, so that I receive clear errors instead of incorrect results.

#### Acceptance Criteria

1. IF the participants list contains fewer than 2 entries, THEN THE BillService SHALL throw an InvalidArgumentException with the message "A bill requires at least 2 participants".
2. IF the items list is empty, THEN THE BillService SHALL throw an InvalidArgumentException with the message "Bill must have at least one item".
3. IF any item has a price less than or equal to zero, THEN THE BillService SHALL throw an InvalidArgumentException with the message "Item price must be positive".
4. IF any item has a quantity less than 1, THEN THE BillService SHALL throw an InvalidArgumentException indicating an invalid quantity.
5. IF the tax rate is less than 0 or greater than or equal to 1, THEN THE BillService SHALL throw an InvalidArgumentException indicating an invalid tax rate.
6. IF the tip percent is less than 0 or greater than 1, THEN THE BillService SHALL throw an InvalidArgumentException indicating an invalid tip percent.
7. IF any item's assignedTo list contains a participant ID not present in the bill's participants, THEN THE BillService SHALL throw an InvalidArgumentException with the message "Item assigned to unknown participant".
8. IF duplicate participant IDs are provided, THEN THE BillService SHALL throw an InvalidArgumentException indicating duplicate participants.
9. IF duplicate item IDs are provided, THEN THE BillService SHALL throw an InvalidArgumentException indicating duplicate items.

### Requirement 3: Compute Tax and Tip

**User Story:** As a user, I want tax and tip to be calculated automatically, so that the final bill total is accurate.

#### Acceptance Criteria

1. WHEN computing tax, THE TaxTipCalculator SHALL calculate the tax amount as the subtotal multiplied by the tax rate, rounded to 2 decimal places.
2. WHILE the tipOnPreTax flag is true, WHEN computing tip, THE TaxTipCalculator SHALL calculate the tip amount as the subtotal multiplied by the tip percent, rounded to 2 decimal places.
3. WHILE the tipOnPreTax flag is false, WHEN computing tip, THE TaxTipCalculator SHALL calculate the tip amount as the sum of subtotal and tax amount multiplied by the tip percent, rounded to 2 decimal places.
4. THE TaxTipCalculator SHALL return a TaxTipResult where the grand total equals the subtotal plus the tax amount plus the tip amount.

### Requirement 4: Equal Split Strategy

**User Story:** As a user, I want to split the bill equally among all participants, so that everyone pays the same fair share.

#### Acceptance Criteria

1. WHEN the Equal strategy is selected, THE SplitCalculator SHALL divide the grand total equally among all participants.
2. WHEN the Equal strategy produces a remainder due to rounding, THE SplitCalculator SHALL distribute the remainder by adding one cent to the first participants until the remainder is exhausted.
3. WHEN the Equal strategy is applied, THE SplitCalculator SHALL ensure the maximum difference between any two shares is at most 0.01.

### Requirement 5: Item-Based Split Strategy

**User Story:** As a user, I want to split the bill based on what each person ordered, so that each participant pays for their own items.

#### Acceptance Criteria

1. WHEN the ByItem strategy is selected, THE SplitCalculator SHALL assign each item's cost only to the participants listed in that item's assignedTo field.
2. WHEN an item has an empty assignedTo list, THE SplitCalculator SHALL split that item's cost equally among all participants.
3. WHEN item costs are assigned, THE SplitCalculator SHALL distribute tax and tip proportionally based on each participant's subtotal relative to the bill subtotal.
4. WHEN a shared item's cost does not divide evenly, THE SplitCalculator SHALL distribute the remainder by adding one cent to participants in order until the remainder is exhausted.

### Requirement 6: Custom Percentage Split Strategy

**User Story:** As a user, I want to assign custom percentages to each participant, so that I can split the bill according to agreed-upon proportions.

#### Acceptance Criteria

1. WHEN the CustomPercent strategy is selected, THE SplitCalculator SHALL multiply the grand total by each participant's assigned percentage to determine their share.
2. IF the provided custom percentages do not sum to 1.0, THEN THE BillService SHALL throw an InvalidArgumentException with the message "Custom percentages must sum to 100%".

### Requirement 7: Custom Amount Split Strategy

**User Story:** As a user, I want to assign custom fixed amounts to some participants, so that the remainder is split equally among the rest.

#### Acceptance Criteria

1. WHEN the CustomAmount strategy is selected, THE SplitCalculator SHALL assign the specified fixed amounts to the designated participants and split the remainder equally among the remaining participants.

### Requirement 8: Rounding Reconciliation

**User Story:** As a user, I want the split amounts to always add up exactly to the bill total, so that no money is lost or created.

#### Acceptance Criteria

1. THE BillService SHALL ensure that the sum of all share totals equals the grand total exactly after every split calculation.
2. WHEN a rounding difference exists between the sum of shares and the grand total, THE BillService SHALL apply the difference to the first participant's share.
3. THE BillService SHALL ensure the rounding adjustment is less than 0.01 multiplied by the number of participants.

### Requirement 9: Assign Items to Participants

**User Story:** As a user, I want to assign specific items to specific participants, so that item-based splitting reflects who ordered what.

#### Acceptance Criteria

1. WHEN a user assigns an item to one or more participants, THE BillService SHALL update the item's assignedTo list with the provided participant IDs.
2. WHEN an item is assigned, THE BillService SHALL validate that all provided participant IDs exist in the bill.

### Requirement 10: Retrieve Bill Summary

**User Story:** As a user, I want to view a summary of the bill, so that I can review the details before or after splitting.

#### Acceptance Criteria

1. WHEN a user requests a bill summary, THE BillService SHALL return a BillSummary containing the bill details, participants, items, and the most recent split result if available.

### Requirement 11: Split Calculation Determinism

**User Story:** As a developer, I want split calculations to be deterministic, so that the same inputs always produce the same outputs.

#### Acceptance Criteria

1. WHEN calculateSplit is called multiple times with the same bill and strategy, THE BillService SHALL return identical SplitResult objects each time.

### Requirement 12: Share Integrity

**User Story:** As a user, I want every participant to receive exactly one share and no share to be negative, so that the split is fair and complete.

#### Acceptance Criteria

1. THE SplitCalculator SHALL return exactly one Share for each Participant in the bill.
2. THE SplitCalculator SHALL ensure that every Share has a total greater than or equal to zero.

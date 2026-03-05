# Implementation Plan: Split Bill

## Overview

Implement a bill-splitting system in PHP 8.1+ that supports equal, item-based, custom percentage, and custom amount split strategies with tax/tip calculation and rounding reconciliation. The implementation follows a layered architecture: data models → calculators → service → controller.

## Tasks

- [ ] 1. Create data models and enums
  - [x] 1.1 Create the SplitStrategy enum and all value objects (Participant, Item, Share, TaxTipResult, SplitResult, BillSummary, Bill)
    - Define `SplitStrategy` enum with cases: Equal, ByItem, CustomPercent, CustomAmount
    - Define `Participant` with readonly `id` and `name`
    - Define `Item` with readonly `id`, `name`, `price`, `quantity`, and `assignedTo` array
    - Define `Share` with `participantId`, `participantName`, `subtotal`, `tax`, `tip`, `total`
    - Define `TaxTipResult` with readonly `subtotal`, `taxAmount`, `tipAmount`, `grandTotal`
    - Define `SplitResult` with readonly `billId`, `grandTotal`, `shares`, `strategy`, `isReconciled`
    - Define `BillSummary` with bill details, participants, items, and optional last split result
    - Define `Bill` with readonly `id`, `participants`, `items`, `taxRate`, `tipPercent`, `tipOnPreTax`, `createdAt`
    - _Requirements: 1.1, 1.2, 1.3_

- [ ] 2. Implement TaxTipCalculator
  - [~] 2.1 Implement TaxTipCalculatorInterface and TaxTipCalculator class
    - Create `TaxTipCalculatorInterface` with `compute(float $subtotal, float $taxRate, float $tipPercent, bool $tipOnPreTax): TaxTipResult`
    - Implement tax calculation as `round($subtotal * $taxRate, 2)`
    - Implement tip calculation: pre-tax uses `round($subtotal * $tipPercent, 2)`, post-tax uses `round(($subtotal + $taxAmount) * $tipPercent, 2)`
    - Compute grandTotal as `$subtotal + $taxAmount + $tipAmount`
    - _Requirements: 3.1, 3.2, 3.3, 3.4_

  - [ ]* 2.2 Write property test: Tax and Tip Computation Accuracy
    - **Property 7: Tax and Tip Computation Accuracy**
    - Generate random valid subtotals (0.01–10000), tax rates (0–0.99), tip percents (0–1.0), and tipOnPreTax booleans
    - Assert taxAmount === round(subtotal × taxRate, 2)
    - Assert tipAmount matches pre-tax or post-tax formula based on flag
    - Assert grandTotal === subtotal + taxAmount + tipAmount
    - **Validates: Requirements 3.1, 3.2, 3.3, 3.4**

  - [ ]* 2.3 Write unit tests for TaxTipCalculator
    - Test pre-tax tip calculation with known values
    - Test post-tax tip calculation with known values
    - Test zero tax rate and zero tip percent
    - Test rounding behavior with values that produce long decimals
    - _Requirements: 3.1, 3.2, 3.3, 3.4_

- [ ] 3. Implement split strategy classes
  - [~] 3.1 Implement EqualSplitter
    - Create `EqualSplitter` class
    - Implement equal division using floor to 2 decimal places
    - Distribute remainder cents to first participants in order
    - Ensure max difference between any two shares is at most 0.01
    - _Requirements: 4.1, 4.2, 4.3_

  - [ ]* 3.2 Write property test: Equal Split Fairness
    - **Property 4: Equal Split Fairness**
    - Generate random valid grand totals and participant lists (2–20)
    - Assert max difference between any two share totals is at most 0.01
    - **Validates: Requirements 4.1, 4.2, 4.3**

  - [~] 3.3 Implement ItemBasedSplitter
    - Create `ItemBasedSplitter` class
    - Assign each item's cost to its assignedTo participants; split shared items equally among all
    - Distribute shared item remainder cents in order
    - Calculate proportional tax and tip per participant based on subtotal ratio
    - _Requirements: 5.1, 5.2, 5.3, 5.4_

  - [ ]* 3.4 Write property test: Item Assignment Integrity
    - **Property 5: Item Assignment Integrity**
    - Generate random bills with mixed assigned and shared items
    - Assert each participant's subtotal includes only their assigned items plus proportional shared items
    - Assert a participant with no assigned items and no shared items has subtotal of zero
    - **Validates: Requirements 5.1, 5.2, 5.4**

  - [ ]* 3.5 Write property test: Proportional Tax and Tip in Item-Based Split
    - **Property 6: Proportional Tax and Tip in Item-Based Split**
    - Generate random valid item-based bills
    - Assert each participant's tax and tip are proportional to their subtotal relative to the bill subtotal
    - **Validates: Requirement 5.3**

  - [~] 3.6 Implement CustomPercentSplitter
    - Create `CustomPercentSplitter` class
    - Multiply grand total by each participant's assigned percentage
    - Validate that percentages sum to 1.0; throw InvalidArgumentException if not
    - _Requirements: 6.1, 6.2_

  - [ ]* 3.7 Write property test: Custom Percent Proportionality
    - **Property 8: Custom Percent Proportionality**
    - Generate random grand totals and percentage distributions summing to 1.0
    - Assert each share (before reconciliation) equals grandTotal × assigned percentage
    - **Validates: Requirement 6.1**

  - [~] 3.8 Implement CustomAmountSplitter
    - Create `CustomAmountSplitter` class
    - Assign fixed amounts to designated participants
    - Split remainder equally among remaining participants
    - _Requirements: 7.1_

  - [ ]* 3.9 Write property test: Custom Amount Remainder Distribution
    - **Property 11: Custom Amount Remainder Distribution**
    - Generate random grand totals, fixed amounts for some participants, and remaining participants
    - Assert fixed-amount participants receive exactly their amounts
    - Assert remainder is split equally among remaining participants
    - **Validates: Requirement 7.1**

- [ ] 4. Implement SplitCalculator
  - [~] 4.1 Implement SplitCalculatorInterface and SplitCalculator class
    - Create `SplitCalculatorInterface` with `split(float $total, array $participants, SplitStrategy $strategy, ?array $customData = null): array`
    - Implement strategy delegation: route to EqualSplitter, ItemBasedSplitter, CustomPercentSplitter, or CustomAmountSplitter based on strategy enum
    - _Requirements: 4.1, 5.1, 6.1, 7.1_

  - [ ]* 4.2 Write property test: Participant Coverage
    - **Property 2: Participant Coverage**
    - Generate random valid bills and strategies
    - Assert the number of returned shares equals the number of participants
    - Assert exactly one share per participant
    - **Validates: Requirement 12.1**

  - [ ]* 4.3 Write property test: Non-Negative Shares
    - **Property 3: Non-Negative Shares**
    - Generate random valid bills and strategies
    - Assert every share total is >= 0
    - **Validates: Requirement 12.2**

- [~] 5. Checkpoint
  - Ensure all tests pass, ask the user if questions arise.

- [ ] 6. Implement BillRepository and validation logic
  - [~] 6.1 Create BillRepositoryInterface and an in-memory InMemoryBillRepository
    - Define `BillRepositoryInterface` with `save(Bill $bill): void`, `findById(string $id): ?Bill`, `update(Bill $bill): void`
    - Implement `InMemoryBillRepository` storing bills in an associative array
    - _Requirements: 1.2_

  - [~] 6.2 Implement bill data validation logic
    - Create a `BillValidator` class (or validation method within BillService)
    - Validate: at least 2 participants, non-empty items, positive prices, quantity >= 1
    - Validate: taxRate in [0, 1), tipPercent in [0, 1]
    - Validate: no duplicate participant IDs, no duplicate item IDs
    - Validate: all assignedTo participant IDs exist in the bill's participants
    - Throw `\InvalidArgumentException` with appropriate messages for each violation
    - _Requirements: 2.1, 2.2, 2.3, 2.4, 2.5, 2.6, 2.7, 2.8, 2.9_

  - [ ]* 6.3 Write property test: Invalid Input Rejection
    - **Property 9: Invalid Input Rejection**
    - Generate invalid bill inputs: fewer than 2 participants, empty items, non-positive prices, invalid quantities, out-of-range tax/tip, unknown participant IDs in assignments, duplicate IDs
    - Assert InvalidArgumentException is thrown for each invalid case
    - **Validates: Requirements 2.1, 2.2, 2.3, 2.4, 2.5, 2.6, 2.7, 2.8, 2.9, 6.2**

  - [ ]* 6.4 Write unit tests for bill validation
    - Test each validation rule with specific invalid inputs
    - Test that valid inputs pass without exception
    - _Requirements: 2.1, 2.2, 2.3, 2.4, 2.5, 2.6, 2.7, 2.8, 2.9_

- [ ] 7. Implement BillService
  - [~] 7.1 Implement BillServiceInterface and BillService class
    - Implement `createBill()`: validate inputs, generate UUID, create Bill, persist via repository, return bill ID
    - Implement `calculateSplit()`: retrieve bill, compute tax/tip via TaxTipCalculator, delegate to SplitCalculator, reconcile rounding, return SplitResult
    - Implement `assignItem()`: retrieve bill, validate participant IDs, update item assignments
    - Implement `getBillSummary()`: retrieve bill and return BillSummary with last split result if available
    - _Requirements: 1.1, 1.2, 1.3, 8.1, 8.2, 8.3, 9.1, 9.2, 10.1_

  - [~] 7.2 Implement reconcileRounding within BillService
    - Calculate difference between sum of share totals and grand total
    - Apply difference to first participant's share
    - Ensure adjustment is less than 0.01 × number of participants
    - _Requirements: 8.1, 8.2, 8.3_

  - [ ]* 7.3 Write property test: Total Reconciliation
    - **Property 1: Total Reconciliation**
    - Generate random valid bills across all strategies
    - Assert sum of all share totals equals grand total exactly
    - **Validates: Requirements 8.1, 8.2, 8.3**

  - [ ]* 7.4 Write property test: Split Calculation Determinism
    - **Property 10: Split Calculation Determinism**
    - Generate random valid bills and strategies
    - Call calculateSplit twice with identical inputs
    - Assert both SplitResult objects are identical
    - **Validates: Requirement 11.1**

  - [ ]* 7.5 Write unit tests for BillService
    - Test createBill returns a valid bill ID and persists the bill
    - Test calculateSplit with Equal strategy using the design's Example 1 (3 friends, pizza/pasta/salad)
    - Test calculateSplit with ByItem strategy using the design's Example 2 (steak/soup/shared appetizer)
    - Test calculateSplit with CustomPercent strategy using the design's Example 3 (60/40 split)
    - Test assignItem updates item assignments correctly
    - Test getBillSummary returns correct data
    - _Requirements: 1.1, 1.2, 1.3, 4.1, 5.1, 6.1, 8.1, 9.1, 10.1_

- [~] 8. Checkpoint
  - Ensure all tests pass, ask the user if questions arise.

- [ ] 9. Implement BillController
  - [~] 9.1 Create BillController class
    - Implement `createBill()` action: accept request data, delegate to BillService, return bill ID response
    - Implement `splitBill()` action: accept bill ID and strategy, delegate to BillService, return SplitResult response
    - Implement `assignItem()` action: accept bill ID, item ID, and participant IDs, delegate to BillService
    - Implement `getBillSummary()` action: accept bill ID, return BillSummary response
    - Handle InvalidArgumentException and return appropriate error responses
    - _Requirements: 1.1, 4.1, 5.1, 6.1, 7.1, 9.1, 10.1_

  - [ ]* 9.2 Write unit tests for BillController
    - Test each action with valid inputs returns expected responses
    - Test error handling returns appropriate error messages
    - _Requirements: 1.1, 9.1, 10.1_

- [~] 10. Final checkpoint
  - Ensure all tests pass, ask the user if questions arise.

## Notes

- Tasks marked with `*` are optional and can be skipped for faster MVP
- Each task references specific requirements for traceability
- Checkpoints ensure incremental validation
- Property tests validate universal correctness properties from the design document
- Unit tests validate specific examples and edge cases
- Implementation uses PHP 8.1+ features: enums, readonly properties, named arguments
- Use `ramsey/uuid` for ID generation and PHPUnit with Eris for testing

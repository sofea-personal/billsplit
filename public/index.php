<?php
declare(strict_types=1);
require_once __DIR__ . '/../vendor/autoload.php';
use App\Models\{Bill, Item, Participant, Share, SplitResult, SplitStrategy, TaxTipResult};

$DOLLAR = chr(36);
$isExport = ($_POST['_export'] ?? '') === '1';
$results = [];
$grandTotals = [];
$paidTotals = [];
$settlements = [];
$categoryTotals = []; // category => total
$error = null;
$categories = ['Food', 'Drinks', 'Dessert', 'Coffee', 'Fast Food', 'Fine Dining', 'Bar', 'Other'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $names = array_filter(array_map('trim', explode(',', $_POST['participants'] ?? '')));
        if (count($names) < 2) throw new \InvalidArgumentException('Need at least 2 participants.');
        $participants = [];
        foreach ($names as $i => $name) {
            $participants[] = new Participant(id: 'p'.($i+1), name: $name);
            $grandTotals[$name] = 0.0;
            $paidTotals[$name] = 0.0;
        }
        $RN = $_POST['receipt_name'] ?? [];
        $RT = $_POST['receipt_tax'] ?? [];
        $RP = $_POST['receipt_tip'] ?? [];
        $RS = $_POST['receipt_strategy'] ?? [];
        $RY = $_POST['receipt_payer'] ?? [];
        $RC = $_POST['receipt_category'] ?? [];
        $RI = $_POST['ritem_name'] ?? [];
        $RIP = $_POST['ritem_price'] ?? [];
        $RIQ = $_POST['ritem_qty'] ?? [];

        foreach ($RN as $r => $rName) {
            $rName = trim($rName);
            if ($rName === '') continue;
            $items = []; $subtotal = 0.0;
            foreach (($RI[$r] ?? []) as $i => $iName) {
                $iName = trim($iName);
                if ($iName === '') continue;
                $price = (float)($RIP[$r][$i] ?? 0);
                $qty = max(1, (int)($RIQ[$r][$i] ?? 1));
                $items[] = new Item(id: "r{$r}i{$i}", name: $iName, price: $price, quantity: $qty);
                $subtotal += $price * $qty;
            }
            if (empty($items)) continue;
            $taxRate = (float)($RT[$r] ?? 0) / 100;
            $tipPct = (float)($RP[$r] ?? 0) / 100;
            $strategy = SplitStrategy::Equal;
            $payer = trim($RY[$r] ?? '');
            $cat = trim($RC[$r] ?? 'Other');
            $bill = new Bill(id: 'bill-'.bin2hex(random_bytes(4)), participants: $participants, items: $items, taxRate: $taxRate, tipPercent: $tipPct, tipOnPreTax: true, createdAt: new \DateTimeImmutable());
            $taxAmt = round($subtotal * $taxRate, 2);
            $tipAmt = round($subtotal * $tipPct, 2);
            $grand = $subtotal + $taxAmt + $tipAmt;
            $taxTip = new TaxTipResult($subtotal, $taxAmt, $tipAmt, $grand);
            $n = count($participants);
            $pp = floor($grand / $n * 100) / 100;
            $rem = round($grand - ($pp * $n), 2);
            $shares = [];
            foreach ($participants as $i => $p) {
                $t = $pp + ($i === 0 ? $rem : 0.0);
                $shares[] = new Share($p->id, $p->name, round($subtotal/$n,2), round($taxAmt/$n,2), round($tipAmt/$n,2), $t);
                $grandTotals[$p->name] += $t;
            }
            if ($payer !== '' && isset($paidTotals[$payer])) $paidTotals[$payer] += $grand;
            $categoryTotals[$cat] = ($categoryTotals[$cat] ?? 0) + $grand;
            $splitResult = new SplitResult($bill->id, $grand, $shares, $strategy, true);
            $results[] = ['name' => $rName, 'bill' => $bill, 'taxTip' => $taxTip, 'split' => $splitResult, 'payer' => $payer, 'category' => $cat];
        }
        if (empty($results)) throw new \InvalidArgumentException('Add at least one receipt with items.');
        // Settlements
        $balances = [];
        foreach ($names as $nm) $balances[$nm] = round($paidTotals[$nm] - $grandTotals[$nm], 2);
        $debtors = []; $creditors = [];
        foreach ($balances as $nm => $bal) {
            if ($bal < -0.004) $debtors[] = ['name'=>$nm,'amount'=>-$bal];
            elseif ($bal > 0.004) $creditors[] = ['name'=>$nm,'amount'=>$bal];
        }
        while (!empty($debtors) && !empty($creditors)) {
            $d =& $debtors[0]; $c =& $creditors[0];
            $tr = min($d['amount'], $c['amount']);
            if ($tr > 0.004) $settlements[] = ['from'=>$d['name'],'to'=>$c['name'],'amount'=>round($tr,2)];
            $d['amount'] = round($d['amount']-$tr,2); $c['amount'] = round($c['amount']-$tr,2);
            if ($d['amount'] < 0.005) array_shift($debtors);
            if ($c['amount'] < 0.005) array_shift($creditors);
        }
    } catch (\Throwable $e) {
        $error = $e->getMessage();
        $results = []; $grandTotals = []; $paidTotals = []; $settlements = []; $categoryTotals = [];
    }
}
// CSV Export
if ($isExport && !empty($results)) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="bill-split-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    // BOM for Excel UTF-8
    fwrite($out, "\xEF\xBB\xBF");
    foreach ($results as $res) {
        fputcsv($out, ['Receipt: ' . $res['name'], 'Category: ' . $res['category'], 'Paid by: ' . ($res['payer'] ?: 'N/A')]);
        fputcsv($out, ['Person', 'Subtotal', 'Tax', 'Tip', 'Total']);
        foreach ($res['split']->shares as $sh) {
            fputcsv($out, [$sh->participantName, number_format($sh->subtotal,2), number_format($sh->tax,2), number_format($sh->tip,2), number_format($sh->total,2)]);
        }
        fputcsv($out, ['Receipt Total', '', '', '', number_format($res['taxTip']->grandTotal, 2)]);
        fputcsv($out, []);
    }
    fputcsv($out, ['--- Grand Summary ---']);
    fputcsv($out, ['Person', 'Owes', 'Paid', 'Balance']);
    foreach ($grandTotals as $nm => $tot) {
        $pd = $paidTotals[$nm] ?? 0;
        $bal = round($pd - $tot, 2);
        fputcsv($out, [$nm, number_format($tot,2), number_format($pd,2), ($bal >= 0 ? '+' : '') . number_format($bal,2)]);
    }
    fputcsv($out, []);
    if (!empty($settlements)) {
        fputcsv($out, ['--- Settlements ---']);
        fputcsv($out, ['From', 'To', 'Amount']);
        foreach ($settlements as $s) {
            fputcsv($out, [$s['from'], $s['to'], number_format($s['amount'], 2)]);
        }
    }
    fclose($out);
    exit;
}
$strategiesJson = json_encode(array_map(fn($s) => ['value'=>$s->value,'label'=>ucwords(str_replace('_',' ',$s->value))], SplitStrategy::cases()));
$categoriesJson = json_encode($categories);
$chartDataJson = json_encode($categoryTotals ?: new \stdClass());

$curSymbols = ['USD'=>chr(36),'EUR'=>'€','GBP'=>'£','JPY'=>'¥','KRW'=>'₩','CNY'=>'¥','INR'=>'₹','THB'=>'฿','CAD'=>chr(36),'AUD'=>chr(36),'SGD'=>chr(36),'MYR'=>'RM'];
$selCur = $_POST['currency'] ?? 'USD';
$SYM = $curSymbols[$selCur] ?? chr(36);

function d(float $v): string { global $SYM; return '<span class="cur" data-val="' . number_format($v, 2) . '">' . $SYM . number_format($v, 2) . '</span>'; }
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Split Bills</title>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4"></script>
<script src="https://cdn.jsdelivr.net/npm/canvas-confetti@1.9.3/dist/confetti.browser.min.js"></script>
<style>
*,*::before,*::after{box-sizing:border-box}
body{font-family:system-ui,-apple-system,sans-serif;max-width:1200px;margin:2rem auto;padding:0 1rem;background:#f8f9fa;color:#212529}
.page-grid{display:grid;grid-template-columns:3fr 2fr;gap:1.5rem;align-items:start}
.col-left,.col-right{min-width:0}
.col-right{position:sticky;top:1rem}
@media(max-width:900px){.page-grid{grid-template-columns:1fr}.col-right{position:static}}
h1{text-align:center;margin-bottom:1.5rem}
h2{margin-top:0}h3{margin:.75rem 0 .25rem}
form{background:#fff;padding:1.5rem;border-radius:8px;box-shadow:0 1px 3px rgba(0,0,0,.1)}
label{display:block;font-weight:600;margin-top:.75rem}
input,select{width:100%;padding:.45rem;border:1px solid #ced4da;border-radius:4px;margin-top:.2rem;font-size:.9rem}
.receipt{border:1px solid #dee2e6;border-radius:6px;padding:1rem;margin-top:1rem;background:#f1f3f5}
.receipt-header{display:flex;gap:.5rem;align-items:end;flex-wrap:wrap}
.receipt-header>div{flex:1;min-width:120px}
.item-row{display:flex;gap:.5rem;margin-top:.25rem;align-items:center}
.item-row input:first-child{flex:2}.item-row input{flex:1}
.item-row .line-total{flex:0 0 70px;text-align:right;font-weight:600;font-size:.9rem;color:#495057}
.receipt-subtotal{text-align:right;font-weight:600;margin-top:.5rem;font-size:.95rem}
.row-4{display:flex;gap:.5rem;margin-top:.5rem}.row-4>div{flex:1}
button{margin-top:1rem;width:100%;padding:.6rem;background:#0d6efd;color:#fff;border:none;border-radius:4px;font-size:1rem;cursor:pointer}
button:hover{background:#0b5ed7}
.btn-sm{width:auto;padding:.3rem .7rem;font-size:.82rem;margin-top:.4rem;background:#6c757d}
.btn-sm:hover{background:#5a6268}
.btn-danger{background:#dc3545}.btn-danger:hover{background:#bb2d3b}
.results{background:#fff;padding:1.5rem;border-radius:8px;box-shadow:0 1px 3px rgba(0,0,0,.1);margin-top:1.5rem}
table{width:100%;border-collapse:collapse;margin-top:.5rem}
th,td{text-align:left;padding:.4rem .5rem;border-bottom:1px solid #dee2e6}
th{background:#f1f3f5}
.totals span{display:inline-block;margin-right:1.2rem;font-size:.9rem}
.error{background:#f8d7da;color:#842029;padding:.75rem;border-radius:4px;margin-top:1rem}
.tag{display:inline-block;background:#e9ecef;padding:.15rem .5rem;border-radius:3px;font-size:.8rem}
.cat-tag{display:inline-block;background:#d0d1ff;color:#3d348b;padding:.15rem .5rem;border-radius:3px;font-size:.8rem;margin-left:.5rem}
.payer-tag{display:inline-block;background:#cff4fc;color:#055160;padding:.15rem .5rem;border-radius:3px;font-size:.8rem;margin-left:.5rem}
.grand-summary{background:#d1e7dd;padding:1.25rem;border-radius:8px}
.grand-summary table th{background:#a3cfbb}
.chart-box{background:#fff;padding:1.25rem;border-radius:8px;margin-top:1.5rem;box-shadow:0 1px 3px rgba(0,0,0,.1)}
.settlements{background:#fff3cd;padding:1.25rem;border-radius:8px;margin-top:1.5rem}
.settlements table th{background:#ffe69c}
.settlement-row{font-size:1.05rem;padding:.6rem .5rem}
.arrow{color:#6c757d;margin:0 .5rem}
.btn-paid{width:auto;padding:.3rem .7rem;font-size:.82rem;margin:0;background:#198754;border:none;color:#fff;border-radius:4px;cursor:pointer}
.btn-paid:hover{background:#157347}
.btn-paid.done{background:#adb5bd;cursor:default}
.settlement-row.settled td{text-decoration:line-through;opacity:.5}
.settlement-row.settled .btn-paid{text-decoration:none;opacity:1}
</style>
</head>
<body>
<h1 contenteditable="true" spellcheck="false" style="outline:none;cursor:text">&#128181; Split Multiple Bills</h1>
<div class="page-grid">
<div class="col-left">
<form method="POST">
  <label for="participants">Participants (shared across all receipts)</label>
  <input type="text" id="participants" name="participants" placeholder="Alice, Bob, Carol" value="<?= htmlspecialchars($_POST['participants'] ?? '') ?>" required>
  <div style="display:flex;gap:.5rem;margin-top:.5rem">
    <div style="flex:0 0 120px">
      <label for="currency">Currency</label>
      <select id="currency" name="currency">
        <?php
        $currencies = [
            'USD' => 'USD (\$)', 'EUR' => 'EUR (€)', 'GBP' => 'GBP (£)', 'JPY' => 'JPY (¥)',
            'KRW' => 'KRW (₩)', 'CNY' => 'CNY (¥)', 'INR' => 'INR (₹)', 'THB' => 'THB (฿)',
            'CAD' => 'CAD (\$)', 'AUD' => 'AUD (\$)', 'SGD' => 'SGD (\$)', 'MYR' => 'MYR (RM)',
        ];
        $selCur = $_POST['currency'] ?? 'USD';
        foreach ($currencies as $code => $label): ?>
        <option value="<?= $code ?>" <?= $selCur === $code ? 'selected' : '' ?>><?= $label ?></option>
        <?php endforeach; ?>
      </select>
    </div>
  </div>
  <div id="receipts-container">
<?php
$rNames = $_POST['receipt_name'] ?? [];
$rTaxes = $_POST['receipt_tax'] ?? [];
$rTips = $_POST['receipt_tip'] ?? [];
$rStrats = $_POST['receipt_strategy'] ?? [];
$rPayers = $_POST['receipt_payer'] ?? [];
$rCats = $_POST['receipt_category'] ?? [];
$rIN = $_POST['ritem_name'] ?? [];
$rIR = $_POST['ritem_price'] ?? [];
$rIQ = $_POST['ritem_qty'] ?? [];
foreach ($rNames as $r => $rn):
    $iN = $rIN[$r] ?? []; $iP = $rIR[$r] ?? []; $iQ = $rIQ[$r] ?? [];
?>
    <div class="receipt" data-r="<?= $r ?>">
      <div class="receipt-header">
        <div style="flex:2"><label>Receipt Name</label><input type="text" name="receipt_name[]" value="<?= htmlspecialchars($rn) ?>" placeholder="Restaurant name"></div>
        <div><label>Category</label>
          <input type="text" name="receipt_category[]" placeholder="e.g. Food, Drinks..." value="<?= htmlspecialchars($rCats[$r] ?? '') ?>">
        </div>
        <div><label>Paid By</label>
          <select name="receipt_payer[]" class="payer-select" data-selected="<?= htmlspecialchars($rPayers[$r] ?? '') ?>">
            <option value="">-- Select --</option>
          </select>
        </div>
        <div><button type="button" class="btn-sm btn-danger" onclick="this.closest('.receipt').remove()">Remove</button></div>
      </div>
      <label>Items</label>
      <div class="items-box">
        <?php foreach ($iN as $i => $in): ?>
        <div class="item-row">
          <input type="text" name="ritem_name[<?= $r ?>][]" placeholder="Name" value="<?= htmlspecialchars($in) ?>">
          <input type="number" name="ritem_price[<?= $r ?>][]" placeholder="Price" step="0.01" min="0" value="<?= htmlspecialchars($iP[$i] ?? '') ?>" oninput="updateTotals(this)">
          <input type="number" name="ritem_qty[<?= $r ?>][]" placeholder="Qty" min="1" value="<?= htmlspecialchars($iQ[$i] ?? '1') ?>" oninput="updateTotals(this)">
          <span class="line-total"></span>
        </div>
        <?php endforeach; ?>
      </div>
      <div class="receipt-subtotal">Subtotal: <?= $SYM ?><span class="subtotal-val">0.00</span></div>
      <button type="button" class="btn-sm" onclick="addItemToReceipt(this)">+ Add Item</button>
      <div class="row-4">
        <div><label>Tax %</label><input type="number" name="receipt_tax[]" step="0.1" min="0" value="<?= htmlspecialchars($rTaxes[$r] ?? '8') ?>"></div>
        <div><label>Tip %</label><input type="number" name="receipt_tip[]" step="0.1" min="0" value="<?= htmlspecialchars($rTips[$r] ?? '18') ?>"></div>
      </div>
    </div>
<?php endforeach; ?>
  </div>
  <button type="button" class="btn-sm" onclick="addReceipt()" style="margin-top:.75rem;">+ Add Receipt</button>
  <button type="submit" style="margin-top:1rem">Split All Bills</button>
</form>
<?php if ($error): ?><div class="error"><?= htmlspecialchars($error) ?></div><?php endif; ?>
<?php foreach ($results as $res): ?>
<div class="results">
  <h3>&#129534; <?= htmlspecialchars($res['name']) ?>
    <span class="cat-tag"><?= htmlspecialchars($res['category']) ?></span>
    <?php if ($res['payer']): ?><span class="payer-tag">Paid by <?= htmlspecialchars($res['payer']) ?></span><?php endif; ?>
  </h3>
  <div class="totals">
    <span>Subtotal: <strong><?= d($res['taxTip']->subtotal) ?></strong></span>
    <span>Tax: <strong><?= d($res['taxTip']->taxAmount) ?></strong></span>
    <span>Tip: <strong><?= d($res['taxTip']->tipAmount) ?></strong></span>
    <span>Total: <strong><?= d($res['taxTip']->grandTotal) ?></strong></span>
  </div>
  <table>
    <thead><tr><th>Person</th><th>Subtotal</th><th>Tax</th><th>Tip</th><th>Total</th></tr></thead>
    <tbody>
    <?php foreach ($res['split']->shares as $sh): ?>
    <tr>
      <td><?= htmlspecialchars($sh->participantName) ?></td>
      <td><?= d($sh->subtotal) ?></td><td><?= d($sh->tax) ?></td><td><?= d($sh->tip) ?></td>
      <td><strong><?= d($sh->total) ?></strong></td>
    </tr>
    <?php endforeach; ?>
    <tr style="border-top:2px solid #212529;">
      <td><strong>Total</strong></td>
      <td><strong><?= d(array_sum(array_map(fn($s)=>$s->subtotal,$res['split']->shares))) ?></strong></td>
      <td><strong><?= d(array_sum(array_map(fn($s)=>$s->tax,$res['split']->shares))) ?></strong></td>
      <td><strong><?= d(array_sum(array_map(fn($s)=>$s->tip,$res['split']->shares))) ?></strong></td>
      <td><strong><?= d(array_sum(array_map(fn($s)=>$s->total,$res['split']->shares))) ?></strong></td>
    </tr>
    </tbody>
  </table>
</div>
<?php endforeach; ?>
</div><!-- col-left -->
<div class="col-right">
<?php if (!empty($results)): ?>
<div style="display:flex;gap:.5rem;margin-bottom:.75rem">
  <button type="button" class="btn-sm" style="background:#198754" onclick="document.getElementById('exportForm').submit()">Export CSV &#128196;</button>
  <a href="/" class="btn-sm" style="background:#dc3545;color:#fff;text-decoration:none;text-align:center;display:inline-block">Reset &#8635;</a>
</div>
<form id="exportForm" method="POST" style="display:none">
  <input type="hidden" name="_export" value="1">
  <input type="hidden" name="currency" value="<?= htmlspecialchars($selCur) ?>">
  <input type="hidden" name="participants" value="<?= htmlspecialchars($_POST['participants'] ?? '') ?>">
  <?php foreach ($rNames as $r => $rn): ?>
  <input type="hidden" name="receipt_name[]" value="<?= htmlspecialchars($rn) ?>">
  <input type="hidden" name="receipt_category[]" value="<?= htmlspecialchars($rCats[$r] ?? '') ?>">
  <input type="hidden" name="receipt_payer[]" value="<?= htmlspecialchars($rPayers[$r] ?? '') ?>">
  <input type="hidden" name="receipt_tax[]" value="<?= htmlspecialchars($rTaxes[$r] ?? '8') ?>">
  <input type="hidden" name="receipt_tip[]" value="<?= htmlspecialchars($rTips[$r] ?? '18') ?>">
  <?php foreach (($rIN[$r] ?? []) as $i => $in): ?>
  <input type="hidden" name="ritem_name[<?= $r ?>][]" value="<?= htmlspecialchars($in) ?>">
  <input type="hidden" name="ritem_price[<?= $r ?>][]" value="<?= htmlspecialchars($rIR[$r][$i] ?? '') ?>">
  <input type="hidden" name="ritem_qty[<?= $r ?>][]" value="<?= htmlspecialchars($rIQ[$r][$i] ?? '1') ?>">
  <?php endforeach; endforeach; ?>
</form>
<?php endif; ?>
<?php if (!empty($grandTotals)): ?>
<div class="grand-summary" style="margin-top:1.5rem">
  <h2>&#128176; Grand Summary</h2>
  <table>
    <thead><tr><th>Person</th><th>Owes</th><th>Paid</th><th>Balance</th></tr></thead>
    <tbody>
    <?php $allT=0; foreach ($grandTotals as $nm=>$tot): $allT+=$tot; $pd=$paidTotals[$nm]??0; $bal=round($pd-$tot,2); ?>
    <tr>
      <td><?= htmlspecialchars($nm) ?></td>
      <td><?= d($tot) ?></td>
      <td><?= d($pd) ?></td>
      <td style="color:<?= $bal>=0?'#198754':'#dc3545' ?>"><strong><?= ($bal>=0?'+':'') . d($bal) ?></strong></td>
    </tr>
    <?php endforeach; ?>
    <tr style="border-top:2px solid #212529"><td><strong>Combined</strong></td><td><strong><?= d($allT) ?></strong></td><td></td><td></td></tr>
    </tbody>
  </table>
</div>
<?php endif; ?>
<?php if (!empty($settlements)): ?>
<div class="settlements">
  <h2>&#129309; Settlements</h2>
  <table>
    <thead><tr><th>From</th><th></th><th>To</th><th>Amount</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($settlements as $s): ?>
    <tr class="settlement-row">
      <td><strong><?= htmlspecialchars($s['from']) ?></strong></td>
      <td class="arrow">&#10132;</td>
      <td><strong><?= htmlspecialchars($s['to']) ?></strong></td>
      <td><strong><?= d($s['amount']) ?></strong></td>
      <td><button type="button" class="btn-paid" onclick="markPaid(this)">Paid &#10003;</button></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php elseif (!empty($results) && empty($settlements)): ?>
<div class="settlements">
  <h2>&#129309; Settlements</h2>
  <p>No settlements needed. Either everyone is even or no payers were specified.</p>
</div>
<?php endif; ?>
<?php if (!empty($categoryTotals)): ?>
<div class="chart-box">
  <h2>&#128200; Expenses by Category</h2>
  <div style="max-width:250px;margin:0 auto"><canvas id="pieChart"></canvas></div>
</div>
<?php endif; ?>
</div><!-- col-right -->
</div><!-- page-grid -->
<script>
var receiptIdx = <?= count($rNames) ?>;
var CHART_DATA = <?= $chartDataJson ?>;
var COLORS = ['#ff6384','#36a2eb','#ffce56','#4bc0c0','#9966ff','#ff9f40','#c9cbcf','#e7e9ed'];
var CUR = <?= json_encode($SYM) ?>;
var CUR_MAP = {'USD':'\x24','EUR':'€','GBP':'£','JPY':'¥','KRW':'₩','CNY':'¥','INR':'₹','THB':'฿','CAD':'\x24','AUD':'\x24','SGD':'\x24','MYR':'RM'};

function getParticipantNames() {
  return document.getElementById('participants').value.split(',').map(function(s){return s.trim()}).filter(Boolean);
}
function refreshPayerDropdowns() {
  var names = getParticipantNames();
  var sels = document.querySelectorAll('.payer-select');
  for (var i=0;i<sels.length;i++) {
    var sel=sels[i], prev=sel.value||sel.getAttribute('data-selected')||'';
    var h='<option value="">-- Select --</option>';
    for (var j=0;j<names.length;j++) h+='<option value="'+names[j]+'"'+(names[j]===prev?' selected':'')+'>'+names[j]+'</option>';
    sel.innerHTML=h;
  }
}
document.getElementById('participants').addEventListener('input', refreshPayerDropdowns);

function addReceipt() {
  var c=document.getElementById('receipts-container'), r=receiptIdx++;
  var div=document.createElement('div');
  div.className='receipt';
  div.innerHTML=
    '<div class="receipt-header">'+
      '<div style="flex:2"><label>Receipt Name</label><input type="text" name="receipt_name[]" placeholder="Restaurant name"></div>'+
      '<div><label>Category</label><input type="text" name="receipt_category[]" placeholder="e.g. Food, Drinks..."></div>'+
      '<div><label>Paid By</label><select name="receipt_payer[]" class="payer-select" data-selected=""><option value="">-- Select --</option></select></div>'+
      '<div><button type="button" class="btn-sm btn-danger" onclick="this.closest(\'.receipt\').remove()">Remove</button></div>'+
    '</div>'+
    '<label>Items</label>'+
    '<div class="items-box">'+
      '<div class="item-row">'+
        '<input type="text" name="ritem_name['+r+'][]" placeholder="Name">'+
        '<input type="number" name="ritem_price['+r+'][]" placeholder="Price" step="0.01" min="0" oninput="updateTotals(this)">'+
        '<input type="number" name="ritem_qty['+r+'][]" placeholder="Qty" min="1" value="1" oninput="updateTotals(this)">'+
        '<span class="line-total"></span>'+
      '</div>'+
    '</div>'+
    '<div class="receipt-subtotal">Subtotal: '+CUR+'<span class="subtotal-val">0.00</span></div>'+
    '<button type="button" class="btn-sm" onclick="addItemToReceipt(this)">+ Add Item</button>'+
    '<div class="row-4">'+
      '<div><label>Tax %</label><input type="number" name="receipt_tax[]" step="0.1" min="0" value="8"></div>'+
      '<div><label>Tip %</label><input type="number" name="receipt_tip[]" step="0.1" min="0" value="18"></div>'+
    '</div>';
  c.appendChild(div);
  refreshPayerDropdowns();
}

function addItemToReceipt(btn) {
  var receipt=btn.closest('.receipt'), box=receipt.querySelector('.items-box');
  var existing=box.querySelector('input[name^="ritem_name"]');
  var m=existing?existing.name.match(/\[(\d+)\]/):null, r=m?m[1]:receiptIdx;
  var row=document.createElement('div');
  row.className='item-row';
  row.innerHTML=
    '<input type="text" name="ritem_name['+r+'][]" placeholder="Name">'+
    '<input type="number" name="ritem_price['+r+'][]" placeholder="Price" step="0.01" min="0" oninput="updateTotals(this)">'+
    '<input type="number" name="ritem_qty['+r+'][]" placeholder="Qty" min="1" value="1" oninput="updateTotals(this)">'+
    '<span class="line-total"></span>';
  box.appendChild(row);
}

function updateTotals(el) {
  var receipt=el.closest('.receipt'), sub=0;
  var rows=receipt.querySelectorAll('.item-row');
  for(var i=0;i<rows.length;i++){
    var p=parseFloat((rows[i].querySelector('input[name*="price"]')||{}).value)||0;
    var q=parseInt((rows[i].querySelector('input[name*="qty"]')||{}).value)||1;
    var lt=p*q; sub+=lt;
    var sp=rows[i].querySelector('.line-total');
    if(sp) sp.textContent=lt>0?CUR+lt.toFixed(2):'';
  }
  var sv=receipt.querySelector('.subtotal-val');
  if(sv) sv.textContent=sub.toFixed(2);
}

function markPaid(btn) {
  var row=btn.closest('tr');
  if(row.classList.contains('settled')){row.classList.remove('settled');btn.classList.remove('done');btn.textContent='Paid \u2713';}
  else{
    row.classList.add('settled');btn.classList.add('done');btn.textContent='Undo';
    var rect=btn.getBoundingClientRect();
    var x=(rect.left+rect.width/2)/window.innerWidth;
    var y=(rect.top+rect.height/2)/window.innerHeight;
    confetti({particleCount:80,spread:60,origin:{x:x,y:y},colors:['#198754','#ffce56','#36a2eb','#ff6384','#4bc0c0']});
  }
}

document.addEventListener('DOMContentLoaded', function() {
  refreshPayerDropdowns();
  var rs=document.querySelectorAll('.receipt');
  for(var i=0;i<rs.length;i++){var f=rs[i].querySelector('input[name*="price"]');if(f)updateTotals(f);}
  // Currency switcher
  document.getElementById('currency').addEventListener('change', function() {
    CUR = CUR_MAP[this.value] || '\x24';
    // Update all line totals and subtotals
    var receipts=document.querySelectorAll('.receipt');
    for(var i=0;i<receipts.length;i++){var f=receipts[i].querySelector('input[name*="price"]');if(f)updateTotals(f);}
    // Update all rendered dollar amounts in results
    var cells=document.querySelectorAll('.cur');
    for(var i=0;i<cells.length;i++){
      var v=cells[i].getAttribute('data-val');
      cells[i].textContent=CUR+v;
    }
  });
  // Pie chart
  var keys=Object.keys(CHART_DATA);
  if(keys.length>0){
    new Chart(document.getElementById('pieChart'),{
      type:'pie',
      data:{labels:keys,datasets:[{data:keys.map(function(k){return CHART_DATA[k]}),backgroundColor:COLORS.slice(0,keys.length)}]},
      options:{responsive:true,plugins:{legend:{position:'bottom'}}}
    });
  }
});
</script>
</body>
</html>

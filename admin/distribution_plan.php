<?php
require_once __DIR__ . '/session.php';
admin_require_login();
require_once __DIR__ . '/../dbconnect.php';
require_once __DIR__ . '/includes/distribution.php';
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/../brgy_liga/includes/db_utils.php';

ensure_distribution_schema($conn);
$rationMap = load_ration_standards($conn);
$stockSummary = get_available_stock_summary($conn);

// Preload barangays server-side to guarantee a functional dropdown without JS
$preloadBarangays = [];
try {
  $useLiga = false;
  if ($chk = $conn->query("SHOW TABLES LIKE 'brgyliga'")) {
    $hasLiga = $chk->num_rows > 0; $chk->close();
    if ($hasLiga) {
      if ($cnt = $conn->query("SELECT COUNT(*) AS c FROM brgyliga WHERE barangay_name IS NOT NULL AND barangay_name<>''")) {
        $useLiga = ((int)($cnt->fetch_assoc()['c'] ?? 0)) > 0; $cnt->close();
      }
    }
  }
  if ($useLiga) {
    $resBrgyCol = detect_residents_barangay_col($conn);
    $sql = "SELECT b.barangay_name AS barangay,
                   COALESCE(COUNT(r.id),0) AS resident_count,
                   COALESCE(SUM(CASE WHEN r.family_members IS NULL OR r.family_members=0 THEN 1 ELSE r.family_members END),0) AS total_family_members
            FROM brgyliga b
            LEFT JOIN residents r ON TRIM(LOWER(r.`$resBrgyCol`)) = TRIM(LOWER(b.barangay_name))
            WHERE (b.status IS NULL OR b.status='Active')
              AND b.barangay_name IS NOT NULL AND b.barangay_name<>''
            GROUP BY b.barangay_name
            ORDER BY b.barangay_name";
    if ($res = $conn->query($sql)) {
      while ($r = $res->fetch_assoc()) {
        $preloadBarangays[] = [
          'barangay' => $r['barangay'],
          'resident_count' => (int)($r['resident_count'] ?? 0),
          'total_family_members' => (int)($r['total_family_members'] ?? 0)
        ];
      }
      $res->close();
    }
  }
  if (empty($preloadBarangays)) {
    // Try residents-derived list
    $resBrgyCol = detect_residents_barangay_col($conn);
    if ($chk2 = $conn->query("SHOW TABLES LIKE 'residents'")) { $hasRes = $chk2->num_rows > 0; $chk2->close(); } else { $hasRes = false; }
    if ($hasRes) {
      $sql = "SELECT TRIM(r.`$resBrgyCol`) AS barangay,
                     COUNT(*) AS resident_count,
                     COALESCE(SUM(CASE WHEN r.family_members IS NULL OR r.family_members=0 THEN 1 ELSE r.family_members END),0) AS total_family_members
              FROM residents r
              WHERE TRIM(r.`$resBrgyCol`) <> '' AND r.`$resBrgyCol` IS NOT NULL
              GROUP BY TRIM(r.`$resBrgyCol`)
              ORDER BY TRIM(r.`$resBrgyCol`)";
      if ($res = $conn->query($sql)) {
        while ($r = $res->fetch_assoc()) {
          $preloadBarangays[] = [
            'barangay' => $r['barangay'],
            'resident_count' => (int)($r['resident_count'] ?? 0),
            'total_family_members' => (int)($r['total_family_members'] ?? 0)
          ];
        }
        $res->close();
      }
    }
  }
  if (empty($preloadBarangays)) {
    // Static fallback
    foreach ([
      "Alta Vista", "Bagong Buhay", "Bantigue", "Barangay 1 Poblacion", "Barangay 2 Poblacion",
      "Barangay 3 Poblacion", "Barangay 4 Poblacion", "Barangay 5 Poblacion", "Barangay 6 Poblacion",
      "Barangay 7 Poblacion", "Bato", "Batuan", "Bugnay", "Can-Adieng", "Can-Untog"
    ] as $b) { $preloadBarangays[] = ['barangay'=>$b,'resident_count'=>0,'total_family_members'=>0]; }
  }
} catch (Throwable $e) { /* ignore */ }
?>
<div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
  <h1 class="h2 text-primary-custom"><i class="fas fa-truck-loading me-2"></i>Distribution Planning</h1>
</div>
<!-- Simple Planning Module (Top) -->
<div class="card mb-4">
  <div class="card-header"><strong>Simple Planning (Families Only)</strong></div>
  <div class="card-body">
    <form id="s_planForm" class="row g-3">
      <div class="col-md-3">
        <label class="form-label">Families / Units *</label>
        <input type="number" min="1" class="form-control" id="s_familiesInput" required value="100">
      </div>
      <div class="col-md-9">
        <div class="d-flex justify-content-between align-items-center">
          <label class="form-label mb-0">Ration Overrides (per family)</label>
          <div class="form-check form-check-inline">
            <input class="form-check-input" type="checkbox" id="s_autoScaleChk">
            <label class="form-check-label small" for="s_autoScaleChk">Auto-scale by inventory</label>
          </div>
        </div>
        <div class="row g-2">
          <?php foreach ($rationMap as $key=>$val): $k = strtolower($key); $stk = $stockSummary[$k] ?? null; $stkVal = $stk ? $stk['value'] : null; $stkUnit = $stk ? $stk['unit'] : null; $stkText = $stkVal!==null ? rtrim(rtrim(number_format($stkVal,2,'.',''),'0'),'.').($stkUnit?(' '.$stkUnit):'') : null; ?>
          <div class="col-6 col-md-3">
            <div class="input-group input-group-sm">
              <span class="input-group-text text-capitalize"><?php echo htmlspecialchars($key); ?></span>
              <input type="number" step="0.01" min="0" inputmode="decimal" class="form-control s-ration-override" data-key="<?php echo htmlspecialchars($k); ?>" value="<?php echo htmlspecialchars($val); ?>">
            </div>
            <?php if ($stkText): ?><div class="form-text">Stock: <?php echo htmlspecialchars($stkText); ?></div><?php endif; ?>
          </div>
          <?php endforeach; ?>
        </div>
        <div class="form-text">Adjust per-family ration before computing.</div>
      </div>
      <div class="col-12 d-flex gap-2">
        <button type="button" id="s_computeBtn" class="btn btn-primary"><i class="fas fa-calculator me-1"></i>Compute Plan</button>
        <button type="button" id="s_finalizeBtn" class="btn btn-success"><i class="fas fa-check me-1"></i>Finalize & Deduct</button>
      </div>
    </form>
  </div>
</div>
<div id="s_resultsSection" style="display:none;">
  <div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
      <strong>Computed Requirements (Simple)</strong>
      <div class="d-flex gap-2">
        <button class="btn btn-sm btn-outline-primary" id="s_exportCsvBtn"><i class="fas fa-file-csv me-1"></i>Export CSV</button>
        <button class="btn btn-sm btn-outline-secondary" id="s_recomputeBtn"><i class="fas fa-sync me-1"></i>Recompute</button>
        <button class="btn btn-sm btn-outline-secondary" id="s_closeResultsBtn"><i class="fas fa-times me-1"></i>Close</button>
      </div>
    </div>
    <div class="card-body table-responsive">
      <table class="table table-sm table-hover align-middle" id="s_planTable">
        <thead class="table-light">
          <tr>
            <th>Item</th>
            <th>Inv Cat</th>
            <th>Subcat</th>
            <th>Ration/Family</th>
            <th>Needed</th>
            <th>Current Stock</th>
            <th>Allocated</th>
            <th>Shortfall</th>
            <th>Remaining Stock</th>
            <th>Cost/Unit</th>
            <th>Allocated Cost</th>
          </tr>
        </thead>
        <tbody></tbody>
      </table>
      <div id="s_summary" class="mt-3 small"></div>
      <div id="s_packsSection" class="mt-4" style="display:none;">
        <h6 class="fw-bold mb-2"><i class="fas fa-boxes me-1"></i>Pack Suggestions</h6>
        <table class="table table-sm" id="s_packsTable">
          <thead class="table-light"><tr><th>Pack</th><th>Type</th><th>Families/Pack</th><th>Packs Needed</th><th>Packs Allocable</th><th>Families Covered</th><th>Coverage %</th></tr></thead>
          <tbody></tbody>
        </table>
      </div>
      <div class="mt-4">
        <button type="button" id="s_addItemBtn" class="btn btn-outline-primary btn-sm"><i class="fas fa-plus me-1"></i>Add Inventory Item</button>
      </div>
    </div>
  </div>
</div>
<div class="card mb-4">
  <div class="card-header"><strong>Plan Inputs</strong></div>
  <div class="card-body">
    <form id="planForm" class="row g-3">
      <div class="col-md-3">
        <div class="d-flex justify-content-between align-items-center">
          <label class="form-label mb-0">Target Barangay</label>
          <button type="button" class="btn btn-sm btn-outline-secondary" id="brgyRefreshBtn" title="Refresh barangays">
            <i class="fas fa-sync"></i>
          </button>
        </div>
        <select class="form-select" id="barangaySelect">
          <option value="">-- Select Barangay --</option>
          <?php foreach ($preloadBarangays as $b): $name=$b['barangay']; $resCt=(int)$b['resident_count']; $famCt=(int)$b['total_family_members']; ?>
            <option value="<?php echo htmlspecialchars($name); ?>" data-residents="<?php echo $resCt; ?>" data-families="<?php echo $famCt; ?>">
              <?php echo htmlspecialchars($name . (($famCt>0||$resCt>0)?(' ('.($famCt>0?$famCt:$resCt).' families)') : '')); ?>
            </option>
          <?php endforeach; ?>
        </select>
        <input type="text" class="form-control form-control-sm mt-2" id="barangayFilter" placeholder="Filter barangays...">
        <div class="form-text" id="barangayStats" style="min-height:1.2em"></div>
      </div>
      <div class="col-md-2">
        <label class="form-label">Families / Units *</label>
        <input type="number" min="1" class="form-control" name="families" id="familiesInput" required value="100">
      </div>
      <div class="col-md-2">
        <label class="form-label">Purok (optional)</label>
        <select class="form-select" id="purokSelect" disabled>
          <option value="">-- Select Purok --</option>
        </select>
      </div>
      <div class="col-md-6">
        <div class="d-flex justify-content-between align-items-center">
          <label class="form-label mb-0">Ration Overrides (per family)</label>
          <div class="form-check form-check-inline">
            <input class="form-check-input" type="checkbox" id="autoScaleChk">
            <label class="form-check-label small" for="autoScaleChk">Auto-scale by inventory</label>
          </div>
        </div>
        <div class="row g-2">
          <?php foreach ($rationMap as $key=>$val): $k = strtolower($key); $stk = $stockSummary[$k] ?? null; $stkVal = $stk ? $stk['value'] : null; $stkUnit = $stk ? $stk['unit'] : null; $stkText = $stkVal!==null ? rtrim(rtrim(number_format($stkVal,2,'.',''),'0'),'.').($stkUnit?(' '.$stkUnit):'') : null; ?>
          <div class="col-6 col-md-3">
            <div class="input-group input-group-sm">
              <span class="input-group-text text-capitalize"><?php echo htmlspecialchars($key); ?></span>
              <input type="number" step="0.01" min="0" inputmode="decimal" class="form-control ration-override" data-key="<?php echo htmlspecialchars($k); ?>" value="<?php echo htmlspecialchars($val); ?>">
            </div>
            <?php if ($stkText): ?><div class="form-text">Stock: <?php echo htmlspecialchars($stkText); ?></div><?php endif; ?>
          </div>
          <?php endforeach; ?>
        </div>
        <div class="form-text">Adjust baseline ration per family before computing. Auto-scale lowers ration if inventory insufficient.</div>
      </div>
      <div class="col-12 d-flex gap-2">
        <button type="button" id="computeBtn" class="btn btn-primary"><i class="fas fa-calculator me-1"></i>Compute Plan</button>
        <button type="button" id="finalizeBtn" class="btn btn-success"><i class="fas fa-check me-1"></i>Finalize & Deduct</button>
      </div>
    </form>
  </div>
</div>
<div id="resultsSection" style="display:none;">
  <div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
      <strong>Computed Requirements</strong>
      <div class="d-flex gap-2">
        <button class="btn btn-sm btn-outline-primary" id="exportCsvBtn"><i class="fas fa-file-csv me-1"></i>Export CSV</button>
        <button class="btn btn-sm btn-outline-secondary" id="recomputeBtn"><i class="fas fa-sync me-1"></i>Recompute</button>
        <button class="btn btn-sm btn-outline-secondary" id="closeResultsBtn"><i class="fas fa-times me-1"></i>Close</button>
      </div>
    </div>
    <div class="card-body table-responsive">
      <table class="table table-sm table-hover align-middle" id="planTable">
        <thead class="table-light">
          <tr>
            <th>Item</th>
            <th>Inv Cat</th>
            <th>Subcat</th>
            <th>Ration/Family</th>
            <th>Needed</th>
            <th>Current Stock</th>
            <th>Allocated</th>
            <th>Shortfall</th>
            <th>Remaining Stock</th>
            <th>Cost/Unit</th>
            <th>Allocated Cost</th>
          </tr>
        </thead>
        <tbody></tbody>
      </table>
      <div id="summary" class="mt-3 small"></div>
      <div id="packsSection" class="mt-4" style="display:none;">
        <h6 class="fw-bold mb-2"><i class="fas fa-boxes me-1"></i>Pack Suggestions</h6>
        <table class="table table-sm" id="packsTable">
          <thead class="table-light"><tr><th>Pack</th><th>Type</th><th>Families/Pack</th><th>Packs Needed</th><th>Packs Allocable</th><th>Families Covered</th><th>Coverage %</th></tr></thead>
          <tbody></tbody>
        </table>
      </div>
      <div class="mt-4">
        <button type="button" id="addItemBtn" class="btn btn-outline-primary btn-sm"><i class="fas fa-plus me-1"></i>Add Inventory Item</button>
      </div>
    </div>
  </div>
</div>
<!-- Finalize Modal -->
<div class="modal fade" id="finalizeModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title"><i class="fas fa-clipboard-check me-2"></i>Finalize Distribution</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <p class="mb-3">This will save the plan as an event and optionally deduct stock.</p>
        <div class="form-check">
          <input class="form-check-input" type="checkbox" id="deductChk" checked>
          <label class="form-check-label" for="deductChk">Deduct allocated quantities from inventory now</label>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="button" class="btn btn-success" id="confirmFinalizeBtn">Finalize</button>
      </div>
    </div>
  </div>
  </div>
<!-- Add Item Modal -->
<div class="modal fade" id="addItemModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title"><i class="fas fa-plus-circle me-2"></i>Add Item to Plan</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <div class="mb-3">
          <input type="text" id="invSearch" class="form-control" placeholder="Search inventory items...">
        </div>
        <div class="table-responsive" style="max-height:400px;">
          <table class="table table-sm" id="invTable">
            <thead class="table-light"><tr><th>Name</th><th>Category</th><th>Subcat</th><th>Qty</th><th>Unit</th><th>Unit Size</th><th>Price</th><th></th></tr></thead>
            <tbody></tbody>
          </table>
        </div>
        <hr>
        <form id="addItemForm" class="row g-2">
          <div class="col-md-6">
            <label class="form-label">Selected Item</label>
            <input type="text" class="form-control" id="selectedItemDisplay" readonly>
            <input type="hidden" id="selectedItemId">
          </div>
          <div class="col-md-3">
            <label class="form-label">Ration / Family *</label>
            <input type="number" step="0.01" min="0" class="form-control" id="selectedItemRation" placeholder="e.g. 1.5" required>
          </div>
          <div class="col-md-3 d-flex align-items-end">
            <button type="submit" class="btn btn-primary w-100" id="confirmAddItemBtn" disabled><i class="fas fa-check me-1"></i>Add</button>
          </div>
        </form>
      </div>
    </div>
  </div>
</div>
<!-- Simple Module Add Item Modal -->
<div class="modal fade" id="s_addItemModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title"><i class="fas fa-plus-circle me-2"></i>Add Item to Plan (Simple)</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <div class="mb-3">
          <input type="text" id="s_invSearch" class="form-control" placeholder="Search inventory items...">
        </div>
        <div class="table-responsive" style="max-height:400px;">
          <table class="table table-sm" id="s_invTable">
            <thead class="table-light"><tr><th>Name</th><th>Category</th><th>Subcat</th><th>Qty</th><th>Unit</th><th>Unit Size</th><th>Price</th><th></th></tr></thead>
            <tbody></tbody>
          </table>
        </div>
        <hr>
        <form id="s_addItemForm" class="row g-2">
          <div class="col-md-6">
            <label class="form-label">Selected Item</label>
            <input type="text" class="form-control" id="s_selectedItemDisplay" readonly>
            <input type="hidden" id="s_selectedItemId">
          </div>
          <div class="col-md-3">
            <label class="form-label">Ration / Family *</label>
            <input type="number" step="0.01" min="0" class="form-control" id="s_selectedItemRation" placeholder="e.g. 1.5" required>
          </div>
          <div class="col-md-3 d-flex align-items-end">
            <button type="submit" class="btn btn-primary w-100" id="s_confirmAddItemBtn" disabled><i class="fas fa-check me-1"></i>Add</button>
          </div>
        </form>
      </div>
    </div>
  </div>
</div>
<script>
(function(){
  const computeBtn = document.getElementById('computeBtn');
  const recomputeBtn = document.getElementById('recomputeBtn');
  const closeResultsBtn = document.getElementById('closeResultsBtn');
  const resultsSection = document.getElementById('resultsSection');
  const planTableBody = document.querySelector('#planTable tbody');
  const summaryEl = document.getElementById('summary');
  const packsSection = document.getElementById('packsSection');
  const packsTableBody = document.querySelector('#packsTable tbody');
  const addItemBtn = document.getElementById('addItemBtn');
  const addItemModalEl = document.getElementById('addItemModal');
  const invTableBody = document.querySelector('#invTable tbody');
  const invSearch = document.getElementById('invSearch');
  const selectedItemDisplay = document.getElementById('selectedItemDisplay');
  const selectedItemId = document.getElementById('selectedItemId');
  const selectedItemRation = document.getElementById('selectedItemRation');
  const confirmAddItemBtn = document.getElementById('confirmAddItemBtn');
  const addItemForm = document.getElementById('addItemForm');
  const finalizeBtn = document.getElementById('finalizeBtn');
  const finalizeModalEl = document.getElementById('finalizeModal');
  const confirmFinalizeBtn = document.getElementById('confirmFinalizeBtn');
  const deductChk = document.getElementById('deductChk');
  const exportCsvBtn = document.getElementById('exportCsvBtn');
  let addedItemRations = {}; // relief_good_id => ration_per_family
  let lastRows = []; // keep track of current plan rows
  let lastOverrides = {}; // snapshot of overrides
  let lastData = null; // full response snapshot
  let lastComputedAt = null; // Date when compute succeeded
  const familiesInput = document.getElementById('familiesInput');
  const barangaySelect = document.getElementById('barangaySelect');
  const barangayStats = document.getElementById('barangayStats');
  const autoScaleChk = document.getElementById('autoScaleChk');
  const purokSelect = document.getElementById('purokSelect');

  async function doCompute(){
    const fam = parseInt(familiesInput.value||'0',10);
    if (!fam || fam < 1){ alert('Enter families count'); return; }
    const overrides = {};
    document.querySelectorAll('.ration-override').forEach(inp=>{
      const k = inp.getAttribute('data-key');
      const v = parseFloat(inp.value||'0');
      overrides[k] = v;
    });
    lastOverrides = overrides;
    planTableBody.innerHTML = '<tr><td colspan="11" class="text-muted">Computing...</td></tr>';
    try {
      const formData = new FormData();
      formData.append('families', fam);
      formData.append('overrides', JSON.stringify(overrides));
      const barangay = barangaySelect.value;
      if (barangay) formData.append('barangay_name', barangay);
      if (autoScaleChk && autoScaleChk.checked) formData.append('auto_scale_inventory','1');
      const r = await fetch('api/compute_distribution.php', { method:'POST', body: formData });
      const data = await r.json();
      if (!data.ok){ throw new Error(data.error||'Failed'); }
      lastData = data; lastComputedAt = new Date();
      renderResults(data);
    } catch(e){
      planTableBody.innerHTML = '<tr><td colspan="11" class="text-danger">Error: '+e.message+'</td></tr>';
    }
  }

  function renderResults(data){
    planTableBody.innerHTML = '';
    if (!data.rows.length){ planTableBody.innerHTML = '<tr><td colspan="10" class="text-muted">No ration-aligned items found.</td></tr>'; }
    data.rows.forEach(r=>{
      const tr = document.createElement('tr');
      tr.innerHTML = '<td>'+esc(r.item_name)+'</td>'+
        '<td>'+esc(r.inv_category||'')+'</td>'+
        '<td>'+esc(r.inv_subcategory||'')+'</td>'+
        '<td>'+num(r.ration_per_family)+'</td>'+
        '<td>'+num(r.needed_total)+' '+esc(r.friendly_unit||'')+'</td>'+
        '<td>'+num(r.available_units)+'</td>'+
        '<td>'+num(r.allocated_total)+' '+esc(r.friendly_unit||'')+'</td>'+
        '<td class="'+(r.shortfall_total>0?'text-danger fw-semibold':'')+'">'+num(r.shortfall_total)+' '+esc(r.friendly_unit||'')+'</td>'+
        '<td>'+num(r.remaining_units)+'</td>'+
        '<td>₱'+num(r.price_per_unit)+'</td>'+
        '<td>₱'+num(r.allocated_cost)+'</td>';
      planTableBody.appendChild(tr);
    });
    summaryEl.innerHTML = '<strong>Families:</strong> '+data.families+' | '+
      (data.barangay_name? ('<strong>Barangay:</strong> '+esc(data.barangay_name)+' | '):'') +
      (data.auto_scaled? '<span class="badge bg-info text-dark">Inventory Auto-Scaled</span> ':'') +
      '<strong>Total Allocated Cost:</strong> ₱'+num(data.total_cost)+' | '+
      '<strong>Coverage:</strong> '+num(data.coverage_pct)+'%';
    renderPacks(data.pack_suggestions||[]);
    lastRows = data.rows || [];
    resultsSection.style.display='block';
  }

  function csvEscape(val){
    const s = (val==null? '': String(val));
    if(/[",\n]/.test(s)) return '"'+s.replace(/"/g,'""')+'"';
    return s;
  }
  function toFixed2(n){ return (typeof n==='number'? n : parseFloat(n||0)).toFixed(2); }

  function exportPlanCSV(){
    if (!lastData || !Array.isArray(lastData.rows)) { alert('Nothing to export. Compute first.'); return; }
    const computedAt = lastComputedAt ? new Date(lastComputedAt) : new Date();
    const ts = computedAt.toISOString().replace('T',' ').substring(0,19);
    const headerLines = [
      ['Computed At', ts],
      ['Barangay', lastData.barangay_name || ''],
      ['Families', lastData.families || ''],
      ['Auto-Scaled', lastData.auto_scaled ? 'Yes' : 'No'],
      ['Total Allocated Cost', toFixed2(lastData.total_cost||0)],
      ['Coverage %', toFixed2(lastData.coverage_pct||0)]
    ];
    const lines = headerLines.map(r=>r.map(csvEscape).join(','));
    lines.push('');
    lines.push(['Item','Inventory Category','Subcategory','Ration/Family','Needed Units','Current Stock','Allocated','Shortfall','Remaining Stock','Cost/Unit','Allocated Cost'].join(','));
    lastData.rows.forEach(r=>{
      lines.push([
        r.item_name,
        r.inv_category||'',
        r.inv_subcategory||'',
        toFixed2(r.ration_per_family),
        toFixed2(r.needed_units),
        toFixed2(r.available_units),
        toFixed2(r.allocated_units),
        toFixed2(r.shortfall_units),
        toFixed2(r.remaining_units),
        toFixed2(r.price_per_unit),
        toFixed2(r.allocated_cost)
      ].map(csvEscape).join(','));
    });
    if (Array.isArray(lastData.pack_suggestions) && lastData.pack_suggestions.length){
      lines.push('');
      lines.push(['Pack Suggestions'].join(','));
      lines.push(['Pack','Type','Families/Pack','Packs Needed','Packs Allocable','Families Covered','Coverage %'].join(','));
      lastData.pack_suggestions.forEach(p=>{
        lines.push([
          p.pack_name,
          p.pack_type,
          toFixed2(p.families_per_pack),
          p.packs_needed,
          p.packs_allocable,
          p.families_covered,
          toFixed2(p.coverage_pct)
        ].map(csvEscape).join(','));
      });
    }
    const csv = lines.join('\r\n');
    const blob = new Blob([csv], {type:'text/csv;charset=utf-8;'});
    const a = document.createElement('a');
    const bname = (lastData.barangay_name ? lastData.barangay_name.replace(/[^A-Za-z0-9_-]+/g,'_') : 'simple');
    const fnameTs = ts.substring(0,10).replace(/-/g,'') + '_' + ts.substring(11,16).replace(':','');
    a.download = 'distribution_plan_'+bname+'_'+fnameTs+'.csv';
    a.href = URL.createObjectURL(blob);
    document.body.appendChild(a); a.click(); a.remove();
    setTimeout(()=>URL.revokeObjectURL(a.href), 1000);
  }

  function renderPacks(packs){
    packsTableBody.innerHTML='';
    if (!packs.length){ packsSection.style.display='none'; return; }
    packs.forEach(p=>{
      const tr=document.createElement('tr');
      tr.innerHTML='<td>'+esc(p.pack_name)+'</td>'+
        '<td>'+esc(p.pack_type)+'</td>'+
        '<td>'+num(p.families_per_pack)+'</td>'+
        '<td>'+p.packs_needed+'</td>'+
        '<td>'+p.packs_allocable+'</td>'+
        '<td>'+p.families_covered+'</td>'+
        '<td>'+num(p.coverage_pct)+'%</td>';
      packsTableBody.appendChild(tr);
    });
    packsSection.style.display='block';
  }

  function esc(s){ return (s||'').replace(/[&<>"']/g,c=>({ '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;' }[c])); }
  function num(n){
    const v = (typeof n==='number') ? n : parseFloat(n||0);
    if (!isFinite(v)) return '0';
    const s = v.toFixed(2);
    return s.replace(/\.00$/,'').replace(/(\.\d)0$/,'$1');
  }

  computeBtn.addEventListener('click', doCompute);
  recomputeBtn.addEventListener('click', doCompute);
  if (closeResultsBtn) closeResultsBtn.addEventListener('click', ()=>{ resultsSection.style.display='none'; });
  if (exportCsvBtn) exportCsvBtn.addEventListener('click', exportPlanCSV);

  // Inventory item addition
  addItemBtn.addEventListener('click', ()=>{
    loadAvailableGoods();
    selectedItemDisplay.value=''; selectedItemId.value=''; selectedItemRation.value=''; confirmAddItemBtn.disabled=true;
    const m = new bootstrap.Modal(addItemModalEl); m.show();
  });

  async function loadAvailableGoods(){
    const exclude = lastRows.map(r=>r.relief_good_id).join(',');
    invTableBody.innerHTML='<tr><td colspan="8" class="text-muted">Loading...</td></tr>';
    try {
      const r = await fetch('api/list_available_goods.php?exclude='+encodeURIComponent(exclude));
      const data = await r.json();
      if(!data.ok) throw new Error('Load failed');
      renderAvailableGoods(data.items||[]);
    } catch(e){ invTableBody.innerHTML='<tr><td colspan="8" class="text-danger">Error: '+e.message+'</td></tr>'; }
  }

  function renderAvailableGoods(items){
    invTableBody.innerHTML='';
    const term = (invSearch.value||'').toLowerCase();
    const filtered = items.filter(it=>{
      if (term){
        const hay = [it.item_name,it.inv_category,it.inv_subcategory,it.unit_size].filter(Boolean).join(' ').toLowerCase();
        return hay.includes(term);
      }
      return true;
    });
    if(!filtered.length){ invTableBody.innerHTML='<tr><td colspan="8" class="text-muted">No matching items.</td></tr>'; return; }
    filtered.forEach(it=>{
      const tr=document.createElement('tr');
      tr.innerHTML='<td>'+esc(it.item_name)+'</td>'+
        '<td>'+esc(it.inv_category||'')+'</td>'+
        '<td>'+esc(it.inv_subcategory||'')+'</td>'+
        '<td>'+it.quantity+'</td>'+
        '<td>'+esc(it.unit||'')+'</td>'+
        '<td>'+esc(it.unit_size||'')+'</td>'+
        '<td>₱'+num(it.price_per_unit||0)+'</td>'+
        '<td><button type="button" class="btn btn-sm btn-outline-success select-inv" data-id="'+it.id+'" data-name="'+esc(it.item_name)+'"><i class="fas fa-plus"></i></button></td>';
      invTableBody.appendChild(tr);
    });
    invTableBody.querySelectorAll('.select-inv').forEach(btn=>{
      btn.addEventListener('click',()=>{
        selectedItemDisplay.value = btn.getAttribute('data-name');
        selectedItemId.value = btn.getAttribute('data-id');
        selectedItemRation.value='';
        confirmAddItemBtn.disabled=false;
        selectedItemRation.focus();
      });
    });
  }
  invSearch.addEventListener('input',()=>{ // re-filter using currently loaded rows in table
    const currentItems=[];
    invTableBody.querySelectorAll('tr').forEach(tr=>{
      const btn=tr.querySelector('.select-inv');
      if(btn){
        currentItems.push({
          id: parseInt(btn.getAttribute('data-id'),10),
          item_name: tr.children[0].textContent,
          inv_category: tr.children[1].textContent,
          inv_subcategory: tr.children[2].textContent,
          quantity: tr.children[3].textContent,
          unit: tr.children[4].textContent,
          unit_size: tr.children[5].textContent,
          price_per_unit: parseFloat((tr.children[6].textContent||'').replace(/[^0-9.]/g,''))
        });
      }
    });
    renderAvailableGoods(currentItems);
  });

  addItemForm.addEventListener('submit',(e)=>{
    e.preventDefault();
    const id = parseInt(selectedItemId.value||'0',10);
    const ration = parseFloat(selectedItemRation.value||'0');
    if(!id || ration<0){ alert('Select item and valid ration'); return; }
    addedItemRations[id]=ration; // store
    // Recompute including added items
    recomputeWithExtras();
    const inst = bootstrap.Modal.getInstance(addItemModalEl); if(inst) inst.hide();
  });

  function recomputeWithExtras(){
    const fam = parseInt(familiesInput.value||'0',10);
    if(!fam){ alert('Enter families count'); return; }
    const overrides = {};
    document.querySelectorAll('.ration-override').forEach(inp=>{
      overrides[inp.getAttribute('data-key')] = parseFloat(inp.value||'0');
    });
    planTableBody.innerHTML = '<tr><td colspan="11" class="text-muted">Computing...</td></tr>';
    const fd = new FormData();
    fd.append('families', fam);
    fd.append('overrides', JSON.stringify(overrides));
    fd.append('item_rations', JSON.stringify(addedItemRations));
    const barangay = barangaySelect.value; if (barangay) fd.append('barangay_name', barangay);
    if (autoScaleChk && autoScaleChk.checked) fd.append('auto_scale_inventory','1');
    fetch('api/compute_distribution.php', {method:'POST', body:fd})
      .then(r=>r.json())
      .then(data=>{ if(!data.ok) throw new Error(data.error||'Failed'); renderResults(data); })
      .catch(e=>{ planTableBody.innerHTML='<tr><td colspan="11" class="text-danger">Error: '+e.message+'</td></tr>'; });
  }

  // Finalize & deduct
  finalizeBtn.addEventListener('click', ()=>{
    if (!lastRows.length) { alert('Compute the plan first.'); return; }
    const m = new bootstrap.Modal(finalizeModalEl); m.show();
  });
  confirmFinalizeBtn.addEventListener('click', async ()=>{
    const fam = parseInt(familiesInput.value||'0',10);
    if(!fam){ alert('Families required'); return; }
    try{
      confirmFinalizeBtn.disabled = true;
      const fd = new FormData();
      fd.append('families', fam);
      fd.append('rows', JSON.stringify(lastRows));
      fd.append('overrides', JSON.stringify(lastOverrides||{}));
      if (barangaySelect && barangaySelect.value) fd.append('barangay_name', barangaySelect.value);
      if (purokSelect && purokSelect.value) fd.append('purok_name', purokSelect.value);
      fd.append('deduct', deductChk.checked ? '1' : '0');
      const r = await fetch('api/finalize_distribution.php', {method:'POST', body: fd});
      const data = await r.json();
      if (!data.ok) throw new Error(data.error||'Failed to finalize');
      const inst = bootstrap.Modal.getInstance(finalizeModalEl); if(inst) inst.hide();
      alert('Distribution finalized. Event ID: '+data.event_id);
    }catch(e){ alert('Error: '+e.message); }
    finally{ confirmFinalizeBtn.disabled=false; }
  });

  // Barangay selection load & change handlers
  const barangayFilter = document.getElementById('barangayFilter');
  const brgyRefreshBtn = document.getElementById('brgyRefreshBtn');
  let barangayListCache = [];
  // Seed from server preloaded list for instant availability
  window.__preloadedBarangays = window.__preloadedBarangays || <?php echo json_encode($preloadBarangays); ?>;
  barangayListCache = Array.isArray(window.__preloadedBarangays) ? window.__preloadedBarangays : [];

  function applyBarangayFilter(){
    const q = (barangayFilter.value||'').toLowerCase();
    const current = barangaySelect.value;
    // Rebuild options with filter applied
    const opts = ['<option value="">-- Select Barangay --</option>'];
    barangayListCache.forEach(b=>{
      const name = String(b.barangay||'');
      if (!q || name.toLowerCase().includes(q)) {
        const residents = parseInt(b.resident_count||0,10);
        const fams = parseInt(b.total_family_members||0,10);
        const label = name + ( (fams>0||residents>0) ? ` (${fams>0?fams:residents} families)` : '' );
        const val = name.replace(/"/g,'&quot;');
        opts.push(`<option value="${val}" data-residents="${residents}" data-families="${fams}">${label}</option>`);
      }
    });
    barangaySelect.innerHTML = opts.join('');
    // Restore selection if still present after filter
    if (current && Array.from(barangaySelect.options).some(o=>o.value===current)) {
      barangaySelect.value = current;
    }
  }

  async function loadBarangays(preserveSelection=true){
    try {
      const prev = preserveSelection ? barangaySelect.value : '';
      barangaySelect.innerHTML = '<option value="">Loading…</option>';
      barangayStats.textContent = 'Loading barangays…';
      const r = await fetch('api/get_barangays.php');
      const data = await r.json();
      if(!data.ok) throw new Error('Load failed');
      const list = Array.isArray(data.barangays) ? data.barangays : [];
      if (list.length === 0) {
        barangayStats.textContent = 'No barangays found. Please add entries in Barangay Liga.';
        barangaySelect.innerHTML = '<option value="">-- Select Barangay --</option>';
        barangayListCache = [];
        return;
      }
      barangayListCache = list;
      applyBarangayFilter();
      // Restore previous selection if possible
      if (prev && Array.from(barangaySelect.options).some(o=>o.value===prev)) {
        barangaySelect.value = prev;
      }
      barangayStats.textContent = '';
    } catch(e){
      console.error('Barangay load error:', e);
      barangaySelect.innerHTML = '<option value="">-- Select Barangay --</option>';
      barangayStats.textContent='Failed to load barangays';
    }
  }
  barangayFilter.addEventListener('input', applyBarangayFilter);
  brgyRefreshBtn.addEventListener('click', ()=> loadBarangays(false));
  // Build initial list from preloaded cache without waiting for fetch
  applyBarangayFilter();
  barangaySelect.addEventListener('change', async ()=>{
    const val = barangaySelect.value;
    if(!val){
      barangayStats.textContent='';
      familiesInput.readOnly = false;
      familiesInput.classList.remove('bg-light');
      purokSelect.innerHTML='<option value="">-- Select Purok --</option>';
      purokSelect.disabled=true;
      return;
    }
    const opt = barangaySelect.selectedOptions[0];
    const fams = parseInt(opt?.dataset?.families||'0',10);
    const residents = parseInt(opt?.dataset?.residents||'0',10);
    const useVal = fams>0 ? fams : residents;
    if (useVal > 0){
      familiesInput.value = useVal;
      barangayStats.innerHTML = '<span class="text-muted">'+(fams>0?('Families: '+fams):('Residents: '+residents))+' (auto-set)</span>';
      familiesInput.readOnly = true;
      familiesInput.classList.add('bg-light');
    }
    // Load puroks for barangay
    try {
      purokSelect.disabled = true;
      purokSelect.innerHTML = '<option value="">Loading...</option>';
      const r = await fetch('api/get_puroks.php?barangay='+encodeURIComponent(val));
      const data = await r.json();
      purokSelect.innerHTML = '<option value="">-- Select Purok --</option>';
      if (data.ok && Array.isArray(data.puroks)){
        data.puroks.forEach(p=>{
          const o=document.createElement('option'); o.value=p.purok; o.textContent=p.purok+' ('+(p.resident_count||0)+' residents)';
          purokSelect.appendChild(o);
        });
      }
      purokSelect.disabled = false;
    } catch(e){ purokSelect.innerHTML='<option value="">-- Select Purok --</option>'; purokSelect.disabled=true; }
  });
  loadBarangays();

})();
</script>
<script>
(function(){
  // Simple module script
  const s_computeBtn = document.getElementById('s_computeBtn');
  const s_recomputeBtn = document.getElementById('s_recomputeBtn');
  const s_resultsSection = document.getElementById('s_resultsSection');
  const s_planTableBody = document.querySelector('#s_planTable tbody');
  const s_summaryEl = document.getElementById('s_summary');
  const s_packsSection = document.getElementById('s_packsSection');
  const s_packsTableBody = document.querySelector('#s_packsTable tbody');
  const s_addItemBtn = document.getElementById('s_addItemBtn');
  const s_addItemModalEl = document.getElementById('s_addItemModal');
  const s_invTableBody = document.querySelector('#s_invTable tbody');
  const s_invSearch = document.getElementById('s_invSearch');
  const s_selectedItemDisplay = document.getElementById('s_selectedItemDisplay');
  const s_selectedItemId = document.getElementById('s_selectedItemId');
  const s_selectedItemRation = document.getElementById('s_selectedItemRation');
  const s_confirmAddItemBtn = document.getElementById('s_confirmAddItemBtn');
  const s_addItemForm = document.getElementById('s_addItemForm');
  const s_finalizeBtn = document.getElementById('s_finalizeBtn');
  const familiesInput = document.getElementById('s_familiesInput');
  const s_autoScaleChk = document.getElementById('s_autoScaleChk');
  const s_closeResultsBtn = document.getElementById('s_closeResultsBtn');
  const s_exportCsvBtn = document.getElementById('s_exportCsvBtn');
  let s_addedItemRations = {};
  let s_lastRows = [];
  let s_lastOverrides = {};
  let s_lastData = null; let s_lastComputedAt = null;

  async function s_doCompute(){
    const fam = parseInt(familiesInput.value||'0',10);
    if (!fam || fam < 1){ alert('Enter families count'); return; }
    const overrides = {};
    document.querySelectorAll('.s-ration-override').forEach(inp=>{
      overrides[inp.getAttribute('data-key')] = parseFloat(inp.value||'0');
    });
    s_lastOverrides = overrides;
    s_planTableBody.innerHTML = '<tr><td colspan="11" class="text-muted">Computing...</td></tr>';
    try{
      const fd = new FormData();
      fd.append('families', fam);
      fd.append('overrides', JSON.stringify(overrides));
      if (s_autoScaleChk && s_autoScaleChk.checked) fd.append('auto_scale_inventory','1');
      if (Object.keys(s_addedItemRations).length){ fd.append('item_rations', JSON.stringify(s_addedItemRations)); }
      const r = await fetch('api/compute_distribution.php', {method:'POST', body: fd});
      const data = await r.json();
      if (!data.ok) throw new Error(data.error||'Failed');
      s_lastData = data; s_lastComputedAt = new Date();
      s_renderResults(data);
    }catch(e){ s_planTableBody.innerHTML = '<tr><td colspan="11" class="text-danger">Error: '+e.message+'</td></tr>'; }
  }

  function s_renderResults(data){
    s_planTableBody.innerHTML='';
    if (!data.rows.length){ s_planTableBody.innerHTML = '<tr><td colspan="11" class="text-muted">No ration-aligned items found.</td></tr>'; }
    data.rows.forEach(r=>{
      const tr = document.createElement('tr');
      tr.innerHTML = '<td>'+s_esc(r.item_name)+'</td>'+
        '<td>'+s_esc(r.inv_category||'')+'</td>'+
        '<td>'+s_esc(r.inv_subcategory||'')+'</td>'+
        '<td>'+s_num(r.ration_per_family)+'</td>'+
        '<td>'+s_num(r.needed_total)+' '+s_esc(r.friendly_unit||'')+'</td>'+
        '<td>'+s_num(r.available_units)+'</td>'+
        '<td>'+s_num(r.allocated_total)+' '+s_esc(r.friendly_unit||'')+'</td>'+
        '<td class="'+(r.shortfall_total>0?'text-danger fw-semibold':'')+'">'+s_num(r.shortfall_total)+' '+s_esc(r.friendly_unit||'')+'</td>'+
        '<td>'+s_num(r.remaining_units)+'</td>'+
        '<td>₱'+s_num(r.price_per_unit)+'</td>'+
        '<td>₱'+s_num(r.allocated_cost)+'</td>';
      s_planTableBody.appendChild(tr);
    });
    s_summaryEl.innerHTML = '<strong>Families:</strong> '+data.families+' | '+
      (data.auto_scaled? '<span class="badge bg-info text-dark">Inventory Auto-Scaled</span> ':'') +
      '<strong>Total Allocated Cost:</strong> ₱'+s_num(data.total_cost)+' | '+
      '<strong>Coverage:</strong> '+s_num(data.coverage_pct)+'%';
    s_renderPacks(data.pack_suggestions||[]);
    s_lastRows = data.rows || [];
    s_resultsSection.style.display='block';
  }

  function s_renderPacks(packs){
    s_packsTableBody.innerHTML='';
    if (!packs.length){ s_packsSection.style.display='none'; return; }
    packs.forEach(p=>{
      const tr=document.createElement('tr');
      tr.innerHTML='<td>'+s_esc(p.pack_name)+'</td>'+
        '<td>'+s_esc(p.pack_type)+'</td>'+
        '<td>'+s_num(p.families_per_pack)+'</td>'+
        '<td>'+p.packs_needed+'</td>'+
        '<td>'+p.packs_allocable+'</td>'+
        '<td>'+p.families_covered+'</td>'+
        '<td>'+s_num(p.coverage_pct)+'%</td>';
      s_packsTableBody.appendChild(tr);
    });
    s_packsSection.style.display='block';
  }

  function s_esc(s){ return (s||'').replace(/[&<>"']/g,c=>({ '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;' }[c])); }
  function s_num(n){
    const v = (typeof n==='number') ? n : parseFloat(n||0);
    if (!isFinite(v)) return '0';
    const s = v.toFixed(2);
    return s.replace(/\.00$/,'').replace(/(\.\d)0$/,'$1');
  }

  s_computeBtn.addEventListener('click', s_doCompute);
  s_recomputeBtn.addEventListener('click', s_doCompute);
  if (s_closeResultsBtn) s_closeResultsBtn.addEventListener('click', ()=>{ s_resultsSection.style.display='none'; });
  function s_csvEscape(val){ const s=(val==null?'':String(val)); return /[",\n]/.test(s) ? '"'+s.replace(/"/g,'""')+'"' : s; }
  function s_toFixed2(n){ return (typeof n==='number'? n : parseFloat(n||0)).toFixed(2); }
  function s_exportPlanCSV(){
    if (!s_lastData || !Array.isArray(s_lastData.rows)) { alert('Nothing to export. Compute first.'); return; }
    const computedAt = s_lastComputedAt ? new Date(s_lastComputedAt) : new Date();
    const ts = computedAt.toISOString().replace('T',' ').substring(0,19);
    const lines = [];
    [['Computed At',ts],['Families', s_lastData.families||''],['Auto-Scaled', s_lastData.auto_scaled?'Yes':'No'],['Total Allocated Cost', s_toFixed2(s_lastData.total_cost||0)],['Coverage %', s_toFixed2(s_lastData.coverage_pct||0)]].forEach(r=>lines.push(r.map(s_csvEscape).join(',')));
    lines.push('');
    lines.push(['Item','Inventory Category','Subcategory','Ration/Family','Needed Units','Current Stock','Allocated','Shortfall','Remaining Stock','Cost/Unit','Allocated Cost'].join(','));
    s_lastData.rows.forEach(r=>{
      lines.push([
        r.item_name,
        r.inv_category||'',
        r.inv_subcategory||'',
        s_toFixed2(r.ration_per_family),
        s_toFixed2(r.needed_units),
        s_toFixed2(r.available_units),
        s_toFixed2(r.allocated_units),
        s_toFixed2(r.shortfall_units),
        s_toFixed2(r.remaining_units),
        s_toFixed2(r.price_per_unit),
        s_toFixed2(r.allocated_cost)
      ].map(s_csvEscape).join(','));
    });
    if (Array.isArray(s_lastData.pack_suggestions) && s_lastData.pack_suggestions.length){
      lines.push(''); lines.push(['Pack Suggestions'].join(','));
      lines.push(['Pack','Type','Families/Pack','Packs Needed','Packs Allocable','Families Covered','Coverage %'].join(','));
      s_lastData.pack_suggestions.forEach(p=>{
        lines.push([p.pack_name,p.pack_type,s_toFixed2(p.families_per_pack),p.packs_needed,p.packs_allocable,p.families_covered,s_toFixed2(p.coverage_pct)].map(s_csvEscape).join(','));
      });
    }
    const csv = lines.join('\r\n');
    const blob = new Blob([csv], {type:'text/csv;charset=utf-8;'});
    const a = document.createElement('a');
    const fnameTs = ts.substring(0,10).replace(/-/g,'') + '_' + ts.substring(11,16).replace(':','');
    a.download = 'distribution_plan_simple_'+fnameTs+'.csv';
    a.href = URL.createObjectURL(blob);
    document.body.appendChild(a); a.click(); a.remove();
    setTimeout(()=>URL.revokeObjectURL(a.href), 1000);
  }
  if (s_exportCsvBtn) s_exportCsvBtn.addEventListener('click', s_exportPlanCSV);

  // Inventory item addition (Simple)
  s_addItemBtn.addEventListener('click', ()=>{
    s_loadAvailableGoods();
    s_selectedItemDisplay.value=''; s_selectedItemId.value=''; s_selectedItemRation.value=''; s_confirmAddItemBtn.disabled=true;
    const m = new bootstrap.Modal(s_addItemModalEl); m.show();
  });

  async function s_loadAvailableGoods(){
    const exclude = s_lastRows.map(r=>r.relief_good_id).join(',');
    s_invTableBody.innerHTML='<tr><td colspan="8" class="text-muted">Loading...</td></tr>';
    try {
      const r = await fetch('api/list_available_goods.php?exclude='+encodeURIComponent(exclude));
      const data = await r.json();
      if(!data.ok) throw new Error('Load failed');
      s_renderAvailableGoods(data.items||[]);
    } catch(e){ s_invTableBody.innerHTML='<tr><td colspan="8" class="text-danger">Error: '+e.message+'</td></tr>'; }
  }

  function s_renderAvailableGoods(items){
    s_invTableBody.innerHTML='';
    const term = (s_invSearch.value||'').toLowerCase();
    const filtered = items.filter(it=>{
      if (term){
        const hay = [it.item_name,it.inv_category,it.inv_subcategory,it.unit_size].filter(Boolean).join(' ').toLowerCase();
        return hay.includes(term);
      }
      return true;
    });
    if(!filtered.length){ s_invTableBody.innerHTML='<tr><td colspan="8" class="text-muted">No matching items.</td></tr>'; return; }
    filtered.forEach(it=>{
      const tr=document.createElement('tr');
      tr.innerHTML='<td>'+s_esc(it.item_name)+'</td>'+
        '<td>'+s_esc(it.inv_category||'')+'</td>'+
        '<td>'+s_esc(it.inv_subcategory||'')+'</td>'+
        '<td>'+it.quantity+'</td>'+
        '<td>'+s_esc(it.unit||'')+'</td>'+
        '<td>'+s_esc(it.unit_size||'')+'</td>'+
        '<td>₱'+s_num(it.price_per_unit||0)+'</td>'+
        '<td><button type="button" class="btn btn-sm btn-outline-success s-select-inv" data-id="'+it.id+'" data-name="'+s_esc(it.item_name)+'"><i class="fas fa-plus"></i></button></td>';
      s_invTableBody.appendChild(tr);
    });
    s_invTableBody.querySelectorAll('.s-select-inv').forEach(btn=>{
      btn.addEventListener('click',()=>{
        s_selectedItemDisplay.value = btn.getAttribute('data-name');
        s_selectedItemId.value = btn.getAttribute('data-id');
        s_selectedItemRation.value='';
        s_confirmAddItemBtn.disabled=false;
        s_selectedItemRation.focus();
      });
    });
  }
  s_invSearch.addEventListener('input',()=>{ // re-filter using currently loaded rows in table
    const currentItems=[];
    s_invTableBody.querySelectorAll('tr').forEach(tr=>{
      const btn=tr.querySelector('.s-select-inv');
      if(btn){
        currentItems.push({
          id: parseInt(btn.getAttribute('data-id'),10),
          item_name: tr.children[0].textContent,
          inv_category: tr.children[1].textContent,
          inv_subcategory: tr.children[2].textContent,
          quantity: tr.children[3].textContent,
          unit: tr.children[4].textContent,
          unit_size: tr.children[5].textContent,
          price_per_unit: parseFloat((tr.children[6].textContent||'').replace(/[^0-9.]/g,''))
        });
      }
    });
    s_renderAvailableGoods(currentItems);
  });

  s_addItemForm.addEventListener('submit',(e)=>{
    e.preventDefault();
    const id = parseInt(s_selectedItemId.value||'0',10);
    const ration = parseFloat(s_selectedItemRation.value||'0');
    if(!id || ration<0){ alert('Select item and valid ration'); return; }
    s_addedItemRations[id]=ration; // store
    // Recompute including added items
    s_recomputeWithExtras();
    const inst = bootstrap.Modal.getInstance(s_addItemModalEl); if(inst) inst.hide();
  });

  function s_recomputeWithExtras(){
    const fam = parseInt(familiesInput.value||'0',10);
    if(!fam){ alert('Enter families count'); return; }
    const overrides = {};
    document.querySelectorAll('.s-ration-override').forEach(inp=>{
      overrides[inp.getAttribute('data-key')] = parseFloat(inp.value||'0');
    });
    s_lastOverrides = overrides;
    s_planTableBody.innerHTML = '<tr><td colspan="11" class="text-muted">Computing...</td></tr>';
    const fd = new FormData();
    fd.append('families', fam);
    fd.append('overrides', JSON.stringify(overrides));
    fd.append('item_rations', JSON.stringify(s_addedItemRations));
    if (s_autoScaleChk && s_autoScaleChk.checked) fd.append('auto_scale_inventory','1');
    fetch('api/compute_distribution.php', {method:'POST', body:fd})
      .then(r=>r.json())
      .then(data=>{ if(!data.ok) throw new Error(data.error||'Failed'); s_renderResults(data); })
      .catch(e=>{ s_planTableBody.innerHTML='<tr><td colspan="11" class="text-danger">Error: '+e.message+'</td></tr>'; });
  }

  // Finalize & deduct (Simple)
  s_finalizeBtn.addEventListener('click', ()=>{
    if (!s_lastRows.length) { alert('Compute the plan first.'); return; }
    // Reuse barangay finalize modal elements? No, simple reuses same modal as barangay would conflict.
    // We'll temporarily reuse the barangay finalize modal if present to avoid extra markup duplication.
    // But we already have a barangay finalize modal; using it here might confuse barangay fields. So we use a quick confirm.
    if (!confirm('Finalize and deduct stock for the simple plan?')) return;
    s_doFinalize();
  });

  async function s_doFinalize(){
    const fam = parseInt(familiesInput.value||'0',10);
    if(!fam){ alert('Families required'); return; }
    try{
      const fd = new FormData();
      fd.append('families', fam);
      fd.append('rows', JSON.stringify(s_lastRows));
      fd.append('overrides', JSON.stringify(s_lastOverrides||{}));
      fd.append('deduct', '1');
      const r = await fetch('api/finalize_distribution.php', {method:'POST', body: fd});
      const data = await r.json();
      if (!data.ok) throw new Error(data.error||'Failed to finalize');
      alert('Distribution finalized. Event ID: '+data.event_id);
    }catch(e){ alert('Error: '+e.message); }
  }

})();
</script>
<?php require_once __DIR__ . '/includes/footer.php'; ?>